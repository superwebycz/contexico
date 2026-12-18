<?php

namespace App\Documents;

use App\Enums\ExtractionStatus;
use App\Enums\FieldType;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentTypeField;
use App\Models\User;
use App\Search\DateTokens;
use App\Search\DocumentSearch;
use App\Search\SearchQuery;
use App\Search\TextFolder;
use App\Settings\Locales;
use App\Webhooks\ModuleClient;
use Closure;
use Illuminate\Support\Facades\App;

/**
 * What the document assistant sends to the module about one document (milestone 25, part A2): the data block of the
 * document in the language of the user (refinement 8: name, type, department, status, created, the values of the fields
 * of its type version with their labels, the business partners and, for a question, the saved summary — never approval
 * comments, history, links or anything else) and the texts of its active attachments with a finished text, by id.
 *
 * The document is the one the {document} route binding authorized (DocumentAccess::visibleTo, P-23); nothing is loaded
 * by an id from outside it. It reads the extracted text (an exception of P-18 like ReferenceExtractor): only the texts
 * of the active attachments of that document, kept in memory for one request and never stored, logged or audited.
 *
 * The data block and the texts stay within the character limit of the module (max_input_chars): the data block first
 * (at most half of the limit and DATA_MAX_BYTES encoded, a field value at most VALUE_MAX_CHARS), the rest for the texts.
 * A summary gets each attachment's even share of the rest (water-filling, at least MIN_SHARE per attachment while the
 * limit allows), a longer text its start and end like the AI module's PromptBuilder::shorten. A question gets all texts
 * when they fit, otherwise the first chunk of every attachment and then the chunks that best match the words of the
 * question and of the previous questions (folded and stemmed like the search), in their original order with GAP between
 * chunks that do not follow each other. The body is measured encoded: when it would exceed the cap of the route the
 * limit shrinks and the same selection runs again. Anything cut makes the request incomplete.
 */
final class DocumentAssistantText
{
    public const SUMMARY = 'summary';

    public const QUESTION = 'question';

    /**
     * The cap of the body of POST <base>/document-assistant (the module's Receiver has the same cap for this route).
     */
    public const MAX_BODY_BYTES = ModuleClient::MAX_DOCUMENT_ASSISTANT_BYTES;

    /**
     * How the module client encodes the body.
     */
    public const JSON_FLAGS = ModuleClient::JSON_FLAGS;

    /**
     * The character limit of the module's setting "max_input_chars": an invalid value means the default.
     */
    public const DEFAULT_LIMIT = 12000;

    public const MIN_LIMIT = 2000;

    public const MAX_LIMIT = 100000;

    /**
     * The data block encoded (with its quotes) and one value of a field.
     */
    public const DATA_MAX_BYTES = 32768;

    public const VALUE_MAX_CHARS = 300;

    /**
     * At most so many attachments go, the first ones by id: the AI module refuses more (MAX_FILES of its
     * DocumentAssistant). The others are left out and the request is incomplete.
     */
    public const MAX_FILES = 100;

    /**
     * Where a text continues elsewhere, as the AI module marks it (PromptBuilder::GAP); GAP_CHARS characters long.
     */
    public const GAP = "\n[…]\n";

    public const GAP_CHARS = 5;

    public const HEAD_SHARE = 0.75;

    public const MIN_SHARE = 500;

    /**
     * Chunks of a question: at most CHUNK_CHARS, ending at a line, a sentence or a space after at least CHUNK_MIN_CHARS,
     * each beginning with about OVERLAP_CHARS of the chunk before.
     */
    public const CHUNK_CHARS = 1000;

    public const CHUNK_MIN_CHARS = 600;

    public const OVERLAP_CHARS = 150;

    /**
     * Words of the previous questions count less than the words of the question; at most MAX_TERMS words are used.
     */
    public const HISTORY_WEIGHT = 0.5;

    public const MAX_TERMS = 64;

    /**
     * Numbers and dates of a question count LITERAL_WEIGHT times a word of it; at most MAX_LITERALS of them are used.
     */
    public const LITERAL_WEIGHT = 2.0;

    public const MAX_LITERALS = 16;

    public function __construct(private readonly Counterparties $counterparties) {}

