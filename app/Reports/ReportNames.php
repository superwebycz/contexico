<?php

namespace App\Reports;

use App\Documents\DocumentAccess;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DocumentTypeField;
use App\Models\User;

/**
 * Names the core fills into a report (milestone 20): the module returns only ids, so documents, departments, people,
 * document types and fields are named here, one query per kind. Documents go through DocumentAccess::listedFor() of
 * the administrator; a document that is gone is "not available" (null).
 *
 * @phpstan-type Names array{documents: array<int, array{id: int, name: string}|null>, departments: array<int, string>, users: array<int, array{name: string, active: bool}>, types: array<int, array{name: string, color: int|null, icon: string|null}>, fields: array<string, string>}
 */
class ReportNames
{
    public function __construct(private readonly DocumentAccess $access) {}

    /**
     * @param  array<string, mixed>  $data  a checked result of the report
     * @param  list<array<string, mixed>>  $rows  the rows to name (the page, or every row of the CSV)
     * @return Names
     */
    public function of(string $report, array $data, array $rows, User $admin): array
    {
        $ids = fn (string $key) => array_values(array_unique(array_filter(array_map(fn (array $row) => $row[$key] ?? null, $rows), 'is_int')));
        $departmentIds = $ids('department_id');
        $userIds = $ids('user_id');
        $typeIds = $ids('document_type_id');
        $fields = [];
        $params = is_array($data['params'] ?? null) ? $data['params'] : [];
        if (is_int($params['department_id'] ?? null)) {
            $departmentIds[] = $params['department_id'];
        }
        if ($report === ReportCatalog::OVERDUE_INVOICES) {
            $config = is_array($data['config'] ?? null) ? $data['config'] : [];
            $typeIds[] = (int) ($config['document_type_id'] ?? 0);
            $fields = array_values(array_filter([$config['date_field'] ?? null, $config['value_field'] ?? null], 'is_string'));
            foreach ($rows as $row) {
                $approval = is_array($row['approval'] ?? null) ? $row['approval'] : [];
                $userIds = [...$userIds, ...array_filter((array) ($approval['approver_ids'] ?? []), 'is_int'), ...(is_int($approval['decided_by_id'] ?? null) ? [$approval['decided_by_id']] : [])];
            }
        }

        $documentIds = $ids('document_id');
        $documents = $documentIds === [] ? collect() : $this->access->listedFor(Document::query(), $admin)->whereIn('documents.id', $documentIds)->pluck('name', 'id');

        return [
            'documents' => array_combine($documentIds, array_map(fn (int $id) => $documents->has($id) ? ['id' => $id, 'name' => (string) $documents[$id]] : null, $documentIds)) ?: [],
            'departments' => Department::query()->whereIn('id', array_unique($departmentIds))->pluck('name', 'id')->map(fn ($name) => (string) $name)->all(),
            'users' => User::query()->whereIn('id', array_unique($userIds))->get(['id', 'name', 'active'])->mapWithKeys(fn (User $user) => [$user->id => ['name' => $user->name, 'active' => (bool) $user->active]])->all(),
            'types' => DocumentType::query()->whereIn('id', array_unique($typeIds))->get(['id', 'name', 'color', 'icon'])->mapWithKeys(fn (DocumentType $type) => [$type->id => ['name' => $type->name, 'color' => $type->color, 'icon' => $type->icon]])->all(),
            'fields' => $fields === [] ? [] : DocumentTypeField::query()->where('document_type_id', (int) (($data['config'] ?? [])['document_type_id'] ?? 0))->whereIn('key', $fields)->orderByDesc('version')->get(['key', 'name'])
                ->unique('key')->mapWithKeys(fn (DocumentTypeField $field) => [$field->key => $field->name])->all(),
        ];
    }
}
