<?php

namespace App\Reports;

use App\Models\Currency;
use App\Models\Module;
use App\Modules\ModuleCapabilities;
use App\Modules\ModuleSettings;
use App\Webhooks\ModuleClient;

/**
 * The Reporty page asks a module that offers the capability "reports" (milestone 20), only on an administrator's
 * action (opening, asking again while it computes, Obnovit, CSV). The module computes, the core checks its answer
 * against the closed catalogue (ReportResult) and shows it. The questions carry the stored settings of the module
 * without secrets.
 *
 * @phpstan-import-type Answer from ReportResult
 */
class Reports
{
    /**
     * A question with less time left than this is not sent.
     */
    public const MIN_SECONDS = 1.0;

    public function __construct(private readonly ModuleClient $client, private readonly ModuleSettings $settings) {}

    /**
     * Active modules offering reports with the switch on.
     *
     * @return list<Module>
     */
    public function modules(): array
    {
        return ModuleCapabilities::offering(ModuleCapabilities::REPORTS);
    }

    public function module(string $slug): ?Module
    {
        foreach ($this->modules() as $module) {
            if ($module->slug === $slug) {
                return $module;
            }
        }

        return null;
    }

    /**
     * @return array{ok: true, reports: list<array{key: string, configured: bool}>}|array{ok: false, error: string}
     */
    public function offered(Module $module): array
    {
        $answer = $this->client->reports($module, $this->question($module));
        if (! $answer['ok']) {
            return ['ok' => false, 'error' => self::error($answer['error'])];
        }
        $reports = ReportResult::offered($answer['data']);

        return $reports === null ? ['ok' => false, 'error' => 'invalid_result'] : ['ok' => true, 'reports' => $reports];
    }

    /**
     * One page of a report, checked against its schema.
     *
     * @param  array<string, mixed>  $params
     * @return array{ok: true, answer: Answer}|array{ok: false, error: string}
     */
    public function page(Module $module, string $report, array $params, int $page, bool $refresh, ?float $seconds = null): array
    {
        if ($seconds !== null && $seconds < self::MIN_SECONDS) {
            return ['ok' => false, 'error' => 'timeout'];
        }
        $answer = $this->client->reportResult($module, ['report' => $report, 'params' => (object) $params, 'page' => $page, 'page_size' => ReportCatalog::PAGE_SIZE, 'refresh' => $refresh], $this->question($module), $seconds);
        if (! $answer['ok']) {
            return ['ok' => false, 'error' => self::error($answer['error'])];
        }
        $checked = ReportResult::check($report, $answer['data'], self::currencies());

        return $checked === null ? ['ok' => false, 'error' => 'invalid_result'] : ['ok' => true, 'answer' => $checked];
    }

    /**
     * @return list<string>
     */
    public static function currencies(): array
    {
        return array_values(array_map('strval', Currency::query()->pluck('code')->all()));
    }

    /**
     * The stored settings of the module without its secrets.
     *
     * @return array<string, mixed>
     */
    private function question(Module $module): array
    {
        $secrets = array_column(array_filter(ModuleSettings::fields($module), fn (array $field) => $field['type'] === 'secret'), 'key');

        return array_diff_key($this->settings->forModule($module), array_flip($secrets));
    }

    /**
     * An answer that is not JSON (an HTML page, a text) is an invalid result like a JSON outside the schema.
     */
    private static function error(string $error): string
    {
        return $error === 'invalid_answer' ? 'invalid_result' : $error;
    }
}
