<?php

namespace App\Audit;

use App\Enums\AuditEventType;
use App\MailImport\MailboxErrors;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;

/**
 * Turns audit events into readable sentences. Names are looked up from the current data at read time; a
 * record that no longer exists reads "deleted record", an event type without a translation reads as its
 * code. Output is plain text (escaped by the client); IP and raw context only for the administrator.
 */
class AuditPresenter
{
    /**
     * @param  Collection<int, AuditEvent>  $events
     * @param  array<int, mixed>|null  $visibleDocumentIds  document links only for these (null = all)
     * @return array<int, array<string, mixed>>
     */
    public function present(Collection $events, bool $details = false, ?array $visibleDocumentIds = null): array
    {
        $ids = fn (string $type) => $events->where('subject_type', $type)->pluck('subject_id')->all();
        $documentIds = [...$ids(AuditLog::SUBJECT_DOCUMENT), ...$events->map(fn (AuditEvent $event) => $event->context['document_id'] ?? null)->filter(fn ($id) => is_int($id))->all(),
            ...$events->map(fn (AuditEvent $event) => $event->context['related_document_id'] ?? null)->filter(fn ($id) => is_int($id))->all()];
        $userIds = [...$events->pluck('actor_id')->filter()->all(), ...$ids(AuditLog::SUBJECT_USER), ...$events->map(fn (AuditEvent $event) => $event->context['user_id'] ?? null)->filter(fn ($id) => is_int($id))->all()];
        $fileIds = $events->map(fn (AuditEvent $event) => $event->context['file_id'] ?? null)->filter(fn ($id) => is_int($id))->all();

        $documents = Document::query()->whereIn('id', array_unique($documentIds))->pluck('name', 'id');
        $users = User::query()->whereIn('id', array_unique($userIds))->pluck('name', 'id');
        $items = InboxItem::query()->whereIn('id', $ids(AuditLog::SUBJECT_INBOX_ITEM))->pluck('original_name', 'id');
        $departments = Department::query()->whereIn('id', $ids(AuditLog::SUBJECT_DEPARTMENT))->pluck('name', 'id');
        $mailboxes = MailAccount::withTrashed()->whereIn('id', $ids(AuditLog::SUBJECT_MAILBOX))->pluck('name', 'id');
        $files = DocumentFile::query()->whereIn('id', array_unique($fileIds))->pluck('original_name', 'id');
        $deleted = __('dms.audit.deleted_record');
        $clients = ApiClient::query()->with('module:id,name,manifest')->whereIn('id', $events->pluck('client_id')->filter()->unique()->all())->get()->keyBy('id');
        $onBehalf = User::query()->whereIn('id', $events->map(fn (AuditEvent $event) => $event->context['on_behalf_of_user_id'] ?? null)->filter(fn ($id) => is_int($id))->unique()->all())->pluck('name', 'id');

        return $events->map(function (AuditEvent $event) use ($documents, $users, $items, $departments, $mailboxes, $files, $deleted, $details, $visibleDocumentIds, $clients, $onBehalf) {
            $context = $event->context;
            $documentId = $event->subject_type === AuditLog::SUBJECT_DOCUMENT ? $event->subject_id : (is_int($context['document_id'] ?? null) ? $context['document_id'] : null);
            $subjectUser = $event->subject_type === AuditLog::SUBJECT_USER ? $event->subject_id : (is_int($context['user_id'] ?? null) ? $context['user_id'] : null);
            $fileId = is_int($context['file_id'] ?? null) ? $context['file_id'] : null;

            $replace = [
                'actor' => match (true) {
                    $event->client_id !== null => self::clientName($clients->get($event->client_id), $onBehalf, $event->context, $deleted),
                    $event->actor_id === null => __('dms.audit.system'),
                    default => $users[$event->actor_id] ?? $deleted,
                },
                'document' => $documentId === null ? '' : ($documents[$documentId] ?? $deleted),
                'related' => is_int($context['related_document_id'] ?? null) ? ($documents[$context['related_document_id']] ?? $deleted) : '',
                'user' => $subjectUser === null ? '' : ($users[$subjectUser] ?? $deleted),
                'item' => $event->subject_type === AuditLog::SUBJECT_INBOX_ITEM ? ($items[$event->subject_id] ?? $deleted) : '',
                'department' => $event->subject_type === AuditLog::SUBJECT_DEPARTMENT ? ($departments[$event->subject_id] ?? $deleted) : '',
                'file' => $fileId === null ? '' : ($files[$fileId] ?? (is_string($context['original_name'] ?? null) ? $context['original_name'] : $deleted)),
                'rule' => is_string($context['name'] ?? null) ? $context['name'] : '',
                'name' => is_string($context['name'] ?? null) ? $context['name'] : '',
                'level' => is_int($context['level_order'] ?? null) ? (string) $context['level_order'] : '',
                'key' => is_string($context['key'] ?? null) ? $context['key'] : '',
                'value' => self::scalar($context['value'] ?? null),
                'previous' => self::scalar($context['previous'] ?? null),
                'count' => is_int($context['count'] ?? null) ? (string) $context['count'] : '',
                'from' => self::scalar($context['from'] ?? null),
                'to' => self::scalar($context['to'] ?? null),
                'module' => is_string($context['module'] ?? null) ? $context['module'] : '',
                'reason' => is_string($context['reason'] ?? null) ? $context['reason'] : (is_string($context['error'] ?? null) ? $context['error'] : ''),
                'type' => is_string($context['type'] ?? null) ? $context['type'] : '',
                'report' => is_string($context['report'] ?? null) ? (Lang::has('dms.reports.catalog.'.$context['report'].'.title') ? (string) __('dms.reports.catalog.'.$context['report'].'.title') : $context['report']) : '',
                'mailbox' => $event->subject_type === AuditLog::SUBJECT_MAILBOX ? ($event->subject_id === 0 ? __('dms.audit.unsaved_mailbox') : ($mailboxes[$event->subject_id] ?? $deleted)) : '',
                'result' => self::testResult($context, $event->event === AuditEventType::MailboxConnected->value ? MailAccount::AUTH_MICROSOFT : null),
                'changed' => self::count($context, 'changed'),
                'unchanged' => self::count($context, 'unchanged'),
                'skipped' => self::count($context, 'skipped'),
                'total' => self::count($context, 'total'),
                'action' => $event->subject_type === AuditLog::SUBJECT_DOCUMENT_BATCH ? self::batchAction($context) : '',
            ];
            $key = 'dms.audit.events.'.$event->event;
            $linked = $documentId !== null && $documents->has($documentId) && ($visibleDocumentIds === null || in_array($documentId, $visibleDocumentIds, true));

            $row = [
                'id' => $event->id,
                'event' => $event->event,
                'sentence' => Lang::has($key) && is_string(__($key)) ? __($key, $replace) : $event->event,
                'actor' => $event->actor_id === null ? null : ['id' => $event->actor_id, 'name' => $users[$event->actor_id] ?? $deleted],
                'client' => $event->client_id === null ? null : ['id' => $event->client_id, 'module' => $clients->get($event->client_id)?->module?->displayName() ?? $clients->get($event->client_id)->name ?? $deleted],
                'document' => $linked ? ['id' => $documentId, 'name' => $documents[$documentId]] : null,
                'batch' => self::batch($context),
                'created_at' => $event->created_at?->toJSON(),
            ];

            if ($details) {
                $row['subject_type'] = $event->subject_type;
                $row['subject_id'] = $event->subject_id;
                $row['context'] = collect($context)->map(fn ($value, $name) => ['key' => (string) $name, 'value' => is_scalar($value) || $value === null ? self::scalar($value) : (string) json_encode($value, JSON_UNESCAPED_UNICODE)])->values()->all();
                $row['ip_address'] = $event->ip_address;
            }

            return $row;
        })->values()->all();
    }

