<?php

namespace App\Enums;

enum ExtractionError: string
{
    case UnsupportedType = 'unsupported_type';
    case BinaryMissing = 'binary_missing';
    case Timeout = 'timeout';
    case CorruptFile = 'corrupt_file';
    case PasswordProtected = 'password_protected';
    case TooLarge = 'too_large';
    case OcrFailed = 'ocr_failed';
    case Unexpected = 'unexpected';
    case ExtractionDisabled = 'extraction_disabled';
    case OcrDisabled = 'ocr_disabled';
    case FileMissing = 'file_missing';

    public function isTransient(): bool
    {
        return in_array($this, [self::BinaryMissing, self::Timeout, self::Unexpected, self::OcrFailed], true);
    }

    public function isSkip(): bool
    {
        return in_array($this, [self::UnsupportedType, self::ExtractionDisabled, self::OcrDisabled], true);
    }
}
