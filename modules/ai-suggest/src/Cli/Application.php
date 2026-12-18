<?php

namespace AiSuggest\Cli;

use AiSuggest\Catalog\Catalog;
use AiSuggest\Config\Config;
use AiSuggest\Config\ConfigException;
use AiSuggest\Contexico\ContexicoApi;
use AiSuggest\Contexico\ContexicoException;
use AiSuggest\Eval\EvalException;
use AiSuggest\Eval\Evaluator;
use AiSuggest\Http\CurlTransport;
use AiSuggest\Provider\ModelProvider;
use AiSuggest\Provider\ProviderException;
use AiSuggest\Provider\ProviderFactory;
use AiSuggest\Queue\JobStore;
use AiSuggest\Settings\AdminSettings;
use AiSuggest\Suggestion\OutputSchema;
use AiSuggest\Suggestion\PromptBuilder;
use AiSuggest\Suggestion\Validator;
use AiSuggest\Webhook\Signature;
use AiSuggest\Worker\JobLog;
use AiSuggest\Worker\Processor;
use AiSuggest\Worker\UsageReporter;

/**
 * bin/ai-suggest. Output goes to the given stream; nothing printed ever contains a key, a token, the webhook
 * secret or document text.
 */
final class Application
{
    public const SCOPES = ['catalog:read', 'inbox:read', 'inbox:suggest', 'inbox:text', 'usage:write'];

    /**
     * A sample without user data, used only by "check" to see that the model answers.
     */
    public const SAMPLE = "Faktura – daňový doklad\nČíslo faktury: TEST-0001\nDatum splatnosti: 1. 1. 2030\nCelkem k úhradě: 100,00 Kč\n";

    private Config $config;

    /**
     * Whether the settings from Contexico (Administration → Modules → Settings) could be read.
     */
    private ?string $adminSettingsProblem = null;

    private string $adminFingerprint = '';

    /**
     * @param  resource  $out
     * @param  (\Closure(string): bool)|null  $extensionLoaded  extension_loaded() unless a test replaces it
     */
    public function __construct(private readonly Config $base, private $out, private readonly ?\Closure $extensionLoaded = null)
    {
        $this->config = $base;
    }

    /**
     * Completes the .env configuration with the settings the administrator entered in Contexico; values set
     * in .env win. Without the Contexico address or token, or when Contexico is not reachable, .env alone is
     * used. Returns a fingerprint of the result (the worker reloads when it changes).
     */
    private function loadAdminSettings(): string
    {
        $url = $this->base->string('CONTEXICO_URL');
        $token = $this->base->string('CONTEXICO_TOKEN');
        $admin = [];
        $this->adminSettingsProblem = null;
        if ($url !== '' && $token !== '') {
            try {
                $admin = AdminSettings::toEnv((new ContexicoApi(new CurlTransport([$url], 10), $url, $token))->settings());
            } catch (ContexicoException $e) {
                $this->adminSettingsProblem = $e->code_;
            }
        }
        $this->config = $this->base->withDefaults($admin);

        return $this->adminFingerprint = hash('sha256', (string) json_encode($admin));
    }

    /**
     * @param  list<string>  $argv  arguments after the script name
     */
    public function run(array $argv): int
    {
        $command = $argv[0] ?? 'help';

        try {
            if (in_array($command, ['check', 'eval', 'worker', 'status'], true)) {
                $this->loadAdminSettings();
            }

            return match ($command) {
                'check' => $this->check(),
                'eval' => $this->evaluate(array_slice($argv, 1)),
                'serve' => $this->serve(array_slice($argv, 1)),
                'worker' => $this->worker(array_slice($argv, 1)),
                'status' => $this->status(),
                'retry-failed' => $this->retryFailed(),
                'purge' => $this->purge(),
                'install-user-services' => $this->installUserServices(array_slice($argv, 1)),
                default => $this->help(),
            };
        } catch (ConfigException $e) {
            $this->line('Configuration error: '.$e->getMessage());

            return 2;
        }
    }

