<?php

namespace App\System;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;

class DateTimeBlueprint extends Blueprint
{
    public function timestamp($column, $precision = null): ColumnDefinition
    {
        return $this->dateTime($column, $precision);
    }

    public function timestampTz($column, $precision = null): ColumnDefinition
    {
        return $this->dateTimeTz($column, $precision);
    }
}
