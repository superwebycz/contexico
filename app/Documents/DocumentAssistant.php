<?php

namespace App\Documents;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\Document;
use App\Models\User;
use App\Modules\ModuleSettings;
use App\Search\TextFolder;
use App\Webhooks\ModuleClient;
use Illuminate\Http\Request;

/**
 * The document assistant of the detail of a document (milestone 25, parts A3–A5): a summary proposal and questions about
 * one document the {document} route binding authorized, answered by the module DocumentAssistantScope chooses. The core
 * decides first (no module, excluded department or type, no text for a summary) and sends nothing then; otherwise
 * DocumentAssistantText composes the body with the envelope of the module client and it goes unchanged.
 *
 * The answer is not trusted: a summary and an answer are cleaned like Summary::clean (tags stripped) and cut, a citation
 * survives only when its quote is found in the original full text of an attachment this request sent (or in the data
 * block) and the quote shown is the matching part of that original text. Every call of the module is audited
 * (document.assistant_used, also when it fails or throws) with the task, the module, the outcome, where the text went,
 * how many characters were sent and whether everything was — never the question, the history, the answer or any text.
 * Nothing else is stored or logged, and the message of a module never leaves this class (it may quote the document).
 */
final class DocumentAssistant
{
    /**
     * The bounds of a question and of the conversation sent with it (refinement 4).
     */
    public const MAX_QUESTION = 500;

    public const MAX_HISTORY = 3;

    public const MAX_HISTORY_ANSWER = 1000;

    /**
     * The bounds of an answer shown to the user (refinement 4).
     */
    public const MAX_ANSWER = 2000;

    public const MAX_CITATIONS = 5;

    public const MAX_QUOTE = 300;

    /**
     * A shorter quote would be found almost anywhere and point to no place in particular.
     */
    public const MIN_QUOTE = 3;

    /**
     * Where the text went, as the module tells (cloud provider, own remote server, local model, fake provider).
     */
    public const LEAVES = ['cloud', 'remote', 'local', 'fake'];

    /**
     * Answers of the module mapped to the codes the detail explains; anything else is module_error.
     */
    private const MODULE_ERRORS = ['disabled' => 'unsupported', 'excluded' => DocumentAssistantScope::EXCLUDED, 'deadline_passed' => 'deadline_passed', 'invalid_question' => 'invalid_question', 'limit_reached' => 'limit_reached', 'not_configured' => 'not_configured', 'timeout' => 'timeout', 'provider_error' => 'provider_error'];

    /**
     * Failures of the module client kept with their own code; anything else (unreachable, refused signature, blocked
     * address…) is module_error.
     */
    private const CLIENT_ERRORS = ['module_not_active' => 'unsupported', 'request_too_large' => 'request_too_large', 'insecure_remote' => 'insecure_remote', 'timeout' => 'timeout', 'invalid_answer' => 'invalid_answer'];

    public function __construct(
        private readonly DocumentAssistantScope $scope,
        private readonly DocumentAssistantText $text,
        private readonly ModuleClient $client,
        private readonly ModuleSettings $settings,
        private readonly AuditLog $audit,
    ) {}

    /**
     * A summary proposal of the document (2–4 sentences in its language) as data {summary, complete, leaves}; the caller
     * checked DocumentPolicy::summary.
     *
     * @return array{ok: true, data: array<string, mixed>}|array{ok: false, error: string}
     */
    public function summary(Request $request, User $user, Document $document): array
    {
        return $this->ask($request, $user, $document, DocumentAssistantText::SUMMARY);
    }

    /**
     * An answer to a question about the document as data {answer, found, complete, leaves, citations [{file_id,
     * file_name, quote}]}, only with the citations the core verified.
     *
     * @param  string  $question  checked and cleaned by the caller (DocumentAssistantText::clean, MAX_QUESTION)
     * @param  list<array{question: string, answer: string}>  $history  checked and cleaned by the caller
     * @return array{ok: true, data: array<string, mixed>}|array{ok: false, error: string}
     */
    public function question(Request $request, User $user, Document $document, string $question, array $history): array
    {
        return $this->ask($request, $user, $document, DocumentAssistantText::QUESTION, $question, $history);
    }

    /**
     * @param  'summary'|'question'  $task
     * @param  list<array{question: string, answer: string}>  $history
     * @return array{ok: true, data: array<string, mixed>}|array{ok: false, error: string}
     */
    private function ask(Request $request, User $user, Document $document, string $task, string $question = '', array $history = []): array
    {
        $module = $this->scope->module();
        if ($module === null) {
            return self::failed('unsupported');
        }
        if ($this->scope->excluded($module, $document)) {
            return self::failed(DocumentAssistantScope::EXCLUDED);
        }
        $reason = $task === DocumentAssistantText::SUMMARY ? DocumentAssistantScope::textReason($document) : null;
        if ($reason !== null) {
            return self::failed($reason);
        }
        $settings = $this->settings->draft($module, []);
        $payload = $this->text->compose($user, $document, $task, $this->scope->limit($module), $question, $history, $this->client->documentAssistantEnvelope($settings), ModuleClient::MAX_DOCUMENT_ASSISTANT_BYTES);
        if ($task === DocumentAssistantText::SUMMARY && ! $payload->hasText()) {
            return self::failed(DocumentAssistantScope::NO_TEXT);
        }

        $answer = null;
        $result = self::failed('module_error');
        try {
            $answer = $this->client->documentAssistant($module, $payload->body);
            $result = $this->read($task, $answer, $payload);
        } finally {
            $this->audit->record($request, AuditEventType::DocumentAssistantUsed, $document, [
                'task' => $task,
                'module' => $module->slug,
                'outcome' => $result['ok'] ? 'ok' : $result['error'],
                'leaves' => $result['ok'] ? $result['data']['leaves'] : self::leaves($answer),
                'sent_chars' => $payload->sentChars,
                'complete' => $result['ok'] ? $result['data']['complete'] : $payload->complete,
            ]);
        }

        return $result;
    }

