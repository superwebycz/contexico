<?php

namespace App\Documents;

use App\Models\DocumentType;
use App\View\Icons;
use Illuminate\Support\Str;

/**
 * Colour and icon of a document type (milestone 17, part D). The colour is one of the eight accent tokens
 * (--accent-1 … --accent-8, defined for every theme), the icon one of Icons::DOCUMENT_TYPE. Presentation only:
 * changing them never creates a new version of the type.
 */
final class TypeAppearance
{
    public const COLORS = [1, 2, 3, 4, 5, 6, 7, 8];

    private const ICONS = [
        'receipt' => ['faktur', 'invoice', 'uctenk', 'receipt', 'dobropis', 'credit', 'proforma'],
        'assignment' => ['smlouv', 'contract', 'dohod', 'agreement'],
        'shopping_cart' => ['objedn', 'order', 'purchase'],
        'local_shipping' => ['dodac', 'delivery', 'shipping'],
        'account_balance' => ['bank', 'vypis', 'statement'],
        'mail' => ['dopis', 'letter', 'posta', 'mail'],
        'gavel' => ['soud', 'court', 'legal', 'pravni'],
        'attach_money' => ['mzd', 'payroll', 'salary', 'plateb', 'payment'],
    ];

    /**
     * The next colour in turn, so that new types differ from the previous ones.
     */
    public static function nextColor(): int
    {
        return DocumentType::query()->count() % count(self::COLORS) + 1;
    }

    /**
     * An icon that fits words in the name or code (Czech and English), otherwise a plain document.
     */
    public static function defaultIcon(string $name, string $code = ''): string
    {
        $text = Str::lower(Str::ascii($name.' '.$code));
        foreach (self::ICONS as $icon => $words) {
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    return $icon;
                }
            }
        }

        return Icons::DOCUMENT_TYPE[0];
    }
}
