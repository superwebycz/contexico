<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Synthetic dataset for measuring the reports of milestone 20 (scripts/report-benchmark.sh). Only for a throw-away test
 * database: 20 000 documents created over 18 months, 8 000 of them invoices (type code "fa") in three versions of the
 * type (amount_due a number in version 1, an amount in versions 2 and 3) and in all four states, and 5 000 approval
 * steps (decided in the last 120 days, the active level of every invoice in approval with two approvers).
 */
class ReportBenchmarkSeeder extends Seeder
{
    public const DOCUMENTS = 20000;

    public const INVOICES = 8000;

    public const STEPS = 5000;

    public const INVOICE_CODE = 'fa';

    private const BATCH = 1000;

    public function run(): void
    {
        if (app()->environment('production') || ! str_contains((string) DB::connection()->getDatabaseName(), 'test')) {
            throw new RuntimeException('The benchmark seeder runs only against a test database.');
        }

        mt_srand(2026);
        $users = array_values(array_map('intval', User::factory()->count(30)->create()->pluck('id')->all()));
        $approvers = array_slice($users, 0, 20);
        $departments = array_values(array_map('intval', Department::factory()->count(10)->create()->pluck('id')->all()));
        $invoice = $this->invoiceType();
        $others = array_values(array_map('intval', DocumentType::factory()->count(4)->create()->pluck('id')->all()));
        $now = Carbon::now('UTC');
        $today = Carbon::now('Europe/Prague')->startOfDay();

        $invoiceIds = [];
        for ($start = 0; $start < self::DOCUMENTS; $start += self::BATCH) {
            $rows = [];
            $invoiceFlags = [];
            foreach (range($start, min(self::DOCUMENTS, $start + self::BATCH) - 1) as $i) {
                $isInvoice = $i % 5 < 2;
                $created = self::stamp($now->copy()->subSeconds(mt_rand(0, 548 * 86400)))->toDateTimeString();
                $row = [
                    'document_type_id' => $isInvoice ? $invoice : $others[$i % count($others)], 'type_version' => 1,
                    'department_id' => $departments[$i % count($departments)], 'name' => 'Benchmark '.$i, 'status' => 'draft',
                    'metadata' => '{}', 'created_by' => $users[$i % count($users)], 'created_at' => $created, 'updated_at' => $created,
                ];
                if ($isInvoice) {
                    $row = [...$row, ...$this->invoiceRow(count($invoiceIds) + count(array_filter($invoiceFlags)), $today)];
                } else {
                    $row['status'] = ['draft', 'in_approval', 'approved', 'rejected'][intdiv($i, 5) % 4];
                }
                $rows[] = $row;
                $invoiceFlags[] = $isInvoice;
            }
            DB::table('documents')->insert($rows);
            $ids = array_reverse(array_map('intval', DB::table('documents')->orderByDesc('id')->limit(count($rows))->pluck('id')->all()));
            foreach ($ids as $offset => $id) {
                if ($invoiceFlags[$offset]) {
                    $invoiceIds[] = ['id' => $id, 'status' => $rows[$offset]['status'], 'department_id' => $rows[$offset]['department_id'], 'created_by' => $rows[$offset]['created_by']];
                }
            }
        }

        $this->approvals($invoiceIds, $approvers, $now);
    }

    /**
     * A time that exists in the database session's zone: the hour 2 is moved to 3, so no stamp falls into the hour
     * skipped when the clock goes forward (the session rejects it, CP-103).
     */
    private static function stamp(Carbon $time): Carbon
    {
        return $time->hour === 2 ? $time->addHour() : $time;
    }

    protected function invoiceType(): int
    {
        $type = DocumentType::factory()->create(['name' => 'Faktura', 'code' => self::INVOICE_CODE, 'version' => 3]);
        $fields = [];
        foreach ([1 => 'number', 2 => 'amount', 3 => 'amount'] as $version => $amountType) {
            $fields[] = ['document_type_id' => $type->id, 'version' => $version, 'name' => 'Datum splatnosti', 'key' => 'due_date', 'data_type' => 'date', 'required' => false, 'position' => 1];
            $fields[] = ['document_type_id' => $type->id, 'version' => $version, 'name' => 'K úhradě', 'key' => 'amount_due', 'data_type' => $amountType, 'required' => false, 'position' => 2];
        }
        DB::table('document_type_fields')->insert($fields);

        return (int) $type->id;
    }

