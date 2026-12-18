<?php

namespace AiSuggest\Settings;

/**
 * The texts of the answers to POST /options and /check in the language of the asking administrator (Contexico 0.21
 * sends "locale" with both questions). A code the module does not know, or no code (an older core), gets the module's
 * own language, Czech. Placeholders are :name. The command line (bin/ai-suggest) always speaks English.
 */
final class Messages
{
    public const DEFAULT = 'cs';

    public const CLI = 'en';

    public const TEXTS = [
        'cs' => [
            'no_module_options' => 'Toto pole nemá volby od modulu.',
            'choose_provider_first' => 'Nejdřív vyberte poskytovatele.',
            'remote_host' => 'Adresa poskytovatele je mimo tento server a vaši síť; použije se jen se zaškrtnutým „Povolit poskytovatele mimo tento server“ (text dokumentů se pošle na tuto adresu).',
            'unknown_connector' => 'Neznámý konektor.',
            'connected' => 'Připojeno, dostupných modelů: :count.',
            'model_available' => 'Model :model je dostupný.',
            'model_not_offered' => 'Model :model poskytovatel nenabízí; vyberte jiný (Načíst).',
            'missing_key' => 'Chybí API klíč.',
            'key_refused' => 'Poskytovatel klíč odmítl — zkontrolujte API klíč.',
            'not_found' => 'Na této adrese poskytovatel neodpovídá (zkontrolujte adresu).',
            'rate_limited' => 'Poskytovatel dočasně omezuje požadavky; zkuste to za chvíli.',
            'outage' => 'Poskytovatel má výpadek; zkuste to za chvíli.',
            'blocked_target' => 'Adresa není povolená.',
            'timeout' => 'Poskytovatel neodpověděl včas.',
            'refusal' => 'Model odpověď odmítl.',
            'output_truncated' => 'Odpověď modelu se nevešla do limitu délky.',
            'invalid_output' => 'Model vrátil neplatnou odpověď; zkuste to znovu nebo zvolte jiný model.',
            'invalid_response' => 'Poskytovatel vrátil neplatnou odpověď.',
            'unreachable' => 'Poskytovatel není dostupný (zkontrolujte adresu a síť).',
            'cloud_ack' => 'Cloud vyžaduje potvrzení „Rozumím, že text příchozích položek i dokladů jde poskytovateli mimo moji síť“.',
            'choose_model' => 'Vyberte model.',
            'choose_provider' => 'Vyberte poskytovatele.',
            'incomplete' => 'Nastavení není úplné.',
            'describe' => 'Poskytovatel AI: :provider, model: :model, adresa: :address; data opouštějí místní síť: :leaves',
            'describe_cloud' => 'ANO — text dokumentů se posílá společnosti Anthropic',
            'describe_fake' => 'ne (testovací poskytovatel)',
            'describe_remote' => 'ANO — na vzdálený server :address',
            'describe_local' => 'ne — model běží ve vaší síti',
            'assistant_disabled' => 'Asistent filtrů je v nastavení modulu vypnutý.',
            'assistant_invalid_question' => 'Dotaz nenese otázku (1–300 znaků), dnešní datum a katalog v mezích modulu.',
            'limit_reached' => 'Limit požadavků modulu je vyčerpaný do :time UTC.',
            'model_timeout' => 'Model neodpověděl do :seconds s.',
            'document_disabled' => 'AI u dokladu je v nastavení modulu vypnutá.',
            'document_invalid_request' => 'Dotaz nenese úlohu, otázku (1–500 znaků), nejvýš 3 předchozí výměny, údaje a texty dokladu a termín v mezích modulu.',
            'document_excluded' => 'Oddělení nebo typ dokladu je v nastavení modulu vyloučený z AI.',
            'deadline_passed' => 'Contexico už na odpověď nečeká (termín uplynul).',
            'input_limit' => 'Text pro model u Příchozích: nejvýše :chars znaků (:origin).',
            'input_limit_provider' => 'výchozí pro :provider',
            'input_limit_administration' => 'z Administrace',
            'input_limit_env' => 'z .env modulu',
        ],
        'en' => [
            'no_module_options' => 'This field has no options from the module.',
            'choose_provider_first' => 'Choose the provider first.',
            'remote_host' => 'The address of the provider is outside this server and your network; it is used only with “Allow a provider outside this server” checked (document text is sent to this address).',
            'unknown_connector' => 'Unknown connector.',
            'connected' => 'Connected, available models: :count.',
            'model_available' => 'The model :model is available.',
            'model_not_offered' => 'The provider does not offer the model :model; choose another one (Load).',
            'missing_key' => 'The API key is missing.',
            'key_refused' => 'The provider refused the key — check the API key.',
            'not_found' => 'The provider does not answer at this address (check the address).',
            'rate_limited' => 'The provider is limiting requests for now; try again in a moment.',
            'outage' => 'The provider has an outage; try again in a moment.',
            'blocked_target' => 'The address is not allowed.',
            'timeout' => 'The provider did not answer in time.',
            'refusal' => 'The model refused to answer.',
            'output_truncated' => 'The answer of the model did not fit into the length limit.',
            'invalid_output' => 'The model returned an invalid answer; try again or choose another model.',
            'invalid_response' => 'The provider returned an invalid answer.',
            'unreachable' => 'The provider is not reachable (check the address and the network).',
            'cloud_ack' => 'The cloud requires the confirmation “I understand that Inbox and document text goes to a provider outside my network”.',
            'choose_model' => 'Choose a model.',
            'choose_provider' => 'Choose a provider.',
            'incomplete' => 'The settings are not complete.',
            'describe' => 'AI provider: :provider, model: :model, address: :address; data leave the local network: :leaves',
            'describe_cloud' => 'YES — document text is sent to Anthropic',
            'describe_fake' => 'no (test provider)',
            'describe_remote' => 'YES — to the remote host :address',
            'describe_local' => 'no — the model runs in your network',
            'assistant_disabled' => 'The filter assistant is switched off in the module settings.',
            'assistant_invalid_question' => 'The request does not carry a question (1–300 characters), today’s date and a catalogue within the limits of the module.',
            'limit_reached' => 'The request limit of the module is used up until :time UTC.',
            'model_timeout' => 'The model did not answer within :seconds s.',
            'document_disabled' => 'AI for documents is switched off in the module settings.',
            'document_invalid_request' => 'The request does not carry a task, a question (1–500 characters), at most 3 previous exchanges, the data and texts of the document and a deadline within the limits of the module.',
            'document_excluded' => 'The department or the type of the document is excluded from AI in the module settings.',
            'deadline_passed' => 'Contexico no longer waits for the answer (the deadline has passed).',
            'input_limit' => 'Text for the model in the Inbox: at most :chars characters (:origin).',
            'input_limit_provider' => 'default for :provider',
            'input_limit_administration' => 'from Administration',
            'input_limit_env' => 'from the module .env',
        ],
    ];

    public const THOUSANDS = ['cs' => ' ', 'en' => ','];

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

    public static function number(int $value, string $locale): string
    {
        return number_format($value, 0, '', self::THOUSANDS[self::locale($locale)]);
    }
}
