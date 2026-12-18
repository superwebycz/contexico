<?php

namespace App\Audit;

use App\Enums\FieldType;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentTypeField;
use App\Models\User;
use App\Settings\Locales;
use Illuminate\Support\Collection;

/**
 * The administrator's audit of one document: every event with its details and, for creating and editing,
 * the change of each value (added, changed, removed) with labels and readable values. Events written
 * before values were recorded (before milestone 8) list the changed fields only.
 */
class DocumentAuditTrail
{
    public function __construct(private readonly AuditFeed $feed, private readonly AuditPresenter $presenter) {}

    /**
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function page(Document $document, int $limit, ?string $cursor): array
    {
        $page = $this->feed->history($document, $limit, $cursor, withAdminOnly: true);
        $fields = $document->type()->firstOrFail()->fieldsAtVersion($document->type_version)->get()->keyBy('key');
        $rows = $this->presenter->present($page['events'], details: true);
        $names = $this->names($page['events']);

        $data = [];
        foreach ($page['events']->values() as $index => $event) {
            $data[] = [...$rows[$index], ...$this->changes($event, $fields, $names)];
        }

        return ['data' => $data, 'next_cursor' => $page['next_cursor']];
    }

    /**
     * @param  Collection<string, DocumentTypeField>  $fields
     * @param  array{departments: Collection<int, string>, users: Collection<int, User>}  $names
     * @return array{changes: list<array{field: string, action: string, from: string, to: string}>|null, unrecorded: list<string>}
     */
    private function changes(AuditEvent $event, Collection $fields, array $names): array
    {
        $context = $event->context;

        $list = match (true) {
            $event->event === 'document.created' && array_key_exists('metadata', $context) => [
                ['field' => 'name', 'from' => null, 'to' => $context['name'] ?? null],
                ['field' => 'department_id', 'from' => null, 'to' => $context['department_id'] ?? null],
                ['field' => 'summary', 'from' => null, 'to' => $context['summary'] ?? null],
                ...array_map(fn (string $key) => ['field' => 'metadata.'.$key, 'from' => null, 'to' => $context['metadata'][$key]], array_keys((array) $context['metadata'])),
            ],
            $event->event === 'document.updated' && is_array($context['changes'] ?? null) => $context['changes'],
            default => null,
        };

        if ($list === null) {
            $unrecorded = $event->event === 'document.updated' && is_array($context['changed'] ?? null) ? array_map(fn ($key) => $this->label((string) $key, $fields), $context['changed']) : [];

            return ['changes' => null, 'unrecorded' => array_values($unrecorded)];
        }

        $order = ['name', 'department_id', 'summary', ...$fields->keys()->map(fn (string $key) => 'metadata.'.$key)->all()];
        usort($list, fn (array $a, array $b) => (array_search($a['field'] ?? '', $order, true) === false ? PHP_INT_MAX : array_search($a['field'] ?? '', $order, true))
            <=> (array_search($b['field'] ?? '', $order, true) === false ? PHP_INT_MAX : array_search($b['field'] ?? '', $order, true)));

        $changes = [];
        foreach ($list as $change) {
            $key = (string) ($change['field'] ?? '');
            $from = $this->value($key, $change['from'] ?? null, $fields, $names);
            $to = $this->value($key, $change['to'] ?? null, $fields, $names);

            if ($from === '' && $to === '') {
                continue;
            }

            $changes[] = ['field' => $this->label($key, $fields), 'action' => $from === '' ? 'added' : ($to === '' ? 'removed' : 'changed'), 'from' => $from, 'to' => $to];
        }

        return ['changes' => $changes, 'unrecorded' => []];
    }

    /**
     * @param  Collection<string, DocumentTypeField>  $fields
     */
    private function label(string $key, Collection $fields): string
    {
        return match (true) {
            $key === 'name' => __('dms.documents.name'),
            $key === 'department_id' => __('dms.documents.department'),
            $key === 'summary' => __('dms.documents.summary'),
            str_starts_with($key, 'metadata.') => $fields->get(substr($key, 9))->name ?? substr($key, 9),
            default => $key,
        };
    }

    /**
     * @param  Collection<string, DocumentTypeField>  $fields
     * @param  array{departments: Collection<int, string>, users: Collection<int, User>}  $names
     */
    private function value(string $key, mixed $value, Collection $fields, array $names): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }

        $type = $key === 'department_id' ? FieldType::DepartmentRef : (str_starts_with($key, 'metadata.') ? $fields->get(substr($key, 9))?->data_type : null);
        $deleted = __('dms.audit.deleted_record');

        return match (true) {
            $type === FieldType::DepartmentRef && is_int($value) => $names['departments'][$value] ?? $deleted,
            $type === FieldType::UserRef && is_int($value) => isset($names['users'][$value]) ? $names['users'][$value]->name.($names['users'][$value]->active ? '' : ' '.__('dms.users.inactive_suffix')) : $deleted,
            $type === FieldType::Date && is_string($value) => Locales::date($value),
            $type === FieldType::Amount && is_array($value) => Locales::amount((float) ($value['value'] ?? 0), is_string($value['currency'] ?? null) ? $value['currency'] : ''),
            is_bool($value) => $value ? __('dms.audit.yes') : __('dms.audit.no'),
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }

    /**
     * @param  Collection<int, AuditEvent>  $events
     * @return array{departments: Collection<int, string>, users: Collection<int, User>}
     */
    private function names(Collection $events): array
    {
        $ids = $events->flatMap(function (AuditEvent $event) {
            $context = $event->context;
            $values = [$context['department_id'] ?? null, ...array_values((array) ($context['metadata'] ?? []))];
            foreach ((array) ($context['changes'] ?? []) as $change) {
                $values[] = $change['from'] ?? null;
                $values[] = $change['to'] ?? null;
            }

            return array_filter($values, 'is_int');
        })->unique()->values()->all();

        return [
            'departments' => Department::query()->whereIn('id', $ids)->pluck('name', 'id'),
            'users' => User::query()->whereIn('id', $ids)->get(['id', 'name', 'active'])->keyBy('id'),
        ];
    }
}
