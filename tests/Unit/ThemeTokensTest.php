<?php

namespace Tests\Unit;

use App\Settings\AppSettings;
use PHPUnit\Framework\TestCase;

/**
 * Appearance themes in public/css/tokens.css (milestone 17, parts B and H): every theme defines the same tokens, print
 * always uses the light theme, and every text and icon colour meets WCAG AA on the background it is used on.
 */
class ThemeTokensTest extends TestCase
{
    private const SELECTORS = ['teal' => ':root,[data-theme="teal"]', 'light' => '[data-theme="light"]', 'dark' => '[data-theme="dark"]'];

    private const TEXT = 4.5;

    private const LARGE = 3.0;

    /**
     * Foreground token, background token and the minimum ratio: 4.5 for text, 3 for large text, icons and the focus
     * ring (WCAG 2.1 AA, 1.4.3 and 1.4.11). Names without a prefix are --color-*.
     *
     * @var list<array{string, string, float}>
     */
    private const PAIRS = [
        ['text', 'bg', self::TEXT], ['text', 'surface', self::TEXT], ['text', 'surface-alt', self::TEXT], ['text', 'surface-sunken', self::TEXT],
        ['text', 'row-hover', self::TEXT], ['text', 'highlight', self::TEXT], ['text', 'approval-step-bg', self::TEXT], ['text', 'text-preview-bg', self::TEXT],
        ['text', 'warning-softer', self::TEXT], ['text', 'input-focus-bg', self::TEXT],
        ['text-muted', 'surface', self::TEXT], ['text-muted', 'bg', self::TEXT], ['text-muted', 'surface-alt', self::TEXT], ['text-muted', 'surface-sunken', self::TEXT],
        ['text-muted', 'input-focus-bg', self::TEXT],
        ['heading', 'surface', self::TEXT], ['heading', 'bg', self::TEXT], ['heading', 'primary-soft', self::TEXT],
        ['link', 'surface', self::TEXT], ['link', 'bg', self::TEXT], ['link', 'row-hover', self::TEXT],
        ['primary-contrast', 'primary', self::TEXT], ['primary-contrast', 'primary-strong', self::TEXT], ['primary-strong', 'primary-soft', self::TEXT],
        ['danger-contrast', 'danger', self::TEXT], ['danger-contrast', 'danger-strong', self::TEXT], ['danger-text', 'danger-soft', self::TEXT],
        ['warning-contrast', 'warning', self::TEXT], ['warning-text', 'warning-soft', self::TEXT], ['warning-text', 'surface', self::TEXT],
        ['field-error', 'surface', self::TEXT], ['danger', 'surface', self::TEXT], ['success', 'surface', self::TEXT], ['caution', 'surface', self::TEXT],
        ['primary-contrast', 'success', self::TEXT], ['primary-contrast', 'neutral', self::TEXT], ['primary-contrast', 'caution', self::TEXT],
        ['primary-contrast', 'neutral-strong', self::TEXT], ['neutral-soft-text', 'neutral-soft', self::TEXT],
        ['nav-text', 'nav-bg', self::TEXT], ['nav-text-strong', 'nav-hover', self::TEXT], ['nav-active-text', 'nav-active', self::TEXT], ['nav-muted', 'nav-bg', self::TEXT],
        ['appbar-text', 'appbar-bg', self::TEXT], ['appbar-text', 'appbar-brand-bg', self::TEXT], ['appbar-text', 'appbar-button', self::TEXT],
        ['appbar-text', 'appbar-button-hover', self::TEXT], ['appbar-text', 'appbar-input-bg', self::TEXT], ['appbar-placeholder', 'appbar-input-bg', self::TEXT],
        ['appbar-placeholder', 'appbar-bg', self::TEXT], ['tooltip-text', 'tooltip-bg', self::TEXT],
        ['login-head-text', 'login-head-bg', self::TEXT], ['primary-contrast', 'login-button', self::TEXT], ['primary-contrast', 'login-button-hover', self::TEXT],
        ['table-head-text', 'table-head-bg', self::TEXT], ['table-head-control', 'table-head-bg', self::LARGE], ['preview-text', 'preview-bg', self::TEXT],
        ['audit-added', 'surface', self::TEXT], ['audit-removed', 'surface', self::TEXT], ['audit-changed', 'surface', self::TEXT], ['audit-meta', 'surface', self::TEXT],
        ['status-draft-fg', 'status-draft-bg', self::TEXT], ['status-pending-fg', 'status-pending-bg', self::TEXT],
        ['status-approved-fg', 'status-approved-bg', self::TEXT], ['status-rejected-fg', 'status-rejected-bg', self::TEXT],
        ['accent-1-fg', 'accent-1-bg', self::TEXT], ['accent-2-fg', 'accent-2-bg', self::TEXT], ['accent-3-fg', 'accent-3-bg', self::TEXT], ['accent-4-fg', 'accent-4-bg', self::TEXT],
        ['accent-5-fg', 'accent-5-bg', self::TEXT], ['accent-6-fg', 'accent-6-bg', self::TEXT], ['accent-7-fg', 'accent-7-bg', self::TEXT], ['accent-8-fg', 'accent-8-bg', self::TEXT],
        ['focus', 'bg', self::LARGE], ['focus', 'surface', self::LARGE], ['nav-focus', 'nav-bg', self::LARGE], ['nav-focus', 'appbar-bg', self::LARGE],
        ['primary', 'surface', self::LARGE], ['neutral', 'surface', self::LARGE],
        ['primary-strong', 'surface', self::LARGE], ['danger-text', 'surface', self::LARGE], ['text-muted', 'surface-sunken', self::LARGE],
    ];

