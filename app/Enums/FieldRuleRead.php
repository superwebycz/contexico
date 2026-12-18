<?php

namespace App\Enums;

enum FieldRuleRead: string
{
    case Token = 'token';
    case Line = 'line';
    case LineFull = 'line_full';
}
