<?php

namespace App\Documents;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\FieldType;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\DocumentTypeLinking;
use App\Models\DocumentTypeLinkTarget;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The Propojení settings of document types (milestone 18, part C): reading and saving them (administrator only,
 * audited with the old and new values, never a new type version) and the recommendation for types recognised as an
 * invoice, an order or a contract by their name or code, Czech or English. Types are the user's data: nothing is
 * saved without the administrator; a target type is proposed only when exactly one type fits.
 */
class LinkingSettings
{
    public const KINDS = ['invoice', 'order', 'contract'];

    private const WORDS = [
        'invoice' => ['faktur', 'invoice', 'dobropis', 'credit note'],
        'order' => ['objedn', 'order', 'purchase'],
        'contract' => ['smlouv', 'contract', 'agreement'],
    ];

    private const OWN_LABELS = [
        'invoice' => ['Číslo faktury', 'Faktura č.', 'Faktura číslo', 'Daňový doklad č.', 'Opravný daňový doklad č.', 'Invoice No.', 'Invoice number', 'Credit note No.'],
        'order' => ['Objednávka č.', 'Číslo objednávky', 'Purchase Order No.', 'PO Number', 'Purchase Order', 'Order No.', 'Order number'],
        'contract' => ['Číslo smlouvy', 'Smlouva č.', 'Smlouva o dílo č.', 'Contract No.', 'Contract number', 'Agreement No.'],
    ];

    private const CITED_LABELS = [
        'invoice' => [
            'order' => ['Číslo objednávky', 'Vaše objednávka č.', 'Objednávka č.', 'objednávky č.', 'Your PO number', 'Your PO', 'PO number', 'Purchase Order No.', 'Order No.', 'Order number'],
            'contract' => ['Číslo smlouvy', 'smlouvy č.', 'ke smlouvě č.', 'Smlouva č.', 'Contract No.', 'Contract number', 'Agreement No.'],
            'invoice' => ['k dokladu č.', 'k faktuře č.', 'Oprava faktury č.', 'Původní doklad č.', 'Původní daňový doklad č.', 'Credit note for invoice', 'Credit against invoice', 'Original invoice No.'],
        ],
        'order' => [
            'contract' => ['smlouvy č.', 'ke smlouvě č.', 'Smlouva č.', 'Contract No.', 'Agreement No.'],
        ],
        'contract' => [
            'contract' => ['ke smlouvě č.', 'navazuje na smlouvu č.', 'Amendment to contract No.', 'Amendment to agreement No.'],
        ],
    ];

    private const SEARCH_WORDS = [
        'invoice' => ['faktura', 'faktury', 'faktuře', 'fakturu', 'fakturou', 'faktur', 'dobropis', 'dobropisu', 'invoice', 'invoices', 'credit note'],
        'order' => ['objednávka', 'objednávky', 'objednávce', 'objednávku', 'objednávkou', 'objednávek', 'order', 'orders', 'purchase order', 'PO'],
        'contract' => ['smlouva', 'smlouvy', 'smlouvě', 'smlouvu', 'smlouvou', 'smluv', 'contract', 'contracts', 'agreement', 'agreements'],
    ];

    /**
     * Fields that hold a number of a kind (key or name without diacritics).
     */
    private const NUMBER_FIELDS = [
        'invoice' => ['invoice_number', 'cislo faktury', 'invoice number', 'cislo dokladu'],
        'order' => ['order_number', 'cislo objednavky', 'po number', 'order number'],
        'contract' => ['contract_number', 'cislo smlouvy', 'contract number', 'parent_contract', 'navazuje na smlouvu'],
    ];

    public function __construct(private readonly AuditLog $audit, private readonly DocumentLinks $links) {}

    /**
     * @return array{own_fields: list<string>, own_labels: list<string>, own_from_name: bool, search_words: list<string>, targets: list<array{target_type_id: int, fields: list<string>, labels: list<string>}>}|null
     */
    public function present(DocumentType $type): ?array
    {
        $settings = DocumentTypeLinking::query()->with('targets')->find($type->id);

        return $settings === null ? null : self::shape($settings);
    }

