<?php

namespace Tests\Unit;

use App\Documents\MetadataSchema;
use PHPUnit\Framework\TestCase;

class MetadataSchemaTest extends TestCase
{
    public function test_changed_keys_covers_added_removed_and_modified_values_sorted(): void
    {
        $before = ['b' => 1, 'a' => 'x', 'amount' => ['value' => 10, 'currency' => 'CZK'], 'same' => true];
        $after = ['a' => 'y', 'c' => 3, 'amount' => ['value' => 10, 'currency' => 'EUR'], 'same' => true];

        $this->assertSame(['a', 'amount', 'b', 'c'], MetadataSchema::changedKeys($before, $after));
    }

    public function test_no_changes_yield_an_empty_list(): void
    {
        $this->assertSame([], MetadataSchema::changedKeys(['a' => 1], ['a' => 1]));
        $this->assertSame([], MetadataSchema::changedKeys([], []));
    }

    public function test_type_change_with_equal_looking_value_counts_as_change(): void
    {
        $this->assertSame(['a'], MetadataSchema::changedKeys(['a' => 1], ['a' => '1']));
    }
}
