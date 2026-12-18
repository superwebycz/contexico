<?php

namespace Reports\Settings;

/**
 * The settings Contexico sends with every question (Administrace → Moduly → Nastavení, without secrets), read the way
 * the reports need them. Selects hold the code of the invoice type and the keys of its fields.
 */
final class ReportSettings
{
    public const ENABLED = 'reports_enabled';

    public const INVOICE_TYPE = 'invoice_type';

    public const DATE_FIELD = 'due_date_field';

    public const VALUE_FIELD = 'amount_field';

    public const TIMEZONE = 'timezone';

    public const DAYS_AHEAD = 'days_ahead';

    public const APPROVALS = 'approvals_report';

    public const DEFAULT_DAYS_AHEAD = 7;

    public const MAX_DAYS_AHEAD = 60;

    private const KEY = '/^[a-z][a-z0-9_]{0,63}$/';

    /**
     * @param  string|null  $zone  the IANA zone used, null when the setting names no zone
     * @param  'setting'|'server'|'fallback'|'invalid'  $zoneSource  fallback = the server's zone is unknown, UTC is used
     * @param  int|null  $daysGiven  the stored value when it lies outside 1–60
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly ?string $invoiceType,
        public readonly ?string $dateField,
        public readonly ?string $valueField,
        public readonly ?string $zone,
        public readonly string $zoneSource,
        public readonly int $daysAhead,
        public readonly ?int $daysGiven,
        public readonly bool $approvals,
        public readonly string $zoneGiven = '',
    ) {}

    /**
     * @param  array<mixed>  $settings
     */
    public static function fromPayload(array $settings, SystemZone $system): self
    {
        $text = fn (string $key): ?string => is_string($settings[$key] ?? null) && trim($settings[$key]) !== '' ? trim($settings[$key]) : null;
        $key = fn (string $name): ?string => ($value = $text($name)) !== null && preg_match(self::KEY, $value) === 1 ? $value : null;

        $given = $text(self::TIMEZONE);
        if ($given !== null) {
            $zone = SystemZone::canonical($given);
            $source = $zone === null ? 'invalid' : 'setting';
        } else {
            $zone = $system->detect();
            $source = $zone === null ? 'fallback' : 'server';
            $zone ??= 'UTC';
        }

        $days = $settings[self::DAYS_AHEAD] ?? null;
        $days = is_string($days) && preg_match('/^-?\d{1,9}$/', $days) === 1 ? (int) $days : $days;
        $daysAhead = is_int($days) ? max(1, min(self::MAX_DAYS_AHEAD, $days)) : self::DEFAULT_DAYS_AHEAD;

        return new self(
            ($settings[self::ENABLED] ?? true) !== false,
            $text(self::INVOICE_TYPE),
            $key(self::DATE_FIELD),
            $key(self::VALUE_FIELD),
            $zone,
            $source,
            $daysAhead,
            is_int($days) && $days !== $daysAhead ? $days : null,
            ($settings[self::APPROVALS] ?? true) !== false,
            (string) $given,
        );
    }

    /**
     * R1 needs the invoice type and its due date field.
     */
    public function overdueConfigured(): bool
    {
        return $this->invoiceType !== null && $this->dateField !== null;
    }

    /**
     * What a report depends on besides its parameters (part of its fingerprint).
     *
     * @return array<string, string|int|null>
     */
    public function relevant(string $report): array
    {
        return $report === 'overdue_invoices'
            ? ['invoice_type' => $this->invoiceType, 'date_field' => $this->dateField, 'value_field' => $this->valueField, 'days_ahead' => $this->daysAhead, 'timezone' => $this->zone]
            : ['timezone' => $this->zone];
    }
}
