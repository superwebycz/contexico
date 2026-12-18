<?php

namespace AiSuggest\Worker;

use AiSuggest\Catalog\Catalog;
use AiSuggest\Config\Config;
use AiSuggest\Contexico\ContexicoApi;
use AiSuggest\Contexico\ContexicoException;
use AiSuggest\Provider\ModelProvider;
use AiSuggest\Provider\ProviderException;
use AiSuggest\Queue\Job;
use AiSuggest\Queue\JobStore;
use AiSuggest\Suggestion\OutputSchema;
use AiSuggest\Suggestion\PromptBuilder;
use AiSuggest\Suggestion\Validator;
use AiSuggest\Text\Folding;
use Throwable;

/**
 * One step of bin/ai-suggest worker: take a due job, read the item, the catalogue and the text from Contexico,
 * ask the model, validate and put the suggestion. Rules come first: when the rules already suggest a type,
 * a department and every field of the type (and, for a type that links to other documents, the rules found at
 * least one of their numbers — Contexico 0.18), or a department or type that is excluded from AI, the model is
 * not called — not even for mentions of other documents without a number (Návrhy souvislostí, Contexico 0.19): such
 * an item gets none. With excluded departments set, an item the rules leave without a department is skipped too, and
 * with excluded types an item the rules do not classify (unclassified, the rule of Contexico 0.34.0), before the
 * cost limit and before its text is read. Temporary failures are retried with a growing delay (at most 5 attempts),
 * permanent ones fail the job, stale items (404/409) and items whose text Contexico refuses by the exclusions
 * (403 item_excluded, item_unclassified) are skipped; an exhausted cost limit only postpones the job. A failure of
 * one job never stops the worker. The text is held in memory only.
 */
final class Processor
{
    public const MAX_ATTEMPTS = 5;

    public const FIRST_DELAY = 30;

    /**
     * Pauses (seconds) before repeating a PUT that failed temporarily, while the validated suggestion is still
     * in memory — so that a short outage of Contexico does not cost a second model call.
     */
    public const PUT_RETRY_DELAYS = [1, 3];

    public function __construct(
        private readonly JobStore $store,
        private readonly ContexicoApi $api,
        private readonly ModelProvider $provider,
        private readonly Config $config,
        private readonly JobLog $log,
        private readonly ?\Closure $sleep = null,
    ) {}

    /**
     * @return string|null result of the processed job, null when nothing was due
     */
    public function runOnce(int $now): ?string
    {
        $job = $this->store->claim($now);
        if ($job === null) {
            return null;
        }

        try {
            return $this->process($job, $now);
        } catch (Throwable $e) {
            return $this->close($job, 'failed', 'internal_error:'.(new \ReflectionClass($e))->getShortName(), $now);
        }
    }

