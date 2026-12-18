<?php

namespace App\Documents;

use App\Classification\ExternalSuggestionProvider;
use App\Models\DocumentFile;
use App\Models\DocumentReference;
use App\Models\DocumentType;
use App\Models\DocumentTypeLinkTarget;
use App\Models\InboxItem;
use App\Search\DateTokens;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Numbers of other documents a module found in the text of an incoming item (milestone 18, part G). The core checks
 * every one itself and drops what fails, one by one: the target type is allowed for the suggested type, the evidence
 * occurs in the text of the item (whitespace collapsed, as the module checks it) and the number is a whole token of the
 * text at that place with the same canonical form that passes the filters of the rules (no date, amount, IBAN, VAT
 * number, identifier after its label). Filing the item copies the references of active modules for the target types of the
 * chosen type into the register of the document; the links come from the same matching as for the rules.
 * Milestone 19 (part B2): mentions of other documents without a number are checked the same way, one by one
 * (checkRelations); DocumentLinks copies them to the document at filing, they never create a link.
 */
class ModuleReferences
{
    public const MAX = 10;

    /**
     * The length of the canonical column of the register (as for the numbers of the rules).
     */
    public const CANONICAL_MAX = 120;

    /**
     * How far around an occurrence of the evidence the text is read for its line.
     */
    private const WINDOW = 2000;

    public function __construct(private readonly RelationHints $hints) {}

    /**
     * @param  list<mixed>  $given  validated shape: type_code, number, evidence
     * @return array{kept: list<array{type_id: int, number: string, canonical: string, evidence: string}>, dropped: int}
     */
    public function check(?int $typeId, ?string $text, array $given): array
    {
        $targets = $typeId === null ? [] : $this->targets($typeId);
        $haystack = $text === null ? '' : self::collapse($text);
        $codes = $targets === [] ? [] : DocumentType::query()->whereIn('id', $targets)->where('active', true)->pluck('id', 'code')->all();
        $kept = [];

        foreach ($given as $reference) {
            if (! is_array($reference) || ! is_string($reference['type_code'] ?? null) || ! is_string($reference['number'] ?? null) || ! is_string($reference['evidence'] ?? null)) {
                continue;
            }
            $target = $codes[$reference['type_code']] ?? null;
            $evidence = self::collapse($reference['evidence']);
            $number = trim($reference['number']);
            $canonical = ReferenceNumbers::canonical($number);
            $found = $target === null || $evidence === '' || $haystack === '' || ! str_contains($haystack, $evidence) || ! ReferenceNumbers::acceptable($number)
                ? null : self::inText($canonical, $evidence, (string) $text);
            $canonical = mb_substr($canonical, 0, self::CANONICAL_MAX);
            if ($found === null || isset($kept[$target.'|'.$canonical])) {
                continue;
            }
            $kept[$target.'|'.$canonical] = ['type_id' => (int) $target, 'number' => $found, 'canonical' => $canonical, 'evidence' => $evidence];
        }

        return ['kept' => array_values($kept), 'dropped' => count($given) - count($kept)];
    }

    /**
     * Mentions of other documents without a number (milestone 19, part B2), checked one by one like the references: a
     * target type of the suggested type, the quote in the text of the item (both cleaned by RelationHints, whitespace
     * collapsed) and at least one date or one subject word in it. Kept cleaned, with the dates it gives, each once.
     *
     * @param  list<mixed>  $given  validated shape: type_code, quote
     * @return array{kept: list<array{type_id: int, quote: string, dates: list<string>}>, dropped: int}
     */
    public function checkRelations(?int $typeId, ?string $text, array $given): array
    {
        $targets = $typeId === null ? [] : $this->targets($typeId);
        $haystack = $text === null ? '' : RelationHints::flatten($text);
        $codes = $targets === [] ? [] : DocumentType::query()->whereIn('id', $targets)->where('active', true)->pluck('id', 'code')->all();
        $kept = [];

        foreach ($given as $relation) {
            if (! is_array($relation) || ! is_string($relation['type_code'] ?? null) || ! is_string($relation['quote'] ?? null)) {
                continue;
            }
            $target = $codes[$relation['type_code']] ?? null;
            $quote = RelationHints::clean($relation['quote']);
            $key = $target.'|'.mb_strtolower($quote);
            if ($target === null || $quote === '' || $haystack === '' || ! str_contains($haystack, $quote) || isset($kept[$key])) {
                continue;
            }
            $dates = DateTokens::find($quote);
            if ($dates === [] && $this->hints->subjectWords($quote) === []) {
                continue;
            }
            $kept[$key] = ['type_id' => (int) $target, 'quote' => $quote, 'dates' => $dates];
        }

        return ['kept' => array_values($kept), 'dropped' => count($given) - count($kept)];
    }

    /**
     * The checked mentions of active modules for the target types of the type, each once (the first module by activation
     * gives it), for Příchozí before filing.
     *
     * @return list<array{type_id: int, quote: string, dates: list<string>}>
     */
    public function relationsForPreview(InboxItem $item, int $typeId): array
    {
        $targets = $this->targets($typeId);
        $rows = [];
        foreach (ExternalSuggestionProvider::stored($item) as $suggestion) {
            foreach ($suggestion->relations ?? [] as $relation) {
                if (in_array($relation['type_id'], $targets, true)) {
                    $rows[$relation['type_id'].'|'.mb_strtolower($relation['quote'])] ??= ['type_id' => $relation['type_id'], 'quote' => $relation['quote'], 'dates' => $relation['dates']];
                }
            }
        }

        return array_values($rows);
    }

