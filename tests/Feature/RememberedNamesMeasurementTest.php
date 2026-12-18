<?php

namespace Tests\Feature;

use App\Documents\DocumentLinks;
use App\Jobs\RecomputeRememberedName;
use App\Models\User;
use App\Settings\AppSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLinks;
use Tests\Concerns\CommitsFulltextData;
use Tests\TestCase;

/**
 * Milestone 19, part B3 measured on the set in tests/Fixtures/linking (remembered_names): the remembered name an
 * administrator adds recomputes exactly the documents whose text contains it, the document with only our company and
 * the supplier by name gets the expected counterparty (counterparty_with_remembered_names) and no other check changes.
 */
class RememberedNamesMeasurementTest extends TestCase
{
    use BuildsLinks, CommitsFulltextData;

    public function test_on_the_measurement_set_the_remembered_name_gives_the_expected_counterparty_and_changes_no_other_check(): void
    {
        /** @var array{our_company: list<array{ico: string, dic: string}>} $set */
        $set = json_decode((string) file_get_contents(base_path('tests/Fixtures/linking/expected.json')), true);
        $admin = User::factory()->admin()->create();
        app(AppSettings::class)->set(Request::create('/'), $admin, AppSettings::OUR_COMPANY, array_map(fn (array $row) => ['ico' => $row['ico'], 'dic' => $row['dic']], $set['our_company']));
        ['documents' => $documents, 'expected' => $expected] = $this->loadMeasurementSet($admin);
        $checks = function () use ($documents, $expected) {
            $found = [];
            foreach ($expected['links'] as $link) {
                $found[$link['from'].' → '.$link['to']] = app(DocumentLinks::class)->activeLink($documents[$link['from']], $documents[$link['to']])?->counterparty_check;
            }

            return $found;
        };
        $this->assertSame(array_combine(array_map(fn (array $link) => $link['from'].' → '.$link['to'], $expected['links']), array_column($expected['links'], 'counterparty')), $checks());

        Sanctum::actingAs($admin);
        foreach ($expected['remembered_names'] as $remembered) {
            $field = $remembered['identifier']['kind'] === 'company' ? 'ico' : 'dic';
            $queue = Queue::fake();
            $this->postJson('/api/admin/remembered-names', ['name' => $remembered['name'], $field => $remembered['identifier']['value']])->assertCreated();
            $recomputed = [];
            foreach ($queue->pushed(RecomputeRememberedName::class) as $job) {
                array_push($recomputed, ...$job->documentIds);
                $job->handle(app(DocumentLinks::class));
            }
            $wanted = array_map(fn (string $key) => $documents[$key]->id, $remembered['documents']);
            sort($wanted);
            sort($recomputed);
            $this->assertSame($wanted, $recomputed, $remembered['name'].': only the documents whose text contains it.');
        }
        $this->assertSame(array_combine(array_map(fn (array $link) => $link['from'].' → '.$link['to'], $expected['links']), array_map(fn (array $link) => $link['counterparty_with_remembered_names'] ?? $link['counterparty'], $expected['links'])), $checks(),
            'fv-lambda gets the counterparty by the name; no other check changes.');
    }
}
