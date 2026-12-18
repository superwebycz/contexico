<?php

namespace Reports\Cli;

use Reports\Config\Config;
use Reports\Contexico\ContexicoApi;
use Reports\Contexico\ContexicoException;
use Reports\Contexico\Pacer;
use Reports\Http\CurlTransport;
use Reports\Http\Transport;
use Reports\Report\Calendar;
use Reports\Report\Computer;
use Reports\Report\Params;
use Reports\Report\ReportError;
use Reports\Settings\ReportSettings;
use Reports\Settings\SystemZone;
use Reports\Store\Store;
use Reports\Worker\Worker;

/**
 * bin/reports: serve, worker, run <report> and purge. Output goes to the given stream; nothing printed ever contains
 * the token or the webhook secret. The worker and "run" compute only while they hold job.lock (one computation at a
 * time) and release it a second after their last request to Contexico (at most one request a second).
 */
final class Application
{
    public const TIMEOUT = 30;

    public const DEFAULT_PORT = '9302';

    /**
     * How often the worker notes that it runs (for /check); not every second, to spare the disk.
     */
    public const HEARTBEAT = 30;

    private bool $stop = false;

    /**
     * @param  resource  $out
     * @param  (\Closure(string): Transport)|null  $transport  the transport to Contexico (tests replace it)
     * @param  (\Closure(int): void)|null  $nice  proc_nice() unless a test replaces it
     * @param  (\Closure(): int)|null  $clock  time() unless a test replaces it
     * @param  float  $interval  seconds between two requests to Contexico (tests shorten it)
     */
    public function __construct(private readonly Config $config, private $out, private readonly ?\Closure $transport = null, private readonly ?\Closure $nice = null, private readonly ?\Closure $clock = null, private readonly ?SystemZone $zone = null, private readonly float $interval = 1.0) {}

    /**
     * @param  list<string>  $argv  arguments after the script name
     */
    public function run(array $argv): int
    {
        return match ($argv[0] ?? 'help') {
            'serve' => $this->serve(array_slice($argv, 1)),
            'worker' => $this->worker(array_slice($argv, 1)),
            'run' => $this->report(array_slice($argv, 1)),
            'purge' => $this->purge(),
            default => $this->help(),
        };
    }

    private function help(): int
    {
        $this->line('Usage: bin/reports <command>');
        $this->line('  serve [--host H] [--port P]   answer the questions of Contexico from the stored results (default 127.0.0.1:9302)');
        $this->line('  worker [--once] [--sleep S]   compute the queued reports, one at a time (--once: until the queue is empty)');
        $this->line('  run <report> [--from D --to D --bucket month|week|day --department ID --group G]');
        $this->line('                                compute a report now with the saved settings and print it as JSON (to compare with the page)');
        $this->line('  purge                         delete the stored results, the copy of the catalogue and the jobs not running');
        $this->line('Reports: '.implode(', ', Params::REPORTS));

        return 0;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private function store(): Store
    {
        return Store::inDirectory($this->config->dataDirectory());
    }

    /**
     * @param  list<string>  $options
     */
    private static function option(array $options, string $name, ?string $default = null): ?string
    {
        $index = array_search($name, $options, true);

        return $index === false ? $default : ($options[$index + 1] ?? $default);
    }

    private function api(Pacer $pacer, ?Store $store = null): ContexicoApi
    {
        $url = $this->config->string('CONTEXICO_URL');
        $contact = $store === null ? null : function (bool $ok, ?string $error) use ($store): void {
            $store->setState('last_contact', (string) json_encode(['at' => $this->now(), 'ok' => $ok, 'error' => $error]));
        };

        return new ContexicoApi($this->transport !== null ? ($this->transport)($url) : new CurlTransport([$url], self::TIMEOUT), $url, $this->config->string('CONTEXICO_TOKEN'), $pacer, $contact);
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
        $this->store();
        $address = self::option($options, '--host', '127.0.0.1').':'.self::option($options, '--port', self::DEFAULT_PORT);
        $this->line('Answering Contexico on http://'.$address.' (/reports, /reports/result, /options, /check)');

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
        if ($this->config->string('CONTEXICO_URL') === '' || $this->config->string('CONTEXICO_TOKEN') === '') {
            $this->line('[error] set CONTEXICO_URL and CONTEXICO_TOKEN');

            return 1;
        }
        $once = in_array('--once', $options, true);
        $sleep = max(1, (int) self::option($options, '--sleep', '1'));
        $store = $this->store();
        $lock = $this->lockFile('worker.lock');
        $jobLock = $this->lockFile('job.lock');
        if ($lock === null || $jobLock === null) {
            return 1;
        }
        if (! $once && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () {
                $this->stop = true;
            });
            pcntl_signal(SIGINT, function () {
                $this->stop = true;
            });
        }
        while (! flock($lock, LOCK_EX | LOCK_NB)) {
            if ($once || $this->stop) {
                $this->line('[error] another worker is running (one job at a time)');

                return 1;
            }
            $this->line('Another worker is running; waiting.');
            sleep(5);
        }
        ($this->nice ?? function (int $increment): void {
            @proc_nice($increment);
        })(10);
        $recovered = $store->recoverInterrupted();
        if ($recovered > 0) {
            $this->line("Back in the queue after an interrupted run: $recovered");
        }
        $store->setState('auth_pause_until', '0');

        $seen = 0;
        $heartbeat = function () use ($store, &$seen): void {
            $now = $this->now();
            if ($now - $seen >= self::HEARTBEAT) {
                try {
                    $store->setState('worker_seen_at', (string) $now);
                    $seen = $now;
                } catch (\PDOException) {
                    return;
                }
            }
        };
        $pacer = new Pacer($this->interval, null, null, fn (): bool => $this->stop, $heartbeat);
        $worker = new Worker($store, fn () => new Computer($this->api($pacer, $store), $store));
        $cleaned = 0;
        $recover = false;
        while (! $this->stop) {
            $now = $this->now();
            $paused = null;
            $result = null;
            try {
                if ($recover) {
                    $store->recoverInterrupted();
                    $recover = false;
                }
                $heartbeat();
                if ($now - $cleaned >= 3600) {
                    $store->housekeeping($now);
                    $cleaned = $now;
                }
                $paused = $worker->pausedUntil($now);
                if ($paused === null && flock($jobLock, LOCK_EX | LOCK_NB)) {
                    try {
                        $result = $worker->runOnce($now, fn (): int => $this->now());
                        $pacer->settle();
                    } finally {
                        flock($jobLock, LOCK_UN);
                    }
                }
            } catch (\PDOException) {
                $this->line(gmdate('c', $now).' the store is busy or unavailable, trying again');
                $recover = true;
            }
            if ($result !== null) {
                $this->line(gmdate('c', $this->now()).' '.$result);

                continue;
            }
            if ($once) {
                break;
            }
            sleep($paused === null ? $sleep : min($sleep * 5, $paused - $now));
        }
        fclose($jobLock);
        flock($lock, LOCK_UN);
        fclose($lock);

        return 0;
    }