    /**
     * Saves (or with null removes) the settings of the type; audited only when they change. Existing documents are not
     * recomputed here: that is an explicit action (recompute); those of a type that stops taking part in linking lose
     * their identifiers at once.
     *
     * @param  array{own_fields?: list<string>, own_labels?: list<string>, own_from_name?: bool, search_words?: list<string>, targets?: list<array{target_type_id: int, fields?: list<string>, labels?: list<string>}>}|null  $linking
     */
    public function save(Request $request, DocumentType $type, ?array $linking): void
    {
        DB::transaction(function () use ($request, $type, $linking) {
            $before = $this->present($type);
            $participating = $this->links->participatingTypes();
            $hadSettings = DocumentTypeLinking::query()->whereKey($type->id)->exists();
            $targetsBefore = array_values(array_map('intval', DocumentTypeLinkTarget::query()->distinct()->pluck('target_type_id')->all()));
            if ($linking === null) {
                DocumentTypeLinking::query()->whereKey($type->id)->delete();
                DocumentTypeLinkTarget::query()->where('document_type_id', $type->id)->delete();
            } else {
                DocumentTypeLinking::query()->updateOrCreate(['document_type_id' => $type->id], [
                    'own_fields' => array_values($linking['own_fields'] ?? []),
                    'own_labels' => self::clean($linking['own_labels'] ?? []),
                    'own_from_name' => (bool) ($linking['own_from_name'] ?? false),
                    'search_words' => self::clean($linking['search_words'] ?? []),
                ]);
                DocumentTypeLinkTarget::query()->where('document_type_id', $type->id)->delete();
                foreach ($linking['targets'] ?? [] as $target) {
                    DocumentTypeLinkTarget::query()->create([
                        'document_type_id' => $type->id,
                        'target_type_id' => (int) $target['target_type_id'],
                        'fields' => array_values($target['fields'] ?? []),
                        'labels' => self::clean($target['labels'] ?? []),
                    ]);
                }
            }
            $after = $this->present($type);
            $this->links->forgetSettings();

            $switchSelf = $linking !== null && ! $hadSettings && ! $request->has('counterparties') && ! (bool) DocumentType::query()->whereKey($type->id)->value('counterparties');
            if ($before !== $after) {
                $this->links->forgetRefreshed($type->id, $participating);
                $changes = ['linking' => ['from' => $before, 'to' => $after], ...($switchSelf ? ['counterparties' => ['from' => false, 'to' => true]] : [])];
                $this->audit->recordDocumentType($request, AuditEventType::DocumentTypeUpdated, $type, ['name' => $type->name, 'changes' => $changes]);
            }
            if ($switchSelf) {
                $this->switchOn($request, $type->id, $participating, false);
            }
            foreach ($linking['targets'] ?? [] as $target) {
                $targetId = (int) $target['target_type_id'];
                if ($targetId !== $type->id && ! in_array($targetId, $targetsBefore, true)) {
                    $this->switchOn($request, $targetId, $participating);
                }
            }
        }, 3);
    }

    /**
     * Switches Protistrany on for a type that gets its first Propojení or first becomes a target of the Propojení of
     * another type (milestone 22, part A4, the rule of the migration for new types); audited like the switch in the
     * form (the type of the saved Propojení in the same event as its settings), the documents through
     * DocumentLinks::forgetRefreshed. A type already switched on stays as it is.
     *
     * @param  list<int>  $participating
     */
    private function switchOn(Request $request, int $typeId, array $participating, bool $audited = true): void
    {
        $target = DocumentType::query()->lockForUpdate()->find($typeId);
        if ($target === null || (bool) $target->counterparties) {
            return;
        }
        $target->counterparties = true;
        $target->save();
        if ($audited) {
            $this->audit->recordDocumentType($request, AuditEventType::DocumentTypeUpdated, $target, ['name' => $target->name, 'changes' => ['counterparties' => ['from' => false, 'to' => true]]]);
        }
        $this->links->forgetRefreshed($typeId, $participating, false);
    }

