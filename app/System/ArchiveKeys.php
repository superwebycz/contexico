<?php

namespace App\System;

use Illuminate\Support\Facades\DB;

/**
 * The storage keys the database refers to, read for the archive check and the quarantine (milestone 29, T4): every
 * attachment, removed ones included, and every incoming item in every state. Keys have the form xx/<uuid>, so they are
 * read by subdirectory: a range on the index (storage_key >= 'xx/' and < 'xx0', never LIKE, P-18) filtered in PHP,
 * because in utf8mb4_unicode_ci the range also returns keys such as AB/… or áb/… (verified in part 0). A key outside
 * the form exists only after a manual change of the database and is found by a full pass, only when the subdirectories
 * did not account for every row. A key shared by an attachment and its filed item belongs to the attachment.
 */
final class ArchiveKeys
{
    /**
     * A key in the form of the application: two lower-case hex digits, a slash, the rest.
     */
    public const SHAPE = '/^[0-9a-f]{2}\//';

    /**
     * A subdirectory of the keys in the root of the storage.
     */
    public const DIRECTORY = '/^[0-9a-f]{2}$/';

    /**
     * The 256 subdirectories 00 … ff.
     *
     * @return list<string>
     */
    public static function prefixes(): array
    {
        return array_map(fn (int $prefix) => sprintf('%02x', $prefix), range(0, 255));
    }

    /**
     * The keys of one subdirectory with their owner: the attachment, or the incoming item when no attachment has the
     * key. rows counts every row read (shared keys twice), for the comparison with all rows.
     *
     * @return array{owned: array<string, array{file: int|null, item: int|null, size: int|null}>, rows: int}
     */
    public function prefix(string $prefix): array
    {
        $range = fn (string $table, string $size) => DB::table($table)->select(['id', 'storage_key', $size.' as size'])
            ->where('storage_key', '>=', $prefix.'/')->where('storage_key', '<', $prefix.'0')->orderBy('id')->get()
            ->filter(fn (object $row) => str_starts_with((string) $row->storage_key, $prefix.'/'));

        return self::owners($range('document_files', 'size')->all(), $range('inbox_items', 'size_bytes')->all());
    }

    /**
     * The keys outside the form xx/…, read row by row (only after a manual change of the database).
     *
     * @return array{owned: array<string, array{file: int|null, item: int|null, size: int|null}>, rows: int}
     */
    public function outOfShape(): array
    {
        $rows = fn (string $table, string $size) => DB::table($table)->select(['id', 'storage_key', $size.' as size'])->whereNotNull('storage_key')
            ->lazyById(1000)->filter(fn (object $row) => preg_match(self::SHAPE, (string) $row->storage_key) !== 1)->values()->all();

        return self::owners($rows('document_files', 'size'), $rows('inbox_items', 'size_bytes'));
    }

    /**
     * All rows with a key: every attachment and every incoming item with a stored file.
     */
    public function rows(): int
    {
        return DB::table('document_files')->count() + DB::table('inbox_items')->whereNotNull('storage_key')->count();
    }

    /**
     * Different keys the database refers to (for the count of a summary finding).
     */
    public function distinct(): int
    {
        return DB::query()->fromSub(DB::table('document_files')->select('storage_key')->union(DB::table('inbox_items')->select('storage_key')->whereNotNull('storage_key')), 'keys')->count();
    }

    /**
     * Whether any attachment or incoming item refers to the key; the collation compares without case, so a key
     * that differs only in case counts as referenced too (the quarantine never moves such a file).
     */
    public function referenced(string $key): bool
    {
        return DB::table('document_files')->where('storage_key', $key)->exists() || DB::table('inbox_items')->where('storage_key', $key)->exists();
    }

    /**
     * @param  array<array-key, \stdClass>  $files
     * @param  array<array-key, \stdClass>  $items
     * @return array{owned: array<string, array{file: int|null, item: int|null, size: int|null}>, rows: int}
     */
    private static function owners(array $files, array $items): array
    {
        $owned = [];
        foreach ($files as $row) {
            $owned[(string) $row->storage_key] = ['file' => (int) $row->id, 'item' => null, 'size' => $row->size === null ? null : (int) $row->size];
        }
        foreach ($items as $row) {
            $owned[(string) $row->storage_key] ??= ['file' => null, 'item' => (int) $row->id, 'size' => $row->size === null ? null : (int) $row->size];
        }

        return ['owned' => $owned, 'rows' => count($files) + count($items)];
    }
}
