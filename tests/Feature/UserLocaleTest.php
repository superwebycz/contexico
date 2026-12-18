<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\User;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Milestone 21, parts A1–A3: the own language of the user through PUT /api/me/locale, data.locale and meta.locale.
 */
class UserLocaleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['email' => 'jana@example.test', 'password' => 'Stavajici-heslo-1']);
    }

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_the_user_chooses_czech_english_or_no_own_language(): void
    {
        Sanctum::actingAs($this->user);

        foreach (['en', 'cs', null] as $locale) {
            $this->putJson('/api/me/locale', ['locale' => $locale])->assertOk()
                ->assertExactJsonStructure(['data' => ['id', 'name', 'email', 'role' => ['id', 'name'], 'is_admin', 'can_process_inbox', 'navigation' => ['document_groups'], 'must_change_password', 'locale']])
                ->assertJsonPath('data.id', $this->user->id)->assertJsonPath('data.locale', $locale)->assertJsonPath('data.email', 'jana@example.test')
                ->assertJsonPath('data.is_admin', false)->assertJsonPath('data.must_change_password', false);
            $this->assertSame($locale, $this->user->refresh()->locale);
        }
    }

    public function test_only_put_changes_the_language(): void
    {
        Sanctum::actingAs($this->user);

        foreach (['GET', 'POST', 'PATCH', 'DELETE'] as $method) {
            $this->json($method, '/api/me/locale', ['locale' => 'en'])->assertStatus(405);
        }
        $this->assertNull($this->user->refresh()->locale);
    }

    public function test_an_empty_string_clears_the_choice_and_spaces_are_trimmed(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/me/locale', ['locale' => ' en '])->assertOk()->assertJsonPath('data.locale', 'en');
        $this->assertSame('en', $this->user->refresh()->locale);

        $this->putJson('/api/me/locale', ['locale' => ''])->assertOk()->assertJsonPath('data.locale', null)->assertJsonStructure(['data' => ['locale']]);
        $this->assertNull($this->user->refresh()->locale);
    }

    public function test_an_unsupported_or_missing_language_is_refused_in_the_language_of_the_request(): void
    {
        app(UserAccounts::class)->setLocale($this->user, 'en');
        Sanctum::actingAs($this->user);

        $cases = [[['locale' => 'de'], 'is invalid.', 'není platná.'], [['locale' => 'EN'], 'is invalid.', 'není platná.'], [['locale' => 1], 'must be a string.', 'musí být text.'], [[], 'must be present.', 'musí být přítomno.']];
        foreach ($cases as [$body, $english, $czech]) {
            $message = (string) $this->putJson('/api/me/locale', $body)->assertUnprocessable()->assertJsonValidationErrors('locale')->json('errors.locale.0');
            $this->assertStringEndsWith($english, $message, json_encode($body).' is answered in English, the language of the user.');
        }
        $this->assertSame('en', $this->user->refresh()->locale, 'A refused value changes nothing.');

        app(UserAccounts::class)->setLocale($this->user, null);
        foreach ($cases as [$body, $english, $czech]) {
            $this->assertStringEndsWith($czech, (string) $this->putJson('/api/me/locale', $body)->assertUnprocessable()->json('errors.locale.0'), json_encode($body).' is answered in Czech, the default language.');
        }
        $this->assertNull($this->user->refresh()->locale);
    }

    public function test_the_choice_is_not_audited(): void
    {
        Sanctum::actingAs($this->user);
        $events = AuditEvent::query()->count();

        $this->putJson('/api/me/locale', ['locale' => 'en'])->assertOk();
        $this->putJson('/api/me/locale', ['locale' => null])->assertOk();

        $this->assertSame($events, AuditEvent::query()->count(), 'A personal display setting is not audited.');
    }

    public function test_me_carries_the_own_choice_and_the_language_of_the_request(): void
    {
        Sanctum::actingAs($this->user);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.locale', null)->assertJsonPath('meta.locale', 'cs');

        $this->putJson('/api/me/locale', ['locale' => 'en'])->assertOk();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.locale', 'en')->assertJsonPath('meta.locale', 'en');

        $this->putJson('/api/me/locale', ['locale' => 'cs'])->assertOk();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.locale', 'cs')->assertJsonPath('meta.locale', 'cs');
    }

    public function test_the_sign_in_response_carries_the_own_choice_of_the_account(): void
    {
        $this->postJson('/api/login', ['email' => 'jana@example.test', 'password' => 'Stavajici-heslo-1'])->assertOk()->assertJsonPath('user.locale', null);

        app(UserAccounts::class)->setLocale($this->user, 'en');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => 'jana@example.test', 'password' => 'Stavajici-heslo-1'])->assertOk()->assertJsonPath('user.locale', 'en')->assertJsonMissingPath('data');
    }

    public function test_a_temporary_password_allows_the_change_of_language_and_nothing_more(): void
    {
        $this->user->forceFill(['must_change_password' => true])->save();
        $token = $this->user->createToken('test')->plainTextToken;

        $this->bearer($token)->putJson('/api/me/locale', ['locale' => 'en'])->assertOk()->assertJsonPath('data.locale', 'en')->assertJsonPath('data.must_change_password', true);
        $this->bearer($token)->getJson('/api/documents')->assertForbidden()->assertJsonPath('code', 'password_change_required');
        $this->bearer($token)->getJson('/api/users')->assertForbidden()->assertJsonPath('code', 'password_change_required');
        $this->assertSame('en', $this->user->refresh()->locale);
    }

    public function test_a_deactivated_account_cannot_change_its_language(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;
        $this->user->forceFill(['active' => false])->save();

        $this->bearer($token)->putJson('/api/me/locale', ['locale' => 'en'])->assertUnauthorized()->assertJsonPath('code', 'account_deactivated');
        $this->assertNull($this->user->refresh()->locale);
    }

    public function test_a_token_changes_only_its_own_account_and_a_guest_nothing(): void
    {
        $other = User::factory()->create();
        app(UserAccounts::class)->setLocale($other, 'cs');
        $token = $this->user->createToken('test')->plainTextToken;

        $this->bearer($token)->putJson('/api/me/locale', ['locale' => 'en', 'user_id' => $other->id, 'id' => $other->id])->assertOk()->assertJsonPath('data.id', $this->user->id);
        $this->assertSame(['en', 'cs'], [$this->user->refresh()->locale, $other->refresh()->locale]);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->putJson('/api/me/locale', ['locale' => 'cs'])->assertUnauthorized();
        $this->assertSame('en', $this->user->refresh()->locale);
    }

    public function test_the_change_is_rate_limited_like_the_rest_of_the_application(): void
    {
        config(['contexico.app_per_minute' => 2]);
        Sanctum::actingAs($this->user);

        $this->putJson('/api/me/locale', ['locale' => 'en'])->assertOk();
        $this->putJson('/api/me/locale', ['locale' => 'cs'])->assertOk();
        $this->putJson('/api/me/locale', ['locale' => 'en'])->assertTooManyRequests();
        $this->assertSame('cs', $this->user->refresh()->locale);
    }
}
