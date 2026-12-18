<?php

namespace App\System;

use App\Approvals\ApprovalService;
use App\Approvals\WorkflowService;
use App\Audit\AuditLog;
use App\Documents\CompanyIdentifiers;
use App\Documents\Counterparties;
use App\Documents\DocumentCreator;
use App\Documents\DocumentLinks;
use App\Documents\LinkingSettings;
use App\Enums\ApprovalStepStatus;
use App\Enums\AuditEventType;
use App\Models\ApprovalStep;
use App\Models\ClassificationRule;
use App\Models\ClassificationRuleCondition;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\FieldExtractionRule;
use App\Models\Role;
use App\Models\User;
use App\Settings\AppSettings;
use App\Users\PasswordPolicy;
use App\Users\UserAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fictitious demo data for trying Contexico out (contexico:demo-seed). Never mixed with real data: it refuses a
 * database with documents, document types or users other than the first administrator. Everything goes through
 * the same services as the application (documents, workflow, approvals), so the audit and states are real.
 */
class DemoData
{
    public const MARKER = 'demo_seeded_at';

    /**
     * Naše firma of the demo (milestone 19): the customer of the demo documents and files, Demo odběratel a.s.; the
     * supplier Ukázková dodávka s.r.o. is the counterparty.
     */
    public const OUR_COMPANY_ICO = '87654321';

    public const SUPPLIER_ICO = '12345678';

    /**
     * login => name (all ordinary users)
     */
    public const USERS = [
        'demo.ucetni' => 'Účetní (ukázka)',
        'demo.obchod' => 'Obchodník (ukázka)',
        'demo.vedouci' => 'Vedoucí financí (ukázka)',
        'demo.reditel' => 'Ředitel (ukázka)',
    ];

    public function __construct(
        private readonly DocumentCreator $documents,
        private readonly WorkflowService $workflows,
        private readonly ApprovalService $approvals,
        private readonly UserAccounts $accounts,
        private readonly LinkingSettings $linking,
        private readonly AppSettings $settings,
        private readonly DocumentLinks $links,
        private readonly Counterparties $counterparties,
        private readonly AuditLog $audit,
    ) {}

    public function alreadySeeded(): bool
    {
        return DB::table('settings')->where('key', self::MARKER)->exists();
    }

    /**
     * Why the database is not suitable, or null when it is (empty, or only the first administrator).
     */
    public function refusal(): ?string
    {
        $users = User::query()->with('role')->get(['id', 'role_id']);

        return match (true) {
            Document::query()->exists() => 'documents',
            DocumentType::query()->exists() => 'document_types',
            $users->count() > 1 || ($users->count() === 1 && $users->first()?->isAdmin() !== true) => 'users',
            default => null,
        };
    }

