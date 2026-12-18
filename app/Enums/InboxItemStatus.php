<?php

namespace App\Enums;

enum InboxItemStatus: string
{
    case Importing = 'importing';
    case New = 'new';
    case Converted = 'converted';
    case Discarded = 'discarded';
    case Failed = 'failed';
}
