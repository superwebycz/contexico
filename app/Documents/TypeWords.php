<?php

namespace App\Documents;

use App\Http\Requests\Api\DocumentTypeRequest;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\Module;
use App\Modules\ModuleSettings;
use App\Webhooks\ModuleClient;
use Illuminate\Support\Str;

/**
 * Proposals of search words and labels for the Propojení of a document type from a module (milestone 19, part B1),
 * administrator only. The module gets only the type (name, code, fields), today's words and labels and the names and
 * codes of the target types — never documents. The answer is checked against the limits of the form
 * (DocumentTypeRequest: lengths, counts, duplicates, only the target types asked about) and only returned: nothing is
 * saved until the administrator saves the Propojení (LinkingSettings::save, audited).
 */
class TypeWords
{
    public const MAX_WORDS = 40;

    public const WORD_LENGTH = [2, 40];

    public const LABEL_LENGTH = [2, 80];

    /**
     * Answers of the module mapped to the codes the administration explains; anything else is module_error.
     */
    private const MODULE_ERRORS = ['disabled' => 'unsupported', 'timeout' => 'timeout', 'limit_reached' => 'limit_reached'];

    public function __construct(private readonly ModuleClient $client, private readonly ModuleSettings $settings, private readonly LinkingSettings $linking) {}

    /**
     * @param  array{search_words?: array<int, string|null>, own_labels?: array<int, string|null>, targets?: array<int, array{target_type_id?: int|string|null, labels?: array<int, string|null>}>}|null  $current  the unsaved form, or null for the saved settings
     * @return array{ok: true, data: array{search_words: list<string>, own_labels: list<string>, targets: list<array{target_type_id: int, labels: list<string>}>, dropped: int}}|array{ok: false, error: string, message: string|null}
     */
    public function propose(Module $module, DocumentType $type, ?array $current): array
    {
        $current ??= $this->linking->present($type) ?? [];
        $words = self::clean($current['search_words'] ?? [], self::WORD_LENGTH);
        $ownLabels = self::clean($current['own_labels'] ?? [], self::LABEL_LENGTH);
        $labels = [];
        foreach ($current['targets'] ?? [] as $target) {
            $id = (int) ($target['target_type_id'] ?? 0);
            if ($id > 0) {
                $labels[$id] = self::clean([...($labels[$id] ?? []), ...($target['labels'] ?? [])], self::LABEL_LENGTH);
            }
        }
        $targets = DocumentType::query()->whereIn('id', array_keys($labels))->orderBy('name')->orderBy('id')->get(['id', 'name', 'code']);

        $question = [
            'document_type' => [
                'name' => $type->name,
                'code' => $type->code,
                'fields' => array_values($type->fieldsAtVersion($type->version)->get()->map(fn (DocumentTypeField $field) => ['key' => $field->key, 'name' => $field->name, 'data_type' => $field->data_type->value])->all()),
            ],
            'search_words' => $words,
            'own_labels' => $ownLabels,
            'targets' => array_values($targets->map(fn (DocumentType $target) => ['name' => $target->name, 'code' => $target->code, 'labels' => $labels[$target->id]])->all()),
        ];
        $settings = $this->settings->draft($module, []);
        $answer = $this->client->linkingWords($module, $question, $settings, ModuleSettings::carriesSecret($module, $settings));
        if (! $answer['ok']) {
            return ['ok' => false, 'error' => $answer['error'], 'message' => null];
        }
        $data = $answer['data'];
        if (array_key_exists('error', $data) || ($data['status'] ?? 'ok') !== 'ok') {
            $code = is_string($data['error'] ?? null) ? $data['error'] : '';

            return ['ok' => false, 'error' => self::MODULE_ERRORS[$code] ?? 'module_error', 'message' => is_string($data['message'] ?? null) ? mb_substr(trim(strip_tags($data['message'])), 0, 300) : null];
        }

        $dropped = 0;
        $codes = $targets->pluck('id', 'code')->all();
        $proposed = [];
        foreach (is_array($data['targets'] ?? null) ? array_slice($data['targets'], 0, 100) : [] as $target) {
            $id = is_array($target) && is_string($target['code'] ?? null) ? ($codes[$target['code']] ?? null) : null;
            $offered = is_array($target) && is_array($target['labels'] ?? null) ? $target['labels'] : [];
            if ($id === null) {
                $dropped += max(1, count($offered));

                continue;
            }
            $proposed[$id] = [...($proposed[$id] ?? []), ...$offered];
        }
        $result = [
            'search_words' => self::proposals($data['search_words'] ?? [], self::WORD_LENGTH, $words, self::MAX_WORDS, $dropped),
            'own_labels' => self::proposals($data['own_labels'] ?? [], self::LABEL_LENGTH, $ownLabels, DocumentTypeRequest::MAX_LABELS, $dropped),
            'targets' => [],
            'dropped' => 0,
        ];
        foreach ($targets as $target) {
            $kept = self::proposals($proposed[$target->id] ?? [], self::LABEL_LENGTH, $labels[$target->id], DocumentTypeRequest::MAX_LABELS, $dropped);
            if ($kept !== []) {
                $result['targets'][] = ['target_type_id' => $target->id, 'labels' => $kept];
            }
        }
        $result['dropped'] = $dropped;

        return ['ok' => true, 'data' => $result];
    }

    /**
     * New proposals that the form can save: plain text of the allowed length, neither among today's values nor twice
     * (ignoring case and diacritics), and only as many as fit beside today's values.
     *
     * @param  array{0: int, 1: int}  $length
     * @param  list<string>  $existing
     * @return list<string>
     */
    private static function proposals(mixed $offered, array $length, array $existing, int $max, int &$dropped): array
    {
        $seen = array_map(self::fold(...), $existing);
        $kept = [];
        foreach (is_array($offered) ? array_slice(array_values($offered), 0, 200) : [] as $value) {
            $plain = is_string($value) ? self::plain($value) : '';
            $folded = self::fold($plain);
            if (mb_strlen($plain) < $length[0] || mb_strlen($plain) > $length[1] || in_array($folded, $seen, true) || count($existing) + count($kept) >= $max) {
                $dropped++;

                continue;
            }
            $seen[] = $folded;
            $kept[] = $plain;
        }

        return $kept;
    }

    /**
     * Today's values that the form would save (as LinkingSettings::save tidies them), for the question.
     *
     * @param  array<int, mixed>  $values
     * @param  array{0: int, 1: int}  $length
     * @return list<string>
     */
    private static function clean(array $values, array $length): array
    {
        $kept = [];
        foreach ($values as $value) {
            $plain = is_string($value) ? self::plain($value) : '';
            if (mb_strlen($plain) >= $length[0] && mb_strlen($plain) <= $length[1] && ! in_array($plain, $kept, true)) {
                $kept[] = $plain;
            }
        }

        return $kept;
    }

    private static function plain(string $value): string
    {
        $plain = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}<>]/u', ' ', strip_tags($value));

        return trim((string) preg_replace('/\s+/u', ' ', $plain));
    }

    private static function fold(string $value): string
    {
        return Str::lower(Str::ascii($value));
    }
}