    /**
     * Copies the checked references of active modules (in the order of their activation) for the target types of the
     * chosen type into the register of the document, in the transaction of the filing and before the suggestions are
     * deleted; the rest is dropped.
     *
     * @return array{module_references: int, module_references_dropped: int}
     */
    public function copy(InboxItem $item, DocumentFile $file, int $typeId): array
    {
        $targets = $this->targets($typeId);
        $rows = [];
        $all = 0;
        $now = Carbon::now();

        foreach (ExternalSuggestionProvider::stored($item) as $suggestion) {
            foreach ($suggestion->references ?? [] as $reference) {
                $all++;
                $key = $reference['type_id'].'|'.$reference['canonical'];
                if (! in_array($reference['type_id'], $targets, true) || isset($rows[$key])) {
                    continue;
                }
                $rows[$key] = [
                    'document_id' => $file->document_id, 'kind' => DocumentReference::REFERENCE, 'type_id' => $reference['type_id'], 'number' => mb_substr($reference['number'], 0, ReferenceNumbers::MAX_LENGTH),
                    'canonical' => mb_substr($reference['canonical'], 0, self::CANONICAL_MAX), 'source' => DocumentReference::FROM_MODULE, 'source_key' => null, 'document_file_id' => $file->id, 'client_id' => $suggestion->api_client_id, 'created_at' => $now,
                ];
            }
        }
        if ($rows !== []) {
            DB::table('document_references')->insert(array_values($rows));
        }

        return ['module_references' => count($rows), 'module_references_dropped' => $all - count($rows)];
    }

    /**
     * The checked references of active modules for the target types of the type, in the shape of the numbers the rules
     * read (for the preview in Příchozí before filing).
     *
     * @return list<array{kind: string, type_id: int, number: string, canonical: string, source: string, source_key: string|null, document_file_id: int|null}>
     */
    public function forPreview(InboxItem $item, int $typeId): array
    {
        $targets = $this->targets($typeId);
        $rows = [];
        foreach (ExternalSuggestionProvider::stored($item) as $suggestion) {
            foreach ($suggestion->references ?? [] as $reference) {
                if (in_array($reference['type_id'], $targets, true)) {
                    $rows[] = ['kind' => DocumentReference::REFERENCE, 'type_id' => $reference['type_id'], 'number' => $reference['number'], 'canonical' => mb_substr($reference['canonical'], 0, self::CANONICAL_MAX),
                        'source' => DocumentReference::FROM_MODULE, 'source_key' => null, 'document_file_id' => null];
                }
            }
        }

        return $rows;
    }

    /**
     * The target types of the type's Propojení settings.
     *
     * @return list<int>
     */
    private function targets(int $typeId): array
    {
        return array_values(array_map('intval', DocumentTypeLinkTarget::query()->where('document_type_id', $typeId)->pluck('target_type_id')->all()));
    }

    /**
     * A number token of the item text inside a place where the evidence occurs (whitespace of the evidence matches any
     * whitespace of the text, line breaks stay), with the same canonical form, a number by the rules itself (not only as
     * the module wrote it) and not right after an identifier label on its line ("IČO: …"), as the text writes it (what is
     * stored and shown); an evidence that cuts a longer number ("OBJ-2026-600" of "OBJ-2026-6001") finds no such token.
     * Only the lines around each occurrence are read.
     */
    private static function inText(string $canonical, string $evidence, string $text): ?string
    {
        $words = preg_split('/\s+/u', $evidence, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || ! preg_match_all('/'.implode('\s+', array_map(fn (string $word) => preg_quote($word, '/'), $words)).'/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach ($matches[0] as [$occurrence, $at]) {
            $start = self::lineStart($text, $at);
            $end = self::lineEnd($text, $at + strlen($occurrence));
            if ($start === null || $end === null) {
                continue;
            }
            $window = substr($text, $start, $end - $start);
            $from = mb_strlen(substr($text, $start, $at - $start));
            $to = $from + mb_strlen($occurrence);
            foreach (ReferenceNumbers::tokens($window) as $token) {
                if ($token['offset'] >= $from && $to >= $token['offset'] + $token['length'] && ReferenceNumbers::canonical($token['token']) === $canonical
                    && ReferenceNumbers::acceptable($token['token']) && ! ReferenceNumbers::afterIdentifierLabel(mb_substr($window, 0, $token['offset']))) {
                    return $token['token'];
                }
            }
        }

        return null;
    }

    /**
     * The start of the line of a byte position (at most WINDOW bytes back; then after the nearest space).
     */
    private static function lineStart(string $text, int $at): ?int
    {
        $from = max(0, $at - self::WINDOW);
        $before = substr($text, $from, $at - $from);
        $line = strrpos($before, "\n");
        if ($line !== false || $from === 0) {
            return $line === false ? 0 : $from + $line + 1;
        }
        $space = strpos($before, ' ');

        return $space === false ? null : $from + $space + 1;
    }

    /**
     * The end of the line of a byte position (at most WINDOW bytes on; then at the nearest space before).
     */
    private static function lineEnd(string $text, int $at): ?int
    {
        $after = substr($text, $at, self::WINDOW);
        $line = strpos($after, "\n");
        if ($line !== false || $at + strlen($after) >= strlen($text)) {
            return $line === false ? strlen($text) : $at + $line;
        }
        $space = strrpos($after, ' ');

        return $space === false ? null : $at + $space;
    }

    private static function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
