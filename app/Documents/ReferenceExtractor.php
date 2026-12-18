<?php

namespace App\Documents;

use App\Enums\ExtractionStatus;
use App\Enums\FieldType;
use App\Models\Document;
use App\Models\DocumentIdentifier;
use App\Models\DocumentReference;
use App\Models\DocumentTypeLinking;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of a document by the linking settings of its type (milestone 18, part D): its own numbers and the
 * numbers it cites, from the metadata fields, from the whole stored text of its active attachments after the labels
 * (no CLASSIFY_TEXT_LIMIT) and from its name. Reads, never writes; never the text of another document. Where labels
 * overlap in the text the longest one wins ("Amendment to contract No." over "Contract No."); a number the document
 * cites by its settings is never taken from its name as its own (a number a module cites, see namesNotCited()); a cited number equal to an own number from a field or a label is
 * left out (a document never cites itself); a number equal to the document's IČO or DIČ field is never a number.
 */
class ReferenceExtractor
{
    /**
     * @return list<array{kind: string, type_id: int, number: string, canonical: string, source: string, source_key: string|null, document_file_id: int|null}>
     */
    public function rows(Document $document, ?DocumentTypeLinking $settings): array
    {
        if ($settings === null) {
            return [];
        }

        $own = [];
        $cited = [];
        foreach ($settings->own_fields as $key) {
            $own[] = $this->fromField($document, $key);
        }
        foreach ($settings->targets as $target) {
            foreach ($target->fields as $key) {
                $field = $this->fromField($document, $key);
                $cited[] = $field === null ? null : [...$field, $target->target_type_id];
            }
        }
        foreach ($this->texts($document, [...$settings->own_labels, ...$settings->targets->flatMap(fn ($target) => $target->labels)->all()]) as $fileId => $text) {
            [$ownInText, $citedInText] = self::labelled($text, $settings);
            foreach ($ownInText as $found) {
                $own[] = [$found['token'], DocumentReference::FROM_TEXT, $found['label'], $fileId];
            }
            foreach ($citedInText as $found) {
                $cited[] = [$found['token'], DocumentReference::FROM_TEXT, $found['label'], $fileId, $found['target']];
            }
        }
        $own = array_values(array_filter($own));
        $cited = array_values(array_filter($cited));
        $citedNumbers = array_map(fn (array $entry) => ReferenceNumbers::canonical($entry[0]), $cited);
        $firm = array_map(fn (array $entry) => ReferenceNumbers::canonical($entry[0]), $own);
        if ($settings->own_from_name) {
            foreach ($this->namesNotCited($document, $settings, $citedNumbers) as $token) {
                $own[] = [$token, DocumentReference::FROM_NAME, null, null];
            }
        }

        $identifiers = $this->identifiers($document);
        $rows = [];
        foreach ($own as [$token, $source, $key, $fileId]) {
            if (! self::isIdentifier($token, $identifiers)) {
                $rows[] = self::row(DocumentReference::OWN, $document->document_type_id, $token, $source, $key, $fileId);
            }
        }
        foreach ($cited as [$token, $source, $key, $fileId, $target]) {
            $row = self::row(DocumentReference::REFERENCE, $target, $token, $source, $key, $fileId);
            if (! in_array($row['canonical'], $firm, true) && ! self::isIdentifier($token, $identifiers)) {
                $rows[] = $row;
            }
        }

        return self::unique($rows);
    }

    /**
     * The numbers a text cites by the labels of the settings (the text of an incoming item before it is filed),
     * without the numbers the text gives as its own.
     *
     * @return list<array{kind: string, type_id: int, number: string, canonical: string, source: string, source_key: string|null, document_file_id: int|null}>
     */
    public function cited(string $text, DocumentTypeLinking $settings): array
    {
        [$ownInText, $citedInText] = self::labelled($text, $settings);
        $own = array_map(fn (array $found) => ReferenceNumbers::canonical($found['token']), $ownInText);
        $rows = [];
        foreach ($citedInText as $found) {
            $row = self::row(DocumentReference::REFERENCE, $found['target'], $found['token'], DocumentReference::FROM_TEXT, $found['label'], null);
            if (! in_array($row['canonical'], $own, true)) {
                $rows[] = $row;
            }
        }

        return self::unique($rows);
    }

    /**
     * Own number candidates from the name, without the numbers the document cites: by its fields and labels always; by
     * a module (for a current link target) when the module cites it as a number of another type, or as one of its own
     * type while another number of the name stays ("Dobropis DB-… k faktuře FV-…" keeps DB-…).
     *
     * @param  list<string>  $citedNumbers
     * @return list<string>
     */
    private function namesNotCited(Document $document, DocumentTypeLinking $settings, array $citedNumbers): array
    {
        $names = array_values(array_filter(ReferenceNumbers::fromName($document->name), fn (string $token) => ! in_array(ReferenceNumbers::canonical($token), $citedNumbers, true)));
        $module = DB::table('document_references')->where('document_id', $document->id)->where('kind', DocumentReference::REFERENCE)->where('source', DocumentReference::FROM_MODULE)
            ->whereIn('type_id', $settings->targets->pluck('target_type_id')->all())->get(['type_id', 'canonical']);
        $otherType = $module->where('type_id', '!=', $document->document_type_id)->pluck('canonical')->all();
        $sameType = $module->where('type_id', $document->document_type_id)->pluck('canonical')->all();
        $kept = array_values(array_filter($names, fn (string $token) => ! in_array(ReferenceNumbers::canonical($token), $otherType, true)));
        $withoutSame = array_values(array_filter($kept, fn (string $token) => ! in_array(ReferenceNumbers::canonical($token), $sameType, true)));

        return $withoutSame !== [] ? $withoutSame : $kept;
    }