    /**
     * Invoice n of 8 000: 40 % drafts, 15 % in approval, 35 % approved, 10 % rejected; versions 1/2/3 in 20/30/50 %;
     * the due date from 150 days ago to 30 days ahead, 3 % without one and 1 % with an impossible one; amounts mostly
     * in CZK, some in EUR and USD.
     *
     * @return array<string, mixed>
     */
    protected function invoiceRow(int $n, Carbon $today): array
    {
        $status = match (true) {
            $n % 20 < 8 => 'draft',
            $n % 20 < 11 => 'in_approval',
            $n % 20 < 18 => 'approved',
            default => 'rejected',
        };
        $version = match (true) {
            $n % 10 < 2 => 1,
            $n % 10 < 5 => 2,
            default => 3,
        };
        $metadata = [];
        if ($n % 100 === 7) {
            $metadata['due_date'] = '2026-02-30';
        } elseif ($n % 100 >= 97) {
            $metadata['due_date'] = '';
        } else {
            $metadata['due_date'] = $today->copy()->addDays(mt_rand(-150, 30))->toDateString();
        }
        $value = sprintf('%d.%02d', mt_rand(100, 200000), mt_rand(0, 99));
        if ($n % 50 !== 3) {
            $currency = intdiv($n, 20) % 20 < 16 ? 'CZK' : (intdiv($n, 20) % 20 < 19 ? 'EUR' : 'USD');
            $metadata['amount_due'] = $version === 1 ? (float) $value : ['value' => $value, 'currency' => $currency];
        }

        return ['type_version' => $version, 'status' => $status, 'metadata' => (string) json_encode($metadata)];
    }

    /**
     * 5 000 steps: every invoice in approval has level 1 approved and level 2 active with two approvers, every rejected
     * one a rejected level, and approved invoices two approved levels until the steps are used up. 5 % of the decided
     * steps have no activated_at (not timed).
     *
     * @param  list<array{id: int, status: string, department_id: int, created_by: int}>  $invoices
     * @param  list<int>  $approvers
     */
    private function approvals(array $invoices, array $approvers, Carbon $now): void
    {
        $plan = [];
        $steps = 0;
        foreach (['in_approval' => 2, 'rejected' => 1, 'approved' => 2] as $status => $levels) {
            foreach ($invoices as $invoice) {
                if ($invoice['status'] === $status && $steps + $levels <= self::STEPS) {
                    $plan[] = [$invoice, $levels];
                    $steps += $levels;
                }
            }
        }

        foreach (array_chunk($plan, 500) as $chunk) {
            $instances = [];
            foreach ($chunk as [$invoice]) {
                $submitted = self::stamp($now->copy()->subSeconds(mt_rand(10 * 86400, 120 * 86400)));
                $instances[] = [
                    'document_id' => $invoice['id'], 'round' => 1, 'department_id' => $invoice['department_id'],
                    'status' => ['in_approval' => 'in_progress', 'rejected' => 'rejected', 'approved' => 'approved'][$invoice['status']],
                    'submitted_by' => $invoice['created_by'], 'submitted_at' => $submitted->toDateTimeString(),
                    'finished_at' => $invoice['status'] === 'in_approval' ? null : self::stamp($submitted->copy()->addDays(5))->toDateTimeString(),
                    'created_at' => $submitted->toDateTimeString(), 'updated_at' => $submitted->toDateTimeString(),
                ];
            }
            DB::table('approval_instances')->insert($instances);
            $instanceIds = array_reverse(array_map('intval', DB::table('approval_instances')->orderByDesc('id')->limit(count($instances))->pluck('id')->all()));

            $rows = [];
            $active = [];
            foreach ($chunk as $index => [$invoice, $levels]) {
                $activated = Carbon::parse($instances[$index]['submitted_at'], 'UTC');
                foreach (range(1, $levels) as $level) {
                    $last = $level === $levels;
                    $status = match (true) {
                        $invoice['status'] === 'in_approval' && $last => 'active',
                        $invoice['status'] === 'rejected' => 'rejected',
                        default => 'approved',
                    };
                    $decided = $status === 'active' ? null : self::stamp($activated->copy()->addSeconds(mt_rand(600, 400000)));
                    $rows[] = [
                        'approval_instance_id' => $instanceIds[$index], 'level_order' => $level, 'name' => 'Úroveň '.$level, 'status' => $status,
                        'activated_at' => $decided !== null && mt_rand(1, 20) === 1 ? null : $activated->toDateTimeString(),
                        'decided_by' => $decided === null ? null : $approvers[mt_rand(0, count($approvers) - 1)],
                        'decided_at' => $decided?->toDateTimeString(),
                        'created_at' => $activated->toDateTimeString(), 'updated_at' => $activated->toDateTimeString(),
                    ];
                    $active[] = $status === 'active';
                    $activated = $decided ?? $activated;
                }
            }
            DB::table('approval_steps')->insert($rows);
            $stepIds = array_reverse(array_map('intval', DB::table('approval_steps')->orderByDesc('id')->limit(count($rows))->pluck('id')->all()));
            $assigned = [];
            foreach ($stepIds as $offset => $stepId) {
                if ($active[$offset]) {
                    foreach (array_rand(array_flip($approvers), 2) as $user) {
                        $assigned[] = ['approval_step_id' => $stepId, 'user_id' => $user, 'created_at' => $now->toDateTimeString(), 'updated_at' => $now->toDateTimeString()];
                    }
                }
            }
            DB::table('approval_step_approvers')->insert($assigned);
        }
    }
}