    /**
     * "Module X" or "Module X on behalf of Jana" for events of a module client.
     *
     * @param  Collection<int, string>  $onBehalf
     * @param  array<string, mixed>  $context
     */
    private static function clientName(?ApiClient $client, Collection $onBehalf, array $context, string $deleted): string
    {
        $module = $client?->module?->displayName() ?? $client->name ?? $deleted;
        $user = is_int($context['on_behalf_of_user_id'] ?? null) ? ($onBehalf[$context['on_behalf_of_user_id']] ?? $deleted) : null;

        return $user === null ? __('dms.audit.module_actor', ['module' => $module]) : __('dms.audit.module_on_behalf', ['module' => $module, 'user' => $user]);
    }

    /**
     * The result of a test of a mailbox connection (milestone 30): connected, or the text of the error code.
     *
     * @param  array<string, mixed>  $context
     */
    private static function testResult(array $context, ?string $auth = null): string
    {
        if (! is_bool($context['ok'] ?? null)) {
            return '';
        }
        if ($context['ok']) {
            return __('dms.audit.mailbox_connected');
        }

        return MailboxErrors::message(is_string($context['error'] ?? null) ? $context['error'] : '', is_string($context['address_class'] ?? null) ? $context['address_class'] : null, $auth);
    }

    /**
     * A whole number of the context as text (milestone 31, T15: the counts of a bulk change), empty otherwise.
     *
     * @param  array<string, mixed>  $context
     */
    private static function count(array $context, string $key): string
    {
        return is_int($context[$key] ?? null) ? (string) $context[$key] : '';
    }

    /**
     * The translated name of the action of a bulk change (milestone 31, T15), its code without a translation.
     *
     * @param  array<string, mixed>  $context
     */
    private static function batchAction(array $context): string
    {
        $action = is_string($context['action'] ?? null) ? $context['action'] : '';

        return $action !== '' && Lang::has('dms.document_batches.actions.'.$action) ? (string) __('dms.document_batches.actions.'.$action) : $action;
    }

    /**
     * The bulk change an event belongs to (milestone 31, T15), only from the context of the event, without a query:
     * null, or its id and whether it is an undo (batch_undo_of in the events of documents, undo_of in the event of the
     * change itself), for the label in the history and the audit.
     *
     * @param  array<string, mixed>  $context
     * @return array{id: int, undo: bool}|null
     */
    private static function batch(array $context): ?array
    {
        return is_int($context['batch_id'] ?? null) ? ['id' => $context['batch_id'], 'undo' => is_int($context['batch_undo_of'] ?? $context['undo_of'] ?? null)] : null;
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? __('dms.audit.yes') : __('dms.audit.no'),
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }
}
