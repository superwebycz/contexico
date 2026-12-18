<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Milestone 28, part B (clarification 13, variant B): attachment jobs queued before the update wait in the default
 * queue, where the worker of light jobs would take them one by one. The waiting ones move once to the attachment queue;
 * a reserved (running) row and every other job stay. The job is told by the displayName of its payload, read as JSON.
 * No change of the schema.
 */
return new class extends Migration
{
    private const JOBS = ['App\\Jobs\\ExtractFileText', 'App\\Jobs\\ExtractInboxItemText', 'App\\Jobs\\GenerateThumbnail'];

    public function up(): void
    {
        $this->move('default', 'extraction');
    }

    public function down(): void
    {
        $this->move('extraction', 'default');
    }

    private function move(string $from, string $to): void
    {
        DB::table('jobs')->where('queue', $from)->whereNull('reserved_at')->whereIn('payload->displayName', self::JOBS)->update(['queue' => $to]);
    }
};
