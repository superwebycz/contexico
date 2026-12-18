<?php

namespace App\Enums;

enum FieldRuleMethod: string
{
    case Anchor = 'anchor';
    case Regex = 'regex';
}
