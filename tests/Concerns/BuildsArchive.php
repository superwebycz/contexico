<?php

namespace Tests\Concerns;

use App\Enums\InboxItemStatus;
use App\Models\ArchiveCheckFinding;
use App\Models\ArchiveCheckRun;
use App\Models\Document;
use App\System\ArchiveCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Attachments, incoming items and stored files for the tests of the archive check (milestone 29): rows written
 * directly with the sizes and SHA-256 of their content, files on the fake documents disk (never the disk of the dev
 * instance), and a check run to its end.
 */
trait BuildsArchive
{
    private ?Document $archiveDocument = null;

    protected function archiveKey(string $prefix = ''): string
    {
        $uuid = (string) Str::uuid();

        return ($prefix !== '' ? $prefix : substr($uuid, 0, 2)).'/'.$uuid;
    }

    /**
     * An attachment whose row describes $content; the disk gets $stored instead (null: the same, false: no file).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function attachment(string $content = 'content', array $attributes = [], string|false|null $stored = null, ?string $key = null): int
    {
        $this->archiveDocument ??= Document::factory()->create();
        $key ??= $this->archiveKey();
        if ($stored !== false) {
            Storage::disk('documents')->put($key, $stored ?? $content);
        }

        return (int) DB::table('document_files')->insertGetId([
            'document_id' => $this->archiveDocument->id, 'original_name' => 'priloha.pdf', 'storage_key' => $key, 'sha256' => hash('sha256', $content),
            'size' => strlen($content), 'mime_type' => 'application/x-test', 'uploaded_by' => $this->archiveDocument->created_by, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ...$attributes,
        ]);
    }

    /**
     * An incoming item with a stored file of $content (false: no file on the disk, null: no stored file at all).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function inboxItem(string|false|null $content = 'item', array $attributes = [], ?string $key = null): int
    {
        $key ??= $this->archiveKey();
        if (is_string($content)) {
            Storage::disk('documents')->put($key, $content);
        }
        $body = is_string($content) ? $content : 'missing';

        return (int) DB::table('inbox_items')->insertGetId([
            'status' => InboxItemStatus::New->value, 'original_name' => 'prichozi.pdf', 'source_name' => 'prichozi.pdf', 'source_fingerprint' => hash('sha256', Str::uuid()->toString()),
            'mime_type' => 'application/x-test', 'size_bytes' => $content === null ? null : strlen($body), 'sha256' => $content === null ? null : hash('sha256', $body),
            'storage_key' => $content === null ? null : $key, 'attempts' => 0, 'imported_at' => Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ...$attributes,
        ]);
    }

    /**
     * Sets the time of the last change of a stored file, relative to the (possibly frozen) test clock.
     */
    protected function ageFile(string $key, int $seconds): void
    {
        touch(Storage::disk('documents')->path($key), Carbon::now()->getTimestamp() - $seconds);
    }

    /**
     * A check run to its end: full by default, light with a content limit in bytes (0 = no content).
     */
    protected function runCheck(?int $hashLimitBytes = null): ArchiveCheckRun
    {
        $check = app(ArchiveCheck::class);
        $run = $check->start($hashLimitBytes === null ? ArchiveCheckRun::FULL : ArchiveCheckRun::LIGHT, 'terminal', $hashLimitBytes);
        $this->assertNotNull($run, 'No other check runs.');
        $this->assertTrue($check->advance($run));

        return $run->refresh();
    }

    /**
     * @return array<string, array<string, int>>
     */
    protected function kinds(ArchiveCheckRun $run): array
    {
        $kinds = (array) ($run->counts['kinds'] ?? []);
        ksort($kinds);
        foreach ($kinds as &$severities) {
            ksort($severities);
        }

        return $kinds;
    }

    /**
     * Stored findings as "kind/severity/file id/item id/expected/actual", sorted (strcmp).
     *
     * @return list<string>
     */
    protected function findingsOf(ArchiveCheckRun $run): array
    {
        $findings = ArchiveCheckFinding::query()->where('run_id', $run->id)->get()
            ->map(fn (ArchiveCheckFinding $f) => implode('/', [$f->kind, $f->severity, $f->document_file_id ?? '-', $f->inbox_item_id ?? '-', $f->expected_size ?? '-', $f->actual_size ?? '-']))->all();
        sort($findings, SORT_STRING);

        return $findings;
    }
}