    /**
     * The canonical own numbers a text gives after the own labels of the type (an incoming item before filing).
     *
     * @return list<string>
     */
    public function ownInText(string $text, DocumentTypeLinking $settings): array
    {
        return array_values(array_unique(array_map(fn (array $found) => ReferenceNumbers::canonical($found['token']), self::labelled($text, $settings)[0])));
    }

    /**
     * The own and the cited numbers after the labels of one text; a label found inside a longer label (of any
     * kind) gives nothing.
     *
     * @return array{0: list<array{label: string, token: string}>, 1: list<array{label: string, token: string, target: int}>}
     */
    private static function labelled(string $text, DocumentTypeLinking $settings): array
    {
        $matches = array_map(fn (array $match) => [...$match, 'target' => null], ReferenceNumbers::labelMatches($text, $settings->own_labels));
        foreach ($settings->targets as $target) {
            foreach (ReferenceNumbers::labelMatches($text, $target->labels) as $match) {
                $matches[] = [...$match, 'target' => $target->target_type_id];
            }
        }

        $own = [];
        $cited = [];
        $reach = self::reach($matches);
        foreach ($matches as $match) {
            if ($match['token'] === null) {
                continue;
            }
            [$before, $upTo] = $reach[$match['start']];
            if ($before >= $match['end'] || $upTo > $match['end']) {
                continue;
            }
            if ($match['target'] === null) {
                $own[] = ['label' => $match['label'], 'token' => $match['token']];
            } else {
                $cited[] = ['label' => $match['label'], 'token' => $match['token'], 'target' => $match['target']];
            }
        }

        return [$own, $cited];
    }

    /**
     * For each start of a match: the furthest end of the matches that start before it and of those that start there or
     * before it (PHP_INT_MIN without any). A match lies inside a longer one exactly when the first reaches its end or
     * the second goes past it; one pass in the order of starts instead of comparing every pair of matches.
     *
     * @param  list<array{start: int, end: int}>  $matches
     * @return array<int, array{0: int, 1: int}>
     */
    private static function reach(array $matches): array
    {
        $ends = [];
        foreach ($matches as $match) {
            $ends[$match['start']] = max($ends[$match['start']] ?? PHP_INT_MIN, $match['end']);
        }
        ksort($ends);

        $reach = [];
        $furthest = PHP_INT_MIN;
        foreach ($ends as $start => $end) {
            $reach[$start] = [$furthest, max($furthest, $end)];
            $furthest = max($furthest, $end);
        }

        return $reach;
    }

    /**
     * @param  list<array{kind: string, type_id: int, number: string, canonical: string, source: string, source_key: string|null, document_file_id: int|null}>  $rows
     * @return list<array{kind: string, type_id: int, number: string, canonical: string, source: string, source_key: string|null, document_file_id: int|null}>
     */
    public static function unique(array $rows): array
    {
        $unique = [];
        foreach ($rows as $row) {
            $unique[implode("\x1f", [$row['kind'], $row['type_id'], $row['canonical'], $row['source'], (string) $row['source_key'], (string) $row['document_file_id']])] ??= $row;
        }

        return array_values($unique);
    }

