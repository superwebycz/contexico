<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

class DaylightSavingTimeTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    private User $user;

    private DocumentType $type;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['password' => 'secret-pass-123']);
        $this->type = $this->makeType();
        $this->department = Department::factory()->create();
    }

    public function test_the_spring_hour_that_central_europe_skips_takes_logins_requests_and_new_documents(): void
    {
        foreach (['2027-03-28 02:00:00', '2027-03-28 02:30:00', '2027-03-28 02:59:59', '2028-03-26 02:30:00'] as $utc) {
            $this->travelTo(Carbon::parse($utc, 'UTC')->subDay());
            $token = $this->user->createToken('probe');
            $this->travelTo(Carbon::parse($utc, 'UTC'));
            $this->app['auth']->forgetGuards();

            $this->postJson('/api/login', ['email' => $this->user->email, 'password' => 'secret-pass-123'])->assertOk();
            $this->assertSame($utc, $this->user->fresh()?->getRawOriginal('last_login_at'), $utc);

            $this->app['auth']->forgetGuards();
            $this->withToken($token->plainTextToken)->getJson('/api/me')->assertOk();
            $this->assertSame($utc, DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->value('last_used_at'), $utc);

            $this->app['auth']->forgetGuards();
            Sanctum::actingAs($this->user);
            $id = $this->withHeaders(['Authorization' => ''])->postJson('/api/documents', $this->documentPayload($this->type, $this->department, ['metadata' => ['invoice_number' => 'DST-'.$utc]]))->assertCreated()->json('data.id');
            $this->assertSame([$utc, $utc], array_values((array) DB::table('documents')->where('id', $id)->first(['created_at', 'updated_at'])), $utc);
        }
    }

    public function test_times_of_the_autumn_hour_that_repeats_and_of_summer_and_winter_read_back_as_written(): void
    {
        Sanctum::actingAs($this->user);
        foreach (['2026-10-25 00:30:00', '2026-10-25 01:30:00', '2026-10-25 02:30:00', '2027-07-01 12:00:00', '2027-12-01 12:00:00'] as $utc) {
            $this->travelTo(Carbon::parse($utc, 'UTC'));
            $id = $this->postJson('/api/documents', $this->documentPayload($this->type, $this->department, ['metadata' => ['invoice_number' => 'DST-'.$utc]]))->assertCreated()->json('data.id');

            $this->assertSame($utc, DB::table('documents')->where('id', $id)->value('created_at'), $utc);
            $this->assertSame(Carbon::parse($utc, 'UTC')->toIso8601ZuluString(), Carbon::parse((string) $this->getJson('/api/documents/'.$id)->assertOk()->json('data.created_at'))->utc()->toIso8601ZuluString(), $utc);
        }
    }
}
