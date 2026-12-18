<?php

namespace App\Roles;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\DocumentType;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Administration of roles (milestone 14): a name and the document types the members see. Every change is
 * audited with its values; the read-only system role Správce is never changed here. A role that selects
 * all types keeps no list of types.
 */
class RoleAdministration
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array{name: string, description: string|null, all_types: bool, sees_all_documents: bool, can_process_inbox: bool, document_type_ids: list<int>}  $data
     */
    public function create(Request $request, array $data): Role
    {
        return DB::transaction(function () use ($request, $data) {
            $types = $data['all_types'] ? [] : $data['document_type_ids'];
            $role = new Role;
            $role->forceFill([
                'name' => $data['name'], 'name_key' => Role::key($data['name']), 'description' => $data['description'],
                'is_system' => false, 'is_admin' => false, 'is_default' => false, 'all_types' => $data['all_types'], 'sees_all_documents' => $data['sees_all_documents'], 'can_process_inbox' => $data['can_process_inbox'],
            ])->save();
            $role->documentTypes()->sync($types);
            $role->forgetTypeIds();
            $this->audit->recordRole($request, AuditEventType::RoleCreated, $role, [
                'name' => $role->name, 'description' => $role->description, 'all_types' => $role->all_types, 'sees_all_documents' => $role->sees_all_documents,
                'can_process_inbox' => $role->can_process_inbox, 'document_types' => self::typeNames($types),
            ]);

            return $role;
        });
    }

    /**
     * @param  array{name: string, description: string|null, all_types: bool, sees_all_documents: bool, can_process_inbox: bool, document_type_ids: list<int>}  $data
     */
    public function update(Request $request, Role $role, array $data): Role
    {
        return DB::transaction(function () use ($request, $role, $data) {
            $locked = Role::query()->lockForUpdate()->findOrFail($role->id);
            if ($locked->isLocked()) {
                throw new AccessDeniedHttpException(__('dms.roles.errors.locked'));
            }

            $before = ['name' => $locked->name, 'description' => $locked->description, 'all_types' => $locked->all_types, 'sees_all_documents' => $locked->sees_all_documents, 'can_process_inbox' => $locked->can_process_inbox];
            $oldTypes = array_map('intval', $locked->documentTypes()->pluck('document_types.id')->all());
            $newTypes = $data['all_types'] ? [] : $data['document_type_ids'];
            $name = RoleNames::stored($locked, $data['name']);

            $locked->forceFill([
                'name' => $name, 'name_key' => Role::key($name), 'description' => $data['description'],
                'all_types' => $data['all_types'], 'sees_all_documents' => $data['sees_all_documents'], 'can_process_inbox' => $data['can_process_inbox'],
            ])->save();
            $locked->documentTypes()->sync($newTypes);
            $locked->forgetTypeIds();

            $changes = [];
            foreach ($before as $field => $value) {
                if ($value !== $locked->getAttribute($field)) {
                    $changes[$field] = ['from' => $value, 'to' => $locked->getAttribute($field)];
                }
            }
            $added = array_values(array_diff($newTypes, $oldTypes));
            $removed = array_values(array_diff($oldTypes, $newTypes));

            if ($changes !== [] || $added !== [] || $removed !== []) {
                $this->audit->recordRole($request, AuditEventType::RoleUpdated, $locked, [
                    'name' => $locked->name, 'changes' => $changes, 'types_added' => self::typeNames($added), 'types_removed' => self::typeNames($removed),
                ]);
            }

            return $locked;
        });
    }

    /**
     * Makes the role the default of new users; exactly one role is the default. Správce never is.
     */
    public function makeDefault(Request $request, Role $role): Role
    {
        return DB::transaction(function () use ($request, $role) {
            $locked = Role::query()->lockForUpdate()->findOrFail($role->id);
            if ($locked->is_admin) {
                throw new ConflictHttpException(__('dms.roles.errors.admin_not_default'));
            }
            $previous = Role::query()->where('is_default', true)->lockForUpdate()->first();
            if ($previous?->id !== $locked->id) {
                Role::query()->where('is_default', true)->update(['is_default' => false]);
                $locked->forceFill(['is_default' => true])->save();
                $this->audit->recordRole($request, AuditEventType::RoleDefaultChanged, $locked, ['name' => $locked->name, 'from' => $previous?->name, 'to' => $locked->name]);
            }

            return $locked;
        });
    }

    /**
     * Deletes a role without users and returns 0; a role with users stays and the number of its users is returned.
     */
    public function delete(Request $request, Role $role): int
    {
        return DB::transaction(function () use ($request, $role) {
            $locked = Role::query()->lockForUpdate()->findOrFail($role->id);
            if ($locked->isLocked()) {
                throw new AccessDeniedHttpException(__('dms.roles.errors.locked'));
            }
            if ($locked->is_default) {
                throw new ConflictHttpException(__('dms.roles.errors.is_default'));
            }

            $users = $locked->users()->count();
            if ($users > 0) {
                return $users;
            }

            $this->audit->recordRole($request, AuditEventType::RoleDeleted, $locked, ['name' => $locked->name]);
            $locked->delete();

            return 0;
        });
    }

    /**
     * @param  list<int>  $ids
     * @return list<string>
     */
    private static function typeNames(array $ids): array
    {
        return $ids === [] ? [] : array_values(DocumentType::query()->whereIn('id', $ids)->orderBy('name')->pluck('name')->all());
    }
}
