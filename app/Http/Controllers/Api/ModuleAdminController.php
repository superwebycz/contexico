<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Http\Resources\ModuleResource;
use App\Jobs\ScanModules;
use App\Models\Module;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Modules\ModuleActivation;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleSettings;
use App\Modules\ModuleUsage;
use App\Webhooks\ModuleClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Administration of the module registry. The token and webhook secret leave the server only in the single
 * response of an activation or rotation (Cache-Control: no-store).
 */
class ModuleAdminController extends Controller
{
    public function __construct(private readonly ModuleRegistry $registry, private readonly ModuleActivation $activation, private readonly AuditLog $audit, private readonly ModuleSettings $settings, private readonly ModuleClient $client, private readonly ModuleUsage $usage) {}

    public function index(): AnonymousResourceCollection
    {
        return ModuleResource::collection(Module::query()->with('client')->withDeliverySummary()->orderBy('name')->orderBy('slug')->get());
    }

    public function show(Module $module): ModuleResource
    {
        return new ModuleResource(Module::query()->with('client')->withDeliverySummary()->findOrFail($module->id));
    }

    public function deliveries(Module $module): JsonResponse
    {
        $deliveries = $module->deliveries()->with('event')->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => $deliveries->map(fn (WebhookDelivery $delivery) => [
            'id' => $delivery->id,
            'event' => ['id' => $delivery->event->uid, 'type' => $delivery->event->type, 'occurred_at' => $delivery->event->occurred_at],
            'status' => $delivery->status->value,
            'attempts' => $delivery->attempts,
            'last_status_code' => $delivery->last_status_code,
            'last_error' => $delivery->last_error,
            'next_attempt_at' => $delivery->next_attempt_at,
            'delivered_at' => $delivery->delivered_at,
            'created_at' => $delivery->created_at,
        ])->all()]);
    }

    public function status(): JsonResponse
    {
        return response()->json(['data' => [
            'enabled' => (bool) config('contexico.modules.enabled'),
            'path' => (string) config('contexico.modules.path'),
            'problems' => $this->registry->problems(),
            'last_scan' => Cache::get(ModuleRegistry::LAST_SCAN),
        ]]);
    }

    public function scan(Request $request): JsonResponse
    {
        $lock = ModuleRegistry::lock();

        if (! $lock->get()) {
            return response()->json(['message' => __('dms.modules.scan_running'), 'data' => ['result' => 'already_running']]);
        }

        $lock->release();
        $this->audit->recordModuleScan($request);
        ScanModules::dispatch();

        return response()->json(['data' => ['result' => 'started']], 202);
    }

    public function activate(Request $request, Module $module): JsonResponse
    {
        $result = $this->activation->activate($request, $module, $this->admin($request));

        return (new ModuleResource($result['module']->load('client')))
            ->additional(['meta' => ['token' => $result['token'], 'webhook_secret' => $result['secret']]])
            ->response()->header('Cache-Control', 'no-store');
    }

    public function deactivate(Request $request, Module $module): ModuleResource
    {
        return new ModuleResource($this->activation->deactivate($request, $module)->load('client'));
    }

    public function rotate(Request $request, Module $module): JsonResponse
    {
        $result = $this->activation->rotate($request, $module);

        return (new ModuleResource($result['module']->load('client')))
            ->additional(['meta' => ['token' => $result['token'], 'webhook_secret' => $result['secret']]])
            ->response()->header('Cache-Control', 'no-store');
    }

    public function settings(Module $module): JsonResponse
    {
        return response()->json(['data' => $this->settings->present($module)]);
    }

    public function updateSettings(Request $request, Module $module): JsonResponse
    {
        $data = $request->validate(['values' => ['present', 'array'], 'clear' => ['sometimes', 'array', 'list'], 'clear.*' => ['string'], 'only' => ['sometimes', 'array', 'list'], 'only.*' => ['string'], 'acknowledge' => ['sometimes', 'boolean']]);
        $only = isset($data['only']) ? array_values(array_map('strval', (array) $data['only'])) : null;
        $result = $this->settings->update($request, $module, (array) $data['values'], array_values(array_map('strval', (array) ($data['clear'] ?? []))), $only, (bool) ($data['acknowledge'] ?? false));

        return response()->json(['data' => [...$this->settings->present($module->refresh()), 'changed' => $result['changed'], 'ignored' => $result['ignored'],
            'warning' => $result['ignored'] === [] ? null : __('dms.modules.overridden_ignored', ['keys' => implode(', ', $result['ignored'])])]]);
    }

    /**
     * The settings for a question to the module: a new key needs the administrator's confirmation of the
     * module's address. Whether a secret may go over http is decided by ModuleClient on the address it
     * connects to (one resolution).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function questionPayload(Request $request, Module $module, array $data): array
    {
        $values = (array) ($data['values'] ?? []);
        if (ModuleSettings::newSecretGiven($module, $values)) {
            $this->settings->requireAcknowledgement($request, $module, (bool) ($data['acknowledge'] ?? false));
        }

        return $this->settings->draft($module, $values);
    }

    private static function insecure(): JsonResponse
    {
        return response()->json(['error' => ['code' => 'insecure_remote', 'message' => __('dms.modules.insecure_remote')]], 422);
    }

    /**
     * Options of a field from the module (e.g. the models the entered key may use); nothing is saved.
     */
    public function settingsOptions(Request $request, Module $module): JsonResponse
    {
        $data = $request->validate(['field' => ['required', 'string', 'max:40'], 'values' => ['sometimes', 'array'], 'acknowledge' => ['sometimes', 'boolean']]);
        $field = collect(ModuleSettings::fields($module))->firstWhere('key', $data['field']);
        abort_if($field === null || ! $field['options_from_module'], 422, 'This field has no options from the module.');
        $settings = $this->questionPayload($request, $module, $data);

        $answer = $this->client->options($module, $field['key'], $settings, ModuleSettings::carriesSecret($module, $settings));
        if (! $answer['ok'] && $answer['error'] === 'insecure_remote') {
            return self::insecure();
        }
        if (! $answer['ok']) {
            return response()->json(['error' => ['code' => $answer['error'], 'message' => __('dms.modules.client_errors.'.$answer['error'])]], 502);
        }
        $error = $answer['data']['error'] ?? null;
        $options = [];
        foreach (array_slice(is_array($answer['data']['options'] ?? null) ? $answer['data']['options'] : [], 0, 200) as $option) {
            if (is_array($option) && is_string($option['value'] ?? null) && $option['value'] !== '' && mb_strlen($option['value']) <= 200) {
                $options[] = ['value' => $option['value'], 'label' => mb_substr(strip_tags(is_string($option['label'] ?? null) ? $option['label'] : $option['value']), 0, 120)];
            }
        }

        return response()->json(['data' => ['options' => $options, 'message' => is_string($error) ? mb_substr(strip_tags($error), 0, 300) : null]]);
    }

    /**
     * The module checks a connector (or all settings): connected | not_configured | error, with short messages,
     * and (milestone 13) which fields its own .env overrides — remembered so that a PUT leaves them alone.
     * overridden = null: the module did not answer, nothing is known.
     */
    public function settingsCheck(Request $request, Module $module): JsonResponse
    {
        $data = $request->validate(['group' => ['nullable', 'string', 'max:40'], 'values' => ['sometimes', 'array'], 'acknowledge' => ['sometimes', 'boolean']]);
        $group = $data['group'] ?? null;
        abort_if($group !== null && ! in_array($group, array_column(ModuleSettings::groups($module), 'key'), true), 422, 'Unknown group.');
        $settings = $this->questionPayload($request, $module, $data);

        $answer = $this->client->check($module, $group, $settings, ModuleSettings::carriesSecret($module, $settings));
        if (! $answer['ok'] && $answer['error'] === 'insecure_remote') {
            return self::insecure();
        }
        if (! $answer['ok']) {
            return response()->json(['data' => ['status' => 'unreachable', 'checks' => [['status' => 'warn', 'message' => __('dms.modules.client_errors.'.$answer['error'])]], 'overridden' => null]]);
        }
        $status = in_array($answer['data']['status'] ?? null, ['connected', 'not_configured', 'error'], true) ? $answer['data']['status'] : 'error';
        $checks = [];
        foreach (array_slice(is_array($answer['data']['checks'] ?? null) ? $answer['data']['checks'] : [], 0, 30) as $check) {
            if (is_array($check) && is_string($check['message'] ?? null)) {
                $checks[] = ['status' => in_array($check['status'] ?? null, ['ok', 'warn', 'error'], true) ? $check['status'] : 'error', 'message' => mb_substr(strip_tags($check['message']), 0, 300)];
            }
        }
        $reported = is_array($answer['data']['overridden'] ?? null) ? array_values(array_filter($answer['data']['overridden'], 'is_string')) : [];

        return response()->json(['data' => ['status' => $status, 'checks' => $checks, 'overridden' => ModuleSettings::rememberOverridden($module, $reported)]]);
    }

    /**
     * Token usage the module reported (milestone 13): totals for today, 7 and 30 days and rows by day and model
     * for ?from=&to= (default the last 30 days, at most the retention period).
     */
    public function usage(Request $request, Module $module): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $to = Carbon::parse($data['to'] ?? Carbon::now('UTC')->toDateString(), 'UTC');
        $from = Carbon::parse($data['from'] ?? $to->copy()->subDays(29)->toDateString(), 'UTC');
        if ($from->diffInDays($to) > ModuleUsage::RETENTION_DAYS) {
            $from = $to->copy()->subDays(ModuleUsage::RETENTION_DAYS);
        }

        return response()->json(['data' => [...$this->usage->summary($module, $from->toDateString(), $to->toDateString()), 'granted' => in_array('usage:write', $module->granted_scopes ?? [], true)]]);
    }

    private function admin(Request $request): User
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 401);

        return $admin;
    }
}
