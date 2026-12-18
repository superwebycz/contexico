<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case Draft = 'draft';
    case InApproval = 'in_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Rejected;
    }
}
