<?php

namespace App\System;

use App\MailImport\MailboxHealth;
use App\MailImport\MicrosoftSignIn;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The checks of contexico:doctor (and of the System status page). Every check has a status ok / warning / error,
 * a key whose message and advice are translated (dms.system.checks.*) and the parameters for them. Checks only
 * read; values of secrets are never part of a result, only whether they are set.
 */
class Doctor
{
    public const REQUIRED_EXTENSIONS = ['ctype', 'curl', 'dom', 'fileinfo', 'mbstring', 'openssl', 'pdo_mysql', 'tokenizer', 'xml'];

    /**
     * Extensions the reader of Office and OpenDocument packages needs (milestone 27) by their Debian package; without
     * them the text is not read and the fallback recognition refuses files, so they only warn.
     */
    public const OFFICE_EXTENSIONS = ['zip' => 'php8.3-zip', 'xmlreader' => 'php8.3-xml'];

    public const MIN_FREE_BYTES = 1024 ** 3;

    public function __construct(private readonly SystemProbe $probe, private readonly Heartbeat $heartbeat, private readonly StartupServices $services, private readonly QueueHealth $queues, private readonly ArchiveCheckSummary $archive, private readonly MailboxHealth $mailHealth) {}

    /**
     * @param  bool  $terminal  include checks that only make sense in a terminal
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}>
     */
    public function run(bool $terminal = true): array
    {
        $checks = [...$this->php($terminal), ...$this->database(), ...$this->storage(), ...$this->tools(), ...$this->runtime(), ...$this->configuration($terminal), ...$this->directories(), ...$this->security(), ...$this->microsoft(), $this->mailboxes(), $this->archive()];

        return array_values(array_filter($checks));
    }

    /**
     * @param  list<array{status: string}>  $checks
     */
    public static function failed(array $checks): bool
    {
        return in_array('error', array_column($checks, 'status'), true);
    }

    /**
     * @param  'ok'|'warning'|'error'  $status
     * @param  array<string, string|int>  $params
     * @return array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}
     */
    private static function check(string $area, string $key, string $status, array $params = []): array
    {
        return ['area' => $area, 'key' => $key, 'status' => $status, 'params' => $params];
    }

    /**
     * @param  bool  $terminal  the PHP of the command line (contexico:doctor) rather than of the web server (System status)
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}>
     */
    private function php(bool $terminal): array
    {
        $version = $this->probe->phpVersion();
        $missing = array_values(array_filter(self::REQUIRED_EXTENSIONS, fn (string $extension) => ! $this->probe->extensionLoaded($extension)));
        $needed = (int) config('contexico.documents.max_file_size_kb') * 1024;
        $upload = self::bytes($this->probe->ini('upload_max_filesize'));
        $post = self::bytes($this->probe->ini('post_max_size'));
        $memory = self::bytes($this->probe->ini('memory_limit'));
        $office = array_filter(self::OFFICE_EXTENSIONS, fn (string $extension) => ! $this->probe->extensionLoaded($extension), ARRAY_FILTER_USE_KEY);

        return [
            self::check('php', 'php_version', version_compare($version, '8.3.0', '>=') ? 'ok' : 'error', ['version' => $version]),
            self::check('php', 'php_extensions', $missing === [] ? 'ok' : 'error', ['missing' => implode(', ', $missing)]),
            self::check('php', 'php_office', $office === [] ? 'ok' : 'warning', [
                'php' => __('dms.system.php_sides.'.($terminal ? 'cli' : 'web')), 'missing' => implode(', ', array_keys($office)), 'packages' => implode(', ', array_unique($office)),
            ]),
            self::check('php', 'php_limits', ($upload !== null && $upload < $needed) || ($post !== null && $post < $needed) || ($memory !== null && $memory < 128 * 1024 ** 2) ? 'warning' : 'ok', [
                'upload' => $this->probe->ini('upload_max_filesize'), 'post' => $this->probe->ini('post_max_size'), 'memory' => $this->probe->ini('memory_limit'), 'needed' => (int) ceil($needed / 1024 ** 2).'M',
            ]),
        ];
    }

