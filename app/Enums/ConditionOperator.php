<?php

namespace App\Enums;

enum ConditionOperator: string
{
    case ContainsAny = 'contains_any';
    case ContainsAll = 'contains_all';
    case Regex = 'regex';
}
