<?php

namespace App\Http\Controllers\Api;

use App\Documents\DocumentAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DocumentGroupRequest;
use App\Http\Requests\Api\ReorderDocumentGroupsRequest;
use App\Http\Resources\DocumentGroupResource;
use App\Models\DocumentGroup;
use App\Models\DocumentType;
use App\Models\User;
use App\Roles\DocumentGroups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Groups of documents in the menu (milestone 14), administrator only. Deleting a group keeps its types, they
 * only leave the group.
 */
class DocumentGroupController extends Controller
{
    public function __construct(private readonly DocumentGroups $groups) {}

    public function index(): AnonymousResourceCollection
    {
        return DocumentGroupResource::collection(DocumentGroup::query()->orderBy('sort_order')->orderBy('id')->get());
    }

    /**
     * A group of the menu for its screen: only the types the user's role allows; a group without such a type
     * answers like a missing one.
     */
    public function show(Request $request, DocumentGroup $documentGroup, DocumentAccess $access): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $types = $documentGroup->types()->orderBy('name')->get(['id', 'name', 'active'])->filter(fn (DocumentType $type) => $access->allowsType($user, $type->id));
        abort_if($types->isEmpty(), 404);

        return response()->json(['data' => [
            'id' => $documentGroup->id,
            'name' => $documentGroup->name,
            'document_types' => $types->map(fn (DocumentType $type) => ['id' => $type->id, 'name' => $type->name, 'active' => $type->active])->values()->all(),
        ]]);
    }

    public function store(DocumentGroupRequest $request): JsonResponse
    {
        return (new DocumentGroupResource($this->groups->create($request, (string) $request->validated('name'))))->response()->setStatusCode(201);
    }

    public function update(DocumentGroupRequest $request, DocumentGroup $documentGroup): DocumentGroupResource
    {
        return new DocumentGroupResource($this->groups->rename($request, $documentGroup, (string) $request->validated('name')));
    }

    public function destroy(Request $request, DocumentGroup $documentGroup): Response
    {
        $this->groups->delete($request, $documentGroup);

        return response()->noContent();
    }

    public function reorder(ReorderDocumentGroupsRequest $request): AnonymousResourceCollection
    {
        $this->groups->reorder($request, $request->ids());

        return $this->index();
    }
}