    /**
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}>
     */
    private function database(): array
    {
        $connection = $this->probe->database();

        if (! $connection['ok']) {
            return [self::check('database', 'db_connection', 'error', ['error' => (string) $connection['error']])];
        }

        $version = (string) $connection['version'];
        preg_match('/^(\d+\.\d+(\.\d+)?)/', $version, $match);
        $mariadb = str_contains(strtolower($version), 'mariadb');

        try {
            $tokenSize = $this->probe->databaseVariable('innodb_ft_min_token_size');
            $collation = (string) $this->probe->databaseCollation();
            $fulltext = $this->probe->fulltextTables();
            $pending = $this->probe->pendingMigrations();
        } catch (Throwable $e) {
            return [self::check('database', 'db_connection', 'error', ['error' => class_basename($e)])];
        }

        $indexed = count(array_intersect(['document_file_texts', 'documents'], $fulltext)) === 2;

        return [
            self::check('database', 'db_connection', 'ok'),
            self::check('database', 'db_version', $mariadb && version_compare($match[1] ?? '0', '10.11', '>=') ? 'ok' : 'warning', ['version' => $version]),
            self::check('database', 'db_fulltext', $indexed ? 'ok' : 'error'),
            ...($indexed && $pending === [] ? $this->fulltextFreshness() : []),
            self::check('database', 'db_ft_min_token', $tokenSize !== null && (int) $tokenSize <= 3 ? 'ok' : 'warning', ['value' => (string) $tokenSize]),
            self::check('database', 'db_collation', $collation === 'utf8mb4_unicode_ci' ? 'ok' : 'warning', ['collation' => $collation]),
            self::check('database', 'db_migrations', $pending === [] ? 'ok' : 'error', ['count' => count($pending)]),
        ];
    }

    /**
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}>
     */
    private function fulltextFreshness(): array
    {
        try {
            $result = $this->probe->fulltextMisses();
        } catch (Throwable) {
            return [];
        }

        return [self::check('database', 'db_fulltext_fresh', $result['missing'] === 0 ? 'ok' : 'warning', ['sampled' => $result['sampled'], 'missing' => $result['missing'], 'tables' => implode(', ', $result['tables'])])];
    }

    /**
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}>
     */
    private function storage(): array
    {
        $paths = [storage_path('app'), storage_path('logs'), storage_path('framework'), (string) config('filesystems.disks.'.config('contexico.documents.disk').'.root')];
        // A directory that does not exist yet (the documents disk before the first upload) is fine when it can be created.
        $notWritable = array_values(array_filter($paths, fn (string $path) => ! $this->probe->isWritable($path) && ($this->probe->isReadableDirectory($path) || ! $this->probe->isWritable(dirname($path)))));
        $free = $this->probe->freeBytes(storage_path());

        return [
            self::check('storage', 'storage_writable', $notWritable === [] ? 'ok' : 'error', ['paths' => implode(', ', array_map(fn (string $path) => str_replace(base_path().'/', '', $path), $notWritable))]),
            self::check('storage', 'storage_space', $free === null || $free >= self::MIN_FREE_BYTES ? 'ok' : 'warning', ['free' => $free === null ? '?' : round($free / 1024 ** 3, 1).' GB']),
        ];
    }