    /**
     * invoice, order or contract by words in the name or code (any case, without diacritics), or null.
     */
    public static function kind(string $name, string $code = ''): ?string
    {
        $text = ' '.Str::lower(Str::ascii($name.' '.str_replace('_', ' ', $code))).' ';
        foreach (self::WORDS as $kind => $words) {
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    return $kind;
                }
            }
        }

        return null;
    }

    /**
     * The recommended settings of a recognised type, or null. Each target names the kind it cites; target_type_id
     * only when exactly one active type of that kind exists, otherwise choices lists them.
     *
     * @param  Collection<int, DocumentType>|null  $types  the active types (loaded once for many recommendations)
     * @return array{kind: string, own_fields: list<string>, own_labels: list<string>, own_from_name: bool, search_words: list<string>, targets: list<array{kind: string, target_type_id: int|null, choices: list<array{id: int, name: string}>, fields: list<string>, labels: list<string>}>}|null
     */
    public function recommend(DocumentType $type, ?Collection $types = null): ?array
    {
        $kind = self::kind($type->name, $type->code);
        if ($kind === null) {
            return null;
        }

        $types ??= DocumentType::query()->where('active', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'code']);
        $fields = $type->fieldsAtVersion($type->version)->get();
        $targets = [];
        foreach (self::CITED_LABELS[$kind] as $targetKind => $labels) {
            $choices = array_values($types->filter(fn (DocumentType $candidate) => self::kind($candidate->name, $candidate->code) === $targetKind)
                ->map(fn (DocumentType $candidate) => ['id' => $candidate->id, 'name' => $candidate->name])->all());
            $targets[] = [
                'kind' => $targetKind,
                'target_type_id' => count($choices) === 1 ? $choices[0]['id'] : null,
                'choices' => $choices,
                'fields' => $targetKind === $kind ? self::fields($fields, $kind, cited: true) : self::fields($fields, $targetKind),
                'labels' => $labels,
            ];
        }

        return [
            'kind' => $kind,
            'own_fields' => self::fields($fields, $kind),
            'own_labels' => self::OWN_LABELS[$kind],
            'own_from_name' => true,
            'search_words' => self::SEARCH_WORDS[$kind],
            'targets' => $targets,
        ];
    }

    /**
     * The recommendation in the shape of saved settings: only targets with a single type.
     *
     * @param  array{own_fields: list<string>, own_labels: list<string>, own_from_name: bool, search_words: list<string>, targets: list<array{kind: string, target_type_id: int|null, choices: list<array{id: int, name: string}>, fields: list<string>, labels: list<string>}>}  $recommendation
     * @return array{own_fields: list<string>, own_labels: list<string>, own_from_name: bool, search_words: list<string>, targets: list<array{target_type_id: int, fields: list<string>, labels: list<string>}>}
     */
    public static function asSettings(array $recommendation): array
    {
        $targets = [];
        foreach ($recommendation['targets'] as $target) {
            if ($target['target_type_id'] !== null) {
                $targets[] = ['target_type_id' => $target['target_type_id'], 'fields' => $target['fields'], 'labels' => $target['labels']];
            }
        }

        return ['own_fields' => $recommendation['own_fields'], 'own_labels' => $recommendation['own_labels'], 'own_from_name' => $recommendation['own_from_name'], 'search_words' => $recommendation['search_words'], 'targets' => $targets];
    }

    /**
     * @return array{own_fields: list<string>, own_labels: list<string>, own_from_name: bool, search_words: list<string>, targets: list<array{target_type_id: int, fields: list<string>, labels: list<string>}>}
     */
    private static function shape(DocumentTypeLinking $settings): array
    {
        return [
            'own_fields' => array_values($settings->own_fields),
            'own_labels' => array_values($settings->own_labels),
            'own_from_name' => $settings->own_from_name,
            'search_words' => array_values($settings->search_words),
            'targets' => array_values($settings->targets->map(fn (DocumentTypeLinkTarget $target) => ['target_type_id' => $target->target_type_id, 'fields' => array_values($target->fields), 'labels' => array_values($target->labels)])->all()),
        ];
    }

    /**
     * Text and number fields of the type that hold a number of the kind; for a type citing its own kind only the
     * fields that point elsewhere (parent_contract), never its own number.
     *
     * @param  Collection<int, DocumentTypeField>  $fields
     * @return list<string>
     */
    private static function fields(Collection $fields, string $kind, bool $cited = false): array
    {
        $found = [];
        foreach ($fields as $field) {
            $type = $field->data_type instanceof FieldType ? $field->data_type->value : (string) $field->data_type;
            if (! in_array($type, [FieldType::Text->value, FieldType::Number->value], true)) {
                continue;
            }
            $name = Str::lower(Str::ascii($field->name));
            $matches = in_array($field->key, self::NUMBER_FIELDS[$kind], true) || in_array($name, self::NUMBER_FIELDS[$kind], true);
            $pointsElsewhere = in_array($field->key, ['parent_contract'], true) || str_contains($name, 'navazuje');
            if ($matches && $cited === $pointsElsewhere) {
                $found[] = $field->key;
            }
        }

        return $found;
    }

    /**
     * @param  array<int, string>  $values
     * @return list<string>
     */
    private static function clean(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(fn (string $value) => trim((string) preg_replace('/\s+/u', ' ', $value)), $values), fn (string $value) => $value !== '')));
    }
}
