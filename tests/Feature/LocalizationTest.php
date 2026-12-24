<?php

namespace Tests\Feature;

use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Js;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocalizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function locales(): array
    {
        return ['cs' => ['cs', 'en'], 'en' => ['en', 'cs']];
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    #[DataProvider('locales')]
    public function test_dashboard_texts_follow_the_locale(string $locale, string $other): void
    {
        app()->setLocale($locale);
        $page = $this->actingAs($this->admin())->get('/dashboard')->assertOk();

        foreach (['overview', 'recent_activity', 'recent_documents', 'documents_total', 'awaiting_approval', 'new_this_week', 'today', 'yesterday', 'earlier'] as $key) {
            $page->assertSee(__('dms.dashboard.'.$key, [], $locale), false);
            $page->assertDontSee(__('dms.dashboard.'.$key, [], $other), false);
        }
    }

    #[DataProvider('locales')]
    public function test_login_page_texts_follow_the_locale(string $locale, string $other): void
    {
        User::factory()->create();
        app()->setLocale($locale);
        $page = $this->get('/login')->assertOk();

        foreach (['email', 'password', 'submit'] as $key) {
            $page->assertSee(__('dms.auth.'.$key, [], $locale), false);
        }
        $page->assertSee('<title>'.__('dms.auth.login_title', [], $locale).' – ', false);
        $page->assertDontSee('<title>'.__('dms.auth.login_title', [], $other).' – ', false);
        $page->assertDontSee('>'.__('dms.auth.submit', [], $other).'</button>', false);
        $page->assertSee('<html lang="'.$locale.'" data-theme="teal">', false);

        foreach (['too_many_attempts', 'invalid_credentials', 'check_input'] as $key) {
            $page->assertSee(Js::from(__('dms.auth.'.$key, [], $locale))->toHtml(), false);
        }
        $page->assertSee(Js::from(__('dms.common.network_error', [], $locale))->toHtml(), false);
    }

    #[DataProvider('locales')]
    public function test_logout_page_texts_follow_the_locale(string $locale, string $other): void
    {
        app()->setLocale($locale);

        $this->get('/logout')
            ->assertOk()
            ->assertSee('<title>'.__('dms.auth.logout_title', [], $locale).' – ', false)
            ->assertSee(__('dms.auth.logging_out', [], $locale), false)
            ->assertDontSee(__('dms.auth.logging_out', [], $other), false);
    }

    #[DataProvider('locales')]
    public function test_admin_pages_follow_the_locale(string $locale, string $other): void
    {
        app()->setLocale($locale);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/document-types')->assertOk()->assertSee(__('dms.document_types.title', [], $locale), false)->assertDontSee('>'.__('dms.document_types.new', [], $other).'<', false);
        $this->actingAs($admin)->get('/departments')->assertOk()->assertSee(__('dms.departments.title', [], $locale), false)->assertDontSee('>'.__('dms.departments.new', [], $other).'<', false);
    }

    public function test_unknown_translation_keys_are_not_shown_as_raw_keys_on_pages(): void
    {
        foreach (['cs', 'en'] as $locale) {
            app()->setLocale($locale);
            $admin = $this->admin();

            foreach (['/login', '/logout', '/dashboard', '/document-types', '/document-types/create', '/departments'] as $uri) {
                $content = (string) $this->actingAs($admin)->get($uri)->getContent();
                $this->assertDoesNotMatchRegularExpression('/\bdms\.[a-z_]+\.[a-z_.]+\b/', strip_tags($content === '' ? '' : (string) preg_replace('/<script\b.*?<\/script>/s', '', $content)), "$uri ($locale) shows an untranslated key");
            }
        }
    }

    public function test_default_locale_is_czech_and_fallback_is_english(): void
    {
        $this->assertSame('cs', config('app.locale'));
        $this->assertSame('en', config('app.fallback_locale'));
    }

    public function test_missing_czech_key_falls_back_to_english_instead_of_showing_the_key(): void
    {
        app()->setLocale('cs');

        $message = __('validation.accepted_if', ['attribute' => 'foo', 'other' => 'bar', 'value' => 'baz']);

        $this->assertNotSame('validation.accepted_if', $message);
        $this->assertStringContainsString('foo', $message);
        $this->assertStringContainsString('baz', $message);
        $this->assertStringNotContainsString(':attribute', $message);
    }

    #[DataProvider('locales')]
    public function test_login_validation_messages_are_localized(string $locale, string $other): void
    {
        app()->setLocale($locale);

        $response = $this->postJson('/api/login', [])->assertUnprocessable();

        $expected = __('validation.required', ['attribute' => __('validation.attributes.email', [], $locale)], $locale);
        $this->assertSame($expected, $response->json('errors.email.0'));
        $this->assertNotSame(__('validation.required', ['attribute' => __('validation.attributes.email', [], $other)], $other), $response->json('errors.email.0'));
    }

    public function test_czech_validation_messages_are_czech_not_english(): void
    {
        app()->setLocale('cs');
        $this->actingAs($this->admin());

        $errors = $this->postJson('/api/departments', [])->assertUnprocessable()->json('errors.name.0');

        $this->assertSame('Pole název je povinné.', $errors);
    }

    public function test_english_validation_messages_are_english(): void
    {
        app()->setLocale('en');
        $this->actingAs($this->admin());

        $this->assertSame('The name field is required.', $this->postJson('/api/departments', [])->assertUnprocessable()->json('errors.name.0'));
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}>
     */
    public static function czechValidationCases(): array
    {
        return [
            'string too long' => ['/api/departments', ['name' => str_repeat('a', 256)], 'name', 'Pole název nesmí být delší než 255 znaků.'],
            'name not text' => ['/api/departments', ['name' => ['x']], 'name', 'Pole název musí být text.'],
            'active not boolean' => ['/api/departments', ['name' => 'X', 'active' => 'maybe'], 'active', 'Pole aktivní musí být ano nebo ne.'],
            'code format' => ['/api/document-types', ['name' => 'X', 'code' => 'Bad Code'], 'code', 'Pole kód má neplatný formát.'],
            'code missing' => ['/api/document-types', ['name' => 'X'], 'code', 'Pole kód je povinné.'],
            'fields not array' => ['/api/document-types', ['name' => 'X', 'code' => 'x', 'fields' => 'no'], 'fields', 'Pole pole musí být seznam.'],
            'field name missing' => ['/api/document-types', ['name' => 'X', 'code' => 'x', 'fields' => [['key' => 'a', 'data_type' => 'text']]], 'fields.0.name', 'Pole Název pole je povinné.'],
            'field type invalid' => ['/api/document-types', ['name' => 'X', 'code' => 'x', 'fields' => [['name' => 'A', 'key' => 'a', 'data_type' => 'bogus']]], 'fields.0.data_type', 'Vybraná hodnota pole Datový typ není platná.'],
            'duplicate field key' => ['/api/document-types', ['name' => 'X', 'code' => 'x', 'fields' => [['name' => 'A', 'key' => 'a', 'data_type' => 'text'], ['name' => 'B', 'key' => 'a', 'data_type' => 'text']]], 'fields.0.key', 'Pole Klíč pole obsahuje duplicitní hodnotu.'],
            'select without options' => ['/api/document-types', ['name' => 'X', 'code' => 'x', 'fields' => [['name' => 'A', 'key' => 'a', 'data_type' => 'select']]], 'fields.0.options', 'Pole typu výběr musí mít alespoň jednu možnost.'],
            'options on text' => ['/api/document-types', ['name' => 'X', 'code' => 'x', 'fields' => [['name' => 'A', 'key' => 'a', 'data_type' => 'text', 'options' => ['x']]]], 'fields.0.options', 'Možnosti lze zadat jen u pole typu výběr.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('czechValidationCases')]
    public function test_czech_validation_messages_for_admin_api(string $uri, array $payload, string $field, string $message): void
    {
        app()->setLocale('cs');

        $errors = $this->actingAs($this->admin())->postJson($uri, $payload)->assertUnprocessable()->json('errors');

        $this->assertSame($message, $errors[$field][0]);
    }

    public function test_unique_code_message_is_czech(): void
    {
        app()->setLocale('cs');
        DocumentType::factory()->create(['code' => 'invoice']);

        $this->actingAs($this->admin())->postJson('/api/document-types', ['name' => 'X', 'code' => 'invoice'])->assertJsonPath('errors.code.0', 'Hodnota pole kód už je použita.');
    }

    public function test_filter_validation_messages_are_czech(): void
    {
        app()->setLocale('cs');
        $admin = $this->admin();

        $this->actingAs($admin)->getJson('/api/departments?active=maybe')->assertUnprocessable()->assertJsonPath('errors.active.0', 'Pole aktivní musí být ano nebo ne.');
        $type = DocumentType::factory()->create();
        $this->actingAs($admin)->getJson('/api/document-types/'.$type->id.'?version=0')->assertUnprocessable()->assertJsonPath('errors.version.0', 'Pole verze musí být alespoň 1.');
    }

    public function test_api_machine_messages_stay_english_regardless_of_locale(): void
    {
        app()->setLocale('cs');
        User::factory()->create(['email' => 'a@b.example.test', 'password' => 'secret-pass']);

        $this->postJson('/api/login', ['email' => 'a@b.example.test', 'password' => 'wrong'])->assertUnauthorized()->assertJson(['message' => 'Invalid credentials.']);
    }
}
