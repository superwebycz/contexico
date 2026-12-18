<?php

namespace App\View;

/**
 * Icons of the local SVG sprite public/icons/material.svg (Material Icons by Google, Apache-2.0), used through the
 * <x-icon> component. Nothing is loaded from a CDN.
 */
final class Icons
{
    public const SPRITE = 'icons/material.svg';

    /**
     * Icons an administrator may choose for a document type (milestone 17, part D).
     *
     * @var list<string>
     */
    public const DOCUMENT_TYPE = ['description', 'receipt', 'assignment', 'gavel', 'shopping_cart', 'local_shipping', 'attach_money', 'account_balance', 'mail', 'work', 'event', 'folder', 'insert_drive_file', 'people', 'label'];

    /**
     * Every symbol of the sprite.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        preg_match_all('/<symbol id="([a-z_]+)"/', (string) file_get_contents(public_path(self::SPRITE)), $found);

        return $found[1];
    }
}
