<?php

namespace App\Roles;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\DocumentGroup;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Groups of documents in the menu (milestone 14): administration (audited) and the groups a role or a user
 * sees — those with at least one type the role allows, in the order of sort_order.
 */
class DocumentGroups
{
    public function __construct(private readonly AuditLog $audit) {}

    public function create(Request $request, string $name): DocumentGroup
    {
        return DB::transaction(function () use ($request, $name) {
            $group = DocumentGroup::query()->create(['name' => $name, 'name_key' => Role::key($name), 'sort_order' => (int) DocumentGroup::query()->lockForUpdate()->max('sort_order') + 1]);
            $this->audit->recordDocumentGroup($request, AuditEventType::DocumentGroupCreated, $group->id, ['name' => $group->name]);

            return $group;
        });
    }

    public function rename(Request $request, DocumentGroup $group, string $name): DocumentGroup
    {
        return DB::transaction(function () use ($request, $group, $name) {
            $locked = DocumentGroup::query()->lockForUpdate()->findOrFail($group->id);
            if ($locked->name !== $name) {
                $previous = $locked->name;
                $locked->forceFill(['name' => $name, 'name_key' => Role::key($name)])->save();
                $this->audit->recordDocumentGroup($request, AuditEventType::DocumentGroupUpdated, $locked->id, ['name' => $name, 'changes' => ['name' => ['from' => $previous, 'to' => $name]]]);
            }

            return $locked;
        });
    }

    public function delete(Request $request, DocumentGroup $group): void
    {
        DB::transaction(function () use ($request, $group) {
            $locked = DocumentGroup::query()->lockForUpdate()->findOrFail($group->id);
            $types = $locked->types()->orderBy('name')->pluck('name')->all();
            $this->audit->recordDocumentGroup($request, AuditEventType::DocumentGroupDeleted, $locked->id, ['name' => $locked->name, 'document_types' => $types]);
            $locked->delete();
        });
    }

    /**
     * @param  list<int>  $ids  every group exactly once, in the new order
     */
    public function reorder(Request $request, array $ids): void
    {
        DB::transaction(function () use ($request, $ids) {
            DocumentGroup::query()->lockForUpdate()->get(['id']);
            foreach ($ids as $position => $id) {
                DocumentGroup::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
            $this->audit->recordDocumentGroup($request, AuditEventType::DocumentGroupsReordered, 0, ['names' => DocumentGroup::query()->orderBy('sort_order')->pluck('name')->all()]);
        });
    }

    /**
     * The groups the members of the role see in the menu.
     *
     * @return list<array{id: int, name: string}>
     */
    public function forRole(Role $role): array
    {
        $types = $role->typeIds();

        return array_values(DocumentGroup::query()
            ->whereHas('types', fn ($query) => $types === null ? $query : $query->whereIn('document_types.id', $types))
            ->orderBy('sort_order')->orderBy('id')->get(['id', 'name'])
            ->map(fn (DocumentGroup $group) => ['id' => $group->id, 'name' => $group->name])->all());
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function forUser(User $user): array
    {
        return $this->forRole($user->role);
    }
}
