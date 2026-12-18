<?php

namespace App\Approvals;

use App\Enums\DocumentStatus;
use App\Models\Document;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class DocumentStateMachine
{
    private const TRANSITIONS = [
        'draft' => ['in_approval'],
        'rejected' => ['in_approval'],
        'in_approval' => ['approved', 'rejected'],
    ];

    public function can(Document $document, DocumentStatus $to): bool
    {
        return in_array($to->value, self::TRANSITIONS[$document->status] ?? [], true);
    }

    public function assertCan(Document $document, DocumentStatus $to): void
    {
        if (! $this->can($document, $to)) {
            throw new ConflictHttpException('The document cannot move from '.$document->status.' to '.$to->value.'.');
        }
    }

    public function transition(Document $document, DocumentStatus $to): void
    {
        $this->assertCan($document, $to);

        $document->forceFill(['status' => $to->value])->save();
    }
}
