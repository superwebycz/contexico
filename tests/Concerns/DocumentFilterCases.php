<?php

namespace Tests\Concerns;

use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;

/**
 * The verification set of milestone 26 as BuildsDocumentFilterCases::buildDocumentFilterCases() creates it: the users,
 * the role of invoices, the types with the versions of the invoice, the groups, the business partners in every state,
 * the deactivated type and department, the inactive currency and the documents by their case name.
 */
final readonly class DocumentFilterCases
{
    /**
     * The currency the set deactivates (restored when the test ends).
     */
    public const INACTIVE_CURRENCY = 'GBP';

    /**
     * The own number of the document own-current, a document number in a searched text.
     */
    public const OWN_NUMBER = 'FV-2026-0042';

    /**
     * An id no type, group or business partner of the set has.
     */
    public const MISSING_ID = 999999;

    /**
     * The name of the business partner hidden from the role.
     */
    public const HIDDEN_COUNTERPARTY_NAME = 'Skrytý Partner s.r.o.';

    /**
     * The name of the business partner without documents merged into the hidden one.
     */
    public const MERGED_INTO_HIDDEN_NAME = 'Pohlcený Partner a.s.';

    /**
     * The identifiers of the business partners of the set: visible, hidden, merged into the visible one and deleted.
     */
    public const COUNTERPARTY_IDENTIFIERS = ['41862739', '52714069', '47290615', '63195728'];

    /**
     * @param  array<string, Document>  $documents
     */
    public function __construct(
        public User $admin,
        public User $accountant,
        public User $colleague,
        public Role $invoiceRole,
        public Department $department,
        public Department $closedDepartment,
        public DocumentType $invoice,
        public DocumentType $contract,
        public DocumentType $order,
        public DocumentType $archive,
        public DocumentGroup $oneTypeGroup,
        public DocumentGroup $twoTypeGroup,
        public int $deletedGroupId,
        public int $visibleCounterparty,
        public int $hiddenCounterparty,
        public int $deletedCounterparty,
        public int $mergedCounterparty,
        public int $mergedIntoHiddenCounterparty,
        public array $documents,
    ) {}

    /**
     * The id of a document of the set by its case name.
     */
    public function id(string $case): int
    {
        return $this->documents[$case]->id;
    }

    /**
     * The case name of every document of the set by its id.
     *
     * @return array<int, string>
     */
    public function names(): array
    {
        $names = [];
        foreach ($this->documents as $case => $document) {
            $names[$document->id] = $case;
        }

        return $names;
    }

    /**
     * The case names of the documents with the ids in their order, separated by spaces (#id for one outside the set).
     *
     * @param  array<array-key, mixed>  $ids
     */
    public function caseNames(array $ids): string
    {
        $names = $this->names();

        return implode(' ', array_map(fn (mixed $id) => $names[(int) $id] ?? '#'.(int) $id, $ids));
    }

    /**
     * Every user of the set by its role in the cases.
     *
     * @return array<string, User>
     */
    public function users(): array
    {
        return ['admin' => $this->admin, 'role' => $this->accountant];
    }
}