    private function help(): int
    {
        $this->line('Usage: bin/ai-suggest <command>');
        $this->line('  check                       verify configuration, the model, the Contexico API and the webhook secret');
        $this->line('  eval [--fixtures DIR] [--json] [--references FILE] [--relations]  measure the configured model on documents with known answers');
        $this->line('  serve [--host H] [--port P]  receive webhooks on POST /webhook (default 127.0.0.1:9301)');
        $this->line('  worker [--once] [--sleep S]  process queued jobs (--once: until nothing is due, then exit)');
        $this->line('  status                      queue, limits, recent failures, active provider');
        $this->line('  retry-failed                put failed jobs back into the queue');
        $this->line('  purge                       remove finished jobs older than AI_JOB_RETENTION_DAYS (default 30)');
        $this->line('  install-user-services [--dir D] [--print] [--force] [--host H] [--port P]');
        $this->line('                              write systemd --user units for serve and worker (default ~/.config/systemd/user); enables nothing');

        return 0;
    }

    private function transport(): CurlTransport
    {
        return new CurlTransport(array_values(array_filter([$this->config->baseUrl(), $this->config->string('CONTEXICO_URL')])), $this->config->timeout());
    }

    private function provider(CurlTransport $transport): ModelProvider
    {
        $factory = new ProviderFactory($this->config);
        $provider = $factory->create($transport);
        $this->line($factory->describe());
        $this->exclusionWarning($provider->isCloud());

        return $provider;
    }

    /**
     * AI_EXCLUDE_DEPARTMENTS / AI_EXCLUDE_TYPES are a filter before sending: Contexico (0.34.0) does not give out the
     * text of an Inbox item the rules file under an excluded department or type or do not place, and the worker skips
     * such an item before it reads the text, also for values set in .env, which Contexico does not see. With a cloud
     * provider this is said at every start.
     */
    private function exclusionWarning(bool $cloud): void
    {
        $excluded = array_filter(['AI_EXCLUDE_DEPARTMENTS', 'AI_EXCLUDE_TYPES'], fn (string $name) => $this->config->list($name) !== []);
        if (! $cloud || $excluded === []) {
            return;
        }
        $this->line('[warn]  '.implode(' and ', $excluded).': a filter before sending. The text of an Inbox item that the classification rules file under an excluded department or type, or leave without a department (excluded departments) or unclassified (excluded types), is not given out by Contexico (0.34.0) and not read by the module; such an item gets no AI suggestion and its text never reaches Anthropic. For AI in the document detail (AI_DOCUMENT_ASSISTANT) a document of an excluded department or type is never sent to the model. Contexico sees only the values saved in Administration → Modules → Settings; a value set in .env is invisible to it and the module applies it itself.');
    }

    private function check(): int
    {
        $transport = $this->transport();
        $provider = $this->provider($transport);
        $ok = true;

        if (($this->extensionLoaded ?? extension_loaded(...))('pdo_sqlite')) {
            $this->line('[ok]    PHP extension pdo_sqlite (the job queue is a SQLite file in AI_DATA_DIR)');
        } else {
            $this->line(sprintf('[error] PHP extension pdo_sqlite is missing (the job queue is a SQLite file in AI_DATA_DIR). Install it: sudo apt install php%d.%d-sqlite3 (Debian/Ubuntu), sudo dnf install php-pdo (Fedora/RHEL), or enable extension=pdo_sqlite in php.ini', PHP_MAJOR_VERSION, PHP_MINOR_VERSION));
            $ok = false;
        }

        $catalog = Catalog::fromApi(['data' => [['id' => 1, 'code' => 'faktura', 'name' => 'Faktura', 'fields' => [
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
        ]]]], ['data' => [['id' => 1, 'name' => 'Finanční']]]);
        $prompt = (new PromptBuilder($this->config->maxInputChars()))->build($catalog, self::SAMPLE);
        try {
            $result = $provider->suggest($prompt, OutputSchema::schema());
            $validated = (new Validator($catalog))->validate($result->output, $prompt->text, false);
            $this->line(sprintf('[ok]    model answered in %d ms (%d tokens); sample classified as "%s"', $result->durationMs, $result->inputTokens + $result->outputTokens, $validated->documentTypeCode ?? 'nothing'));
        } catch (ProviderException $e) {
            $this->line('[error] model: '.$e->code_.($e->temporary ? ' (temporary — is the model server running?)' : ''));
            $ok = false;
        }

        $url = $this->config->string('CONTEXICO_URL');
        $token = $this->config->string('CONTEXICO_TOKEN');
        if ($url === '' || $token === '') {
            $this->line('[error] Contexico API: set CONTEXICO_URL and CONTEXICO_TOKEN (the token shown once when the module was activated)');
            $ok = false;
        } else {
            try {
                $scopes = (array) ((new ContexicoApi($transport, $url, $token))->me()['scopes'] ?? []);
                sort($scopes);
                $extra = array_values(array_diff($scopes, self::SCOPES));
                $missing = array_values(array_diff(self::SCOPES, $scopes));
                $this->line($missing === [] ? '[ok]    Contexico API reachable, token valid' : '[error] Contexico API: the module lacks scopes '.implode(', ', $missing));
                if ($extra !== []) {
                    $this->line('[warn]  the token has more scopes than the module needs: '.implode(', ', $extra));
                }
                $ok = $ok && $missing === [];
            } catch (ContexicoException $e) {
                $this->line('[error] Contexico API: '.$e->code_);
                $ok = false;
            }
        }

        $secret = $this->config->string('CONTEXICO_WEBHOOK_SECRET');
        $now = time();
        if ($secret !== '' && Signature::valid(Signature::sign($secret, $now, '{}'), '{}', $secret, $now)) {
            $this->line('[ok]    webhook secret set; signatures are verified');
        } else {
            $this->line('[error] set CONTEXICO_WEBHOOK_SECRET (shown once when the module was activated)');
            $ok = false;
        }

        $this->line($ok ? 'All checks passed.' : 'Some checks failed.');

        return $ok ? 0 : 1;
    }