    /**
     * The answer of the module checked and cleaned: an error by its code only, an answer without a known status, where
     * the text went, completeness and the text of the task is invalid_answer. Complete only when the core sent
     * everything and the module did not cut further.
     *
     * @param  'summary'|'question'  $task
     * @param  array{ok: true, data: array<mixed>}|array{ok: false, error: string}  $answer
     * @return array{ok: true, data: array<string, mixed>}|array{ok: false, error: string}
     */
    private function read(string $task, array $answer, DocumentAssistantPayload $payload): array
    {
        if (! $answer['ok']) {
            return self::failed(self::CLIENT_ERRORS[$answer['error']] ?? 'module_error');
        }
        $data = $answer['data'];
        if (($data['status'] ?? null) === 'error') {
            $code = $data['error'] ?? null;

            return self::failed(is_string($code) ? (self::MODULE_ERRORS[$code] ?? 'module_error') : 'module_error');
        }
        $leaves = $data['leaves'] ?? null;
        $complete = $data['complete'] ?? null;
        if (($data['status'] ?? null) !== 'ok' || ! in_array($leaves, self::LEAVES, true) || ! is_bool($complete)) {
            return self::failed('invalid_answer');
        }
        $complete = $complete && $payload->complete;

        if ($task === DocumentAssistantText::SUMMARY) {
            $summary = is_string($data['summary'] ?? null) ? Summary::clean($data['summary'], stripTags: true) : null;

            return $summary === null ? self::failed('invalid_answer') : ['ok' => true, 'data' => ['summary' => $summary, 'complete' => $complete, 'leaves' => $leaves]];
        }

        $found = $data['found'] ?? null;
        $text = is_string($data['answer'] ?? null) ? (string) Summary::clean($data['answer'], stripTags: true, max: self::MAX_ANSWER) : null;
        if ($text === null || ! is_bool($found) || ($text === '' && $found)) {
            return self::failed('invalid_answer');
        }

        return ['ok' => true, 'data' => ['answer' => $text, 'found' => $found, 'complete' => $complete, 'leaves' => $leaves, 'citations' => self::citations($data['citations'] ?? null, $payload)]];
    }

    /**
     * The citations the core verified, of the first MAX_CITATIONS the module gave: the attachment (file_id) must be one
     * whose text this request sent — an active attachment of this document — or the data block (file_id null), and the
     * quote (at least MIN_QUOTE characters) must be found in its original full text, compared folded (case and
     * diacritics, TextFolder) with whitespace collapsed. The quote shown is the matching part of the original text,
     * cleaned and cut to MAX_QUOTE characters; the same place twice is shown once. Anything else is dropped.
     *
     * @return list<array{file_id: int|null, file_name: string|null, quote: string}>
     */
    private static function citations(mixed $citations, DocumentAssistantPayload $payload): array
    {
        $verified = [];
        foreach (array_slice(is_array($citations) ? array_values($citations) : [], 0, self::MAX_CITATIONS) as $citation) {
            if (! is_array($citation) || ! array_key_exists('file_id', $citation) || ! is_string($citation['quote'] ?? null)) {
                continue;
            }
            $fileId = $citation['file_id'];
            $source = match (true) {
                $fileId === null => $payload->data,
                is_int($fileId) => $payload->original($fileId),
                default => null,
            };
            $quote = $source === null ? null : self::find($source, $citation['quote']);
            if ($quote !== null) {
                $verified[($fileId ?? 'data').':'.$quote] = ['file_id' => $fileId, 'file_name' => $fileId === null ? null : $payload->fileName($fileId), 'quote' => $quote];
            }
        }

        return array_values($verified);
    }

    /**
     * The part of the original text the quote matches, cleaned and at most MAX_QUOTE characters; null when it is not
     * there. The quote is cleaned and cut to MAX_QUOTE first; the expression of TextFolder::regex matches every letter
     * that folds the same and any run of whitespace for a space, so the match is taken from the original text as it is.
     */
    private static function find(string $source, string $quote): ?string
    {
        $quote = mb_substr(DocumentAssistantText::clean($quote), 0, self::MAX_QUOTE);
        if (mb_strlen($quote) < self::MIN_QUOTE || preg_match('/'.TextFolder::regex($quote).'/iu', $source, $match) !== 1) {
            return null;
        }
        $found = mb_substr(DocumentAssistantText::clean($match[0]), 0, self::MAX_QUOTE);

        return $found === '' ? null : $found;
    }

    /**
     * Where the module says the text went in an answer the core did not accept (an error after the text reached the
     * provider, an answer it could not use): one of LEAVES, otherwise null. Only for the audit, never shown.
     *
     * @param  array{ok: true, data: array<mixed>}|array{ok: false, error: string}|null  $answer
     */
    private static function leaves(?array $answer): ?string
    {
        $leaves = $answer !== null && $answer['ok'] ? ($answer['data']['leaves'] ?? null) : null;

        return in_array($leaves, self::LEAVES, true) ? $leaves : null;
    }

    /**
     * @return array{ok: false, error: string}
     */
    private static function failed(string $code): array
    {
        return ['ok' => false, 'error' => $code];
    }
}
