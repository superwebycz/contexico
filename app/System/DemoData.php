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

    private const TEXTS = [
        'cs' => [
            'user.accountant' => 'demo.ucetni', 'user.accountant.name' => 'Účetní (ukázka)',
            'user.sales' => 'demo.obchod', 'user.sales.name' => 'Obchodník (ukázka)',
            'user.manager' => 'demo.vedouci', 'user.manager.name' => 'Vedoucí financí (ukázka)',
            'user.director' => 'demo.reditel', 'user.director.name' => 'Ředitel (ukázka)',
            'role.clerk' => 'Referent', 'role.clerk.description' => 'Zpracovává faktury (ukázka)',
            'role.lead' => 'Vedoucí', 'role.lead.description' => 'Faktury, objednávky a smlouvy (ukázka)',
            'department.finance' => 'Finanční', 'department.sales' => 'Obchodní', 'department.it' => 'IT',
            'level.manager' => 'Vedoucí financí', 'level.director' => 'Ředitel',
            'type.invoice' => 'Faktura', 'code.invoice' => 'faktura', 'group.invoice' => 'Faktury',
            'type.contract' => 'Smlouva', 'code.contract' => 'smlouva', 'group.contract' => 'Smlouvy',
            'type.order' => 'Objednávka', 'code.order' => 'objednavka', 'group.order' => 'Objednávky',
            'field.invoice_number' => 'Číslo faktury', 'field.variable_symbol' => 'Variabilní symbol', 'field.due_date' => 'Datum splatnosti',
            'field.invoice_total' => 'Celkem k úhradě', 'field.supplier_ico' => 'IČO dodavatele', 'field.customer_ico' => 'IČO odběratele',
            'field.order_number' => 'Číslo objednávky', 'field.contract_number' => 'Číslo smlouvy', 'field.price' => 'Cena', 'field.valid_to' => 'Platnost do',
            'field.supplier' => 'Dodavatel', 'field.order_total' => 'Celkem',
            'rule.invoice' => 'Faktury (ukázka)', 'words.invoice' => "faktura\ndaňový doklad\ninvoice",
            'rule.order' => 'Objednávky (ukázka)', 'words.order' => "objednávka\npurchase order",
            'rule.contract' => 'Smlouvy (ukázka)', 'words.contract' => 'smlouva', 'filename.invoice' => 'faktura',
            'label.invoice_number' => 'Číslo faktury', 'label.variable_symbol' => 'Variabilní symbol', 'label.due_date' => 'Datum splatnosti',
            'label.invoice_total' => 'Celkem k úhradě', 'label.company_id' => 'IČO', 'label.supplier' => 'Dodavatel',
            'label.invoice_order' => "Číslo objednávky\nYour PO number", 'label.invoice_contract' => 'Dle smlouvy č.',
            'label.order_number' => "Objednávka č.\nPO Number", 'pattern.contract' => '(KS-\d{4}-\d{4})', 'label.framework' => 'Rámcová smlouva č.',
            'label.valid_to' => 'Platnost do',
            'number.order.1' => 'OBJ-2026-0001', 'number.order.2' => 'OBJ-2026-0002', 'number.order.missing' => 'OBJ-2026-0099',
            'number.invoice.1' => 'FV-2026-0001', 'number.invoice.2' => 'FV-2026-0002', 'number.invoice.3' => 'FV-2026-0003', 'number.contract' => 'KS-2026-0001',
            'doc.order' => 'Objednávka %s', 'doc.invoice.draft' => 'Faktura %s (koncept)', 'doc.invoice.waiting' => 'Faktura %s (ke schválení)',
            'doc.invoice.approved' => 'Faktura %s (schválená)', 'doc.contract.rejected' => 'Smlouva %s (zamítnutá)',
            'currency' => 'CZK', 'currency.other' => 'EUR',
            'comment.approved' => 'Schváleno (ukázka).', 'comment.rejected' => 'Chybí příloha s cenovou nabídkou (ukázka).',
            'supplier' => 'Ukázková dodávka s.r.o.', 'files' => 'examples/demo-files',
        ],
        'en' => [
            'user.accountant' => 'demo.accountant', 'user.accountant.name' => 'Accountant (demo)',
            'user.sales' => 'demo.sales', 'user.sales.name' => 'Salesperson (demo)',
            'user.manager' => 'demo.manager', 'user.manager.name' => 'Finance manager (demo)',
            'user.director' => 'demo.director', 'user.director.name' => 'Director (demo)',
            'role.clerk' => 'Clerk', 'role.clerk.description' => 'Processes invoices (demo)',
            'role.lead' => 'Manager', 'role.lead.description' => 'Invoices, purchase orders and contracts (demo)',
            'department.finance' => 'Finance', 'department.sales' => 'Sales', 'department.it' => 'IT',
            'level.manager' => 'Finance manager', 'level.director' => 'Director',
            'type.invoice' => 'Invoice', 'code.invoice' => 'invoice', 'group.invoice' => 'Invoices',
            'type.contract' => 'Contract', 'code.contract' => 'contract', 'group.contract' => 'Contracts',
            'type.order' => 'Purchase order', 'code.order' => 'purchase_order', 'group.order' => 'Purchase orders',
            'field.invoice_number' => 'Invoice number', 'field.variable_symbol' => 'Payment reference', 'field.due_date' => 'Due date',
            'field.invoice_total' => 'Total due', 'field.supplier_ico' => 'Supplier company ID', 'field.customer_ico' => 'Customer company ID',
            'field.order_number' => 'Purchase order number', 'field.contract_number' => 'Contract number', 'field.price' => 'Price', 'field.valid_to' => 'Valid until',
            'field.supplier' => 'Supplier', 'field.order_total' => 'Total',
            'rule.invoice' => 'Invoices (demo)', 'words.invoice' => "invoice\ncredit note",
            'rule.order' => 'Purchase orders (demo)', 'words.order' => 'purchase order',
            'rule.contract' => 'Contracts (demo)', 'words.contract' => "contract\nagreement", 'filename.invoice' => 'invoice',
            'label.invoice_number' => 'Invoice No.', 'label.variable_symbol' => 'Payment reference', 'label.due_date' => 'Due date',
            'label.invoice_total' => 'Total due', 'label.company_id' => 'Company ID', 'label.supplier' => 'Supplier',
            'label.invoice_order' => 'Your PO number', 'label.invoice_contract' => 'Under agreement No.',
            'label.order_number' => "Purchase Order No.\nPO Number", 'pattern.contract' => '(CT-\d{4}-\d{4})', 'label.framework' => 'Framework Agreement No.',
            'label.valid_to' => 'Valid until',
            'number.order.1' => 'PO-2026-0001', 'number.order.2' => 'PO-2026-0002', 'number.order.missing' => 'PO-2026-0099',
            'number.invoice.1' => 'INV-2026-0001', 'number.invoice.2' => 'INV-2026-0002', 'number.invoice.3' => 'INV-2026-0003', 'number.contract' => 'CT-2026-0001',
            'doc.order' => 'Purchase order %s', 'doc.invoice.draft' => 'Invoice %s (draft)', 'doc.invoice.waiting' => 'Invoice %s (awaiting approval)',
            'doc.invoice.approved' => 'Invoice %s (approved)', 'doc.contract.rejected' => 'Contract %s (rejected)',
            'currency' => 'EUR', 'currency.other' => 'USD',
            'comment.approved' => 'Approved (demo).', 'comment.rejected' => 'The price quote attachment is missing (demo).',
            'supplier' => 'Demo Supplies Ltd.', 'files' => 'examples/demo-files/en',
        ],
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

    public function defaultLocale(): string
    {
        return $this->settings->defaultLocale();
    }

    public static function dataLocale(string $locale): string
    {
        return $locale === 'cs' ? 'cs' : 'en';
    }

    public static function filesPath(string $locale): string
    {
        return self::TEXTS[self::dataLocale($locale)]['files'];
    }

    public function alreadySeeded(): bool
    {
        return DB::table('settings')->where('key', self::MARKER)->exists();
    }

    /**
     * Why the database is not suitable, or null when it is (only the first administrator). Without the administrator
     * the demo users would close the first setup and nobody could administer the instance.
     */
    public function refusal(): ?string
    {
        $users = User::query()->with('role')->get(['id', 'role_id']);

        return match (true) {
            Document::query()->exists() => 'documents',
            DocumentType::query()->exists() => 'document_types',
            $users->isEmpty() => 'no_administrator',
            $users->count() > 1 || $users->first()->isAdmin() !== true => 'users',
            default => null,
        };
    }

    /**
     * @return array<string, string> e-mail => password (shown once, stored only hashed)
     */
    public function seed(?string $locale = null): array
    {
        $t = self::TEXTS[self::dataLocale($locale ?? $this->defaultLocale())];

        return DB::transaction(function () use ($t) {
            $passwords = [];
            $users = [];
            $clerk = Role::query()->create(['name' => $t['role.clerk'], 'name_key' => Role::key($t['role.clerk']), 'description' => $t['role.clerk.description'], 'all_types' => false, 'can_process_inbox' => true]);
            $lead = Role::query()->create(['name' => $t['role.lead'], 'name_key' => Role::key($t['role.lead']), 'description' => $t['role.lead.description'], 'all_types' => false, 'can_process_inbox' => false]);
            $roles = ['accountant' => $clerk, 'manager' => $lead];
            foreach (['accountant', 'sales', 'manager', 'director'] as $who) {
                $password = PasswordPolicy::temporary();
                $user = $this->accounts->createDemoUser($t["user.$who.name"], $t["user.$who"].'@example.test', $password, $roles[$who] ?? null);
                $users[$who] = $user;
                $passwords[$user->email] = $password;
            }

            $finance = Department::create(['name' => $t['department.finance'], 'active' => true]);
            $sales = Department::create(['name' => $t['department.sales'], 'active' => true]);
            Department::create(['name' => $t['department.it'], 'active' => true]);

            $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
            $this->workflowsFor($request, $users, $finance, $sales, $t);

            $invoice = DocumentType::create(['name' => $t['type.invoice'], 'code' => $t['code.invoice'], 'version' => 1, 'active' => true]);
            $invoice->defineFields([
                ['key' => 'invoice_number', 'name' => $t['field.invoice_number'], 'data_type' => 'text', 'required' => true, 'options' => null],
                ['key' => 'variable_symbol', 'name' => $t['field.variable_symbol'], 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'due_date', 'name' => $t['field.due_date'], 'data_type' => 'date', 'required' => false, 'options' => null],
                ['key' => 'amount_total', 'name' => $t['field.invoice_total'], 'data_type' => 'amount', 'required' => true, 'options' => null],
                ['key' => 'supplier_ico', 'name' => $t['field.supplier_ico'], 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'customer_ico', 'name' => $t['field.customer_ico'], 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'order_number', 'name' => $t['field.order_number'], 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'contract_number', 'name' => $t['field.contract_number'], 'data_type' => 'text', 'required' => false, 'options' => null],
            ]);
            $contract = DocumentType::create(['name' => $t['type.contract'], 'code' => $t['code.contract'], 'version' => 1, 'active' => true]);
            $contract->defineFields([
                ['key' => 'contract_number', 'name' => $t['field.contract_number'], 'data_type' => 'text', 'required' => true, 'options' => null],
                ['key' => 'price', 'name' => $t['field.price'], 'data_type' => 'amount', 'required' => false, 'options' => null],
                ['key' => 'valid_to', 'name' => $t['field.valid_to'], 'data_type' => 'date', 'required' => false, 'options' => null],
            ]);

            $order = DocumentType::create(['name' => $t['type.order'], 'code' => $t['code.order'], 'version' => 1, 'active' => true]);
            $order->defineFields([
                ['key' => 'order_number', 'name' => $t['field.order_number'], 'data_type' => 'text', 'required' => true, 'options' => null],
                ['key' => 'supplier', 'name' => $t['field.supplier'], 'data_type' => 'text', 'required' => false, 'options' => null],
                ['key' => 'amount_total', 'name' => $t['field.order_total'], 'data_type' => 'amount', 'required' => false, 'options' => null],
            ]);
            foreach ([[$t['group.invoice'], $invoice], [$t['group.contract'], $contract], [$t['group.order'], $order]] as [$groupName, $type]) {
                $group = DocumentGroup::query()->create(['name' => $groupName, 'name_key' => Role::key($groupName), 'sort_order' => DocumentGroup::query()->count() + 1]);
                $type->forceFill(['group_id' => $group->id])->save();
            }
            $clerk->documentTypes()->sync([$invoice->id]);
            $lead->documentTypes()->sync([$invoice->id, $order->id, $contract->id]);

            $this->rules($invoice, $contract, $order, $finance, $sales, $t);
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
            $this->documentsInStates($request, $users, $invoice, $contract, $order, $finance, $sales, $t);
            $this->links->refreshMany(documentIds: array_values(array_map('intval', Document::query()->orderBy('id')->pluck('id')->all())));
            $this->counterparties->nameByIdentifier(CompanyIdentifiers::COMPANY, self::SUPPLIER_ICO, $t['supplier']);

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
     * @param  array<string, string>  $t
     */
    private function workflowsFor(Request $request, array $users, Department $finance, Department $sales, array $t): void
    {
        $request->setUserResolver(fn () => $users['manager']);
        $this->workflows->replace($request, $finance, [
            ['level_order' => 1, 'name' => $t['level.manager'], 'approvers' => [$users['manager']->id]],
            ['level_order' => 2, 'name' => $t['level.director'], 'approvers' => [$users['director']->id]],
        ]);
        $this->workflows->replace($request, $sales, [
            ['level_order' => 1, 'name' => $t['level.director'], 'approvers' => [$users['director']->id]],
        ]);
    }

    /**
     * @param  array<string, string>  $t
     */
    private function rules(DocumentType $invoice, DocumentType $contract, DocumentType $order, Department $finance, Department $sales, array $t): void
    {
        foreach ([
            [$t['rule.invoice'], 10, $invoice, $finance, [['text', 'contains_any', $t['words.invoice']]]],
            [$t['rule.order'], 15, $order, $sales, [['text', 'contains_any', $t['words.order']]]],
            [$t['rule.contract'], 20, $contract, $sales, [['text', 'contains_any', $t['words.contract']], ['filename', 'contains_any', $t['filename.invoice'], true]]],
        ] as [$name, $priority, $type, $department, $conditions]) {
            $rule = (new ClassificationRule)->forceFill(['name' => $name, 'priority' => $priority, 'enabled' => true, 'document_type_id' => $type->id, 'department_id' => $department->id]);
            $rule->save();
            foreach ($conditions as $position => $condition) {
                (new ClassificationRuleCondition)->forceFill(['classification_rule_id' => $rule->id, 'position' => $position + 1, 'source' => $condition[0], 'operator' => $condition[1], 'value' => $condition[2], 'negate' => $condition[3] ?? false])->save();
            }
        }

        foreach ([
            [$invoice, 'invoice_number', ['method' => 'anchor', 'labels' => [$t['label.invoice_number']], 'read' => 'token']],
            [$invoice, 'variable_symbol', ['method' => 'anchor', 'labels' => [$t['label.variable_symbol']], 'read' => 'token']],
            [$invoice, 'due_date', ['method' => 'anchor', 'labels' => [$t['label.due_date']], 'read' => 'line']],
            [$invoice, 'amount_total', ['method' => 'anchor', 'labels' => [$t['label.invoice_total']], 'read' => 'line']],
            // occurrence and scope: the first IČO after "Dodavatel" is the supplier's, the second IČO is the customer's
            [$invoice, 'supplier_ico', ['method' => 'anchor', 'labels' => [$t['label.company_id']], 'read' => 'token', 'scope_after' => [$t['label.supplier']]]],
            [$invoice, 'customer_ico', ['method' => 'anchor', 'labels' => [$t['label.company_id']], 'read' => 'token', 'occurrence' => 2]],
            [$invoice, 'order_number', ['method' => 'anchor', 'labels' => explode("\n", $t['label.invoice_order']), 'read' => 'token']],
            [$invoice, 'contract_number', ['method' => 'anchor', 'labels' => [$t['label.invoice_contract']], 'read' => 'token']],
            [$order, 'order_number', ['method' => 'anchor', 'labels' => explode("\n", $t['label.order_number']), 'read' => 'token']],
            [$contract, 'contract_number', ['method' => 'regex', 'pattern' => $t['pattern.contract']]],
            [$contract, 'contract_number', ['method' => 'anchor', 'labels' => [$t['label.framework']], 'read' => 'token', 'priority' => 2]],
            [$contract, 'valid_to', ['method' => 'anchor', 'labels' => [$t['label.valid_to']], 'read' => 'line']],
        ] as [$type, $key, $definition]) {
            (new FieldExtractionRule)->forceFill(['document_type_id' => $type->id, 'field_key' => $key, 'priority' => 1, 'occurrence' => 1, ...$definition])->save();
        }
    }

    /**
     * @param  array<string, User>  $users
     * @param  array<string, string>  $t
     */
    private function documentsInStates(Request $request, array $users, DocumentType $invoice, DocumentType $contract, DocumentType $order, Department $finance, Department $sales, array $t): void
    {
        $as = function (User $user) use ($request): Request {
            $request->setUserResolver(fn () => $user);

            return $request;
        };
        $accountant = $users['accountant'];
        $seller = $users['sales'];

        foreach ([[$t['number.order.1'], 1210], [$t['number.order.2'], 24200]] as [$number, $total]) {
            $this->documents->create($as($seller), $seller, $order, $sales->id, sprintf($t['doc.order'], $number), [
                'order_number' => $number, 'supplier' => $t['supplier'], 'amount_total' => ['value' => $total, 'currency' => $t['currency']],
            ]);
        }

        $this->documents->create($as($accountant), $accountant, $invoice, $finance->id, sprintf($t['doc.invoice.draft'], $t['number.invoice.1']), [
            'invoice_number' => $t['number.invoice.1'], 'due_date' => '2026-11-15', 'amount_total' => ['value' => 1210, 'currency' => $t['currency']], 'order_number' => $t['number.order.1'],
            'supplier_ico' => self::SUPPLIER_ICO, 'customer_ico' => self::OUR_COMPANY_ICO,
        ]);

        $waiting = $this->documents->create($as($accountant), $accountant, $invoice, $finance->id, sprintf($t['doc.invoice.waiting'], $t['number.invoice.2']), [
            'invoice_number' => $t['number.invoice.2'], 'variable_symbol' => '20260002', 'amount_total' => ['value' => 24200, 'currency' => $t['currency']],
            'order_number' => $t['number.order.2'], 'contract_number' => $t['number.contract'], 'supplier_ico' => self::SUPPLIER_ICO, 'customer_ico' => self::OUR_COMPANY_ICO,
        ]);
        $this->approvals->submit($as($accountant), $waiting, $accountant);

        $approved = $this->documents->create($as($accountant), $accountant, $invoice, $finance->id, sprintf($t['doc.invoice.approved'], $t['number.invoice.3']), [
            'invoice_number' => $t['number.invoice.3'], 'amount_total' => ['value' => 3630, 'currency' => $t['currency.other']], 'order_number' => $t['number.order.missing'],
            'supplier_ico' => self::SUPPLIER_ICO, 'customer_ico' => self::OUR_COMPANY_ICO,
        ]);
        $this->approvals->submit($as($accountant), $approved, $accountant);
        $this->decide($as($users['manager']), $approved, $users['manager'], true, null);
        $this->decide($as($users['director']), $approved, $users['director'], true, $t['comment.approved']);

        $rejected = $this->documents->create($as($seller), $seller, $contract, $sales->id, sprintf($t['doc.contract.rejected'], $t['number.contract']), [
            'contract_number' => $t['number.contract'], 'price' => ['value' => 150000, 'currency' => $t['currency']], 'valid_to' => '2027-12-31',
        ]);
        $this->approvals->submit($as($seller), $rejected, $seller);
        $this->decide($as($users['director']), $rejected, $users['director'], false, $t['comment.rejected']);
    }

    private function decide(Request $request, Document $document, User $user, bool $approve, ?string $comment): void
    {
        $step = ApprovalStep::query()->whereHas('instance', fn ($q) => $q->where('document_id', $document->id))->where('status', ApprovalStepStatus::Active->value)->firstOrFail();
        $this->approvals->decide($request, $document, $step->id, $user, $approve, $comment);
    }
}
