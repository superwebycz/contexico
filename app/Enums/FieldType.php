<?php

namespace App\Enums;

enum FieldType: string
{
    case Text = 'text';
    case Number = 'number';
    case Date = 'date';
    case Amount = 'amount';
    case Select = 'select';
    case DepartmentRef = 'department_ref';
    case UserRef = 'user_ref';
}
