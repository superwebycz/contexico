<?php

namespace Tests\Architecture;

use App\Documents\DocumentAccess;
use App\Enums\ModuleStatus;
use App\ExtApi\InboxExclusions;
use App\Models\ApiClient;
use App\Models\Department;
use App\Models\Document;
use App\Models\InboxItemExternalSuggestion;
use App\Models\MailAccount;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use App\Modules\Catalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route as Router;
use Tests\Concerns\BuildsClassification;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\TestCase;

/**
 * The OpenAPI specification docs/api/ext-v1.yaml is the contract of the external API: every documented
 * operation exists with its scope, and no route exists that is not documented.
 */
class ExtApiContractTest extends TestCase
{
    use BuildsClassification, BuildsDocuments, BuildsInbox, RefreshDatabase;

    /**
     * @return array<string, string> "METHOD /path" => scope
     */
    private function documented(): array
    {
        $operations = [];
        $path = null;
        $method = null;

        foreach (file(base_path('docs/api/ext-v1.yaml')) ?: [] as $line) {
            if (preg_match('/^  (\/\S*):\s*$/', $line, $m) === 1) {
                $path = $m[1];
            } elseif ($path !== null && preg_match('/^    (get|post|put|delete):\s*$/', $line, $m) === 1) {
                $method = strtoupper($m[1]);
            } elseif ($path !== null && $method !== null && preg_match('/^      x-scope:\s*(\S+)\s*$/', $line, $m) === 1) {
                $operations["$method $path"] = $m[1];
            }
        }

        return $operations;
    }

    /**
     * @return array<string, string>
     */
    private function forbidden(): array
    {
        $answers = [];
        $path = null;
        $operation = null;
        $open = null;

        foreach (file(base_path('docs/api/ext-v1.yaml')) ?: [] as $line) {
            if ($open !== null && (trim($line) === '' || preg_match('/^ {9}/', $line) === 1)) {
                $answers[$open] = ($answers[$open] ?? '').$line;

                continue;
            }
            $open = null;
            if (preg_match('/^  (\/\S*):\s*$/', $line, $m) === 1) {
                $path = $m[1];
                $operation = null;
            } elseif ($path !== null && preg_match('/^    (get|post|put|delete):\s*$/', $line, $m) === 1) {
                $operation = strtoupper($m[1]).' '.$path;
            } elseif ($operation !== null && preg_match('/^ {8}[\'"]?403[\'"]?:\s*$/', $line) === 1) {
                $open = $operation;
                $answers[$open] = '';
            }
        }

        return $answers;
    }

