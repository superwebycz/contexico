<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\User;
use App\Reports\ReportCatalog;
use App\Reports\ReportCsv;
use App\Reports\ReportNames;
use App\Reports\Reports;
use App\Reports\TimeBuckets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;

/**
 * Administrace → Reporty (milestone 20), administrator only: the modules offering reports, one page of a report
 * computed by the module with the names filled in by the core, Obnovit and the CSV. The module is asked only here, on
 * the administrator's action.
 */
class ReportController extends Controller
{
    public function __construct(private readonly Reports $reports, private readonly ReportNames $names, private readonly AuditLog $audit) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['module' => ['nullable', 'string', 'max:40']]);
        $modules = $this->reports->modules();
        $chosen = collect($modules)->firstWhere('slug', $request->query('module')) ?? ($modules[0] ?? null);
        $list = array_map(fn (Module $module) => ['slug' => $module->slug, 'name' => $module->displayName()], $modules);
        if (! $chosen instanceof Module) {
            return response()->json(['data' => ['modules' => $list, 'module' => null, 'reports' => [], 'error' => null]]);
        }
        $offered = $this->reports->offered($chosen);

        return response()->json(['data' => [
            'modules' => $list,
            'module' => $chosen->slug,
            'reports' => $offered['ok'] ? $offered['reports'] : [],
            'error' => $offered['ok'] ? null : self::error($offered['error']),
        ]]);
    }

    public function show(Request $request, Module $module, string $report): JsonResponse
    {
        return $this->answer($request, $module, $report, false);
    }

    public function refresh(Request $request, Module $module, string $report): JsonResponse
    {
        return $this->answer($request, $module, $report, true);
    }

    public function csv(Request $request, Module $module, string $report, ReportCsv $csv): Response|JsonResponse
    {
        $started = microtime(true);
        [$module, $params] = $this->prepare($request, $module, $report);
        $computedAt = $request->validate(['computed_at' => ['nullable', 'string', 'max:40']])['computed_at'] ?? null;
        $offered = $this->offers($module, $report);
        if ($offered !== null) {
            return $offered;
        }

        $built = $csv->build($module, $report, $params, is_string($computedAt) ? $computedAt : null, $this->admin($request), $started);
        if (! $built['ok']) {
            return response()->json(['error' => self::error($built['error'])], $built['status']);
        }
        $this->audit->recordModule($request, AuditEventType::ReportExported, $module, ['report' => $report, 'params' => $params, 'count' => $built['rows'], 'truncated' => $built['truncated']]);

        return response($built['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$report.'-'.now()->format('Y-m-d').'.csv"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function answer(Request $request, Module $module, string $report, bool $refresh): JsonResponse
    {
        $started = microtime(true);
        [$module, $params] = $this->prepare($request, $module, $report);
        $page = (int) ($request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:'.ReportCatalog::maxPages()]])['page'] ?? 1);
        $offered = $this->offers($module, $report);
        if ($offered !== null) {
            return $offered;
        }

        $answer = $this->reports->page($module, $report, $params, $page, $refresh, (float) config('contexico.modules.reports_timeout_seconds') - (microtime(true) - $started));
        if (! $answer['ok']) {
            return response()->json(['error' => self::error($answer['error'])], 502);
        }
        $result = $answer['answer'];
        /** @var list<array<string, mixed>> $rows */
        $rows = $result['data']['rows'] ?? [];

        return response()->json(['data' => [
            'module' => ['slug' => $module->slug, 'name' => $module->displayName()],
            'report' => $report,
            'state' => $result['state'],
            'error' => $result['error'] === null ? null : self::error($result['error']),
            'computed_at' => $result['computed_at'],
            'as_of' => $result['as_of'],
            'page' => $page,
            'page_size' => ReportCatalog::PAGE_SIZE,
            'csv_max_rows' => (int) config('contexico.reports.csv_max_rows'),
            'result' => $result['data'],
            'names' => $result['data'] === null ? null : $this->names->of($report, $result['data'], $rows, $this->admin($request)),
        ]]);
    }

    /**
     * The module must offer reports (active, switch on) and the parameters must fit the report.
     *
     * @return array{0: Module, 1: array<string, mixed>}
     */
    private function prepare(Request $request, Module $module, string $report): array
    {
        $offering = $this->reports->module($module->slug);
        abort_if($offering === null, 404);
        $params = array_filter($request->validate(ReportCatalog::rules($report)), fn ($value) => $value !== null);
        if (isset($params['department_id'])) {
            $params['department_id'] = (int) $params['department_id'];
        }
        if ($report === ReportCatalog::DOCUMENTS_CREATED && isset($params['from'], $params['to'])) {
            $bucket = (string) ($params['bucket'] ?? 'month');
            if (TimeBuckets::count((string) $params['from'], (string) $params['to'], $bucket) > TimeBuckets::LIMITS[$bucket]) {
                throw ValidationException::withMessages(['bucket' => __('dms.reports.errors.range', ['bucket' => __('dms.reports.buckets.'.$bucket), 'max' => TimeBuckets::LIMITS[$bucket]])]);
            }
        }
        if ($report === ReportCatalog::APPROVALS_BY_PERSON && isset($params['from'], $params['to']) && TimeBuckets::days((string) $params['from'], (string) $params['to']) > TimeBuckets::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => __('dms.reports.errors.days', ['max' => TimeBuckets::MAX_DAYS])]);
        }

        return [$offering, $params];
    }

    /**
     * A report the module does not offer (e.g. switched off) is never shown nor exported.
     */
    private function offers(Module $module, string $report): ?JsonResponse
    {
        $offered = $this->reports->offered($module);
        if (! $offered['ok']) {
            return response()->json(['error' => self::error($offered['error'])], 502);
        }
        if (! in_array($report, array_column($offered['reports'], 'key'), true)) {
            return response()->json(['error' => self::error('not_offered')], 404);
        }

        return null;
    }

    /**
     * @return array{code: string, message: string, unreachable: bool}
     */
    private static function error(string $code): array
    {
        $unreachable = in_array($code, ['module_unreachable', 'timeout', 'module_error', 'connect_failed', 'module_not_active'], true);
        $message = match (true) {
            $unreachable => __('dms.reports.errors.unreachable'),
            $code === 'export_timeout' => __('dms.reports.errors.export_timeout', ['seconds' => (int) config('contexico.reports.csv_seconds')]),
            Lang::has('dms.reports.errors.'.$code) => __('dms.reports.errors.'.$code),
            Lang::has('dms.modules.client_errors.'.$code) => __('dms.modules.client_errors.'.$code),
            default => __('dms.reports.errors.failed'),
        };

        return ['code' => $code, 'message' => (string) $message, 'unreachable' => $unreachable];
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
