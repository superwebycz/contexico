<?php

namespace App\Enums;

enum ApprovalInstanceStatus: string
{
    case InProgress = 'in_progress';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
