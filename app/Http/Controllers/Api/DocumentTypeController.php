<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Documents\CompanyIdentifiers;
use App\Documents\DocumentLinks;
use App\Documents\LinkingSettings;
use App\Enums\AuditEventType;
use App\Enums\FieldType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ActiveFilterRequest;
use App\Http\Requests\Api\DocumentTypeRequest;
use App\Http\Requests\Api\ShowDocumentTypeRequest;
use App\Http\Resources\DocumentTypeResource;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class DocumentTypeController extends Controller
{
    public function __construct(private readonly AuditLog $audit, private readonly LinkingSettings $linking, private readonly DocumentLinks $links) {}

    public function index(ActiveFilterRequest $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $allowed = $user instanceof User ? $user->role->typeIds() : [];
        $active = $request->activeFilter();

        return DocumentTypeResource::collection(
            DocumentType::query()->with('group:id,name')->when($active !== null, fn ($query) => $query->where('active', $active))
                ->when($allowed !== null, fn ($query) => $query->whereIn('id', $allowed ?? []))->orderBy('name')->orderBy('id')->get(),
        );
    }

    public function store(DocumentTypeRequest $request): JsonResponse
    {
        $type = DB::transaction(function () use ($request) {
            $type = DocumentType::create([
                'name' => $request->validated('name'),
                'code' => $request->validated('code'),
                'active' => $request->boolean('active', true),
                'group_id' => $request->validated('group_id'),
                'color' => $request->has('color') ? $request->integer('color') : null,
                'icon' => $request->has('icon') ? (string) $request->validated('icon') : null,
                'counterparties' => $request->has('counterparties') ? $request->boolean('counterparties') : $this->identifierField($request->fieldDefinitions() ?? []),
                'version' => 1,
            ]);
            $type->defineFields($request->fieldDefinitions() ?? []);
            if ($request->has('linking')) {
                $this->linking->save($request, $type, $request->linking());
            }

            return $type->refresh();
        }, 3);

        return $this->withLinking(new DocumentTypeResource($type->loadFieldsAtVersion($type->version)), $type)->response()->setStatusCode(201);
    }

    public function show(ShowDocumentTypeRequest $request, DocumentType $documentType): DocumentTypeResource
    {
        $version = $request->filled('version') ? $request->integer('version') : $documentType->version;

        abort_if($version > $documentType->version, 404);
        $resource = new DocumentTypeResource($documentType->loadFieldsAtVersion($version), $version);
        $user = $request->user();

        return $user instanceof User && $user->isAdmin() ? $this->withLinking($resource, $documentType) : $resource;
    }

    public function update(DocumentTypeRequest $request, DocumentType $documentType): DocumentTypeResource
    {
        $type = DB::transaction(function () use ($request, $documentType) {
            $type = DocumentType::query()->lockForUpdate()->findOrFail($documentType->id);
            $participatingBefore = $this->links->participatingTypes();
            $counterpartiesBefore = (bool) $type->counterparties;
            $before = ['name' => $type->name, 'active' => $type->active, 'group' => $type->group?->name, 'color' => $type->color, 'icon' => $type->icon, 'counterparties' => $counterpartiesBefore];
            $type->name = $request->validated('name');

            if ($request->has('active')) {
                $type->active = $request->boolean('active');
            }
            if ($request->has('group_id')) {
                $type->group_id = $request->validated('group_id');
                $type->unsetRelation('group');
            }
            if ($request->has('color')) {
                $type->color = $request->integer('color');
            }
            if ($request->has('icon')) {
                $type->icon = (string) $request->validated('icon');
            }
            if ($request->has('counterparties')) {
                $type->counterparties = $request->boolean('counterparties');
            }

            $type->save();

            $after = ['name' => $type->name, 'active' => $type->active, 'group' => $type->group?->name, 'color' => $type->color, 'icon' => $type->icon, 'counterparties' => (bool) $type->counterparties];
            $changes = [];
            foreach ($before as $field => $value) {
                if ($value !== $after[$field]) {
                    $changes[$field] = ['from' => $value, 'to' => $after[$field]];
                }
            }
            if ($changes !== []) {
                $this->audit->recordDocumentType($request, AuditEventType::DocumentTypeUpdated, $type, ['name' => $type->name, 'changes' => $changes]);
            }

            $definitions = $request->fieldDefinitions();
            if ($definitions !== null) {
                $type->replaceFields($definitions);
            }
            if ($request->has('linking')) {
                $this->linking->save($request, $type, $request->linking());
            }
            if ($counterpartiesBefore !== (bool) $type->counterparties) {
                $this->links->forgetRefreshed($type->id, $participatingBefore, $counterpartiesBefore);
            }

            return $type->refresh();
        }, 3);

        return $this->withLinking(new DocumentTypeResource($type->loadFieldsAtVersion($type->version)), $type);
    }

    /**
     * Whether the definitions hold a text field the reader takes as an identifier field (IČO, DIČ, VAT and the
     * labels of milestone 22, part A1): the default of the switch Protistrany of a new type (milestone 22, part A4).
     *
     * @param  list<array{key: string, name: string, data_type: string}>  $definitions
     */
    private function identifierField(array $definitions): bool
    {
        foreach ($definitions as $field) {
            if ($field['data_type'] === FieldType::Text->value && CompanyIdentifiers::fieldKinds($field['key'], $field['name']) !== []) {
                return true;
            }
        }

        return false;
    }

    private function withLinking(DocumentTypeResource $resource, DocumentType $type): DocumentTypeResource
    {
        $settings = $this->linking->present($type);

        return $resource->withLinking($settings, $this->linking->recommend($type), $this->links->countOfType($type->id));
    }

    public function deactivate(DocumentType $documentType): DocumentTypeResource
    {
        $documentType->update(['active' => false]);

        return new DocumentTypeResource($documentType);
    }
}
