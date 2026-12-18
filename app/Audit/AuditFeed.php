<?php

namespace App\Audit;

use App\Documents\DocumentAccess;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only access to the audit log. Pages by a cursor over (created_at, id) — never OFFSET and never a
 * COUNT over the whole table, the table grows forever.
 */
class AuditFeed
{
    public function __construct(private readonly DocumentAccess $access) {}

    /**
     * Event types only administrators see (also hidden from other people's "recent activity").
     */
    public const ADMIN_ONLY_PREFIXES = ['user.', 'settings.', 'classification.', 'indexing.', 'module.', 'webhook.', 'system.', 'report.', 'counterparty.', 'mailbox.', 'document_batch.'];

    public const ADMIN_ONLY_EVENTS = ['workflow.updated', 'inbox.scan_requested', 'document.assistant_used'];

    /**
     * @param  array{from?: string|null, to?: string|null, actor_id?: int|null, client_id?: int|null, event?: string|null, document_id?: int|null}  $filters
     * @return array{events: Collection<int, AuditEvent>, next_cursor: string|null}
     */
    public function page(array $filters, int $limit, ?string $cursor): array
    {
        $query = AuditEvent::query()
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->where('created_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when($filters['actor_id'] ?? null, fn (Builder $q, int $actor) => $q->where('actor_id', $actor))
            ->when($filters['client_id'] ?? null, fn (Builder $q, int $client) => $q->where('client_id', $client))
            ->when($filters['document_id'] ?? null, fn (Builder $q, int $document) => $q->where('subject_type', AuditLog::SUBJECT_DOCUMENT)->where('subject_id', $document))
            ->when($filters['event'] ?? null, fn (Builder $q, string $event) => self::event($q, $event));

        return $this->slice($query, $limit, $cursor);
    }

    /**
     * The events of one document; for a user other than the administrator without the events about a related document
     * the user may not open (a link to a hidden document never shows, milestone 18).
     *
     * @param  bool  $withAdminOnly  also the events only administrators see (ADMIN_ONLY_EVENTS): their audit of the document
     * @return array{events: Collection<int, AuditEvent>, next_cursor: string|null}
     */
    public function history(Document $document, int $limit, ?string $cursor, ?User $user = null, bool $withAdminOnly = false): array
    {
        $query = AuditEvent::query()->where('subject_type', AuditLog::SUBJECT_DOCUMENT)->where('subject_id', $document->id)
            ->when(! $withAdminOnly, fn (Builder $q) => $q->whereNotIn('event', self::ADMIN_ONLY_EVENTS));

        return $this->slice($this->withVisibleRelated($query, $user), $limit, $cursor);
    }

    /**
     * Latest events for the dashboard: everything for an administrator; for others their own actions and
     * the events of documents they can see, never the administrator-only categories.
     *
     * @return Collection<int, AuditEvent>
     */
    public function activity(User $user, int $limit): Collection
    {
        if ($user->isAdmin()) {
            return self::latest(AuditEvent::query(), $limit)->get();
        }

        $own = self::latest($this->withVisibleRelated(self::withoutAdminOnly(AuditEvent::query()->where('actor_id', $user->id)), $user), $limit)->get();
        $documents = self::latest($this->withVisibleRelated(self::withoutAdminOnly(AuditEvent::query()
            ->where('subject_type', AuditLog::SUBJECT_DOCUMENT)
            ->whereIn('subject_id', $this->access->visibleTo(Document::query(), $user)->select('id'))), $user), $limit)->get();

        return $own->concat($documents)->unique('id')
            ->sortByDesc(fn (AuditEvent $event) => [$event->created_at?->getTimestamp(), $event->id])
            ->take($limit)->values();
    }

    public static function isAdminOnly(string $event): bool
    {
        if (in_array($event, self::ADMIN_ONLY_EVENTS, true)) {
            return true;
        }

        foreach (self::ADMIN_ONLY_PREFIXES as $prefix) {
            if (str_starts_with($event, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    public static function decodeCursor(string $cursor): ?array
    {
        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        if (! is_array($decoded) || count($decoded) !== 2 || ! is_string($decoded[0] ?? null) || ! is_int($decoded[1] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $decoded[0]) !== 1 || $decoded[1] < 1) {
            return null;
        }

        return [$decoded[0], $decoded[1]];
    }

    /**
     * @param  Builder<AuditEvent>  $query
     * @return array{events: Collection<int, AuditEvent>, next_cursor: string|null}
     */
    private function slice(Builder $query, int $limit, ?string $cursor): array
    {
        $position = $cursor === null ? null : self::decodeCursor($cursor);

        if ($position !== null) {
            [$createdAt, $id] = $position;
            $query->where(fn (Builder $q) => $q->where('created_at', '<', $createdAt)->orWhere(fn (Builder $same) => $same->where('created_at', $createdAt)->where('id', '<', $id)));
        }

        $events = self::latest($query, $limit + 1)->get();
        $next = null;

        if ($events->count() > $limit) {
            $events = $events->take($limit);
            $last = $events->last();
            $next = $last === null ? null : rtrim(strtr(base64_encode((string) json_encode([$last->created_at?->format('Y-m-d H:i:s'), $last->id])), '+/', '-_'), '=');
        }

        return ['events' => $events->values(), 'next_cursor' => $next];
    }

    /**
     * Without events whose related document (related_document_id, milestone 18) the user may not open; filtered in
     * the query, never after paging. The administrator sees everything.
     *
     * @param  Builder<AuditEvent>  $query
     * @return Builder<AuditEvent>
     */
    private function withVisibleRelated(Builder $query, ?User $user): Builder
    {
        if ($user === null || $user->isAdmin()) {
            return $query;
        }

        $related = DB::raw("JSON_VALUE(context, '$.related_document_id')");

        return $query->where(fn (Builder $q) => $q->whereNull($related)->orWhereIn($related, $this->access->visibleTo(Document::query(), $user)->select('documents.id')));
    }

    /**
     * @param  Builder<AuditEvent>  $query
     * @return Builder<AuditEvent>
     */
    private static function latest(Builder $query, int $limit): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit);
    }

    /**
     * @param  Builder<AuditEvent>  $query
     * @return Builder<AuditEvent>
     */
    private static function withoutAdminOnly(Builder $query): Builder
    {
        $query->whereNotIn('event', self::ADMIN_ONLY_EVENTS);

        foreach (self::ADMIN_ONLY_PREFIXES as $prefix) {
            $query->where(fn (Builder $q) => $q->where('event', '<', $prefix)->orWhere('event', '>=', self::after($prefix)));
        }

        return $query;
    }

    /**
     * Exact type, or every type of a category when the filter ends with a dot ("inbox.").
     *
     * @param  Builder<AuditEvent>  $query
     */
    private static function event(Builder $query, string $event): void
    {
        if (str_ends_with($event, '.')) {
            $query->where('event', '>=', $event)->where('event', '<', self::after($event));
        } else {
            $query->where('event', $event);
        }
    }

    /**
     * The smallest string greater than every string with the prefix (the trailing dot becomes a slash).
     */
    private static function after(string $prefix): string
    {
        return substr($prefix, 0, -1).chr(ord(substr($prefix, -1)) + 1);
    }
}