    /**
     * @return array<string, string>
     */
    private function implemented(): array
    {
        $operations = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (! $route instanceof Route || ! str_starts_with($route->uri(), 'api/ext/v1/')) {
                continue;
            }

            $scopes = array_values(array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'ext.scope:')));
            $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
            $operations[$method.' '.substr($route->uri(), strlen('api/ext/v1'))] = $scopes === [] ? 'none' : substr((string) $scopes[0], strlen('ext.scope:'));
        }

        return $operations;
    }

    private static function withoutComments(string $code): string
    {
        $kept = '';
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $kept .= is_array($token) ? $token[1] : $token;
        }

        return $kept;
    }

    public function test_routes_methods_and_scopes_match_the_specification(): void
    {
        $documented = $this->documented();
        ksort($documented);
        $implemented = $this->implemented();
        ksort($implemented);

        $this->assertNotEmpty($documented);
        $this->assertSame($documented, $implemented);
    }

    public function test_every_external_route_needs_the_client_token(): void
    {
        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/ext/')) {
                $this->assertContains('ext.client', $route->gatherMiddleware(), $route->uri());
                $this->assertNotContains('auth:sanctum', $route->gatherMiddleware(), $route->uri().': user tokens are never accepted.');
                $this->assertContains('throttle:ext-api', $route->gatherMiddleware(), $route->uri().' is rate limited per client.');
                $this->assertStringStartsWith('App\\Http\\Controllers\\Ext\\', $route->getActionName());
            }
        }
    }

    /**
     * Milestone 30 (T5, P-22, P-31): the core sends out only along these paths — signed webhooks (WebhookDispatcher),
     * questions to modules (ModuleClient) and connections to the mail servers of mailboxes (ImapEngineClient); milestone
     * 33 (T5, T15) adds the fourth, the sign-in with Microsoft 365 (MicrosoftSignIn). The IMAP library is named only in
     * its adapter.
     */
    public function test_only_the_four_outbound_paths_send_requests_out(): void
    {
        $outbound = ['app/Webhooks/WebhookDispatcher.php', 'app/Webhooks/ModuleClient.php', 'app/MailImport/ImapEngineClient.php', 'app/MailImport/MicrosoftSignIn.php'];
        $network = '/Http::|GuzzleHttp|curl_init|fsockopen|stream_socket_client|stream_socket_server|socket_create/';
        foreach (['stream_socket_server(', 'socket_create(AF_INET', 'Http::post('] as $canary) {
            $this->assertMatchesRegularExpression($network, $canary, "The rule must catch $canary.");
        }

        foreach ([app_path(), base_path('routes'), config_path()] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen(base_path()) + 1);
                $code = (string) file_get_contents($file->getPathname());

                if (! in_array($relative, $outbound, true)) {
                    $this->assertDoesNotMatchRegularExpression($network, $code, $file->getFilename().': only the four outbound paths of P-22 may send requests out.');
                }
                if ($relative !== 'app/MailImport/ImapEngineClient.php') {
                    $this->assertStringNotContainsString('DirectoryTree\\ImapEngine', $code, $file->getFilename().': the IMAP library is used only in its adapter (T4).');
                }
            }
        }
    }

    /**
     * Milestone 33 (T5, T6, T12, T15, P-31, P-35): Microsoft 365 is back as a sign-in of a user. Only MicrosoftSignIn
     * names the sign-in server and only MailboxTarget the IMAP server of Microsoft; XOAUTH2 (the library sends it) and
     * the removed client credentials (MicrosoftToken) are named nowhere. The test target, the only target without TLS
     * that no administrator set up, is made in one place, right after the test addresses were found to apply to the
     * mailbox, and only MicrosoftSignIn reads them.
     */
    public function test_microsoft_365_is_reached_only_through_its_sign_in_and_its_fixed_imap_server(): void
    {
        $rules = [
            'login.microsoftonline.com' => ['/login\.microsoftonline\.com/i', ['app/MailImport/MicrosoftSignIn.php']],
            'outlook.office365.com' => ['/outlook\.office365\.com/i', ['app/MailImport/MailboxTarget.php']],
            'XOAUTH2 or MicrosoftToken' => ['/XOAUTH2|MicrosoftToken/i', []],
            'the test target' => ['/(?<!function )\bmicrosoftTest\(/', ['app/MailImport/MicrosoftSignIn.php']],
            'the test addresses' => ['/contexico\.mail\.ms_test\b/', ['app/MailImport/MicrosoftSignIn.php']],
        ];
        $canaries = [
            'login.microsoftonline.com' => ["'https://LOGIN.microsoftonline.com/'"],
            'outlook.office365.com' => ["'outlook.office365.com'"],
            'XOAUTH2 or MicrosoftToken' => ['AUTHENTICATE XOAUTH2', 'xoauth2', 'App\\MailImport\\MicrosoftToken'],
            'the test target' => ['MailboxTarget::microsoftTest($host, 143, $user, $token)', '$target = self::microsoftTest('],
            'the test addresses' => ["config('contexico.mail.ms_test.imap')", "config('contexico.mail.ms_test')"],
        ];
        foreach ($canaries as $name => $examples) {
            foreach ($examples as $canary) {
                $this->assertMatchesRegularExpression($rules[$name][0], $canary, "The rule about $name must catch $canary.");
            }
        }
        $this->assertDoesNotMatchRegularExpression($rules['the test target'][0], 'public static function microsoftTest(string $host', 'The definition is no call.');
        foreach ([
            "<?php \$u = 'https://x'; \$t = MailboxTarget::microsoftTest(\$h, 143, \$user, \$tok);",
            '<?php $u = "/* "; $t = self::microsoftTest($h, 143, $user, $tok); $v = " */";',
            "<?php \$u = '#'; \$t = MailboxTarget::microsoftTest(\$h, 143, \$user, \$tok);",
        ] as $canary) {
            $this->assertSame(1, preg_match_all($rules['the test target'][0], self::withoutComments($canary)), "A call after a string that looks like a comment still counts: $canary");
        }
        foreach ([
            "<?php // MailboxTarget::microsoftTest(\$h, 143, \$user, \$tok)\n\$x = 1;",
            "<?php # self::microsoftTest(\$h)\n\$x = 1;",
            '<?php /** Made only by MailboxTarget::microsoftTest($h). */ $x = 1;',
            '<?php /* self::microsoftTest($h) */ $x = 1;',
        ] as $canary) {
            $this->assertSame(0, preg_match_all($rules['the test target'][0], self::withoutComments($canary)), "A comment is no call: $canary");
        }
        $this->assertFileDoesNotExist(app_path('MailImport/MicrosoftToken.php'));

        $found = array_fill_keys(array_keys($rules), []);
        $calls = 0;
        $checked = 0;
        foreach ([app_path(), base_path('routes'), config_path(), database_path(), base_path('bootstrap')] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen(base_path()) + 1);
                $code = (string) file_get_contents($file->getPathname());
                $withoutComments = self::withoutComments($code);
                foreach ($rules as $name => [$pattern]) {
                    if (preg_match($pattern, $name === 'the test target' ? $withoutComments : $code) === 1) {
                        $found[$name][] = $relative;
                    }
                }
                $calls += preg_match_all($rules['the test target'][0], $withoutComments);
                $checked++;
            }
        }
        $this->assertGreaterThan(100, $checked);
        foreach ($rules as $name => [, $allowed]) {
            $this->assertSame($allowed, $found[$name], "Only these files name $name.");
        }
        $this->assertSame(1, $calls, 'The test target is made in one place.');

        $signIn = (string) file_get_contents(app_path('MailImport/MicrosoftSignIn.php'));
        $this->assertStringContainsString("\$test = self::testEndpoints(\$account->ms_tenant);\n\n        return \$test === null\n            ? MailboxTarget::microsoft(", $signIn, 'The test target only when the test addresses apply to the tenant of the mailbox.');
        $this->assertStringContainsString("if (app()->environment('production') || ! str_ends_with(strtolower(\$tenant), self::TEST_TENANT_SUFFIX)", $signIn, 'The test addresses never apply in production and only to a tenant of the domain .test.');
        $this->assertSame(['password', 'microsoft'], MailAccount::AUTHS, 'A mailbox signs in with a password (or an app password) or with Microsoft 365.');
    }

    public function test_the_module_guide_documents_every_scope_event_and_the_signature_vector(): void
    {
        $guide = (string) file_get_contents(base_path('docs/modules.md'));
        $czech = (string) file_get_contents(base_path('docs/modules.cs.md'));

        foreach ([...array_keys(Catalog::SCOPES), ...array_keys(Catalog::EVENTS)] as $name) {
            $this->assertStringContainsString('| `'.$name.'` |', $guide, $name.' is missing from docs/modules.md.');
            $this->assertStringContainsString('| `'.$name.'` |', $czech, $name.' is missing from docs/modules.cs.md.');
        }

        $this->assertStringContainsString('v1=c89214b5b5da833daed6f0b8c5bb6bd58cea9022bd80ccc78230f3942d632925', $guide);
        $this->assertStringContainsString('docs/modules.md', (string) file_get_contents(base_path('README.md')));
    }

    public function test_a_client_written_for_milestone_9_still_works_with_the_additive_fields(): void
    {
        Queue::fake();
        $type = $this->makeType([['key' => 'invoice_number', 'name' => 'Číslo faktury', 'data_type' => 'text', 'required' => true, 'options' => null]]);
        $department = Department::factory()->create();
        $item = $this->newItem('faktura.pdf');
        $module = (new Module)->forceFill(['slug' => 'old', 'name' => 'Old module', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['inbox:read', 'inbox:suggest'], 'granted_events' => [], 'activated_at' => '2026-10-01 10:00:00']);
        $module->save();
        $token = 'ctx_old-token-0123456789abcdefghijklmnopqrstuvwxyz';
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'old', 'token_prefix' => 'ctx_old', 'token_hash' => hash('sha256', $token), 'scopes' => ['inbox:read', 'inbox:suggest']])->save();
        $this->withHeader('Authorization', 'Bearer '.$token);

        $this->putJson("/api/ext/v1/inbox/{$item->id}/suggestion", ['document_type_id' => $type->id, 'department_id' => $department->id, 'fields' => [['key' => 'invoice_number', 'value' => 'FV-1', 'evidence' => 'FV-1']]])
            ->assertOk()->assertExactJson(['data' => ['inbox_item_id' => $item->id, 'document_type_id' => $type->id, 'department_id' => $department->id, 'fields' => ['invoice_number' => 'FV-1']]]);
        $stored = InboxItemExternalSuggestion::query()->sole();
        $this->assertSame([null, null, false], [$stored->confidence, $stored->reason, $stored->truncated]);

        $detail = $this->getJson("/api/ext/v1/inbox/{$item->id}")->assertOk()->json('data');
        $this->assertIsArray($detail);
        $v090 = ['id', 'name', 'size', 'mime_type', 'status', 'text_status', 'received_at'];
        $this->assertSame($v090, array_slice(array_keys($detail), 0, count($v090)), 'Fields of v0.9.0 keep their names and order.');
        $this->assertSame(['source', 'rule_suggestion', 'summary'], array_values(array_diff(array_keys($detail), $v090)), 'Only optional fields are added.');
        $this->assertSame(['kind' => 'folder'], $detail['source'], 'Since 0.30.0 only the kind of the source (P-22).');
        $this->assertNull($detail['summary'], 'A client of milestone 9 sends no summary and reads null.');
        $this->assertSame([$item->id, 'faktura.pdf', 'new'], [$detail['id'], $detail['name'], $detail['status']]);

        $spec = (string) file_get_contents(base_path('docs/api/ext-v1.yaml'));
        foreach (['rule_suggestion:', 'old_client:', 'new_client:', 'truncated:', 'reason:', 'summary_client:', 'summary: Delivery', 'source: {kind: mail}', 'source: {kind: folder}'] as $documented) {
            $this->assertStringContainsString($documented, $spec, "$documented is documented with an example.");
        }
    }

    public function test_the_refusals_of_an_inbox_text_are_listed_in_the_header_and_at_both_routes(): void
    {
        $header = (string) strstr((string) file_get_contents(base_path('docs/api/ext-v1.yaml')), "\nservers:", true);
        $forbidden = $this->forbidden();

        foreach ([InboxExclusions::EXCLUDED, InboxExclusions::UNCLASSIFIED] as $code) {
            $this->assertStringContainsString($code, $header, "$code is listed among the error codes of the header.");
            foreach (['GET /inbox/{id}/text', 'PUT /inbox/{id}/suggestion'] as $route) {
                $this->assertStringContainsString($code, $forbidden[$route] ?? '', "$code is documented in the 403 answer of $route.");
            }
        }
    }

    public function test_a_client_with_the_scope_sees_documents_regardless_of_the_roles_of_users(): void
    {
        $invoice = $this->makeType();
        $contract = $this->makeType();
        $referent = Role::query()->create(['name' => 'Referent', 'name_key' => 'referent', 'sees_all_documents' => false]);
        $referent->documentTypes()->sync([$invoice->id]);
        $nobody = Role::query()->create(['name' => 'Nikdo', 'name_key' => 'nikdo', 'sees_all_documents' => false]);
        $franta = User::factory()->create(['role_id' => $referent->id]);
        $own = $this->makeDocument($franta, $invoice);
        $contractOfFranta = $this->makeDocument($franta, $contract);
        $ofNobody = $this->makeDocument(User::factory()->create(['role_id' => $nobody->id]), $contract);
        $ofAdmin = $this->makeDocument(User::factory()->admin()->create(), $contract);
        $this->assertSame([], array_column((array) $this->actingAs($franta)->getJson('/api/documents?document_type_id='.$contract->id.'&per_page=100')->json('data'), 'id'), 'Franta lists no contracts in the application, not even his own.');
        $this->assertFalse(app(DocumentAccess::class)->canView($franta, $ofNobody));
        $this->app['auth']->forgetGuards();

        $module = (new Module)->forceFill(['slug' => 'archiv', 'name' => 'Archiv', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => ['documents:read', 'approvals:read'], 'granted_events' => [], 'activated_at' => '2026-10-01 10:00:00']);
        $module->save();
        $token = 'ctx_archiv-token-0123456789abcdefghijklmnopqrstuvwx';
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'archiv', 'token_prefix' => 'ctx_archiv', 'token_hash' => hash('sha256', $token), 'scopes' => ['documents:read', 'approvals:read']])->save();
        $this->withHeader('Authorization', 'Bearer '.$token);

        $listed = array_column((array) $this->getJson('/api/ext/v1/documents?per_page=100')->assertOk()->json('data'), 'id');
        $this->assertEqualsCanonicalizing([$own->id, $contractOfFranta->id, $ofNobody->id, $ofAdmin->id], $listed, 'The external API lists every document; roles apply to people only.');
        foreach ([$own, $contractOfFranta, $ofNobody, $ofAdmin] as $document) {
            $this->getJson("/api/ext/v1/documents/{$document->id}")->assertOk()->assertJsonPath('data.id', $document->id);
            $this->getJson("/api/ext/v1/documents/{$document->id}/approval")->assertOk();
        }

        $query = Document::query()->where('status', 'draft');
        $scoped = app(DocumentAccess::class)->forModule(clone $query);
        $this->assertSame([$query->toSql(), $query->getBindings()], [$scoped->toSql(), $scoped->getBindings()], 'forModule() adds no condition: the behaviour before milestone 14.');
    }
}