    /**
     * @return array<string, string> e-mail => password (shown once, stored only hashed)
     */
    public function seed(): array
    {
        return DB::transaction(function () {
            $passwords = [];
            $users = [];
            $referent = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent', 'description' => 'Zpracovává faktury (ukázka)', 'all_types' => false, 'can_process_inbox' => true]);
            $vedouci = Role::query()->create(['name' => 'Vedoucí', 'name_key' => 'vedouci', 'description' => 'Faktury, objednávky a smlouvy (ukázka)', 'all_types' => false, 'can_process_inbox' => false]);
            $roles = ['demo.ucetni' => $referent, 'demo.vedouci' => $vedouci];
            foreach (self::USERS as $login => $name) {
                $password = PasswordPolicy::temporary();
                $user = $this->accounts->createDemoUser($name, $login.'@example.test', $password, $roles[$login] ?? null);
                $users[$login] = $user;
                $passwords[$user->email] = $password;
            }

            $finance = Department::create(['name' => 'Finanční', 'active' => true]);
            $sales = Department::create(['name' => 'Obchodní', 'active' => true]);
            Department::create(['name' => 'IT', 'active' => true]);

            $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
            $this->workflowsFor($request, $users, $finance, $sales);

            $invoice = DocumentType::create(['name' => 'Faktura', 'code' => 'faktura', 'version' => 1, 'active' => true]);
            $invoice->defineFields([
                ['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null],
                ['key' => 'variable_symbol', 'name' => 'Variabilní symbol', 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'due_date', 'name' => 'Datum splatnosti', 'data_type' => 'date', 'required' => false, 'options' => null],
                ['key' => 'amount_total', 'name' => 'Celkem k úhradě', 'data_type' => 'amount', 'required' => true, 'options' => null],
                ['key' => 'supplier_ico', 'name' => 'IČO dodavatele', 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'customer_ico', 'name' => 'IČO odběratele', 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => false, 'options' => null],
            ]);
            $contract = DocumentType::create(['name' => 'Smlouva', 'code' => 'smlouva', 'version' => 1, 'active' => true]);
            $contract->defineFields([
                ['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => true, 'options' => null],
                ['key' => 'price', 'name' => 'Cena', 'data_type' => 'amount', 'required' => false, 'options' => null],
                ['key' => 'valid_to', 'name' => 'Platnost do', 'data_type' => 'date', 'required' => false, 'options' => null],
            ]);

            $order = DocumentType::create(['name' => 'Objednávka', 'code' => 'objednavka', 'version' => 1, 'active' => true]);
            $order->defineFields([
                ['key' => 'order_number', 'name' => 'Číslo objednávky', 'data_type' => 'text', 'required' => true, 'options' => null],
                ['key' => 'supplier', 'name' => 'Dodavatel', 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'amount_total', 'name' => 'Celkem', 'data_type' => 'amount', 'required' => false, 'options' => null],
            ]);
            foreach (['Faktury' => $invoice, 'Smlouvy' => $contract, 'Objednávky' => $order] as $groupName => $type) {
                $group = DocumentGroup::query()->create(['name' => $groupName, 'name_key' => Role::key($groupName), 'sort_order' => DocumentGroup::query()->count() + 1]);
                $type->forceFill(['group_id' => $group->id])->save();
            }
            $referent->documentTypes()->sync([$invoice->id]);
            $vedouci->documentTypes()->sync([$invoice->id, $order->id, $contract->id]);

            $this->rules($invoice, $contract, $order, $finance, $sales);
            $admin = User::query()->whereHas('role', fn ($role) => $role->where('is_admin', true))->orderBy('id')->first();
            $settingsRequest = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
            $settingsRequest->setUserResolver(fn () => $admin);
            foreach ([$invoice, $contract, $order] as $type) {
                $this->switchCounterpartiesOn($settingsRequest, $type);
            }
            foreach ([$invoice, $order, $contract] as $type) {
                $recommendation = $this->linking->recommend($type);
                if ($recommendation !== null) {
                    $this->linking->save($request, $type, LinkingSettings::asSettings($recommendation));
                }
            }
            $this->settings->set($settingsRequest, $admin, AppSettings::OUR_COMPANY, [['ico' => self::OUR_COMPANY_ICO, 'dic' => null]]);
            $this->documentsInStates($request, $users, $invoice, $contract, $order, $finance, $sales);
            $this->links->refreshMany(documentIds: array_values(array_map('intval', Document::query()->orderBy('id')->pluck('id')->all())));
            $this->counterparties->nameByIdentifier(CompanyIdentifiers::COMPANY, self::SUPPLIER_ICO, 'Ukázková dodávka s.r.o.');

            DB::table('settings')->insert(['key' => self::MARKER, 'value' => json_encode(Carbon::now()->toIso8601String()), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

            return $passwords;
        });
    }

    /**
     * Switches Protistrany on for a demo type the way the form of the type does (milestone 22, part C), whatever the
     * default of a new type or of its first Propojení would be: audited as document_type.updated with the change, its
     * documents through DocumentLinks::forgetRefreshed. A type already switched on stays as it is.
     */
    private function switchCounterpartiesOn(Request $request, DocumentType $type): void
    {
        $locked = DocumentType::query()->lockForUpdate()->findOrFail($type->id);
        $participatingBefore = $this->links->participatingTypes();
        if ((bool) $locked->counterparties) {
            return;
        }
        $locked->counterparties = true;
        $locked->save();
        $this->audit->recordDocumentType($request, AuditEventType::DocumentTypeUpdated, $locked, ['name' => $locked->name, 'changes' => ['counterparties' => ['from' => false, 'to' => true]]]);
        $this->links->forgetRefreshed($locked->id, $participatingBefore, false);
    }

    /**
     * @param  array<string, User>  $users
     */
    private function workflowsFor(Request $request, array $users, Department $finance, Department $sales): void
    {
        $request->setUserResolver(fn () => $users['demo.vedouci']);
        $this->workflows->replace($request, $finance, [
            ['level_order' => 1, 'name' => 'Vedoucí financí', 'approvers' => [$users['demo.vedouci']->id]],
            ['level_order' => 2, 'name' => 'Ředitel', 'approvers' => [$users['demo.reditel']->id]],
        ]);
        $this->workflows->replace($request, $sales, [
            ['level_order' => 1, 'name' => 'Ředitel', 'approvers' => [$users['demo.reditel']->id]],
        ]);
    }

    private function rules(DocumentType $invoice, DocumentType $contract, DocumentType $order, Department $finance, Department $sales): void
    {
        foreach ([
            ['Faktury (ukázka)', 10, $invoice, $finance, [['text', 'contains_any', "faktura\ndaňový doklad\ninvoice"]]],
            ['Objednávky (ukázka)', 15, $order, $sales, [['text', 'contains_any', "objednávka\npurchase order"]]],
            ['Smlouvy (ukázka)', 20, $contract, $sales, [['text', 'contains_any', 'smlouva'], ['filename', 'contains_any', 'faktura', true]]],
        ] as [$name, $priority, $type, $department, $conditions]) {
            $rule = (new ClassificationRule)->forceFill(['name' => $name, 'priority' => $priority, 'enabled' => true, 'document_type_id' => $type->id, 'department_id' => $department->id]);
            $rule->save();
            foreach ($conditions as $position => $condition) {
                (new ClassificationRuleCondition)->forceFill(['classification_rule_id' => $rule->id, 'position' => $position + 1, 'source' => $condition[0], 'operator' => $condition[1], 'value' => $condition[2], 'negate' => $condition[3] ?? false])->save();
            }
        }

        foreach ([
            [$invoice, 'invoice_number', ['method' => 'anchor', 'labels' => ['Číslo faktury'], 'read' => 'token']],
            [$invoice, 'variable_symbol', ['method' => 'anchor', 'labels' => ['Variabilní symbol'], 'read' => 'token']],
            [$invoice, 'due_date', ['method' => 'anchor', 'labels' => ['Datum splatnosti'], 'read' => 'line']],
            [$invoice, 'amount_total', ['method' => 'anchor', 'labels' => ['Celkem k úhradě'], 'read' => 'line']],
            // occurrence and scope: the first IČO after "Dodavatel" is the supplier's, the second IČO is the customer's
            [$invoice, 'supplier_ico', ['method' => 'anchor', 'labels' => ['IČO'], 'read' => 'token', 'scope_after' => ['Dodavatel']]],
            [$invoice, 'customer_ico', ['method' => 'anchor', 'labels' => ['IČO'], 'read' => 'token', 'occurrence' => 2]],
            [$invoice, 'order_number', ['method' => 'anchor', 'labels' => ['Číslo objednávky', 'Your PO number'], 'read' => 'token']],
            [$invoice, 'contract_number', ['method' => 'anchor', 'labels' => ['Dle smlouvy č.'], 'read' => 'token']],
            [$order, 'order_number', ['method' => 'anchor', 'labels' => ['Objednávka č.', 'PO Number'], 'read' => 'token']],
            [$contract, 'contract_number', ['method' => 'regex', 'pattern' => '(KS-\d{4}-\d{4})']],
            [$contract, 'contract_number', ['method' => 'anchor', 'labels' => ['Rámcová smlouva č.'], 'read' => 'token', 'priority' => 2]],
            [$contract, 'valid_to', ['method' => 'anchor', 'labels' => ['Platnost do'], 'read' => 'line']],
        ] as [$type, $key, $definition]) {
            (new FieldExtractionRule)->forceFill(['document_type_id' => $type->id, 'field_key' => $key, 'priority' => 1, 'occurrence' => 1, ...$definition])->save();
        }
    }

    /**
     * @param  array<string, User>  $users
     */
    private function documentsInStates(Request $request, array $users, DocumentType $invoice, DocumentType $contract, DocumentType $order, Department $finance, Department $sales): void
    {
        $as = function (User $user) use ($request): Request {
            $request->setUserResolver(fn () => $user);

            return $request;
        };
        $accountant = $users['demo.ucetni'];
        $seller = $users['demo.obchod'];

        foreach (['OBJ-2026-0001' => 1210, 'OBJ-2026-0002' => 24200] as $number => $total) {
            $this->documents->create($as($seller), $seller, $order, $sales->id, 'Objednávka '.$number, [
                'order_number' => $number, 'supplier' => 'Ukázková dodávka s.r.o.', 'amount_total' => ['value' => $total, 'currency' => 'CZK'],
            ]);
        }

        $this->documents->create($as($accountant), $accountant, $invoice, $finance->id, 'Faktura FV-2026-0001 (koncept)', [
            'invoice_number' => 'FV-2026-0001', 'due_date' => '2026-11-15', 'amount_total' => ['value' => 1210, 'currency' => 'CZK'], 'order_number' => 'OBJ-2026-0001',
            'supplier_ico' => self::SUPPLIER_ICO, 'customer_ico' => self::OUR_COMPANY_ICO,
        ]);

        $waiting = $this->documents->create($as($accountant), $accountant, $invoice, $finance->id, 'Faktura FV-2026-0002 (ke schválení)', [
            'invoice_number' => 'FV-2026-0002', 'variable_symbol' => '20260002', 'amount_total' => ['value' => 24200, 'currency' => 'CZK'],
            'order_number' => 'OBJ-2026-0002', 'contract_number' => 'KS-2026-0001', 'supplier_ico' => self::SUPPLIER_ICO, 'customer_ico' => self::OUR_COMPANY_ICO,
        ]);
        $this->approvals->submit($as($accountant), $waiting, $accountant);

        $approved = $this->documents->create($as($accountant), $accountant, $invoice, $finance->id, 'Faktura FV-2026-0003 (schválená)', [
            'invoice_number' => 'FV-2026-0003', 'amount_total' => ['value' => 3630, 'currency' => 'EUR'], 'order_number' => 'OBJ-2026-0099',
            'supplier_ico' => self::SUPPLIER_ICO, 'customer_ico' => self::OUR_COMPANY_ICO,
        ]);
        $this->approvals->submit($as($accountant), $approved, $accountant);
        $this->decide($as($users['demo.vedouci']), $approved, $users['demo.vedouci'], true, null);
        $this->decide($as($users['demo.reditel']), $approved, $users['demo.reditel'], true, 'Schváleno (ukázka).');

        $rejected = $this->documents->create($as($seller), $seller, $contract, $sales->id, 'Smlouva KS-2026-0001 (zamítnutá)', [
            'contract_number' => 'KS-2026-0001', 'price' => ['value' => 150000, 'currency' => 'CZK'], 'valid_to' => '2027-12-31',
        ]);
        $this->approvals->submit($as($seller), $rejected, $seller);
        $this->decide($as($users['demo.reditel']), $rejected, $users['demo.reditel'], false, 'Chybí příloha s cenovou nabídkou (ukázka).');
    }

    private function decide(Request $request, Document $document, User $user, bool $approve, ?string $comment): void
    {
        $step = ApprovalStep::query()->whereHas('instance', fn ($q) => $q->where('document_id', $document->id))->where('status', ApprovalStepStatus::Active->value)->firstOrFail();
        $this->approvals->decide($request, $document, $step->id, $user, $approve, $comment);
    }
}
