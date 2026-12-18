<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowLevel;
use Illuminate\Database\Seeder;
use RuntimeException;

class E2eSeeder extends Seeder
{
    public const PASSWORD = 'e2e-password';

    public function run(): void
    {
        if (! app()->environment('e2e')) {
            throw new RuntimeException('E2eSeeder runs only with APP_ENV=e2e.');
        }

        Role::query()->where('is_admin', false)->update(['sees_all_documents' => false]);
        /** @var array{admin: User, alice: User, bob: User, carol: User, dave: User, erin: User, frank: User} $users */
        $users = [];
        foreach ([
            'admin' => ['Admin E2E', true],
            'alice' => ['Alice Nováková', false],
            'bob' => ['Bob Svoboda', false],
            'carol' => ['Carol Dvořáková', false],
            'dave' => ['Dave Procházka', false],
            'erin' => ['Erin Horáková', false],
            'frank' => ['Frank Novotný', false],
        ] as $login => [$name, $isAdmin]) {
            $users[$login] = User::create(['name' => $name, 'email' => $login.'@e2e.test', 'password' => self::PASSWORD, 'role_id' => $isAdmin ? Role::administrator()->id : Role::defaultRole()?->id]);
        }

        $finance = Department::create(['name' => 'Finance', 'active' => true]);
        $legal = Department::create(['name' => 'Právní', 'active' => true]);
        Department::create(['name' => 'Obchod', 'active' => true]);
        $archive = Department::create(['name' => 'Archiv', 'active' => true]);

        foreach ([['Vedoucí', $users['dave']], ['Ředitel', $users['erin']]] as $index => [$levelName, $approver]) {
            WorkflowLevel::create(['department_id' => $finance->id, 'level_order' => $index + 1, 'name' => $levelName])->approvers()->attach($approver->id);
        }

        $invoice = DocumentType::create(['name' => 'Faktura', 'code' => 'invoice', 'version' => 1, 'active' => true]);
        $invoiceV1 = [
            ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'quantity', 'name' => 'Množství', 'data_type' => 'number', 'required' => false, 'options' => null],
            ['key' => 'due_date', 'name' => 'Datum splatnosti', 'data_type' => 'date', 'required' => false, 'options' => null],
            ['key' => 'amount_total', 'name' => 'Částka celkem', 'data_type' => 'amount', 'required' => true, 'options' => null],
            ['key' => 'payment_method', 'name' => 'Způsob úhrady', 'data_type' => 'select', 'required' => false, 'options' => ['Převodem', 'Hotově']],
            ['key' => 'cost_department', 'name' => 'Nákladové oddělení', 'data_type' => 'department_ref', 'required' => false, 'options' => null],
            ['key' => 'approver', 'name' => 'Schvalovatel', 'data_type' => 'user_ref', 'required' => false, 'options' => null],
        ];
        $invoice->defineFields($invoiceV1);

        Document::create([
            'document_type_id' => $invoice->id, 'type_version' => 1, 'department_id' => $finance->id, 'name' => 'Faktura na verzi 1',
            'created_by' => $users['alice']->id,
            'metadata' => ['invoice_number' => 'FV-V1', 'amount_total' => ['value' => 100, 'currency' => 'CZK']],
        ]);

        $invoice->replaceFields([...$invoiceV1, ['key' => 'variable_symbol', 'name' => 'Variabilní symbol', 'data_type' => 'text', 'required' => true, 'options' => null]]);

        Document::create([
            'document_type_id' => $invoice->id, 'type_version' => 2, 'department_id' => $finance->id, 'name' => 'Bobova tajná faktura',
            'created_by' => $users['bob']->id,
            'metadata' => ['invoice_number' => 'BOB-1', 'amount_total' => ['value' => 999, 'currency' => 'EUR'], 'variable_symbol' => '777'],
        ]);

        $contract = DocumentType::create(['name' => 'Smlouva', 'code' => 'contract', 'version' => 1, 'active' => true]);
        $contract->defineFields([
            ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => true, 'options' => null],
            ['key' => 'valid_from', 'name' => 'Platnost od', 'data_type' => 'date', 'required' => false, 'options' => null],
        ]);

        for ($i = 1; $i <= 30; $i++) {
            Document::create([
                'document_type_id' => $contract->id, 'type_version' => 1, 'department_id' => $i % 2 === 0 ? $finance->id : $legal->id,
                'name' => sprintf('Smlouva Carol %02d', $i), 'created_by' => $users['carol']->id,
                'metadata' => ['contract_number' => sprintf('S-%02d', $i)],
            ]);
        }

        Document::create([
            'document_type_id' => $contract->id, 'type_version' => 1, 'department_id' => $archive->id, 'name' => 'Smlouva v archivu',
            'created_by' => $users['alice']->id,
            'metadata' => ['contract_number' => 'ARCH-1'],
        ]);
        $archive->update(['active' => false]);

        $legacy = DocumentType::create(['name' => 'Starý typ', 'code' => 'legacy', 'version' => 1, 'active' => false]);
        $legacy->defineFields([['key' => 'note', 'name' => 'Poznámka', 'data_type' => 'text', 'required' => false, 'options' => null]]);
    }
}
