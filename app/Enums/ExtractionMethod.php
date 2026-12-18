<?php

namespace App\Enums;

enum ExtractionMethod: string
{
    case TextLayer = 'text_layer';
    case Ocr = 'ocr';
    case Plain = 'plain';
    case Office = 'office';
}