    /**
     * Rules of app.css that may fade an element with opacity: contrast is measured on the tokens, so text must never be
     * faded. Disabled buttons are exempt from WCAG contrast, the mockup bars on the theme cards are decoration, the native
     * radio inputs of the colour and icon pickers are invisible (the label shows the choice).
     */
    private const OPACITY_ALLOWED = ['button:disabled', '.mock-nav span', '.mock-panel span', '.swatch input,.icon-choice input'];

    private static function css(): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(dirname(__DIR__, 2).'/public/css/tokens.css'));
    }

    /**
     * Declarations of the first rule with exactly this selector.
     *
     * @return array<string, string>
     */
    private static function block(string $css, string $selector): array
    {
        $start = strpos($css, $selector.'{');
        self::assertNotFalse($start, "tokens.css has no rule $selector");
        $body = substr($css, $start + strlen($selector) + 1, (int) strpos($css, '}', $start) - $start - strlen($selector) - 1);
        preg_match_all('/([-\w]+)\s*:\s*([^;]+);/', $body, $found, PREG_SET_ORDER);

        return array_combine(array_column($found, 1), array_map('trim', array_column($found, 2)));
    }

    /**
     * @return array{float, float, float}
     */
    private static function rgb(string $hex): array
    {
        self::assertMatchesRegularExpression('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $hex, 'Colours in contrast pairs are plain hex.');
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        return [hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255];
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(fn (float $c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, self::rgb($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    private static function ratio(string $foreground, string $background): float
    {
        $a = self::luminance($foreground);
        $b = self::luminance($background);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    public function test_every_theme_of_the_settings_has_a_block_and_the_same_tokens(): void
    {
        $this->assertSame(AppSettings::THEMES, array_keys(self::SELECTORS));
        $css = self::css();
        $teal = self::block($css, self::SELECTORS['teal']);
        $this->assertGreaterThan(80, count($teal));
        foreach (self::SELECTORS as $theme => $selector) {
            $tokens = self::block($css, $selector);
            $this->assertSame(array_keys($teal), array_keys($tokens), "Theme $theme defines the same tokens in the same order as Tyrkys.");
            $this->assertSame($theme === 'dark' ? 'dark' : 'light', $tokens['color-scheme'], "Theme $theme tells the browser its colour scheme (form controls, scroll bars).");
        }
        preg_match_all('/\[data-theme="([a-z]+)"\]/', $css, $themes);
        $this->assertSame(AppSettings::THEMES, array_values(array_unique($themes[1])), 'tokens.css offers exactly the themes the settings accept.');
    }

    public function test_print_always_uses_the_light_theme_whatever_the_chosen_one(): void
    {
        $css = self::css();
        $this->assertSame(1, preg_match('/@media print\s*\{\s*:root,\[data-theme\]\s*\{([^}]*)\}\s*\}\s*$/', $css, $print), 'The print block is the last rule, so it wins over every theme.');
        $this->assertSame(self::block($css, self::SELECTORS['light']), self::block($css, ':root,[data-theme]'), 'Print and PDF use the light theme.');
    }

    public function test_no_text_is_faded_with_opacity_below_the_measured_contrast(): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(dirname(__DIR__, 2).'/public/css/app.css'));
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
        $faded = [];
        foreach ($rules as [, $selector, $body]) {
            if (preg_match('/(?:^|;)\s*opacity\s*:\s*(?:0?\.\d+|0)\s*(?:;|$)/', $body) === 1) {
                $faded[] = trim($selector);
            }
        }
        $this->assertNotSame([], $faded, 'The rule sees the opacity of disabled buttons.');
        $this->assertSame([], array_values(array_diff($faded, self::OPACITY_ALLOWED)), 'Text is never faded with opacity; use a token with enough contrast instead.');
    }

    public function test_contrast_meets_wcag_aa_in_every_theme(): void
    {
        $this->assertEqualsWithDelta(21.0, self::ratio('#000', '#fff'), 0.001);
        $this->assertEqualsWithDelta(4.48, self::ratio('#777777', '#ffffff'), 0.01, '#777 on white is the classic just-failing grey.');

        $css = self::css();
        $failures = [];
        foreach (self::SELECTORS as $theme => $selector) {
            $tokens = self::block($css, $selector);
            foreach (self::PAIRS as [$foreground, $background, $minimum]) {
                $fg = $tokens[str_starts_with($foreground, 'status-') || str_starts_with($foreground, 'accent-') ? "--$foreground" : "--color-$foreground"] ?? null;
                $bg = $tokens[str_starts_with($background, 'status-') || str_starts_with($background, 'accent-') ? "--$background" : "--color-$background"] ?? null;
                $this->assertNotNull($fg, "$theme: token $foreground is missing");
                $this->assertNotNull($bg, "$theme: token $background is missing");
                $ratio = self::ratio($fg, $bg);
                if ($ratio < $minimum) {
                    $failures[] = sprintf('%s: %s %s on %s %s = %.2f : 1 (needs %.1f)', $theme, $foreground, $fg, $background, $bg, $ratio, $minimum);
                }
            }
        }
        $this->assertSame([], $failures, 'Every pair meets WCAG AA (4.5 : 1 for text, 3 : 1 for large text, icons and focus).');
    }
}