    /**
     * @return array{kind: string, type_id: int, number: string, canonical: string, source: string, source_key: string|null, document_file_id: int|null}
     */
    private static function row(string $kind, int $typeId, string $token, string $source, ?string $key, ?int $fileId): array
    {
        return [
            'kind' => $kind,
            'type_id' => $typeId,
            'number' => mb_substr($token, 0, 120),
            'canonical' => mb_substr(ReferenceNumbers::canonical($token), 0, 120),
            'source' => $source,
            'source_key' => $key === null ? null : mb_substr($key, 0, 100),
            'document_file_id' => $fileId,
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: null}|null
     */
    private function fromField(Document $document, string $key): ?array
    {
        $value = $document->metadata[$key] ?? null;
        $token = is_string($value) || is_int($value) || is_float($value) ? ReferenceNumbers::first((string) $value) : null;

        return $token !== null && ReferenceNumbers::acceptable($token) ? [$token, DocumentReference::FROM_FIELD, $key, null] : null;
    }

    /**
     * The document's company and tax identifiers (the fields CompanyIdentifiers::fieldKinds counts by their key or name:
     * IČO, IČ, EIN, ABN, Company ID, Company No, DIČ, VAT, Tax ID, USt-IdNr …), letters and digits only, also without
     * the CZ prefix.
     *
     * @return list<string>
     */
    public function identifiers(Document $document): array
    {
        $names = $document->type()->first()?->fieldsAtVersion($document->type_version)->pluck('name', 'key')->all() ?? [];
        $values = [];
        foreach ($document->metadata as $key => $value) {
            if ((is_string($value) || is_int($value)) && CompanyIdentifiers::fieldKinds((string) $key, (string) ($names[$key] ?? '')) !== []) {
                $compact = strtoupper((string) preg_replace('/[^\p{L}\p{N}]/u', '', (string) $value));
                if ($compact !== '') {
                    array_push($values, $compact, (string) preg_replace('/^CZ/', '', $compact));
                }
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * @param  list<string>  $identifiers
     */
    public static function isIdentifier(string $token, array $identifiers): bool
    {
        $compact = strtoupper((string) preg_replace('/[^\p{L}\p{N}]/u', '', $token));

        return $identifiers !== [] && (in_array($compact, $identifiers, true) || in_array((string) preg_replace('/^CZ/', '', $compact), $identifiers, true));
    }

    /**
     * The company and tax identifiers the document gives (milestone 19, part A3), read by CompanyIdentifiers: from its
     * text fields keyed or named as IČO, IČ, DIČ or VAT (never number or amount fields), from the whole stored text of
     * each active attachment and from its name; each once per source, field and attachment. Part B3: the identifiers of
     * every approved remembered name the text of an attachment contains as whole words (CompanyIdentifiers::namesIn),
     * always — whether the counterparty uses them is decided on read. Reads, never writes; never the text of another
     * document, and our company stays in (the counterparty is computed on read).
     *
     * @param  array<int, array{key: string, identifiers: list<array{kind: string, value: string}>}>  $names  the approved remembered names by id
     * @return list<array{kind: string, value: string, source: string, source_key: string|null, document_file_id: int|null, remembered_name_id: int|null}>
     */
    public function identifierRows(Document $document, array $names = []): array
    {
        $rows = [];
        $fields = $document->type()->first()?->fieldsAtVersion($document->type_version)->where('data_type', FieldType::Text->value)->orderBy('position')->get(['key', 'name']) ?? collect();
        foreach ($fields as $field) {
            $value = $document->metadata[$field->key] ?? null;
            $found = is_string($value) ? CompanyIdentifiers::inField($field->key, $field->name, $value) : null;
            if ($found !== null) {
                $rows[] = [...$found, 'source' => DocumentIdentifier::FROM_FIELD, 'source_key' => mb_substr($field->key, 0, 100), 'document_file_id' => null, 'remembered_name_id' => null];
            }
        }
        $keys = array_map(fn (array $name) => $name['key'], $names);
        $remembered = [];
        foreach ($this->texts($document) as $fileId => $text) {
            foreach (CompanyIdentifiers::inText($text) as $found) {
                $rows[] = [...$found, 'source' => DocumentIdentifier::FROM_TEXT, 'source_key' => null, 'document_file_id' => $fileId, 'remembered_name_id' => null];
            }
            foreach (CompanyIdentifiers::namesIn($text, $keys) as $nameId) {
                foreach ($names[$nameId]['identifiers'] as $given) {
                    $remembered[] = [...$given, 'source' => DocumentIdentifier::FROM_REMEMBERED, 'source_key' => null, 'document_file_id' => $fileId, 'remembered_name_id' => $nameId];
                }
            }
        }
        foreach (CompanyIdentifiers::inText($document->name) as $found) {
            $rows[] = [...$found, 'source' => DocumentIdentifier::FROM_NAME, 'source_key' => null, 'document_file_id' => null, 'remembered_name_id' => null];
        }

        $unique = [];
        foreach ([...$rows, ...$remembered] as $row) {
            $unique[implode("\x1f", [$row['kind'], $row['value'], $row['source'], (string) $row['source_key'], (string) $row['document_file_id'], (string) $row['remembered_name_id']])] ??= $row;
        }

        return array_values($unique);
    }

    /**
     * Whether the text of an active attachment of the document contains the name as whole words, compared folded
     * (milestone 19, part B3: a name proposed at the document is checked in its text, which the detail never shows).
     */
    public function nameInText(Document $document, string $name): bool
    {
        $key = CompanyIdentifiers::nameKey($name);
        foreach ($this->texts($document) as $text) {
            if (CompanyIdentifiers::namesIn($text, [$key]) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored texts of the active attachments, by file id; none when labels are given and empty (the type reads no
     * labels).
     *
     * @param  list<string>|null  $labels
     * @return array<int, string>
     */
    private function texts(Document $document, ?array $labels = null): array
    {
        if ($labels === []) {
            return [];
        }

        $texts = [];
        foreach (DB::table('document_file_texts as t')->join('document_files as f', 'f.id', '=', 't.document_file_id')
            ->where('f.document_id', $document->id)->whereNull('f.removed_at')->where('t.status', ExtractionStatus::Done->value)
            ->orderBy('f.id')->get(['f.id', 't.content']) as $row) {
            $texts[(int) $row->id] = (string) $row->content;
        }

        return $texts;
    }
}