    /**
     * @return resource|null
     */
    private function lockFile(string $name)
    {
        $file = fopen($this->config->dataDirectory().'/'.$name, 'c');
        if ($file === false) {
            $this->line('[error] cannot open '.$this->config->dataDirectory().'/'.$name);

            return null;
        }

        return $file;
    }

    /**
     * bin/reports run <report>: the same computation as the worker with the saved settings, printed as JSON; not while
     * the worker computes. A 401 deletes the stored results and the catalogue copy as in the worker.
     *
     * @param  list<string>  $options
     */
    private function report(array $options): int
    {
        $report = $options[0] ?? '';
        if (! in_array($report, Params::REPORTS, true)) {
            $this->line('Usage: bin/reports run <'.implode('|', Params::REPORTS).'> [--from D --to D --bucket B --department ID --group G]');

            return 2;
        }
        if ($this->config->string('CONTEXICO_URL') === '' || $this->config->string('CONTEXICO_TOKEN') === '') {
            $this->line('[error] set CONTEXICO_URL and CONTEXICO_TOKEN');

            return 1;
        }
        $store = $this->store();
        $lock = $this->lockFile('job.lock');
        if ($lock === null) {
            return 1;
        }
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $this->line('[error] the worker is computing a report now (one job at a time); try again in a moment');

            return 1;
        }
        $pacer = new Pacer($this->interval);
        $api = $this->api($pacer, $store);
        $now = $this->now();
        try {
            $settings = ReportSettings::fromPayload($api->settings(), $this->zone ?? SystemZone::fromSystem());
            if ($settings->zone === null || ($report === Params::OVERDUE && ! $settings->overdueConfigured()) || ($report === Params::APPROVALS && ! $settings->approvals)) {
                throw new ReportError('not_configured');
            }
            $asOf = Calendar::today($now, $settings->zone);
            $given = array_filter(['from' => self::option($options, '--from'), 'to' => self::option($options, '--to'), 'bucket' => self::option($options, '--bucket'), 'department_id' => self::option($options, '--department'), 'group' => self::option($options, '--group')], fn ($value) => $value !== null);
            $resolved = Params::resolve($report, $given, $asOf);
            if (! $resolved['ok']) {
                throw new ReportError($resolved['error']);
            }
            $result = (new Computer($api, $store))->compute($report, $resolved['params'], $settings->relevant($report), $asOf, $now);
        } catch (ReportError $e) {
            $this->line((string) json_encode(['report' => $report, 'state' => 'error', 'error' => $e->error], JSON_PRETTY_PRINT));

            return 1;
        } catch (ContexicoException $e) {
            if ($e->status === 401) {
                $store->forgetData();
            }
            $this->line((string) json_encode(['report' => $report, 'state' => 'error', 'error' => $e->status === 401 || $e->unreachable() ? 'core_unreachable' : 'failed', 'contexico' => $e->status.' '.$e->errorCode], JSON_PRETTY_PRINT));

            return 1;
        } finally {
            $pacer->settle();
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $rows = array_values(array_map(fn (array $row) => $row['row'], array_filter($result['rows'], fn (array $row) => $resolved['group'] === 'all' || $row['group'] === $resolved['group'])));
        $this->line((string) json_encode(['report' => $report, 'state' => 'ready', 'computed_at' => gmdate('Y-m-d\TH:i:s\Z', $now), 'as_of' => $asOf,
            'data' => [...$result['head'], 'rows' => $rows, 'total_rows' => count($rows)], 'requests' => $api->requests()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return 0;
    }

    private function purge(): int
    {
        $removed = $this->store()->purge();
        $this->line(sprintf('Removed %d stored result(s), the copy of the catalogue and %d job(s)', $removed['results'], $removed['jobs']));

        return 0;
    }

    private function line(string $text): void
    {
        fwrite($this->out, $text."\n");
    }
}