    /**
     * @param  list<string>  $options
     */
    private function evaluate(array $options): int
    {
        $directory = dirname(__DIR__, 2).'/eval/fixtures';
        $index = array_search('--fixtures', $options, true);
        if ($index !== false) {
            $directory = $options[$index + 1] ?? '';
        }
        $provider = $this->provider($this->transport());

        try {
            $report = (new Evaluator($provider, $this->config->maxInputChars(), $this->config->int('AI_EVIDENCE_MAX', 200), in_array('--relations', $options, true) || $this->config->bool('AI_RELATION_HINTS')))->run($directory);
        } catch (EvalException $e) {
            $this->line('Fixture error: '.$e->getMessage());

            return 2;
        }

        $this->line(in_array('--json', $options, true) ? (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : rtrim(Evaluator::format($report)));
        $file = self::option($options, '--references', '');
        if ($file !== '') {
            file_put_contents($file, json_encode($report['references'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }

        return 0;
    }

    private function store(): JobStore
    {
        return JobStore::inDirectory($this->config->dataDirectory());
    }

    /**
     * @param  list<string>  $options
     */
    private static function option(array $options, string $name, string $default): string
    {
        $index = array_search($name, $options, true);

        return $index === false ? $default : ($options[$index + 1] ?? $default);
    }

    /**
     * @param  list<string>  $options
     */
    private function serve(array $options): int
    {
        if ($this->config->string('CONTEXICO_WEBHOOK_SECRET') === '') {
            $this->line('[error] set CONTEXICO_WEBHOOK_SECRET (shown once when the module was activated)');

            return 1;
        }
        $this->line((new ProviderFactory($this->config))->describe());
        $this->store();
        $address = self::option($options, '--host', '127.0.0.1').':'.self::option($options, '--port', '9301');
        $this->line('Receiving webhooks on http://'.$address.'/webhook (production: behind a web server, see README)');

        $command = [PHP_BINARY, '-S', $address, dirname(__DIR__, 2).'/public/index.php'];
        if (function_exists('pcntl_exec')) {
            pcntl_exec($command[0], array_slice($command, 1));
        }
        $process = proc_open($command, [], $pipes);

        return is_resource($process) ? proc_close($process) : 1;
    }

    /**
     * @param  list<string>  $options
     */
    private function worker(array $options): int
    {
        $url = $this->base->string('CONTEXICO_URL');
        $token = $this->base->string('CONTEXICO_TOKEN');
        if ($url === '' || $token === '') {
            $this->line('[error] set CONTEXICO_URL and CONTEXICO_TOKEN');

            return 1;
        }
        $once = in_array('--once', $options, true);
        $store = $this->store();
        $build = function () use ($store, $url, $token): ?Processor {
            try {
                $transport = $this->transport();
                $provider = $this->provider($transport);
            } catch (ConfigException $e) {
                $this->line('[waiting] configuration incomplete: '.$e->getMessage().' (Administration → Modules → Settings or .env)');

                return null;
            }
            if ($this->config->bool('AI_DEBUG_LOG_PROMPTS')) {
                $this->line('[warn]  AI_DEBUG_LOG_PROMPTS=1: prompts and answers (document text!) are written to '.$this->config->dataDirectory().'/debug-prompts.log');
            }

            return new Processor($store, new ContexicoApi($transport, $url, $token), $provider, $this->config, new JobLog($this->config->dataDirectory(), $this->config->bool('AI_DEBUG_LOG_PROMPTS')));
        };
        $fingerprint = $this->adminFingerprint;
        if ($this->adminSettingsProblem !== null) {
            $this->line('[warn]  settings from Contexico not available ('.$this->adminSettingsProblem.'); using .env only');
        }
        $processor = $build();
        if ($processor === null && $once) {
            return 2;
        }
        $recovered = $store->recoverInterrupted(time());
        if ($recovered > 0) {
            $this->line("Back in the queue after an interrupted run: $recovered");
        }

        $sleep = max(1, (int) self::option($options, '--sleep', '2'));
        $refresh = max(5, (int) self::option($options, '--refresh', '60'));
        $stop = false;
        if (! $once && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () use (&$stop) {
                $stop = true;
            });
            pcntl_signal(SIGINT, function () use (&$stop) {
                $stop = true;
            });
        }
        $purged = 0;
        $refreshed = time();
        $reporter = new UsageReporter($store, new ContexicoApi(new CurlTransport([$url], 10), $url, $token));
        while (! $stop) {
            if (! $once && time() - $refreshed >= $refresh) {
                $refreshed = time();
                $next = $this->loadAdminSettings();
                if ($next !== $fingerprint || $processor === null) {
                    $fingerprint = $next;
                    $this->line(gmdate('c').' settings changed, reloading');
                    $processor = $build();
                }
            }
            if (time() - $purged >= 3600) {
                $store->purge(time(), $this->config->int('AI_JOB_RETENTION_DAYS', 30));
                $purged = time();
            }
            try {
                $result = $processor?->runOnce(time());
            } catch (\PDOException) {
                $this->line(gmdate('c').' queue database busy or unavailable, trying again');
                $result = null;
            }
            if ($result !== null) {
                $this->line(gmdate('c').' '.$result);
                $reporter->touch();

                continue;
            }
            if ($reporter->due(time())) {
                $outcome = $reporter->report(time());
                if (! in_array($outcome, ['reported', 'nothing'], true)) {
                    $this->line(gmdate('c').' usage report not delivered ('.$outcome.'), trying again in '.$reporter->pause().' s'
                        .($outcome === 'contexico_403' ? ' — the module lacks the permission usage:write; approve the new requirements of the module in Contexico, Administration → Modules' : ''));
                }
            }
            if ($once) {
                break;
            }
            sleep($sleep);
        }

        return 0;
    }

    private function status(): int
    {
        $this->line((new ProviderFactory($this->config))->describe());
        $this->exclusionWarning($this->config->provider() === 'anthropic');
        $fromEnv = array_values(array_filter($this->base->setNames(), fn (string $name) => str_starts_with($name, 'AI_')));
        if ($fromEnv !== []) {
            $this->line('Set in .env (the administration cannot change them): '.implode(', ', $fromEnv));
        }
        $overridden = AdminSettings::overridden($this->base);
        if ($overridden !== []) {
            $this->line('Administration fields locked by .env: '.implode(', ', $overridden));
        }
        if ($this->adminSettingsProblem !== null) {
            $this->line('[warn]  settings from Contexico not available ('.$this->adminSettingsProblem.'); using .env only');
        }
        $store = $this->store();
        $counts = $store->counts();
        $this->line('Jobs: '.implode(', ', array_map(fn (string $status, int $n) => str_replace('_', ' ', $status).' '.$n, array_keys($counts), $counts)));
        if ($counts['waiting_limit'] > 0) {
            $this->line('[warn]  '.$counts['waiting_limit'].' job(s) waiting for a limit (they are not cancelled)');
        }
        $limits = $this->config->limits();
        $usage = $store->usage(time());
        $show = fn (int $used, int $limit) => $used.' / '.($limit === 0 ? 'no limit' : $limit);
        $this->line('Model calls: last hour '.$show($usage['hour'], $limits['hour']).', last 24 h '.$show($usage['day'], $limits['day']).'; tokens last 24 h '.$show($usage['tokens'], $limits['tokens']));
        foreach ($store->recentDropped(5) as $job) {
            $this->line(sprintf('[dropped] job %d, item %d: %s', $job->id, $job->itemId, implode(', ', array_map(fn (string $key, string $code) => $key.'='.$code, array_keys($job->dropped), $job->dropped))));
        }
        foreach ($store->recent('failed', 5) as $job) {
            $this->line(sprintf('[failed] job %d, item %d, %s, %d attempt(s), %s', $job->id, $job->itemId, $job->result ?? '-', $job->attempts, gmdate('c', $job->updatedAt)));
        }

        return 0;
    }

    private function retryFailed(): int
    {
        $this->line('Back in the queue: '.$this->store()->retryFailed(time()));

        return 0;
    }

    private function purge(): int
    {
        $days = $this->config->int('AI_JOB_RETENTION_DAYS', 30);
        $removed = $this->store()->purge(time(), $days);
        $this->line(sprintf('Removed %d finished job(s) and %d usage record(s) older than %d days', $removed['jobs'], $removed['calls'], $days));

        return 0;
    }

    /**
     * @param  list<string>  $options
     */
    private function installUserServices(array $options): int
    {
        try {
            $services = new UserServices((string) (realpath(dirname(__DIR__, 2)) ?: dirname(__DIR__, 2)), PHP_BINARY, self::option($options, '--host', '127.0.0.1'), self::option($options, '--port', '9301'));
        } catch (\InvalidArgumentException $e) {
            $this->line('[error] '.$e->getMessage());

            return 1;
        }
        $dir = self::option($options, '--dir', '');
        $dir = $dir !== '' ? rtrim($dir, '/') : UserServices::defaultDirectory(getenv());

        if (in_array('--print', $options, true)) {
            foreach ($services->units() as $name => $content) {
                $this->line('# '.($dir === null ? $name : $dir.'/'.$name));
                $this->line($content);
            }
            $this->line('Printed only, nothing was written. Save the units as shown, then run yourself:');
        } else {
            if ($dir === null) {
                $this->line('[error] HOME is not set; choose the directory with --dir');

                return 1;
            }
            $force = in_array('--force', $options, true);
            $write = [];
            foreach ($services->units() as $name => $content) {
                $path = $dir.'/'.$name;
                $existing = is_file($path) ? file_get_contents($path) : null;
                if ($existing === $content) {
                    $this->line('[ok]    '.$path.' is up to date');
                } elseif ($existing !== null && ! $force) {
                    $this->line('[error] '.$path.' exists with a different content; compare it, then run again with --force');

                    return 1;
                } else {
                    $write[$path] = $content;
                }
            }
            if ($write !== [] && ! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                $this->line('[error] cannot create '.$dir);

                return 1;
            }
            foreach ($write as $path => $content) {
                if (@file_put_contents($path, $content) === false) {
                    $this->line('[error] cannot write '.$path);

                    return 1;
                }
                @chmod($path, 0644);
                $this->line('[ok]    written '.$path);
            }
            $this->line('Nothing was enabled or started. To start serve and worker now and at every login, run yourself:');
        }
        foreach (UserServices::activation() as $command) {
            $this->line('  '.$command);
        }
        $this->line('Stop serve and worker started by hand first, otherwise two of them would run.');
        $this->line('To start them after a reboot without logging in: loginctl enable-linger $USER');
        $this->line('Logs: journalctl --user -u '.UserServices::WORKER.' -f');

        return 0;
    }

    private function line(string $text): void
    {
        fwrite($this->out, $text."\n");
    }
}
