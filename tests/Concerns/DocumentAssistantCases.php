<?php

namespace Tests\Concerns;

use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentType;
use App\Models\User;

/**
 * The verification set of milestone 25 as BuildsDocumentAssistantCases::buildDocumentAssistantCases() creates it: the
 * users, departments, types, documents and attachments by name, with the exclusion settings as the AI module stores
 * them and the sentences a later citation test quotes.
 */
final readonly class DocumentAssistantCases
{
    /**
     * The recognizable sentence in the middle of the long contract.
     */
    public const TERMINATION_SENTENCE = 'Výpovědní lhůta činí sedm měsíců.';

    /**
     * The default "Nejvýše znaků textu pro model" of the AI module (max_input_chars).
     */
    public const TEXT_LIMIT = 12000;

    /**
     * The share of the limit the module keeps from the start of a longer text (the rest comes from its end).
     */
    public const HEAD_SHARE = 0.75;

    /**
     * Setting "Nenavrhovat pro oddělení" as stored: other case, extra spaces, comma separated.
     */
    public const EXCLUDE_DEPARTMENTS = '  PRÁVNÍ   oddělení , Jiné';

    /**
     * Setting "Nenavrhovat pro typy dokumentů" as stored: type codes in other case, comma separated.
     */
    public const EXCLUDE_TYPES = ' INTERNI_SMERNICE ,  cenik ';

    public const INVOICE_QUOTE = 'Celkem k úhradě: 48 400 Kč';

    public const DELIVERY_QUOTE = 'Zboží převzato bez výhrad.';

    /**
     * Only in the text of the removed attachment of the invoice.
     */
    public const REMOVED_QUOTE = 'Celkem k úhradě: 51 900 Kč';

    public function __construct(
        public User $admin,
        public User $author,
        public User $viewer,
        public User $approver,
        public User $outsider,
        public Department $department,
        public Department $excludedDepartment,
        public Department $nearMissDepartment,
        public DocumentType $invoiceType,
        public DocumentType $contractType,
        public DocumentType $excludedType,
        public DocumentType $nearMissType,
        public DocumentType $hiddenType,
        public Document $twoAttachments,
        public DocumentFile $invoiceFile,
        public DocumentFile $deliveryNoteFile,
        public DocumentFile $removedFile,
        public Document $longContract,
        public DocumentFile $longContractFile,
        public Document $withoutText,
        public DocumentFile $unreadableFile,
        public Document $pendingText,
        public DocumentFile $pendingFile,
        public Document $inApproval,
        public Document $approved,
        public Document $excludedByDepartment,
        public Document $excludedByType,
        public Document $nearMiss,
        public Document $hidden,
    ) {}

    /**
     * Every document of the set by its case name.
     *
     * @return array<string, Document>
     */
    public function documents(): array
    {
        return [
            'twoAttachments' => $this->twoAttachments,
            'longContract' => $this->longContract,
            'withoutText' => $this->withoutText,
            'pendingText' => $this->pendingText,
            'inApproval' => $this->inApproval,
            'approved' => $this->approved,
            'excludedByDepartment' => $this->excludedByDepartment,
            'excludedByType' => $this->excludedByType,
            'nearMiss' => $this->nearMiss,
            'hidden' => $this->hidden,
        ];
    }

    /**
     * Every user of the set by its role in the cases.
     *
     * @return array<string, User>
     */
    public function users(): array
    {
        return [
            'admin' => $this->admin,
            'author' => $this->author,
            'viewer' => $this->viewer,
            'approver' => $this->approver,
            'outsider' => $this->outsider,
        ];
    }
}
