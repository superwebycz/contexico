<?php

namespace App\Modules;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\ModuleStatus;
use App\Models\ApiClient;
use App\Models\Module;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Activation, deactivation and token rotation of modules. The token and the webhook secret are returned once
 * and never logged or audited; only the SHA-256 of the token is stored (P-21).
 */
class ModuleActivation
{
    public const TOKEN_PREFIX = 'ctx_';

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @return array{module: Module, token: string|null, secret: string|null}
     */
    public function activate(Request $request, Module $module, User $admin): array
    {
        return DB::transaction(function () use ($request, $module, $admin) {
            $locked = Module::query()->lockForUpdate()->findOrFail($module->id);

            if (! in_array($locked->status, [ModuleStatus::Inactive, ModuleStatus::NeedsReview], true) || $locked->manifest === null) {
                throw new ConflictHttpException(__('dms.modules.errors.cannot_activate'));
            }

            $reapproval = $locked->status === ModuleStatus::NeedsReview;
            $scopes = $locked->requestedScopes();
            $events = $locked->requestedEvents();
            $addressed = self::needsAddress($locked, $events);
            $secret = $addressed && ($locked->webhook_secret === null || ! $reapproval) ? self::secret() : null;

            $locked->forceFill([
                'status' => ModuleStatus::Active, 'status_reason' => null, 'granted_scopes' => $scopes, 'granted_events' => $events,
                'webhook_url' => $addressed ? $locked->manifest['webhook_url'] : null,
                'webhook_secret' => $addressed ? ($secret ?? $locked->webhook_secret) : null,
                'activated_by' => $admin->id, 'activated_at' => $reapproval && $locked->activated_at !== null ? $locked->activated_at : Carbon::now(),
            ])->save();

            $token = null;
            $client = ApiClient::query()->where('module_id', $locked->id)->lockForUpdate()->first();

            if ($reapproval && $client !== null && $client->revoked_at === null) {
                $client->forceFill(['scopes' => $scopes])->save();
            } else {
                $token = $this->issue($locked, $client, $scopes);
            }

            $this->audit->recordModule($request, $reapproval ? AuditEventType::ModuleReapproved : AuditEventType::ModuleActivated, $locked, ['scopes' => $scopes, 'events' => $events]);

            return ['module' => $locked->refresh(), 'token' => $token, 'secret' => $secret];
        });
    }

    public function deactivate(Request $request, Module $module): Module
    {
        return DB::transaction(function () use ($request, $module) {
            $locked = Module::query()->lockForUpdate()->findOrFail($module->id);

            if (! in_array($locked->status, [ModuleStatus::Active, ModuleStatus::NeedsReview, ModuleStatus::Missing], true)) {
                throw new ConflictHttpException(__('dms.modules.errors.not_active'));
            }

            ApiClient::query()->where('module_id', $locked->id)->whereNull('revoked_at')->update(['revoked_at' => Carbon::now()]);
            $locked->forceFill(['status' => $locked->manifest === null ? ModuleStatus::Invalid : ModuleStatus::Inactive, 'granted_scopes' => null, 'granted_events' => null, 'webhook_url' => null, 'webhook_secret' => null])->save();
            event(new ModuleDeactivated($locked->id));
            $this->audit->recordModule($request, AuditEventType::ModuleDeactivated, $locked);

            return $locked;
        });
    }

    /**
     * @return array{module: Module, token: string, secret: string|null}
     */
    public function rotate(Request $request, Module $module): array
    {
        return DB::transaction(function () use ($request, $module) {
            $locked = Module::query()->lockForUpdate()->findOrFail($module->id);

            if (! in_array($locked->status, [ModuleStatus::Active, ModuleStatus::NeedsReview, ModuleStatus::Missing], true)) {
                throw new ConflictHttpException(__('dms.modules.errors.not_active'));
            }

            $client = ApiClient::query()->where('module_id', $locked->id)->lockForUpdate()->first();
            $token = $this->issue($locked, $client, $locked->granted_scopes ?? []);
            $secret = self::needsAddress($locked, $locked->granted_events ?? []) && $locked->webhook_url !== null ? self::secret() : null;

            if ($secret !== null) {
                $locked->forceFill(['webhook_secret' => $secret])->save();
            }

            $this->audit->recordModule($request, AuditEventType::ModuleTokenRotated, $locked);

            return ['module' => $locked->refresh(), 'token' => $token, 'secret' => $secret];
        });
    }

    /**
     * The core sends events or asks about capabilities (milestone 20) at the approved webhook URL, signed with the secret.
     *
     * @param  list<string>  $events
     */
    private static function needsAddress(Module $module, array $events): bool
    {
        return ($events !== [] || ModuleCapabilities::of($module) !== []) && is_string(($module->manifest ?? [])['webhook_url'] ?? null);
    }

    /**
     * @param  list<string>  $scopes
     */
    private function issue(Module $module, ?ApiClient $client, array $scopes): string
    {
        $token = self::TOKEN_PREFIX.Str::random(48);
        ($client ?? (new ApiClient)->forceFill(['module_id' => $module->id]))->forceFill([
            'name' => $module->name, 'token_prefix' => substr($token, 0, 12), 'token_hash' => hash('sha256', $token), 'scopes' => $scopes,
            'revoked_at' => null, 'last_used_at' => null, 'last_used_ip' => null,
        ])->save();

        return $token;
    }

    private static function secret(): string
    {
        return 'whsec_'.Str::random(48);
    }
}