    private function process(Job $job, int $now): string
    {
        $truncated = false;
        $textChars = null;
        try {
            $item = $this->api->item($job->itemId);
            $catalog = $this->api->catalog();
            $skip = $this->ruleDecision($item['rule_suggestion'] ?? null, $catalog);
            if ($skip !== null) {
                return $this->close($job, 'skipped', $skip, $now);
            }

            $waitUntil = $this->store->limitReachedUntil($this->config->limits(), $now);
            if ($waitUntil !== null) {
                $this->store->later($job->id, 'waiting_limit', 'waiting_limit', $waitUntil, $now);
                $this->log->job($now, ['job' => $job->id, 'item_id' => $job->itemId, 'result' => 'waiting_limit', 'until' => gmdate('c', $waitUntil)]);

                return 'waiting_limit';
            }

            $text = $this->api->text($job->itemId);
            if (trim($text) === '') {
                return $this->close($job, 'skipped', 'empty_text', $now);
            }
            $relations = $catalog->hasLinking() && $this->config->bool('AI_RELATION_HINTS');
            $prompt = (new PromptBuilder($this->config->maxInputChars()))->build($catalog, $text, relations: $relations);
            $truncated = $prompt->truncated;
            $textChars = mb_strlen($text);
            unset($text);

            try {
                $result = $this->provider->suggest($prompt, OutputSchema::schema($catalog->hasLinking(), $relations));
            } catch (ProviderException $e) {
                $this->store->countUsage($now, $this->provider->name(), $this->config->string('AI_MODEL', 'unknown'), false);

                return $this->failure($job, $e->code_, $e->temporary, $now, $truncated, $textChars);
            }
            $tokens = $result->inputTokens + $result->outputTokens;
            $this->store->recordCall($now, $tokens);
            $this->store->countUsage($now, $this->provider->name(), $result->model !== '' ? $result->model : $this->config->string('AI_MODEL', 'unknown'), true, $result->inputTokens, $result->outputTokens);
            $this->log->prompt($now, $job->itemId, $prompt->system, $prompt->user, $result->output);

            $validated = (new Validator($catalog, $this->config->int('AI_EVIDENCE_MAX', 200), $this->config->ratio('AI_REQUIRED_RATIO', 0.5), $relations))->validate($result->output, $prompt->text, $prompt->truncated);
            $meta = [$result->model, $tokens, $result->durationMs, $validated->dropped, $truncated, $textChars];
            if ($validated->status !== 'suggest') {
                return $this->close($job, 'done', (string) $validated->reason, $now, ...$meta);
            }
            if ($this->excluded('AI_EXCLUDE_TYPES', (string) $validated->documentTypeCode)) {
                return $this->close($job, 'skipped', 'excluded_type', $now, ...$meta);
            }
            $departments = array_column($catalog->departments, 'name', 'id');
            if ($validated->departmentId !== null && $this->excluded('AI_EXCLUDE_DEPARTMENTS', $departments[$validated->departmentId] ?? '')) {
                return $this->close($job, 'skipped', 'excluded_department', $now, ...$meta);
            }

            $this->put($job->itemId, $validated->payload());
            if ($validated->references !== [] || $validated->droppedReferences !== []) {
                $this->log->job($now, ['job' => $job->id, 'item_id' => $job->itemId, 'references' => count($validated->references), 'references_dropped' => $validated->droppedReferences === [] ? null : (string) json_encode(array_count_values($validated->droppedReferences))]);
            }
            if ($validated->relations !== [] || $validated->droppedRelations !== []) {
                $this->log->job($now, ['job' => $job->id, 'item_id' => $job->itemId, 'relations' => count($validated->relations), 'relations_dropped' => $validated->droppedRelations === [] ? null : (string) json_encode(array_count_values($validated->droppedRelations))]);
            }

            return $this->close($job, 'done', 'suggested', $now, ...$meta);
        } catch (ContexicoException $e) {
            return $e->stale
                ? $this->close($job, 'skipped', $e->code_, $now, truncated: $truncated, textChars: $textChars)
                : $this->failure($job, $e->code_, $e->temporary, $now, $truncated, $textChars);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function put(int $itemId, array $payload): void
    {
        foreach ([...self::PUT_RETRY_DELAYS, null] as $delay) {
            try {
                $this->api->putSuggestion($itemId, $payload);

                return;
            } catch (ContexicoException $e) {
                if (! $e->temporary || $delay === null) {
                    throw $e;
                }
                ($this->sleep ?? sleep(...))($delay);
            }
        }
    }

    /**
     * Why the model is not needed (rules are complete, an excluded department or type, or an item the rules leave
     * without a department or a type while such exclusions are set — the rule of Contexico 0.34.0, here with the
     * module's own configuration, .env first), or null.
     */
    private function ruleDecision(mixed $rule, Catalog $catalog): ?string
    {
        $rule = is_array($rule) ? $rule : [];
        $department = is_array($rule['department'] ?? null) && is_string($rule['department']['name'] ?? null) ? $rule['department']['name'] : null;
        $code = is_array($rule['document_type'] ?? null) && is_string($rule['document_type']['code'] ?? null) ? $rule['document_type']['code'] : null;

        if ($department !== null && $this->excluded('AI_EXCLUDE_DEPARTMENTS', $department)) {
            return 'excluded_department';
        }
        if ($code !== null && $this->excluded('AI_EXCLUDE_TYPES', $code)) {
            return 'excluded_type';
        }
        if (($department === null && $this->config->list('AI_EXCLUDE_DEPARTMENTS') !== []) || ($code === null && $this->config->list('AI_EXCLUDE_TYPES') !== [])) {
            return 'unclassified';
        }

        $type = $code === null ? null : $catalog->type($code);
        if ($type === null || $department === null) {
            return null;
        }
        $ruled = array_filter(is_array($rule['fields'] ?? null) ? $rule['fields'] : [], 'is_string');
        $unlinked = $type['linking'] !== [] && is_int($rule['references'] ?? null) && $rule['references'] === 0;

        return array_diff(array_column($type['fields'], 'key'), $ruled) === [] && ! $unlinked ? 'rules_complete' : null;
    }

    private function excluded(string $setting, string $value): bool
    {
        $wanted = Folding::normalize($value);

        return $wanted !== '' && in_array($wanted, array_map(Folding::normalize(...), $this->config->list($setting)), true);
    }

    private function failure(Job $job, string $code, bool $temporary, int $now, bool $truncated = false, ?int $textChars = null): string
    {
        if ($temporary && $job->attempts < self::MAX_ATTEMPTS) {
            $at = $now + self::FIRST_DELAY * 2 ** ($job->attempts - 1);
            $this->store->later($job->id, 'queued', 'retry:'.$code, $at, $now);
            $this->log->job($now, ['job' => $job->id, 'item_id' => $job->itemId, 'provider' => $this->provider->name(), 'attempt' => $job->attempts, 'result' => 'retry:'.$code, 'next_attempt' => gmdate('c', $at),
                ...($textChars === null ? [] : ['truncated' => $truncated, 'text_chars' => $textChars])]);

            return 'retry:'.$code;
        }

        return $this->close($job, 'failed', $code, $now, truncated: $truncated, textChars: $textChars);
    }

    /**
     * @param  'done'|'skipped'|'failed'  $status
     * @param  array<string, string>  $dropped  why the validator left values out (codes only)
     */
    private function close(Job $job, string $status, string $result, int $now, ?string $model = null, int $tokens = 0, int $durationMs = 0, array $dropped = [], bool $truncated = false, ?int $textChars = null): string
    {
        $this->store->finish($job->id, $status, $result, $now, $this->provider->name(), $model, $tokens, $durationMs, $dropped);
        $this->log->job($now, ['job' => $job->id, 'item_id' => $job->itemId, 'provider' => $this->provider->name(), 'model' => $model, 'tokens' => $tokens, 'duration_ms' => $durationMs, 'attempt' => $job->attempts, 'status' => $status, 'result' => $result,
            'dropped' => $dropped === [] ? null : (string) json_encode($dropped), ...($textChars === null ? [] : ['truncated' => $truncated, 'text_chars' => $textChars])]);

        return $result;
    }
}
