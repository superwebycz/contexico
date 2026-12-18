<?php

namespace App\Documents;

use App\Audit\AuditLog;
use App\Enums\AuditEventType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The limit of the bulk changes of documents (milestone 31, R3, refinement 4, P0-L, T14): at most this many documents
 * in one change, for the ticked documents and for every document by the filter alike, 1 to MAX_LIMIT, DEFAULT_LIMIT
 * without a row of settings (a fresh install and the update). The row is written only when the limit differs from the
 * default, and a change is audited with its key, the previous and the new value only when it really changes. An undo
 * is not limited by it, and a running change keeps its own number of documents.
 */
final class DocumentBatchSettings
{
    public const LIMIT = 'document_batches.limit';

    public const DEFAULT_LIMIT = 500;

    /**
     * The highest limit an administrator may set (P0-L): the dry run of a change of fields takes about 10 ms a document
     * on a small server, so 1 000 documents stay well within the 30 s of a web request.
     */
    public const MAX_LIMIT = 1000;

    /**
     * A change of the limit is audited.
     */
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * The limit in effect: the stored value when it is a whole number from 1 to MAX_LIMIT, DEFAULT_LIMIT otherwise.
     */
    public function limit(): int
    {
        $stored = DB::table('settings')->where('key', self::LIMIT)->value('value');
        $limit = is_string($stored) ? json_decode($stored, true) : null;

        return is_int($limit) && $limit >= 1 && $limit <= self::MAX_LIMIT ? $limit : self::DEFAULT_LIMIT;
    }

    /**
     * The limit for the administration with its default and its highest value.
     *
     * @return array{limit: int, default: int, max: int}
     */
    public function overview(): array
    {
        return ['limit' => $this->limit(), 'default' => self::DEFAULT_LIMIT, 'max' => self::MAX_LIMIT];
    }

    /**
     * Stores the limit (the default deletes the row) and audits a real change of the limit in effect.
     *
     * @throws InvalidArgumentException when the limit is not from 1 to MAX_LIMIT
     */
    public function setLimit(Request $request, User $admin, int $limit): void
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('The limit of a bulk change is 1 to '.self::MAX_LIMIT.' documents.');
        }

        DB::transaction(function () use ($request, $admin, $limit) {
            $previous = $this->limit();
            if ($limit === self::DEFAULT_LIMIT) {
                DB::table('settings')->where('key', self::LIMIT)->delete();
            } else {
                DB::table('settings')->updateOrInsert(['key' => self::LIMIT], ['value' => json_encode($limit), 'updated_by' => $admin->id, 'updated_at' => now(), 'created_at' => now()]);
            }

            if ($previous !== $limit) {
                $this->audit->recordSettings($request, AuditEventType::SettingsUpdated, ['key' => self::LIMIT, 'previous' => $previous, 'value' => $limit]);
            }
        });
    }
}