    /**
     * The character limit from the stored "max_input_chars": an integer (or digits) within MIN_LIMIT and MAX_LIMIT;
     * anything else, zero or negative is DEFAULT_LIMIT.
     */
    public static function limit(mixed $value): int
    {
        $chars = match (true) {
            is_int($value) => $value,
            is_string($value) && preg_match('/^\d{1,9}$/', trim($value)) === 1 => (int) trim($value),
            default => 0,
        };

        return $chars <= 0 ? self::DEFAULT_LIMIT : max(self::MIN_LIMIT, min(self::MAX_LIMIT, $chars));
    }

    /**
     * The body for the module: task, locale, question, history, document {department, type_code, data}, files [{id,
     * name, text}], complete and the other keys of the envelope (limits, settings — exactly as they will be sent, so the
     * measured size is the size sent). Its encoded size stays within $maxBytes unless the parts without any text alone
     * exceed it. The question and the history are expected checked and cleaned by the caller.
     *
     * @param  'summary'|'question'  $task
     * @param  int  $limit  characters of the data block and the texts together (DocumentAssistantScope::limit)
     * @param  list<array{question: string, answer: string}>  $history
     * @param  array<string, mixed>  $envelope
     */
    public function compose(User $user, Document $document, string $task, int $limit, string $question = '', array $history = [], array $envelope = [], int $maxBytes = self::MAX_BODY_BYTES): DocumentAssistantPayload
    {
        $limit = max(0, $limit);
        [$data, $dataComplete] = $this->data($user, $document, $task, intdiv($limit, 2));
        [$files, $read] = $this->files($document);
        $extracted = $read && ! in_array(true, array_column($files, 'truncated'), true);
        $select = $task === self::QUESTION ? $this->questionSelection($files, $question, $history) : $this->summarySelection($files);

        $head = ['task' => $task, 'locale' => App::getLocale(), 'question' => $question, 'history' => $history,
            'document' => ['department' => (string) $document->department->name, 'type_code' => (string) $document->type->code, 'data' => $data]];
        $rest = array_diff_key($envelope, [...$head, 'files' => null, 'complete' => null]);
        $empty = strlen(self::encode([...$head, 'files' => self::entries($files, array_fill_keys(array_column($files, 'id'), '')), 'complete' => false, ...$rest]));

        $chars = max(0, $limit - mb_strlen($data));
        $shrunk = false;
        while (true) {
            [$texts, $cut] = $select($chars);
            $complete = $dataComplete && $extracted && ! $cut && ! $shrunk;
            $body = [...$head, 'files' => self::entries($files, $texts), 'complete' => $complete, ...$rest];
            $bytes = strlen(self::encode($body));
            if ($bytes <= $maxBytes || $chars === 0) {
                break;
            }
            $chars = max(0, min($chars - 1, (int) floor($chars * max(0, $maxBytes - $empty) / max(1, $bytes - $empty) * 0.98)));
            $shrunk = true;
        }

        $originals = [];
        $sent = mb_strlen($data);
        foreach ($files as $file) {
            if (isset($texts[$file['id']])) {
                $originals[$file['id']] = ['name' => $file['name'], 'text' => $file['text']];
                $sent += mb_strlen($texts[$file['id']]);
            }
        }

        return new DocumentAssistantPayload($body, $bytes, $complete, $sent, $data, $originals);
    }

    /**
     * The data block: one line "Label: value" per item in the language of the user, at most $maxChars characters and
     * DATA_MAX_BYTES encoded; whether nothing was cut.
     *
     * @param  'summary'|'question'  $task
     * @return array{0: string, 1: bool}
     */
    private function data(User $user, Document $document, string $task, int $maxChars): array
    {
        $label = fn (string $key): string => __('dms.documents.document_assistant.data.'.$key);
        $lines = [
            [$label('name'), (string) $document->name, false],
            [$label('type'), (string) $document->type->name, false],
            [$label('department'), (string) $document->department->name, false],
            [$label('status'), __('dms.documents.statuses.'.$document->status), false],
            [$label('created'), $document->created_at === null ? '' : Locales::date($document->created_at->toDateString()), false],
            ...$this->fieldLines($document),
            [$label('partners'), $this->partners($user, $document), false],
            [$label('summary'), $task === self::QUESTION ? (string) $document->summary : '', false],
        ];

        $data = '';
        $chars = 0;
        $bytes = 2;
        $complete = true;
        foreach ($lines as [$name, $value, $limited]) {
            $value = self::clean($value);
            if ($value === '') {
                continue;
            }
            if ($limited && mb_strlen($value) > self::VALUE_MAX_CHARS) {
                $value = mb_substr($value, 0, self::VALUE_MAX_CHARS);
                $complete = false;
            }
            $line = ($data === '' ? '' : "\n").self::clean($name).': '.$value;
            $lineChars = mb_strlen($line);
            $lineBytes = strlen(self::encode($line)) - 2;
            if ($chars + $lineChars > $maxChars || $bytes + $lineBytes > self::DATA_MAX_BYTES) {
                $data .= self::fit($line, $maxChars - $chars, self::DATA_MAX_BYTES - $bytes);
                $complete = false;
                break;
            }
            $data .= $line;
            $chars += $lineChars;
            $bytes += $lineBytes;
        }

        return [$data, $complete];
    }

