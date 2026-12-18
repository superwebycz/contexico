<?php

namespace App\Enums;

enum SuggestionStatus: string
{
    case Pending = 'pending';
    case Suggested = 'suggested';
    case None = 'none';
}
