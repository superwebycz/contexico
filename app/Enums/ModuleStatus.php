<?php

namespace App\Enums;

enum ModuleStatus: string
{
    case Inactive = 'inactive';
    case Active = 'active';
    case NeedsReview = 'needs_review';
    case Invalid = 'invalid';
    case Missing = 'missing';
}
