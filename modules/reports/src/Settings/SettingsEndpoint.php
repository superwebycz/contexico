<?php

namespace Reports\Settings;

use Reports\Report\CatalogCopy;
use Reports\Store\Store;

/**
 * POST /options and POST /check of "serve" (signed by Contexico): the choices of the invoice type, its due date field
 * and its amount field from the module's copy of the catalogue, and a check of the settings sent with the question
 * (possibly not saved yet). Like every answer of serve, without asking Contexico: an empty or old copy queues its
 * refresh for the worker. Messages are short plain Czech text without values of documents.
 */
final class SettingsEndpoint
{
    public const FIELDS = [ReportSettings::INVOICE_TYPE, ReportSettings::DATE_FIELD, ReportSettings::VALUE_FIELD];

    /**
     * A copy older than this is refreshed in the background (the old one still answers).
     */
    public const CATALOG_MAX_AGE = 600;

    /**
     * The worker counts as running when it was seen within this time.
     */
    public const WORKER_SEEN = 120;

    public const LOADING = Messages::TEXTS[Messages::DEFAULT]['loading'];

    public function __construct(private readonly Store $store, private readonly SystemZone $zone) {}

    /**
     * @param  array<mixed>  $payload
     * @return array<string, mixed>
     */
    public function handle(string $route, array $payload, int $now): array
    {
        $settings = ReportSettings::fromPayload(is_array($payload['settings'] ?? null) ? $payload['settings'] : [], $this->zone);
        $catalog = $this->catalog($now);
        $locale = Messages::locale($payload['locale'] ?? null);

        return $route === '/options'
            ? $this->options(is_string($payload['field'] ?? null) ? $payload['field'] : '', $settings, $catalog, $locale)
            : $this->check($settings, $catalog, $now, $locale);
    }

    /**
     * The copy of the catalogue; queues a refresh when it is missing or old.
     *
     * @return list<array<string, mixed>>|null
     */
    private function catalog(int $now): ?array
    {
        $catalog = $this->store->catalog();
        if ($catalog === null || $catalog['fetched_at'] < $now - self::CATALOG_MAX_AGE) {
            $this->store->enqueue(Store::CATALOG, Store::CATALOG, Store::CATALOG, '', [], [], '', $now);
        }

        return $catalog === null ? null : $catalog['types'];
    }

    /**
     * @param  list<array<string, mixed>>|null  $catalog
     * @return array<string, mixed>
     */
    private function options(string $field, ReportSettings $settings, ?array $catalog, string $locale): array
    {
        if (! in_array($field, self::FIELDS, true)) {
            return ['options' => [], 'error' => Messages::text('no_module_options', $locale)];
        }
        if ($catalog === null) {
            return ['options' => [], 'error' => Messages::text('loading', $locale)];
        }
        if ($field === ReportSettings::INVOICE_TYPE) {
            return ['options' => array_map(fn (array $type) => ['value' => $type['code'], 'label' => Messages::text('option', $locale, ['name' => $type['name'], 'key' => $type['code']])], CatalogCopy::fromApi($catalog))];
        }
        $type = CatalogCopy::type($catalog, $settings->invoiceType);
        if ($type === null) {
            return ['options' => [], 'error' => $settings->invoiceType === null ? Messages::text('choose_invoice_type', $locale) : Messages::text('invoice_type_not_active', $locale, ['type' => $settings->invoiceType])];
        }
        $dataTypes = $field === ReportSettings::DATE_FIELD ? ['date'] : ['amount', 'number'];
        $options = array_map(fn (array $item) => ['value' => $item['key'], 'label' => Messages::text($item['data_type'] === 'number' ? 'option_number' : 'option', $locale, ['name' => $item['name'], 'key' => $item['key']])], CatalogCopy::fields($type, $dataTypes));
        if ($options === []) {
            return ['options' => [], 'error' => Messages::text($field === ReportSettings::DATE_FIELD ? 'no_date_field' : 'no_amount_field', $locale, ['type' => $type['name']])];
        }

        return ['options' => $options];
    }