    /**
     * The values of the fields of the document's type version with their labels, readable (dates and amounts in the
     * format of the language, names of departments and users); empty values are left out.
     *
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    private function fieldLines(Document $document): array
    {
        $metadata = $document->metadata;
        $fields = $document->type->fieldsAtVersion($document->type_version)->get()->all();
        $ids = fn (FieldType $type): array => array_values(array_unique(array_filter(array_map(fn (DocumentTypeField $field) => $field->data_type === $type ? ($metadata[$field->key] ?? null) : null, $fields), 'is_int')));
        $departments = ($found = $ids(FieldType::DepartmentRef)) === [] ? [] : Department::query()->whereIn('id', $found)->pluck('name', 'id')->all();
        $users = ($found = $ids(FieldType::UserRef)) === [] ? [] : User::query()->whereIn('id', $found)->pluck('name', 'id')->all();

        $lines = [];
        foreach ($fields as $field) {
            $value = self::value($field->data_type, $metadata[$field->key] ?? null, $departments, $users);
            if ($value !== null) {
                $lines[] = [(string) $field->name, $value, true];
            }
        }

        return $lines;
    }

    /**
     * One value of a field as the detail shows it; null for an empty value.
     *
     * @param  array<array-key, mixed>  $departments
     * @param  array<array-key, mixed>  $users
     */
    private static function value(FieldType $type, mixed $value, array $departments, array $users): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        return match (true) {
            $type === FieldType::Date && is_string($value) => Locales::date($value),
            $type === FieldType::Amount && is_array($value) => Locales::amount(is_numeric($value['value'] ?? null) ? (float) $value['value'] : 0.0, is_string($value['currency'] ?? null) ? $value['currency'] : ''),
            $type === FieldType::Number && (is_int($value) || is_float($value)) => self::number($value),
            $type === FieldType::DepartmentRef && is_int($value) => is_scalar($departments[$value] ?? null) ? (string) $departments[$value] : __('dms.audit.deleted_record'),
            $type === FieldType::UserRef && is_int($value) => is_scalar($users[$value] ?? null) ? (string) $users[$value] : __('dms.audit.deleted_record'),
            is_scalar($value) => (string) $value,
            default => self::encode($value),
        };
    }

    /**
     * A number with the decimal separator of the language, without grouping and without trailing zeros.
     */
    private static function number(int|float $value): string
    {
        $text = is_int($value) ? (string) $value : rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return str_replace('.', Locales::format('decimal'), $text);
    }

    /**
     * The names of the business partners of the document as its detail shows them (an unnamed one by its identifier).
     */
    private function partners(User $user, Document $document): string
    {
        $names = [];
        foreach ($this->counterparties->ofDocument($user, $document)['counterparties'] as $party) {
            $names[] = $party['name'] ?? ($party['identifiers'][0]['value'] ?? '');
        }

        return implode(', ', array_filter(array_map(self::clean(...), $names), fn (string $name) => $name !== ''));
    }

    /**
     * The active attachments of the document with a finished text that is not empty, by id.
     * At most MAX_FILES of them; whether every active attachment is among them (pending, processing, failed, skipped,
     * empty and the ones over MAX_FILES were not read).
     *
     * @return array{0: list<array{id: int, name: string, text: string, chars: int, truncated: bool}>, 1: bool}
     */
    private function files(Document $document): array
    {
        $files = [];
        $read = true;
        $query = $document->files()->whereNull('removed_at')->orderBy('id')->with(['text' => fn ($text) => $text->select(['id', 'document_file_id', 'status', 'content', 'content_truncated'])]);
        foreach ($query->get(['id', 'document_id', 'original_name']) as $file) {
            $text = $file->text;
            $content = $text !== null && $text->status === ExtractionStatus::Done ? $text->content : null;
            if ($content === null || $content === '' || count($files) >= self::MAX_FILES) {
                $read = false;

                continue;
            }
            $files[] = ['id' => $file->id, 'name' => $file->original_name, 'text' => $content, 'chars' => mb_strlen($content), 'truncated' => $text->content_truncated];
        }

        return [$files, $read];
    }

    /**
     * The files entries of the body for the attachments with a selected text, by id.
     *
     * @param  list<array{id: int, name: string, text: string, chars: int}>  $files
     * @param  array<int, string>  $texts
     * @return list<array{id: int, name: string, text: string}>
     */
    private static function entries(array $files, array $texts): array
    {
        $entries = [];
        foreach ($files as $file) {
            if (isset($texts[$file['id']])) {
                $entries[] = ['id' => $file['id'], 'name' => $file['name'], 'text' => $texts[$file['id']]];
            }
        }

        return $entries;
    }

    /**
     * The selection of a summary: each attachment its share of the characters, a longer text its start and end.
     *
     * @param  list<array{id: int, name: string, text: string, chars: int}>  $files
     * @return Closure(int): array{0: array<int, string>, 1: bool}
     */
    private function summarySelection(array $files): Closure
    {
        return function (int $chars) use ($files): array {
            $shares = self::shares(array_column($files, 'chars'), $chars);
            $texts = [];
            $cut = false;
            foreach ($files as $index => $file) {
                if ($shares[$index] >= $file['chars']) {
                    $texts[$file['id']] = $file['text'];

                    continue;
                }
                $cut = true;
                if ($shares[$index] > 0) {
                    $texts[$file['id']] = self::shorten($file['text'], $shares[$index]);
                }
            }

            return [$texts, $cut];
        };
    }

    /**
     * The selection of a question: every text when all fit, otherwise the chunks (cut and ranked once, on first need).
     *
     * @param  list<array{id: int, name: string, text: string, chars: int}>  $files
     * @param  list<array{question: string, answer: string}>  $history
     * @return Closure(int): array{0: array<int, string>, 1: bool}
     */
    private function questionSelection(array $files, string $question, array $history): Closure
    {
        $total = array_sum(array_column($files, 'chars'));
        $chunks = null;
        $order = null;

        return function (int $chars) use ($files, $question, $history, $total, &$chunks, &$order): array {
            if ($total <= $chars) {
                return [array_column($files, 'text', 'id'), false];
            }
            $chunks ??= array_map(fn (array $file) => self::chunks($file['text']), $files);
            $order ??= self::ranked($files, $chunks, $question, $history);

            return [self::pick($files, $chunks, $order, $chars), true];
        };
    }

    /**
     * Shares of a limit for texts of the given lengths, in order: the first attachments that can each get at least
     * MIN_SHARE (or their whole length) take part, the first one always; among them the limit is split evenly and a
     * shorter text passes on what it does not need (water-filling). The others get nothing.
     *
     * @param  list<int>  $lengths
     * @return list<int>
     */
    private static function shares(array $lengths, int $limit): array
    {
        $shares = array_fill(0, count($lengths), 0);
        if ($lengths === [] || $limit <= 0) {
            return array_values($shares);
        }
        $taken = 0;
        $need = 0;
        foreach ($lengths as $index => $length) {
            $need += min($length, self::MIN_SHARE);
            if ($need > $limit && $index > 0) {
                break;
            }
            $taken = $index + 1;
        }
        $order = range(0, $taken - 1);
        usort($order, fn (int $a, int $b) => [$lengths[$a], $a] <=> [$lengths[$b], $b]);
        $remaining = $limit;
        foreach ($order as $position => $index) {
            $shares[$index] = min($lengths[$index], intdiv($remaining, $taken - $position));
            $remaining -= $shares[$index];
        }

        return array_values($shares);
    }

    /**
     * A text cut to the share: its start and end around GAP, like the AI module's PromptBuilder::shorten.
     */
    private static function shorten(string $text, int $share): string
    {
        $budget = $share - self::GAP_CHARS;
        if ($budget <= 0) {
            return mb_substr($text, 0, $share);
        }
        $head = (int) floor($budget * self::HEAD_SHARE);

        return mb_substr($text, 0, $head).self::GAP.self::tail($text, $budget - $head);
    }

    /**
     * The start of a text cut to the share, GAP at its end.
     */
    private static function head(string $text, int $share): string
    {
        return $share <= self::GAP_CHARS ? mb_substr($text, 0, $share) : mb_substr($text, 0, $share - self::GAP_CHARS).self::GAP;
    }

    /**
     * The last characters of a text without counting the whole text (a character takes at most four bytes).
     */
    private static function tail(string $text, int $chars): string
    {
        return $chars <= 0 ? '' : mb_substr(mb_strcut($text, max(0, strlen($text) - 4 * $chars)), -$chars);
    }

    /**
     * The chunks of a text: [first character, end character, first byte, end byte], each but the first starting with
     * about OVERLAP_CHARS of the chunk before (from a word boundary).
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int}>
     */
    private static function chunks(string $text): array
    {
        $min = self::CHUNK_MIN_CHARS;
        $max = self::CHUNK_CHARS;
        $found = preg_match_all("/\\G(?:.{1,$max}\\z|.{{$min},$max}\\n|.{{$min},".($max - 1)."}(?:[.!?…](?=\\s)|[。！？])|.{{$min},$max}(?=\\s)|.{1,$max})/su", $text, $matches, PREG_OFFSET_CAPTURE);

        $chunks = [];
        $char = 0;
        $previous = null;
        foreach ($found === false ? self::pieces($text) : $matches[0] as [$piece, $byte]) {
            $overlap = '';
            if ($previous !== null) {
                $overlap = mb_substr($previous, -self::OVERLAP_CHARS);
                if (preg_match('/\s/u', $overlap, $space, PREG_OFFSET_CAPTURE) === 1) {
                    $overlap = substr($overlap, $space[0][1] + strlen($space[0][0]));
                }
            }
            $length = mb_strlen($piece);
            $chunks[] = [$char - mb_strlen($overlap), $char + $length, $byte - strlen($overlap), $byte + strlen($piece)];
            $char += $length;
            $previous = $piece;
        }

        return $chunks;
    }

    /**
     * Pieces of CHUNK_CHARS characters with their byte offsets, when the text cannot be cut at its lines and sentences.
     *
     * @return list<array{0: string, 1: int}>
     */
    private static function pieces(string $text): array
    {
        $pieces = [];
        $byte = 0;
        foreach (mb_str_split($text, self::CHUNK_CHARS) as $piece) {
            $pieces[] = [$piece, $byte];
            $byte += strlen($piece);
        }

        return $pieces;
    }

    /**
     * All chunks of all attachments, best match of the words of the question first (and of the previous questions with
     * HISTORY_WEIGHT): a word of a chunk matches a term when it starts with it after folding, as the search matches
     * "term*"; a term counts by its rarity among the chunks and the number of its words in the chunk. Ties and chunks
     * without a match come by their place: the first chunks of all attachments, then the second ones and so on.
     *
     * @param  list<array{id: int, name: string, text: string, chars: int}>  $files
     * @param  list<list<array{0: int, 1: int, 2: int, 3: int}>>  $chunks
     * @param  list<array{question: string, answer: string}>  $history
     * @return list<array{0: int, 1: int}> [index of the attachment, index of the chunk]
     */
    private static function ranked(array $files, array $chunks, string $question, array $history): array
    {
        $positions = [];
        $most = max([0, ...array_map('count', $chunks)]);
        for ($chunk = 0; $chunk < $most; $chunk++) {
            foreach ($chunks as $index => $list) {
                if (isset($list[$chunk])) {
                    $positions[] = [$index, $chunk];
                }
            }
        }
        [$terms, $weights] = self::terms($question, $history);
        [$literals, $literalWeights] = self::literals($question, $history);
        if ($terms === [] && $literals === []) {
            return $positions;
        }

        $first = count($terms);
        $weights = [...$weights, ...$literalWeights];
        $known = [];
        $counts = [];
        $spread = array_fill(0, count($weights), 0);
        foreach ($positions as $position => [$index, $chunk]) {
            [, , $start, $end] = $chunks[$index][$chunk];
            $text = substr($files[$index]['text'], $start, $end - $start);
            $words = preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches) === false ? [] : $matches[0];
            $found = [];
            foreach ($words as $word) {
                foreach ($known[$word] ??= self::matching(TextFolder::fold($word), $terms) as $term) {
                    $found[$term] = ($found[$term] ?? 0) + 1;
                }
            }
            foreach ($literals as $offset => $literal) {
                $count = (int) preg_match_all($literal, $text);
                if ($count > 0) {
                    $found[$first + $offset] = $count;
                }
            }
            foreach (array_keys($found) as $term) {
                $spread[$term]++;
            }
            $counts[$position] = $found;
        }

        $total = count($positions);
        $scores = [];
        foreach ($counts as $position => $found) {
            $score = 0.0;
            foreach ($found as $term => $count) {
                $score += $weights[$term] * log(1 + $total / $spread[$term]) * (1 + log($count));
            }
            $scores[$position] = $score;
        }
        $order = array_keys($positions);
        usort($order, fn (int $a, int $b) => [$scores[$b], $a] <=> [$scores[$a], $b]);

        return array_map(fn (int $position) => $positions[$position], $order);
    }

    /**
     * The folded stems of the question (weight 1) and of the previous questions (HISTORY_WEIGHT), as the search parses
     * and stems a query (SearchQuery::parse()->stemmed()), quotes ignored, at most MAX_TERMS.
     *
     * @param  list<array{question: string, answer: string}>  $history
     * @return array{0: list<string>, 1: list<float>}
     */
    private static function terms(string $question, array $history): array
    {
        $terms = [];
        $weights = [];
        $seen = [];
        $sources = [[$question, 1.0], ...array_map(fn (array $entry) => [$entry['question'], self::HISTORY_WEIGHT], $history)];
        foreach ($sources as [$text, $weight]) {
            foreach (SearchQuery::parse(str_replace('"', ' ', $text), DocumentSearch::minTokenSize())->stemmed()->terms as $stem) {
                $folded = TextFolder::fold($stem);
                if ($folded === '' || isset($seen['t'.$folded]) || count($terms) >= self::MAX_TERMS) {
                    continue;
                }
                $seen['t'.$folded] = true;
                $terms[] = $folded;
                $weights[] = $weight;
            }
        }

        return [$terms, $weights];
    }

    /**
     * What the words of a question leave out (SearchQuery drops words shorter than the search's minimum and cuts "4.2"
     * into "4" and "2"): its dates in every usual written form (DateTokens::pattern), its numbers with a dot, comma, slash
     * or dash inside ("4.2", "0,5"), its numbers shorter than a word of the search ("12") and its sections ("§ 5"); then
     * those of the previous questions. Each is a pattern for the original text of a chunk with the weight of its question
     * times LITERAL_WEIGHT, at most MAX_LITERALS. A number matches only whole: "6.2" is not in "16.2", "1.6.2" or "6.25".
     *
     * @param  list<array{question: string, answer: string}>  $history
     * @return array{0: list<string>, 1: list<float>}
     */
    private static function literals(string $question, array $history): array
    {
        $literals = [];
        $sources = [[$question, 1.0], ...array_map(fn (array $entry) => [$entry['question'], self::HISTORY_WEIGHT], $history)];
        foreach ($sources as [$text, $weight]) {
            ['groups' => $dates, 'rest' => $rest] = DateTokens::inQuery($text);
            $patterns = array_map(fn (array $readings) => '~'.DateTokens::pattern($readings).'~u', $dates);
            preg_match_all('/(§\s*)?(\d+(?:[.,\/-]\d+)*)/u', $rest, $numbers, PREG_SET_ORDER);
            foreach ($numbers as [, $section, $number]) {
                if ($section !== '') {
                    $patterns[] = '/§\s*'.preg_quote($number, '/').'(?!\d)/u';
                } elseif (! ctype_digit($number) || strlen($number) < DocumentSearch::minTokenSize()) {
                    $patterns[] = '/(?<!\d)(?<!\d[.,])'.preg_quote($number, '/').'(?!\d)/u';
                }
            }
            foreach ($patterns as $pattern) {
                if (count($literals) < self::MAX_LITERALS) {
                    $literals[$pattern] ??= $weight * self::LITERAL_WEIGHT;
                }
            }
        }

        return [array_keys($literals), array_values($literals)];
    }

    /**
     * The terms a folded word starts with.
     *
     * @param  list<string>  $terms
     * @return list<int>
     */
    private static function matching(string $word, array $terms): array
    {
        $found = [];
        foreach ($terms as $index => $term) {
            if (str_starts_with($word, $term)) {
                $found[] = $index;
            }
        }

        return $found;
    }

    /**
     * The texts of a question over the limit: the first chunk of every attachment (when they do not all fit, the start
     * of each by its share), then the ranked chunks that still fit, each text in its original order with GAP between
     * parts that do not follow each other and after a text that goes on.
     *
     * @param  list<array{id: int, name: string, text: string, chars: int}>  $files
     * @param  list<list<array{0: int, 1: int, 2: int, 3: int}>>  $chunks
     * @param  list<array{0: int, 1: int}>  $order
     * @return array<int, string>
     */
    private static function pick(array $files, array $chunks, array $order, int $chars): array
    {
        $segments = [];
        $costs = [];
        foreach ($files as $index => $file) {
            $segments[$index] = [$chunks[$index][0]];
            $costs[$index] = self::cost($segments[$index], $file['chars']);
        }

        $texts = [];
        if (array_sum($costs) > $chars) {
            foreach (self::shares(array_values($costs), $chars) as $index => $share) {
                if ($share > 0) {
                    $texts[$files[$index]['id']] = $share >= $costs[$index] ? self::emit($files[$index], $segments[$index]) : self::head($files[$index]['text'], $share);
                }
            }

            return $texts;
        }

        $used = array_sum($costs);
        foreach ($order as [$index, $chunk]) {
            if ($used >= $chars) {
                break;
            }
            $merged = self::merge($segments[$index], $chunks[$index][$chunk]);
            $added = self::cost($merged, $files[$index]['chars']) - $costs[$index];
            if ($used + $added <= $chars) {
                $segments[$index] = $merged;
                $costs[$index] += $added;
                $used += $added;
            }
        }
        foreach ($files as $index => $file) {
            $texts[$file['id']] = self::emit($file, $segments[$index]);
        }

        return $texts;
    }

    /**
     * The sorted parts of a text with one more chunk; overlapping or touching parts become one.
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $segments
     * @param  array{0: int, 1: int, 2: int, 3: int}  $chunk
     * @return list<array{0: int, 1: int, 2: int, 3: int}>
     */
    private static function merge(array $segments, array $chunk): array
    {
        $merged = [];
        $placed = false;
        foreach ($segments as $segment) {
            if ($segment[1] < $chunk[0]) {
                $merged[] = $segment;
            } elseif ($segment[0] > $chunk[1]) {
                if (! $placed) {
                    $merged[] = $chunk;
                    $placed = true;
                }
                $merged[] = $segment;
            } else {
                $chunk = [min($chunk[0], $segment[0]), max($chunk[1], $segment[1]), min($chunk[2], $segment[2]), max($chunk[3], $segment[3])];
            }
        }
        if (! $placed) {
            $merged[] = $chunk;
        }

        return $merged;
    }

    /**
     * Characters of the parts of a text as emit() writes them: the parts and a GAP before, between and after them
     * wherever the text goes on.
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $segments
     */
    private static function cost(array $segments, int $length): int
    {
        if ($segments === []) {
            return 0;
        }
        $covered = 0;
        foreach ($segments as $segment) {
            $covered += $segment[1] - $segment[0];
        }
        $gaps = count($segments) - 1 + ($segments[0][0] > 0 ? 1 : 0) + ($segments[count($segments) - 1][1] < $length ? 1 : 0);

        return $covered + $gaps * self::GAP_CHARS;
    }

    /**
     * The parts of a text in their order, cut by bytes from the original text.
     *
     * @param  array{id: int, name: string, text: string, chars: int}  $file
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $segments
     */
    private static function emit(array $file, array $segments): string
    {
        $text = '';
        foreach ($segments as $position => $segment) {
            $text .= ($position > 0 || $segment[0] > 0 ? self::GAP : '').substr($file['text'], $segment[2], $segment[3] - $segment[2]);
        }

        return $text.($segments !== [] && $segments[count($segments) - 1][1] < $file['chars'] ? self::GAP : '');
    }

    /**
     * The longest start of a line within the characters and the encoded bytes left.
     */
    private static function fit(string $line, int $chars, int $bytes): string
    {
        $low = 0;
        $high = max(0, min($chars, mb_strlen($line)));
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if (strlen(self::encode(mb_substr($line, 0, $middle))) - 2 <= $bytes) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return mb_substr($line, 0, $low);
    }

    /**
     * Control, zero-width and bidirectional characters and line separators become a space, whitespace is collapsed.
     */
    public static function clean(string $text): string
    {
        return trim((string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\s]+/u', ' ', mb_scrub($text, 'UTF-8')));
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
    }
}
