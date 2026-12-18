<?php

namespace App\Webhooks;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Enums\DeliveryStatus;
use App\Enums\ModuleStatus;
use App\Jobs\DispatchWebhooks;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Module;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Turns audited domain changes into catalogue events and pending deliveries. Called from AuditLog, so the
 * event is written in the same transaction as the change and its audit: no change, no event; a crash after
 * the commit loses nothing (deliveries are sent from the table). Only identifiers, never names or values.
 */
class EventPublisher
{
    /**
     * Audit event => catalogue event.
     */
    private const MAP = [
        'document.created' => 'document.created',
        'document.updated' => 'document.updated',
        'document.submitted' => 'document.submitted',
        'document.approved' => 'document.approved',
        'document.rejected' => 'document.rejected',
        'document.file_uploaded' => 'file.attached',
        'file.text_extracted' => 'file.text_extracted',
        'inbox.item_imported' => 'inbox.item_imported',
        'inbox.text_extracted' => 'inbox.item_text_ready',
        'inbox.item_converted' => 'inbox.item_converted',
    ];

    public function publish(AuditEvent $audit): void
    {
        $type = self::MAP[$audit->event] ?? null;

        if ($type === null || ! config('contexico.modules.enabled')) {
            return;
        }

        $origin = $audit->client_id === null ? null : ApiClient::query()->find($audit->client_id)?->module_id;
        $modules = Module::query()
            ->whereIn('status', [ModuleStatus::Active->value, ModuleStatus::NeedsReview->value, ModuleStatus::Missing->value])
            ->whereNotNull('webhook_url')
            ->whereJsonContains('granted_events', $type)
            ->when($origin !== null, fn ($q) => $q->whereKeyNot($origin))
            ->pluck('id');

        if ($modules->isEmpty()) {
            return;
        }

        $now = Carbon::now();
        $event = (new WebhookEvent)->forceFill([
            'uid' => 'evt_'.strtolower((string) Str::ulid()),
            'type' => $type,
            'payload' => [],
            'origin_client_id' => $audit->client_id,
            'occurred_at' => $now,
        ]);
        $event->save();
        $event->forceFill(['payload' => self::body($event, $audit)])->save();

        foreach ($modules as $moduleId) {
            (new WebhookDelivery)->forceFill(['module_id' => $moduleId, 'webhook_event_id' => $event->id, 'status' => DeliveryStatus::Pending, 'next_attempt_at' => $now])->save();
        }

        DispatchWebhooks::dispatch()->afterCommit();
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(WebhookEvent $event, AuditEvent $audit): array
    {
        $context = $audit->context;
        $document = $audit->subject_type === AuditLog::SUBJECT_DOCUMENT ? $audit->subject_id : null;
        $item = $audit->subject_type === AuditLog::SUBJECT_INBOX_ITEM ? $audit->subject_id : null;

        $data = match ($event->type) {
            'document.created', 'document.updated' => ['document_id' => $document],
            'document.submitted', 'document.approved', 'document.rejected' => ['document_id' => $document, 'round' => $context['round'] ?? null],
            'file.attached', 'file.text_extracted' => ['document_id' => $document, 'file_id' => $context['file_id'] ?? null],
            'inbox.item_imported', 'inbox.item_text_ready' => ['inbox_item_id' => $item],
            default => ['inbox_item_id' => $item, 'document_id' => $context['document_id'] ?? null],
        };

        return [
            'id' => $event->uid,
            'type' => $event->type,
            'api_version' => 'v1',
            'occurred_at' => $event->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'subject' => $document !== null ? ['type' => 'document', 'id' => $document] : ['type' => 'inbox_item', 'id' => $item],
            'data' => $data,
        ];
    }

    /**
     * @return list<string>
     */
    public static function mappedAuditEvents(): array
    {
        return array_keys(self::MAP);
    }

    public static function auditEventFor(string $catalogueEvent): ?AuditEventType
    {
        $audit = array_search($catalogueEvent, self::MAP, true);

        return $audit === false ? null : AuditEventType::tryFrom($audit);
    }
}
