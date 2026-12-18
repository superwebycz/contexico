<?php

namespace Reports\Settings;

/**
 * The texts of the answers to POST /options and /check in the language of the asking administrator (Contexico 0.21
 * sends "locale" with both questions), including the labels of the choices the module builds. A code the module does
 * not know, or no code (an older core), gets the module's own language, Czech. Placeholders are :name.
 */
final class Messages
{
    public const DEFAULT = 'cs';

    public const TEXTS = [
        'cs' => [
            'no_module_options' => 'Toto pole nemá volby od modulu.',
            'loading' => 'Typy dokladů se právě načítají z Contexica (služba worker modulu); klikněte na Načíst znovu za několik sekund.',
            'choose_invoice_type' => 'Nejdřív vyberte typ faktury.',
            'invoice_type_not_active' => 'Typ faktury :type mezi aktivními typy dokladů není.',
            'option' => ':name (:key)',
            'option_number' => ':name (:key, číslo bez měny)',
            'no_date_field' => 'Typ :type nemá v aktuální verzi pole typu datum.',
            'no_amount_field' => 'Typ :type nemá v aktuální verzi pole typu částka ani číslo.',
            'zone_setting' => 'Časové pásmo: :zone.',
            'zone_server' => 'Časové pásmo podle serveru: :zone.',
            'zone_fallback' => 'Časové pásmo serveru se nepodařilo zjistit, používá se UTC; zadejte pásmo v nastavení (např. Europe/Prague).',
            'zone_invalid' => 'Časové pásmo „:zone“ neexistuje; zadejte název IANA, např. Europe/Prague. Reporty do opravy nic nespočítají.',
            'days_ahead' => 'Dní dopředu musí být 1–:max; používá se :days.',
            'overdue_not_configured' => 'Report Neschválené faktury po splatnosti není nastavený: vyberte typ faktury a pole splatnosti. Ostatní reporty fungují.',
            'no_catalog' => 'Typy dokladů z Contexica modul zatím nemá (načte je služba worker); nastavení faktury ověří až potom.',
            'worker_running' => 'Služba worker běží.',
            'worker_stopped' => 'Služba worker neběží, reporty se nespočítají: zapněte ji v Nastavení → Služby při startu.',
            'invoice_type_missing' => 'Typ faktury :type mezi aktivními typy dokladů není; vyberte jiný (Načíst).',
            'invoice' => 'Faktura: :type, splatnost z pole :field.',
            'due_date_not_date' => 'Pole :field není v aktuální verzi typu :type datum; vyberte pole splatnosti (Načíst).',
            'no_amount' => 'Bez pole částky: report ukáže jen počty.',
            'amount' => 'Částka z pole :field.',
            'amount_number' => 'Částka z pole :field (číslo, sčítá se bez měny).',
            'amount_not_amount' => 'Pole :field není v aktuální verzi typu :type částka ani číslo; vyberte pole částky (Načíst).',
            'no_contact' => 'S Contexicem se modul zatím nespojil (spojí se služba worker při první úloze).',
            'contact' => 'Poslední kontakt s Contexicem: :when.',
            'contact_failed' => 'Poslední kontakt s Contexicem :when selhal (:error).',
            'contact_unauthenticated' => 'Poslední kontakt s Contexicem :when selhal (:error); token modulu neplatí, zkopírujte nový po rotaci klíčů do .env modulu.',
            'contact_error' => 'chyba',
        ],
        'en' => [
            'no_module_options' => 'This field has no options from the module.',
            'loading' => 'Document types are being loaded from Contexico right now (the worker service of the module); click Load again in a few seconds.',
            'choose_invoice_type' => 'Choose the invoice type first.',
            'invoice_type_not_active' => 'The invoice type :type is not among the active document types.',
            'option' => ':name (:key)',
            'option_number' => ':name (:key, number without currency)',
            'no_date_field' => 'The current version of the type :type has no date field.',
            'no_amount_field' => 'The current version of the type :type has no amount or number field.',
            'zone_setting' => 'Time zone: :zone.',
            'zone_server' => 'Time zone of the server: :zone.',
            'zone_fallback' => 'The server time zone could not be determined, so UTC is used; enter the time zone in the settings (e.g. Europe/Prague).',
            'zone_invalid' => 'The time zone “:zone” does not exist; enter an IANA name, e.g. Europe/Prague. Reports compute nothing until it is fixed.',
            'days_ahead' => 'Days ahead must be 1–:max; :days is used.',
            'overdue_not_configured' => 'The Unapproved overdue invoices report is not configured: choose the invoice type and the due date field. The other reports work.',
            'no_catalog' => 'The module does not have the document types from Contexico yet (the worker service loads them); it checks the invoice settings after that.',
            'worker_running' => 'The worker service is running.',
            'worker_stopped' => 'The worker service is not running, so reports are not computed: switch it on in Settings → Services at startup.',
            'invoice_type_missing' => 'The invoice type :type is not among the active document types; choose another one (Load).',
            'invoice' => 'Invoice: :type, due date from the field :field.',
            'due_date_not_date' => 'The field :field is not a date in the current version of the type :type; choose the due date field (Load).',
            'no_amount' => 'No amount field: the report shows counts only.',
            'amount' => 'Amount from the field :field.',
            'amount_number' => 'Amount from the field :field (a number, summed without currency).',
            'amount_not_amount' => 'The field :field is neither an amount nor a number in the current version of the type :type; choose the amount field (Load).',
            'no_contact' => 'The module has not contacted Contexico yet (the worker service does so with its first job).',
            'contact' => 'Last contact with Contexico: :when.',
            'contact_failed' => 'The last contact with Contexico at :when failed (:error).',
            'contact_unauthenticated' => 'The last contact with Contexico at :when failed (:error); the module token is not valid. Click Renew token on the Modules page and copy the new token into the module\'s .env file.',
            'contact_error' => 'error',
        ],
    ];

    /**
     * The language of the answer: a code of TEXTS, otherwise DEFAULT (an unknown code or none).
     */
    public static function locale(mixed $locale): string
    {
        return is_string($locale) && isset(self::TEXTS[$locale]) ? $locale : self::DEFAULT;
    }

    /**
     * The text of $code in $locale with :name placeholders replaced (values are not searched again); an unknown code
     * is returned as it is.
     *
     * @param  array<string, string|int>  $replace  placeholder name without the colon => value
     */
    public static function text(string $code, string $locale, array $replace = []): string
    {
        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs[':'.$name] = (string) $value;
        }

        return strtr(self::TEXTS[self::locale($locale)][$code] ?? $code, $pairs);
    }
}
