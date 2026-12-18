<?php

namespace App\Audit;

use App\Enums\AuditEventType;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentType;
use App\Models\InboxItem;
use App\Models\MailAccount;
use App\Models\Module;
use App\Models\Role;
use App\Webhooks\EventPublisher;
use Illuminate\Http\Request;

class AuditLog
{
    public const SUBJECT_DOCUMENT = 'document';

    public const SUBJECT_DEPARTMENT = 'department';

    public const SUBJECT_INDEXING = 'indexing';

    public const SUBJECT_INBOX_ITEM = 'inbox_item';

    public const SUBJECT_INBOX = 'inbox';

    public const SUBJECT_CLASSIFICATION = 'classification';

    public const SUBJECT_SETTINGS = 'settings';

    public const SUBJECT_USER = 'user';

    public const SUBJECT_MODULE = 'module';

    public const SUBJECT_SYSTEM = 'system';

    public const SUBJECT_ROLE = 'role';

    public const SUBJECT_DOCUMENT_GROUP = 'document_group';

    public const SUBJECT_DOCUMENT_TYPE = 'document_type';

    public const SUBJECT_COUNTERPARTY = 'counterparty';

    public const SUBJECT_MAILBOX = 'mailbox';

    /**
     * A bulk change of documents (milestone 31, T15): its one event when it reaches a final state.
     */
    public const SUBJECT_DOCUMENT_BATCH = 'document_batch';

    /**
     * @param  array<string, mixed>  $context
     */
    public function record(Request $request, AuditEventType $event, Document $document, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_DOCUMENT, $document->id, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function recordDepartment(Request $request, AuditEventType $event, Department $department, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_DEPARTMENT, $department->id, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function recordSystem(AuditEventType $event, Document $document, array $context = []): AuditEvent
    {
        return $this->write(null, $event, self::SUBJECT_DOCUMENT, $document->id, $context);
    }

    /**
     * An event of a document in the name of a module client outside its own request (milestone 18: a link from a
     * number the module sent, created when a person files the item or in a queued job): the actor is "Module X".
     *
     * @param  array<string, mixed>  $context
     */
    public function recordForClient(ApiClient $client, AuditEventType $event, Document $document, array $context = []): AuditEvent
    {
        $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => null]);
        $request->attributes->set('api_client', $client);

        return $this->write($request, $event, self::SUBJECT_DOCUMENT, $document->id, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function recordIndexing(Request $request, AuditEventType $event, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_INDEXING, 0, $context);
    }

    /**
     * Incoming item events; without a request the actor is null (a system event). Never paths or file contents.
     *
     * @param  array<string, mixed>  $context
     */
    public function recordInbox(?Request $request, AuditEventType $event, InboxItem $item, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_INBOX_ITEM, $item->id, ['item_id' => $item->id, ...$context]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function recordInboxScan(Request $request, array $context = []): AuditEvent
    {
        return $this->write($request, AuditEventType::InboxScanRequested, self::SUBJECT_INBOX, 0, $context);
    }

    /**
     * Settings of the application; without a request the actor is null (a system run after a change, milestone 19).
     *
     * @param  array<string, mixed>  $context
     */
    public function recordSettings(?Request $request, AuditEventType $event, array $context): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_SETTINGS, 0, $context);
    }

    /**
     * User accounts; without a request the actor is null (a system event). Never passwords, temporary
     * passwords, hashes or tokens (P-21).
     *
     * @param  array<string, mixed>  $context
     */
    public function recordUser(?Request $request, AuditEventType $event, int $userId, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_USER, $userId, ['user_id' => $userId, ...$context]);
    }

    /**
     * Roles (milestone 14): names and flags with their old and new values, types by name.
     *
     * @param  array<string, mixed>  $context
     */
    public function recordRole(Request $request, AuditEventType $event, Role $role, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_ROLE, $role->id, $context);
    }

    /**
     * Groups of documents in the menu (milestone 14); subject 0 for a new order of all groups.
     *
     * @param  array<string, mixed>  $context
     */
    public function recordDocumentGroup(Request $request, AuditEventType $event, int $groupId, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_DOCUMENT_GROUP, $groupId, $context);
    }

    /**
     * A change of a document type's name, state or group (milestone 14), with old and new values.
     *
     * @param  array<string, mixed>  $context
     */
    public function recordDocumentType(Request $request, AuditEventType $event, DocumentType $type, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_DOCUMENT_TYPE, $type->id, $context);
    }

    /**
     * A counterparty (milestone 22): ids, kinds of identifiers and counts only, never a name or the value of an
     * identifier; without a request the actor is null (a system event, the demo data).
     *
     * @param  array<string, mixed>  $context
     */
    public function recordCounterparty(?Request $request, AuditEventType $event, int $counterpartyId, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_COUNTERPARTY, $counterpartyId, $context);
    }

    /**
     * Module registry; without a request the actor is null (scan). Never tokens or webhook secrets (P-21).
     *
     * @param  array<string, mixed>  $context
     */
    public function recordModule(?Request $request, AuditEventType $event, Module $module, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_MODULE, $module->id, ['module' => $module->slug, ...$context]);
    }

    /**
     * A mailbox of the import from email (milestone 30, T13): the id of the mailbox, names of changed fields, codes and
     * the class of an address only, never the server, the user name, the secret, a sender or a subject. A test of
     * unsaved form data has no mailbox (subject id 0, mailbox_id null).
     *
     * @param  array<string, mixed>  $context
     */
    public function recordMailbox(Request $request, AuditEventType $event, ?MailAccount $account, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_MAILBOX, $account->id ?? 0, ['mailbox_id' => $account?->id, ...$context]);
    }

    /**
     * The one event of a bulk change of documents when it reaches a final state (milestone 31, T15: completed, undone,
     * stopped or failed), in the name of the person of the request (the author, or who stopped it): the id of the
     * change, its action, codes and counts only, never a value of a field or a name. Only administrators see it
     * (AuditFeed::ADMIN_ONLY_PREFIXES).
     *
     * @param  array<string, mixed>  $context
     */
    public function recordBatch(Request $request, AuditEventType $event, DocumentBatch $batch, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_DOCUMENT_BATCH, $batch->id, ['batch_id' => $batch->id, ...$context]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function recordSystemAdmin(Request $request, AuditEventType $event, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_SYSTEM, 0, $context);
    }

    public function recordModuleScan(Request $request): AuditEvent
    {
        return $this->write($request, AuditEventType::ModuleScanRequested, self::SUBJECT_MODULE, 0, []);
    }

    /**
     * Administration of the rules; only identifiers and rule names, never texts, excerpts or expressions.
     *
     * @param  array<string, mixed>  $context
     */
    public function recordClassification(Request $request, AuditEventType $event, int $subjectId, array $context = []): AuditEvent
    {
        return $this->write($request, $event, self::SUBJECT_CLASSIFICATION, $subjectId, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function write(?Request $request, AuditEventType $event, string $subjectType, int $subjectId, array $context): AuditEvent
    {
        $client = $request?->attributes->get('api_client');

        $event = AuditEvent::create([
            'actor_id' => $client instanceof ApiClient ? null : $request?->user()?->getAuthIdentifier(),
            'client_id' => $client instanceof ApiClient ? $client->id : null,
            'event' => $event->value,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'context' => $context,
            'ip_address' => $request?->ip(),
        ]);
        app(EventPublisher::class)->publish($event);

        return $event;
    }
}
