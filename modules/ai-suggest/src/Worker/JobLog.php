<?php

namespace AiSuggest\Worker;

/**
 * The job log (AI_DATA_DIR/ai-suggest.log, one JSON object per line): item id, provider, model, tokens,
 * duration and result — never document text, prompt or model answer. Only with AI_DEBUG_LOG_PROMPTS=1 are
 * prompts and answers written, to a separate file that starts with a warning.
 */
final class JobLog
{
    public const WARNING = '# WARNING: this file contains document text sent to the model and its answers. Delete it after debugging; AI_DEBUG_LOG_PROMPTS=0 turns it off.';

    public function __construct(private readonly string $directory, private readonly bool $debugPrompts = false) {}

    /**
     * @param  array<string, scalar|null>  $entry
     */
    public function job(int $now, array $entry): void
    {
        $this->append('ai-suggest.log', (string) json_encode(['at' => gmdate('c', $now), ...$entry], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function prompt(int $now, int $itemId, string $system, string $user, mixed $answer): void
    {
        if (! $this->debugPrompts) {
            return;
        }
        $file = $this->directory.'/debug-prompts.log';
        if (! is_file($file)) {
            $this->append('debug-prompts.log', self::WARNING);
        }
        $this->append('debug-prompts.log', (string) json_encode(['at' => gmdate('c', $now), 'item_id' => $itemId, 'system' => $system, 'user' => $user, 'answer' => $answer], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function append(string $name, string $line): void
    {
        if (! is_dir($this->directory)) {
            mkdir($this->directory, 0700, true);
        }
        file_put_contents($this->directory.'/'.$name, $line."\n", FILE_APPEND | LOCK_EX);
        @chmod($this->directory.'/'.$name, 0600);
    }
}