    /**
     * Missing tools only warn: documents and search work, text extraction and OCR do not.
     *
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}>
     */
    private function tools(): array
    {
        $checks = [];
        foreach (['pdftotext', 'pdftoppm', 'tesseract'] as $tool) {
            $checks[] = self::check('tools', 'tool', $this->probe->binaryAvailable((string) config('contexico.extraction.'.$tool)) ? 'ok' : 'warning', ['tool' => $tool]);
        }
        $checks[] = self::check('tools', 'office_limit', $this->probe->binaryAvailable('prlimit') ? 'ok' : 'warning', ['tool' => 'prlimit', 'memory' => (int) config('contexico.extraction.package.address_space_mb')]);

        if ((bool) config('contexico.thumbnails.enabled')) {
            $checks[] = self::check('tools', 'thumbnail_tool', $this->probe->binaryAvailable((string) config('contexico.thumbnails.convert')) ? 'ok' : 'warning', ['tool' => 'convert']);
            if ((int) config('contexico.thumbnails.memory_mb') > 0) {
                $checks[] = self::check('tools', 'thumbnail_limit', $this->probe->binaryAvailable('prlimit') ? 'ok' : 'warning', ['tool' => 'prlimit', 'memory' => (int) config('contexico.thumbnails.memory_mb')]);
            }
        }

        $tesseract = (string) config('contexico.extraction.tesseract');
        $missing = $this->probe->binaryAvailable($tesseract) ? array_values(array_diff(['ces', 'eng'], $this->probe->tesseractLanguages($tesseract))) : ['ces', 'eng'];
        $checks[] = self::check('tools', 'tool_languages', $missing === [] ? 'ok' : 'warning', ['missing' => implode(', ', $missing)]);

        return $checks;
    }

    /**
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}>
     */
    private function runtime(): array
    {
        $checks = [];
        foreach (['scheduler' => Heartbeat::SCHEDULE, 'queue' => Heartbeat::QUEUE] as $name => $key) {
            $status = $this->heartbeat->status($key);
            $checks[] = self::check('runtime', 'heartbeat_'.$name, $status['status'], ['last' => $status['age_seconds'] === null ? __('dms.system.never') : __('dms.system.minutes_ago', ['minutes' => intdiv($status['age_seconds'], 60)])]);
        }
        $stuck = $this->queues->stuck();
        $checks[] = self::check('runtime', 'queue_extraction', $stuck['status'], ['count' => $stuck['count'], 'minutes' => $stuck['minutes'], 'jobs' => trans_choice('dms.system.checks.queue_extraction.jobs', $stuck['count'], ['count' => $stuck['count']])]);
        $checks[] = $this->supervisorGeneration();

        return $checks;
    }

    /**
     * A running supervisor of services older than the code (upgraded without a restart) does not know the new queue
     * workers; a warning, never an error. Reads only its status file, so it works before the first migration too.
     *
     * @return array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}
     */
    private function supervisorGeneration(): array
    {
        $status = $this->services->supervisorStatus();
        $outdated = $this->services->supervisorAlive($status) && $status['generation'] < ServiceSupervisor::GENERATION;

        return self::check('runtime', 'supervisor_generation', $outdated ? 'warning' : 'ok', ['generation' => $status['generation'], 'required' => ServiceSupervisor::GENERATION]);
    }

    /**
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}|null>
     */
    private function configuration(bool $terminal): array
    {
        $production = app()->environment('production');

        return [
            self::check('configuration', 'app_key', (string) config('app.key') !== '' ? 'ok' : 'error'),
            self::check('configuration', 'app_debug', $production && (bool) config('app.debug') ? 'error' : 'ok'),
            self::check('configuration', 'app_url', in_array((string) config('app.url'), ['', 'http://localhost'], true) ? 'warning' : 'ok', ['url' => (string) config('app.url')]),
            $terminal ? self::check('configuration', 'caches', ! $production || ($this->probe->configurationCached() && $this->probe->routesCached()) ? 'ok' : 'warning') : null,
        ];
    }

    /**
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}>
     */
    private function directories(): array
    {
        $checks = [];
        foreach (['inbox' => ['contexico.inbox.enabled', 'contexico.inbox.path'], 'modules' => ['contexico.modules.enabled', 'contexico.modules.path']] as $name => [$enabled, $path]) {
            if (! config($enabled)) {
                continue;
            }
            $directory = (string) config($path);
            $status = $directory !== '' && $this->probe->isReadableDirectory($directory) && ($name === 'modules' || $this->probe->isWritable($directory)) ? 'ok' : 'error';
            $checks[] = self::check('directories', 'dir_'.$name, $status, ['path' => $directory]);
        }

        return $checks;
    }

