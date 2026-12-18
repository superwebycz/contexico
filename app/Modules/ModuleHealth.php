<?php

namespace App\Modules;

use App\Enums\DeliveryStatus;
use App\Enums\ModuleStatus;
use App\Models\Module;
use App\Models\WebhookDelivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Health of the active modules for Administration → System status and the module list, read only from the
 * webhook outbox and the usage reports (the module itself is never called). Only the host of the webhook
 * address is shown: no path, query or credentials.
 */
class ModuleHealth
{
    public const FAILED_WITHIN_SECONDS = 3600;

    public const PENDING_AFTER_SECONDS = 600;

    public const FAILED_IN_A_ROW = 5;

    public const NO_SUCCESS_SECONDS = 86400;

    /**
     * @return list<array<string, mixed>>
     */
    public function report(): array
    {
        return array_values(Module::query()->where('status', ModuleStatus::Active->value)->orderBy('name')->orderBy('slug')->get()
            ->map(fn (Module $module) => $this->of($module))->all());
    }

    /**
     * @return array{slug: string, name: string, host: string|null, status: string, rule: string, message: string, advice: string|null, last_delivered_at: Carbon|null, pending: int, failed: int, reports_usage: bool, last_usage_report_at: Carbon|null}
     */
    public function of(Module $module): array
    {
        $now = Carbon::now();
        $undelivered = [DeliveryStatus::Pending->value, DeliveryStatus::Failed->value];
        $lastDelivered = $this->deliveries($module)->max('delivered_at');
        $lastFailure = $this->deliveries($module)->whereIn('status', $undelivered)->whereNotNull('last_error')
            ->orderByDesc('updated_at')->orderByDesc('id')->first(['id', 'last_error', 'last_status_code', 'updated_at']);
        $recentErrors = $this->deliveries($module)->where('attempts', '>', 0)->whereIn('status', [...$undelivered, DeliveryStatus::Delivered->value])
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::FAILED_IN_A_ROW)->pluck('last_error');
        $oldestWaiting = $this->deliveries($module)->whereIn('status', $undelivered)
            ->when($lastDelivered !== null, fn (Builder $query) => $query->where('created_at', '>', $lastDelivered))->min('created_at');

        [$status, $rule] = match (true) {
            ! $this->deliveries($module)->exists() => ['ok', 'no_events'],
            $recentErrors->count() >= self::FAILED_IN_A_ROW && $recentErrors->every(fn (mixed $error) => $error !== null) => ['error', 'failed_in_a_row'],
            $oldestWaiting !== null && Carbon::parse($oldestWaiting)->lte($now->copy()->subSeconds(self::NO_SUCCESS_SECONDS)) => ['error', 'no_success'],
            $lastFailure !== null && $lastFailure->updated_at !== null && $lastFailure->updated_at->gte($now->copy()->subSeconds(self::FAILED_WITHIN_SECONDS)) => ['warning', 'failed_recently'],
            $this->deliveries($module)->where('status', DeliveryStatus::Pending->value)->where('created_at', '<', $now->copy()->subSeconds(self::PENDING_AFTER_SECONDS))->exists() => ['warning', 'pending_too_long'],
            default => ['ok', 'delivering'],
        };
        $cause = match (true) {
            $status === 'ok' => null,
            $lastFailure === null => 'not_dispatched',
            in_array($lastFailure->last_error, ['connect_failed', 'timeout'], true) => 'unreachable',
            $lastFailure->last_error === 'blocked_address' => 'blocked',
            $lastFailure->last_error === 'non_2xx' => 'rejected',
            default => 'failing',
        };
        $host = parse_url((string) $module->webhook_url, PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : null;
        $reportsUsage = in_array('usage:write', $module->granted_scopes ?? [], true);
        $lastReport = $reportsUsage ? DB::table('module_usage')->where('module_id', $module->id)->max('updated_at') : null;

        return [
            'slug' => $module->slug,
            'name' => $module->displayName(),
            'host' => $host,
            'status' => $status,
            'rule' => $rule,
            'message' => self::text('dms.system.modules.rules.'.$rule, ['minutes' => intdiv(self::PENDING_AFTER_SECONDS, 60), 'count' => self::FAILED_IN_A_ROW, 'hours' => intdiv(self::NO_SUCCESS_SECONDS, 3600)]),
            'advice' => $cause === null ? null : self::text('dms.system.modules.advice.'.$cause, ['host' => $host ?? '–', 'code' => (string) ($lastFailure->last_status_code ?? '–'), 'error' => (string) ($lastFailure->last_error ?? '–')]),
            'last_delivered_at' => $lastDelivered === null ? null : Carbon::parse($lastDelivered),
            'pending' => $this->deliveries($module)->where('status', DeliveryStatus::Pending->value)->count(),
            'failed' => $this->deliveries($module)->where('status', DeliveryStatus::Failed->value)->count(),
            'reports_usage' => $reportsUsage,
            'last_usage_report_at' => $lastReport === null ? null : Carbon::parse($lastReport),
        ];
    }

    /**
     * @param  array<string, int|string>  $params
     */
    private static function text(string $key, array $params): string
    {
        $text = __($key, $params);

        return is_string($text) ? $text : $key;
    }

    /**
     * @return Builder<WebhookDelivery>
     */
    private function deliveries(Module $module): Builder
    {
        return WebhookDelivery::query()->where('module_id', $module->id);
    }
}