    /**
     * @param  list<array<string, mixed>>|null  $catalog
     * @return array{status: string, checks: list<array{status: string, message: string}>, overridden: list<string>}
     */
    private function check(ReportSettings $settings, ?array $catalog, int $now, string $locale): array
    {
        $checks = [];
        $checks[] = match ($settings->zoneSource) {
            'setting' => ['status' => 'ok', 'message' => Messages::text('zone_setting', $locale, ['zone' => (string) $settings->zone])],
            'server' => ['status' => 'ok', 'message' => Messages::text('zone_server', $locale, ['zone' => (string) $settings->zone])],
            'fallback' => ['status' => 'warn', 'message' => Messages::text('zone_fallback', $locale)],
            default => ['status' => 'error', 'message' => Messages::text('zone_invalid', $locale, ['zone' => mb_substr($settings->zoneGiven, 0, 64)])],
        };
        if ($settings->daysGiven !== null) {
            $checks[] = ['status' => 'warn', 'message' => Messages::text('days_ahead', $locale, ['max' => ReportSettings::MAX_DAYS_AHEAD, 'days' => $settings->daysAhead])];
        }

        $configured = $settings->overdueConfigured();
        if (! $configured) {
            $checks[] = ['status' => 'warn', 'message' => Messages::text('overdue_not_configured', $locale)];
        } elseif ($catalog === null) {
            $checks[] = ['status' => 'warn', 'message' => Messages::text('no_catalog', $locale)];
        } else {
            array_push($checks, ...self::invoiceChecks($settings, $catalog, $locale));
        }
        $checks[] = $this->contact($now, $locale);
        $seen = (int) ($this->store->state('worker_seen_at') ?? 0);
        $checks[] = $seen >= $now - self::WORKER_SEEN
            ? ['status' => 'ok', 'message' => Messages::text('worker_running', $locale)]
            : ['status' => 'warn', 'message' => Messages::text('worker_stopped', $locale)];

        $statuses = array_column($checks, 'status');

        return ['status' => in_array('error', $statuses, true) ? 'error' : ($configured ? 'connected' : 'not_configured'), 'checks' => $checks, 'overridden' => []];
    }

    /**
     * @param  list<array<string, mixed>>  $catalog
     * @return list<array{status: string, message: string}>
     */
    private static function invoiceChecks(ReportSettings $settings, array $catalog, string $locale): array
    {
        $type = CatalogCopy::type($catalog, $settings->invoiceType);
        if ($type === null) {
            return [['status' => 'error', 'message' => Messages::text('invoice_type_missing', $locale, ['type' => (string) $settings->invoiceType])]];
        }
        $byKey = array_column($type['fields'], 'data_type', 'key');
        $checks = [($byKey[$settings->dateField] ?? null) === 'date'
            ? ['status' => 'ok', 'message' => Messages::text('invoice', $locale, ['type' => $type['name'], 'field' => (string) $settings->dateField])]
            : ['status' => 'error', 'message' => Messages::text('due_date_not_date', $locale, ['field' => (string) $settings->dateField, 'type' => $type['name']])]];
        if ($settings->valueField === null) {
            $checks[] = ['status' => 'ok', 'message' => Messages::text('no_amount', $locale)];
        } else {
            $checks[] = in_array($byKey[$settings->valueField] ?? null, ['amount', 'number'], true)
                ? ['status' => 'ok', 'message' => Messages::text($byKey[$settings->valueField] === 'number' ? 'amount_number' : 'amount', $locale, ['field' => $settings->valueField])]
                : ['status' => 'error', 'message' => Messages::text('amount_not_amount', $locale, ['field' => $settings->valueField, 'type' => $type['name']])];
        }

        return $checks;
    }

    /**
     * @return array{status: string, message: string}
     */
    private function contact(int $now, string $locale): array
    {
        $contact = json_decode((string) $this->store->state('last_contact'), true);
        if (! is_array($contact) || ! is_int($contact['at'] ?? null)) {
            return ['status' => 'warn', 'message' => Messages::text('no_contact', $locale)];
        }
        $when = gmdate('Y-m-d H:i', $contact['at']).' UTC';

        return ($contact['ok'] ?? false) === true
            ? ['status' => 'ok', 'message' => Messages::text('contact', $locale, ['when' => $when])]
            : ['status' => 'error', 'message' => Messages::text(($contact['error'] ?? null) === 'unauthenticated' ? 'contact_unauthenticated' : 'contact_failed', $locale, ['when' => $when, 'error' => is_string($contact['error'] ?? null) ? $contact['error'] : Messages::text('contact_error', $locale)])];
    }
}