    /**
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}|null>
     */
    private function security(): array
    {
        if (! app()->environment('production')) {
            return [];
        }

        $https = str_starts_with((string) config('app.url'), 'https://') && (bool) config('session.secure');

        return [
            self::check('security', 'https', $https ? 'ok' : 'warning'),
            self::check('security', 'admin_password', (string) config('contexico.admin.password') === '' ? 'ok' : 'warning'),
        ];
    }

    /**
     * @return list<array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}>
     */
    private function microsoft(): array
    {
        $checks = [];
        if ($this->mailHealth->hasMicrosoft()) {
            $uri = MicrosoftSignIn::redirectUri();
            $checks[] = self::check('mail', 'ms_redirect', MicrosoftSignIn::allowsRedirect($uri) ? 'ok' : 'warning', ['url' => $uri]);
        }
        $settings = MicrosoftSignIn::testSettings();
        if ($settings !== []) {
            $checks[] = self::check('mail', 'ms_test_addresses', 'warning', ['settings' => implode(', ', $settings)]);
        }

        return $checks;
    }

    /**
     * The row of the mailboxes of the import from email (milestone 30, T15, refinement 10), before the row Archiv so
     * that one stays last: a warning while a mailbox has an error or a warning (MailboxHealth), never an error, so
     * contexico:doctor and install-check never fail because of a mailbox; ok without any mailbox. Its text is one
     * translated sentence with the counts only.
     *
     * @return array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}
     */
    private function mailboxes(): array
    {
        $summary = $this->mailHealth->summary();
        $counts = ['mailboxes' => $summary['mailboxes'], 'enabled' => $summary['enabled'], 'errors' => $summary['errors'], 'warnings' => $summary['warnings']];
        $state = match (true) {
            $summary['errors'] + $summary['warnings'] > 0 => __('dms.system.mail.state_problems', $counts),
            $summary['mailboxes'] === 0 => __('dms.system.mail.state_none'),
            $summary['enabled'] === 0 => __('dms.system.mail.state_off', $counts),
            default => __('dms.system.mail.state_ok', $counts),
        };

        return self::check('mail', 'mailboxes', $summary['errors'] + $summary['warnings'] > 0 ? 'warning' : 'ok', ['state' => $state, ...$counts]);
    }

    /**
     * The row Archiv (milestone 29, refinement 5, T14), appended last so the order of the other rows stays: the last
     * finished archive check with an error is an error (contexico:doctor ends with 1), with warnings or after a check
     * that did not finish a warning, otherwise ok; never run yet is ok. Its text is one translated sentence of the
     * state in the language of the output, with the counts and the time.
     *
     * @return array{area: string, key: string, status: 'ok'|'warning'|'error', params: array<string, string|int>}
     */
    private function archive(): array
    {
        $summary = $this->archive->latest();
        $when = '';
        if ($summary['last_finished_at'] !== null) {
            $finished = Carbon::parse($summary['last_finished_at']);
            $finished->locale(app()->getLocale());
            $when = $finished->diffForHumans();
        }
        $state = match (true) {
            ! $summary['ran'] && ! $summary['unfinished'] => __('dms.system.archive.state_never'),
            $summary['status'] === 'ok' => __('dms.system.archive.state_clean', ['when' => $when]),
            default => trim(($summary['ran'] && $summary['errors'] + $summary['warnings'] > 0 ? __('dms.system.archive.state_problems', ['when' => $when, 'errors' => $summary['errors'], 'warnings' => $summary['warnings']]).' ' : '')
                .($summary['unfinished'] ? __('dms.system.archive.state_unfinished') : '')),
        };

        return self::check('archive', 'archive_check', $summary['status'], ['state' => $state, 'errors' => $summary['errors'], 'warnings' => $summary['warnings'], 'when' => $when]);
    }

    private static function bytes(string $value): ?int
    {
        if (! preg_match('/^\s*(-?\d+)\s*([kmg]?)/i', $value, $match)) {
            return null;
        }
        if ((int) $match[1] < 0) {
            return null;
        }

        return (int) $match[1] * (1024 ** (int) strpos(' kmg', strtolower($match[2] ?: ' ')));
    }
}
