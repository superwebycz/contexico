<?php

namespace Tests\Feature;

use App\Enums\InboxItemStatus;
use App\System\ArchiveKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsArchive;
use Tests\TestCase;

/**
 * Milestone 29, part B (T4, part 0 item 12) on MariaDB: the keys of one subdirectory come from a range on the index
 * (never LIKE, P-18) that utf8mb4_unicode_ci makes wider than the prefix (AB/…, áb/…, ab#…), so PHP keeps only the keys
 * starting with "ab/"; the others are found by the pass over keys outside the form. A shared key belongs to the
 * attachment; the quarantine treats a key that differs only in case as referenced.
 */
class ArchiveKeysTest extends TestCase
{
    use BuildsArchive, RefreshDatabase;

    public function test_a_subdirectory_gets_exactly_its_keys_although_the_range_of_the_collation_is_wider(): void
    {
        $file = $this->attachment('a', stored: false, key: 'ab/0001');
        $nested = $this->attachment('b', stored: false, key: 'ab/sub/0002');
        $outside = [];
        foreach (['AB/0003', 'áb/0004', 'ab#0005', 'ab+0006', 'ab／0007', 'ab'."\u{200B}".'/0008', 'zz/0009'] as $key) {
            $outside[$key] = $this->attachment($key, stored: false, key: $key);
        }
        $item = $this->inboxItem(false, ['status' => InboxItemStatus::Failed->value], 'ab/0010');
        $this->inboxItem(false, ['status' => InboxItemStatus::Converted->value, 'size_bytes' => 99], 'ab/0001');
        $this->inboxItem(false, [], 'Ab/0011');
        $keys = new ArchiveKeys;

        $prefix = $keys->prefix('ab');

        $this->assertSame([
            'ab/0001' => ['file' => $file, 'item' => null, 'size' => 1],
            'ab/sub/0002' => ['file' => $nested, 'item' => null, 'size' => 1],
            'ab/0010' => ['file' => null, 'item' => $item, 'size' => 7],
        ], $prefix['owned'], 'Only keys starting with ab/; the shared key belongs to the attachment.');
        $this->assertSame(4, $prefix['rows'], 'Every row read counts, the filed item too.');

        $outOfShape = $keys->outOfShape()['owned'];
        $this->assertEqualsCanonicalizing([...array_keys($outside), 'Ab/0011'], array_keys($outOfShape));
        $this->assertArrayHasKey('zz/0009', $outOfShape, 'z is no hex digit: zz/ is outside the form.');
    }

    public function test_the_rows_the_distinct_keys_and_the_reference_of_a_key(): void
    {
        $this->attachment('a', stored: false, key: 'ab/0001');
        $this->inboxItem(false, ['status' => InboxItemStatus::Converted->value], 'ab/0001');
        $this->inboxItem(false, ['status' => InboxItemStatus::Discarded->value], 'cd/0002');
        $this->inboxItem(null);
        $keys = new ArchiveKeys;

        $this->assertSame([3, 2], [$keys->rows(), $keys->distinct()]);
        $this->assertTrue($keys->referenced('ab/0001'));
        $this->assertTrue($keys->referenced('cd/0002'), 'A discarded item keeps its file.');
        $this->assertTrue($keys->referenced('AB/0001'), 'The collation ignores case: never quarantined.');
        $this->assertFalse($keys->referenced('ab/0003'));
    }
}
