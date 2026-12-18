<?php

namespace App\Enums;

enum ApprovalStepStatus: string
{
    case Waiting = 'waiting';
    case Active = 'active';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
