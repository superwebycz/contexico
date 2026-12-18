<?php

namespace AiSuggest\Tests\Settings;

use AiSuggest\Settings\Messages;
use PHPUnit\Framework\TestCase;

final class MessagesTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function placeholders(string $text): array
    {
        preg_match_all('/:[a-z_]+/', $text, $matches);
        $names = $matches[0];
        sort($names);

        return $names;
    }

    public function test_every_language_has_the_same_codes_and_placeholders(): void
    {
        $this->assertSame(['cs', 'en'], array_keys(Messages::TEXTS));
        $this->assertArrayHasKey(Messages::DEFAULT, Messages::TEXTS);
        $this->assertArrayHasKey(Messages::CLI, Messages::TEXTS);
        $czech = Messages::TEXTS['cs'];
        foreach (Messages::TEXTS as $locale => $texts) {
            $this->assertSame(array_keys($czech), array_keys($texts), "$locale has exactly the codes of cs.");
            foreach ($texts as $code => $text) {
                $this->assertNotSame('', trim($text), "$locale.$code");
                $this->assertSame(self::placeholders($czech[$code]), self::placeholders($text), "$locale.$code has the placeholders of cs.");
            }
        }
        foreach (Messages::TEXTS['en'] as $code => $text) {
            $this->assertDoesNotMatchRegularExpression('/[ěščřžýáíéůúťďňó]/iu', $text, "en.$code is English.");
        }
    }

    public function test_every_code_is_used_by_the_module(): void
    {
        $sources = '';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && $file->getFilename() !== 'Messages.php') {
                $sources .= (string) file_get_contents($file->getPathname());
            }
        }
        foreach (array_keys(Messages::TEXTS['cs']) as $code) {
            $this->assertStringContainsString("'$code'", $sources, "$code is not a dead text.");
        }
    }

    public function test_an_unknown_or_missing_language_gets_the_language_of_the_module(): void
    {
        $this->assertSame('en', Messages::locale('en'));
        $this->assertSame('cs', Messages::locale('cs'));
        foreach ([null, '', 'de', 'sk', 'EN', ' en', 'en-US', 1, ['en'], true] as $locale) {
            $this->assertSame('cs', Messages::locale($locale), (string) json_encode($locale));
        }
        $this->assertSame('Neznámý konektor.', Messages::text('unknown_connector', 'de'));
        $this->assertSame('Unknown connector.', Messages::text('unknown_connector', 'en'));
    }

    public function test_placeholders_are_replaced_once_and_an_unknown_code_stays_visible(): void
    {
        $this->assertSame('Model :count je dostupný.', Messages::text('model_available', 'cs', ['model' => ':count', 'count' => 3]), 'A value is not searched for placeholders again.');
        $this->assertSame('Connected, available models: 7.', Messages::text('connected', 'en', ['count' => 7]));
        $this->assertSame('Connected, available models: :count.', Messages::text('connected', 'en'));
        $this->assertSame('no_such_text', Messages::text('no_such_text', 'en'));
    }
}
