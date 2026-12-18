<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property int|null $actor_id
 * @property int|null $client_id
 * @property string $event
 * @property string $subject_type
 * @property int $subject_id
 * @property array<string, mixed> $context
 * @property string|null $ip_address
 */
#[Fillable(['actor_id', 'client_id', 'event', 'subject_type', 'subject_id', 'context', 'ip_address'])]
class AuditEvent extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit events are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit events are append-only.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['context' => 'array', 'subject_id' => 'integer'];
    }
}
