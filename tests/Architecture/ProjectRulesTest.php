<?php

namespace Tests\Architecture;

use App\Audit\AuditFeed;
use App\Classification\ExternalSuggestionProvider;
use App\Classification\RulesSuggestionProvider;
use App\Classification\SuggestionProvider;
use App\Classification\SuggestionService;
use App\Documents\DocumentBatchStarter;
use App\Documents\DocumentListCriteria;
use App\Documents\MetadataSchema;
use App\Enums\FieldType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Ext\InboxController as ExtInboxController;
use App\Http\Controllers\Ext\SuggestionController as ExtSuggestionController;
use App\Http\Middleware\SetRequestLocale;
use App\Http\Requests\Api\ActiveFilterRequest;
use App\Http\Requests\Api\AddApproverRequest;
use App\Http\Requests\Api\ApproveStepRequest;
use App\Http\Requests\Api\AssignInboxItemRequest;
use App\Http\Requests\Api\AuditListRequest;
use App\Http\Requests\Api\ChangePasswordRequest;
use App\Http\Requests\Api\ClassificationRuleRequest;
use App\Http\Requests\Api\ClassificationTestRequest;
use App\Http\Requests\Api\ConvertInboxItemRequest;
use App\Http\Requests\Api\DepartmentRequest;
use App\Http\Requests\Api\DocumentBatchItemsRequest;
use App\Http\Requests\Api\DocumentBatchRequest;
use App\Http\Requests\Api\DocumentBatchSettingsRequest;
use App\Http\Requests\Api\DocumentBatchUndoRequest;
use App\Http\Requests\Api\DocumentFilterRequest;
use App\Http\Requests\Api\DocumentGroupRequest;
use App\Http\Requests\Api\DocumentTypeRequest;
use App\Http\Requests\Api\FieldExtractionRulesRequest;
use App\Http\Requests\Api\FieldSuggestionsRequest;
use App\Http\Requests\Api\HintCandidateRequest;
use App\Http\Requests\Api\ListDocumentsRequest;
use App\Http\Requests\Api\ListInboxRequest;
use App\Http\Requests\Api\ListPendingApprovalsRequest;
use App\Http\Requests\Api\ListUsersRequest;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Requests\Api\MailAccountRequest;
use App\Http\Requests\Api\MailAccountTestRequest;
use App\Http\Requests\Api\ProposeRememberedNameRequest;
use App\Http\Requests\Api\RejectStepRequest;
use App\Http\Requests\Api\ReorderClassificationRulesRequest;
use App\Http\Requests\Api\ReorderDocumentFiltersRequest;
use App\Http\Requests\Api\ReorderDocumentGroupsRequest;
use App\Http\Requests\Api\RoleRequest;
use App\Http\Requests\Api\SearchRequest;
use App\Http\Requests\Api\SetupRequest;
use App\Http\Requests\Api\ShowDocumentTypeRequest;
use App\Http\Requests\Api\StoreDocumentRequest;
use App\Http\Requests\Api\StoreRelatedDocumentRequest;
use App\Http\Requests\Api\StoreRememberedNameRequest;
use App\Http\Requests\Api\StoreUserRequest;
use App\Http\Requests\Api\UpdateDocumentRequest;
use App\Http\Requests\Api\UpdateLocaleRequest;
use App\Http\Requests\Api\UpdateSettingsRequest;
use App\Http\Requests\Api\UpdateUserRequest;
use App\Http\Requests\Api\UploadDocumentFileRequest;
use App\Http\Requests\Api\WorkflowRequest;
use App\Http\Requests\Ext\ClientSearchRequest;
use App\Http\Requests\Ext\StoreClientDocumentRequest;
use App\Http\Requests\Ext\UpdateClientDocumentRequest;
use App\Http\Requests\Ext\UploadClientFileRequest;
use App\Jobs\ApplyDocumentBatch;
use App\Jobs\Queues;
use App\MailImport\MailboxException;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentFilter;
use App\Models\DocumentTypeField;
use App\Models\Module;
use App\Models\User;
use App\Modules\ModuleSettings;
use App\Policies\DocumentPolicy;
use App\Settings\AppSettings;
use App\Settings\Locales;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Queue\Attributes\Queue as QueueAttribute;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\RequiredIf;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use Tests\Concerns\IsolatesDocumentStorage;
use Tests\TestCase;

/**
 * Static guards for the rules in .windsurf/patterns.md and the milestone 1 scope.
 */
class ProjectRulesTest extends TestCase
{
    /**
     * The language the other languages are compared with: Czech, the only one with the whole validation file.
     */
    private const REFERENCE_LOCALE = 'cs';

    /**
     * The formats of a language read by Locales::format() (milestone 21).
     */
    private const FORMATS = ['decimal', 'thousands', 'date', 'csv_separator', 'currency'];

    /**
     * The languages of config/contexico.php, sorted; Czech must be one of them.
     *
     * @return list<string>
     */
    private static function configuredLocales(): array
    {
        $codes = Locales::codes();
        sort($codes);
        self::assertContains(self::REFERENCE_LOCALE, $codes);

        return $codes;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function translations(string $locale, string $file): array
    {
        $translations = require lang_path("$locale/$file");

        return is_array($translations) ? $translations : [];
    }

    /**
     * @return list<string>
     */
    private static function langFiles(string $locale): array
    {
        $files = array_map('basename', glob(lang_path("$locale/*")) ?: []);
        sort($files);

        return $files;
    }

    /**
     * The keys whose texts use other placeholders (":name") than the reference; Laravel replaces :name, :Name and
     * :NAME alike, so the case is ignored.
     *
     * @param  array<array-key, mixed>  $reference
     * @param  array<array-key, mixed>  $translations
     * @return list<string>
     */
    private static function placeholderDifferences(array $reference, array $translations): array
    {
        $placeholders = function (mixed $text): array {
            preg_match_all('/:([A-Za-z_]\w*)/', is_string($text) ? $text : '', $matches);
            $names = array_values(array_unique(array_map('strtolower', $matches[1])));
            sort($names);

            return $names;
        };

        return array_values(array_map('strval', array_keys(array_filter($reference, fn (mixed $text, int|string $key) => $placeholders($text) !== $placeholders($translations[$key] ?? null), ARRAY_FILTER_USE_BOTH))));
    }

    /**
     * @return array<int, string>
     */
    private function files(string $relativeDir, string $extension): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($relativeDir), RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (str_ends_with((string) $file, '.'.$extension)) {
                $files[] = (string) $file;
            }
        }

        return $files;
    }

    /**
     * @return array<string, LaravelRoute>
     */
    private function routes(string $prefix, bool $wantApi): array
    {
        $result = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $isApi = str_starts_with($route->uri(), 'api/');
            if (str_starts_with($route->uri(), 'api/ext/')) {
                continue;
            }
            if ($isApi === $wantApi && ! in_array($route->uri(), ['up', 'storage/{path}', 'sanctum/csrf-cookie'], true)) {
                $result[implode('|', $route->methods()).' '.$route->uri()] = $route;
            }
        }

        return $result;
    }

    public function test_p1_web_layer_does_not_touch_database_or_models(): void
    {
        $sources = [...$this->files('app/Http/Controllers/Web', 'php'), ...$this->files('resources/views', 'php'), base_path('routes/web.php')];

        foreach ($sources as $file) {
            $code = (string) file_get_contents($file);
            foreach (['Facades\\DB', 'DB::', 'App\\Models', 'Eloquent', '::query()', '::where(', '::find(', '::all(', 'Illuminate\\Support\\Facades\\Auth', 'Auth::'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $code, basename($file)." must not use $forbidden (P-1)");
            }
        }
    }

    public function test_p2_controllers_live_in_their_layer_and_extend_base_controller(): void
    {
        foreach (['Api', 'Web'] as $layer) {
            foreach ($this->files("app/Http/Controllers/$layer", 'php') as $file) {
                $class = 'App\\Http\\Controllers\\'.$layer.'\\'.basename($file, '.php');
                $this->assertTrue(is_subclass_of($class, Controller::class), "$class must extend Controller");
            }
        }
    }

    public function test_api_routes_are_exactly_the_milestone_9_set(): void
    {
        $this->assertSame(
            collect([
                'DELETE api/classification-rules/{classificationRule}',
                'DELETE api/documents/{document}/files/{file}',
                'GET|HEAD api/admin/inbox/status',
                'GET|HEAD api/admin/services',
                'GET|HEAD api/admin/settings',
                'GET|HEAD api/admin/users',
                'GET|HEAD api/admin/users/{user}',
                'GET|HEAD api/admin/users/{user}/impact',
                'DELETE api/admin/roles/{role}',
                'POST api/admin/roles/{role}/default',
                'GET|HEAD api/admin/document-groups',
                'GET|HEAD api/document-groups/{documentGroup}',
                'GET|HEAD api/document-filters',
                'POST api/document-filters',
                'POST api/document-filters/reorder',
                'GET|HEAD api/document-filters/{documentFilter}',
                'PUT api/document-filters/{documentFilter}',
                'DELETE api/document-filters/{documentFilter}',
                'POST api/admin/document-groups',
                'POST api/admin/document-groups/reorder',
                'PUT api/admin/document-groups/{documentGroup}',
                'DELETE api/admin/document-groups/{documentGroup}',
                'GET|HEAD api/admin/roles',
                'GET|HEAD api/admin/roles/{role}',
                'POST api/admin/roles',
                'PUT api/admin/roles/{role}',
                'GET|HEAD api/admin/approvals/stuck',
                'GET|HEAD api/admin/modules',
                'GET|HEAD api/admin/system-status',
                'GET|HEAD api/admin/archive-check',
                'POST api/admin/archive-check/run',
                'POST api/admin/archive-check/thumbnails',
                'GET|HEAD api/admin/archive-check/settings',
                'PUT api/admin/archive-check/settings',
                'GET|HEAD api/admin/document-batches/settings',
                'PUT api/admin/document-batches/settings',
                'POST api/document-batches/preview',
                'POST api/document-batches',
                'GET|HEAD api/document-batches',
                'GET|HEAD api/document-batches/{documentBatch}',
                'GET|HEAD api/document-batches/{documentBatch}/items',
                'POST api/document-batches/{documentBatch}/stop',
                'POST api/document-batches/{documentBatch}/undo',
                'GET|HEAD api/admin/modules/status',
                'GET|HEAD api/admin/modules/{module}',
                'GET|HEAD api/admin/modules/{module}/deliveries',
                'POST api/admin/modules/scan',
                'POST api/admin/system-status/retry-failed',
                'POST api/admin/modules/{module}/activate',
                'POST api/admin/modules/{module}/deactivate',
                'POST api/admin/modules/{module}/rotate',
                'GET|HEAD api/admin/modules/{module}/settings',
                'PUT api/admin/modules/{module}/settings',
                'POST api/admin/modules/{module}/settings/options',
                'POST api/admin/modules/{module}/settings/check',
                'GET|HEAD api/admin/modules/{module}/usage',
                'GET|HEAD api/admin/reports',
                'GET|HEAD api/admin/reports/{module}/{report}',
                'POST api/admin/reports/{module}/{report}/refresh',
                'GET|HEAD api/admin/reports/{module}/{report}/csv',
                'GET|HEAD api/audit',
                'GET|HEAD api/audit/{auditEvent}',
                'GET|HEAD api/documents/{document}/history',
                'POST api/documents/{document}/summary-proposal',
                'POST api/documents/{document}/questions',
                'PUT api/documents/{document}/summary',
                'GET|HEAD api/documents/{document}/related',
                'GET|HEAD api/documents/{document}/counterparty',
                'PUT api/documents/{document}/counterparty',
                'GET|HEAD api/counterparties',
                'GET|HEAD api/counterparties/{counterparty}',
                'PUT api/counterparties/{counterparty}',
                'POST api/admin/counterparties/{counterparty}/merge',
                'POST api/admin/counterparties/{counterparty}/identifiers',
                'DELETE api/admin/counterparties/{counterparty}/identifiers/{identifier}',
                'GET|HEAD api/inbox/{inboxItem}/related',
                'POST api/document-types/{documentType}/linking/recompute',
                'GET|HEAD api/admin/linking/recommended',
                'POST api/admin/linking/recommended',
                'GET|HEAD api/admin/linking/word-modules',
                'POST api/document-types/{documentType}/linking/words',
                'POST api/documents/{document}/related',
                'DELETE api/documents/{document}/related/{relatedDocument}',
                'POST api/documents/{document}/related/{relatedDocument}/confirm',
                'POST api/documents/{document}/related/{relatedDocument}/keep-counterparty',
                'POST api/documents/{document}/hints/{hint}/link',
                'POST api/documents/{document}/hints/{hint}/reject',
                'POST api/documents/{document}/remembered-names',
                'GET|HEAD api/admin/remembered-names',
                'POST api/admin/remembered-names',
                'POST api/admin/remembered-names/{rememberedName}/approve',
                'DELETE api/admin/remembered-names/{rememberedName}',
                'GET|HEAD api/documents/{document}/audit',
                'GET|HEAD api/activity',
                'POST api/admin/users',
                'PUT api/admin/users/{user}',
                'POST api/admin/users/{user}/deactivate',
                'POST api/admin/users/{user}/reactivate',
                'POST api/admin/users/{user}/reset-password',
                'PUT api/me/password',
                'PUT api/me/locale',
                'PUT api/admin/services/{service}',
                'PUT api/admin/settings',
                'GET|HEAD api/classification-rules',
                'GET|HEAD api/classification-rules/{classificationRule}',
                'GET|HEAD api/admin/indexing',
                'GET|HEAD api/approvals/pending',
                'GET|HEAD api/currencies',
                'GET|HEAD api/departments',
                'GET|HEAD api/departments/{department}/workflow',
                'GET|HEAD api/document-types',
                'GET|HEAD api/document-types/{documentType}',
                'GET|HEAD api/document-types/{documentType}/extraction-rules',
                'GET|HEAD api/documents',
                'GET|HEAD api/documents/{document}',
                'GET|HEAD api/documents/{document}/approval',
                'GET|HEAD api/documents/{document}/files',
                'GET|HEAD api/documents/{document}/files/{file}',
                'GET|HEAD api/documents/{document}/files/{file}/thumbnail',
                'GET|HEAD api/documents/{document}/thumbnail',
                'GET|HEAD api/health',
                'GET|HEAD api/inbox',
                'GET|HEAD api/inbox/{inboxItem}',
                'GET|HEAD api/inbox/{inboxItem}/field-suggestions',
                'GET|HEAD api/inbox/{inboxItem}/file',
                'GET|HEAD api/inbox/{inboxItem}/thumbnail',
                'GET|HEAD api/inbox/{inboxItem}/suggestion',
                'GET|HEAD api/me',
                'GET|HEAD api/search',
                'GET|HEAD api/users',
                'POST api/admin/classification/recompute',
                'POST api/admin/inbox/scan',
                'GET|HEAD api/admin/mail-accounts',
                'POST api/admin/mail-accounts',
                'POST api/admin/mail-accounts/test',
                'GET|HEAD api/admin/mail-accounts/{mailAccount}',
                'PUT api/admin/mail-accounts/{mailAccount}',
                'DELETE api/admin/mail-accounts/{mailAccount}',
                'POST api/admin/mail-accounts/{mailAccount}/fetch',
                'POST api/admin/mail-accounts/{mailAccount}/microsoft/start',
                'POST api/admin/mail-accounts/microsoft/complete',
                'POST api/admin/indexing/retry-failed',
                'POST api/admin/indexing/requeue-stuck',
                'POST api/departments',
                'POST api/departments/{department}/deactivate',
                'POST api/document-types',
                'POST api/document-types/{documentType}/deactivate',
                'POST api/documents',
                'POST api/documents/filter-assistant',
                'POST api/documents/{document}/approval/steps/{stepId}/approve',
                'POST api/documents/{document}/approval/steps/{stepId}/approvers',
                'POST api/documents/{document}/approval/steps/{stepId}/reject',
                'POST api/documents/{document}/files',
                'POST api/documents/{document}/files/{file}/reindex',
                'POST api/documents/{document}/submit',
                'POST api/inbox/{inboxItem}/assign',
                'POST api/inbox/{inboxItem}/convert',
                'POST api/classification-rules',
                'POST api/classification-rules/reorder',
                'POST api/classification/test',
                'POST api/inbox/{inboxItem}/discard',
                'POST api/inbox/{inboxItem}/reclassify',
                'POST api/inbox/{inboxItem}/retry',
                'POST api/login',
                'POST api/logout',
                'POST api/setup',
                'PUT api/departments/{department}',
                'PUT api/classification-rules/{classificationRule}',
                'PUT api/departments/{department}/workflow',
                'PUT api/document-types/{documentType}',
                'PUT api/document-types/{documentType}/extraction-rules',
                'PUT api/documents/{document}',
            ])->sort()->values()->all(),
            collect(array_keys($this->routes('api', true)))->sort()->values()->all(),
        );
    }

    public function test_web_routes_are_exactly_the_milestone_10_set(): void
    {
        $uris = collect($this->routes('', false))->map(fn (LaravelRoute $r) => $r->uri())->sort()->values()->all();

        $this->assertSame(['/', 'approvals', 'audit', 'classification-rules', 'counterparties', 'counterparties/{counterpartyId}', 'dashboard', 'departments', 'document-types', 'document-types/create', 'document-types/{documentType}/edit', 'documents', 'documents/create', 'documents/{documentId}', 'documents/{documentId}/edit', 'inbox', 'inbox/import', 'inbox/import/microsoft', 'inbox/{itemId}', 'indexing', 'login', 'logout', 'modules', 'password', 'reports', 'roles', 'search', 'settings', 'setup', 'system', 'users'], $uris);
    }

    public function test_p3_only_login_the_first_setup_and_health_are_public_api_routes(): void
    {
        $this->assertContains('first-setup', $this->routes('api', true)['POST api/setup']->gatherMiddleware(), 'The first setup closes with the first account.');
        foreach ($this->routes('api', true) as $route) {
            if (in_array($route->uri(), ['api/login', 'api/setup', 'api/health'], true)) {
                continue;
            }
            $this->assertContains('auth:sanctum', $route->gatherMiddleware(), $route->uri().' must be protected');
        }
    }

    public function test_p10_all_administration_write_api_routes_require_the_admin_middleware(): void
    {
        foreach ($this->routes('api', true) as $route) {
            if (str_starts_with($route->uri(), 'api/document-types') || str_starts_with($route->uri(), 'api/departments')) {
                $isRead = $route->methods() === ['GET', 'HEAD'] && ! str_ends_with($route->uri(), '/workflow') && ! str_ends_with($route->uri(), '/extraction-rules');
                $this->assertSame(! $isRead, in_array('admin', $route->gatherMiddleware(), true), $route->uri().': writes are admin only, reads serve the document form (P-10).');
                $this->assertContains('auth:sanctum', $route->gatherMiddleware());
            }
        }
    }

    public function test_p10_all_administration_web_routes_require_the_admin_middleware(): void
    {
        foreach ($this->routes('', false) as $route) {
            if (str_starts_with($route->uri(), 'document-types') || str_starts_with($route->uri(), 'departments')) {
                $this->assertContains('admin', $route->gatherMiddleware(), $route->uri().' must be admin only (enforced on the server).');
                $this->assertContains('auth', $route->gatherMiddleware());
            }
        }
    }

    public function test_authenticated_api_routes_except_session_and_currencies_are_throttled(): void
    {
        foreach ($this->routes('api', true) as $route) {
            if (in_array($route->uri(), ['api/login', 'api/setup', 'api/health', 'api/logout', 'api/me', 'api/currencies'], true)) {
                continue;
            }
            if ($route->uri() === 'api/me/password') {
                $this->assertContains('throttle:password-change', $route->gatherMiddleware(), 'Password changes have their own strict limit.');

                continue;
            }

            if (str_ends_with($route->uri(), '/thumbnail')) {
                $this->assertContains('throttle:thumbnails', $route->gatherMiddleware(), 'Thumbnails have their own limit: a card grid loads one per document (milestone 17).');

                continue;
            }
            $expected = in_array('admin', $route->gatherMiddleware(), true) ? 'throttle:admin' : 'throttle:app';
            $this->assertContains($expected, $route->gatherMiddleware(), $route->uri().' must be rate limited');
        }

        foreach (['POST api/admin/users', 'POST api/admin/users/{user}/reset-password'] as $key) {
            $this->assertContains('throttle:user-secrets', $this->routes('api', true)[$key]->gatherMiddleware(), "$key creates a temporary password and needs a stricter limit.");
        }
        foreach (['POST api/admin/mail-accounts', 'PUT api/admin/mail-accounts/{mailAccount}', 'POST api/admin/mail-accounts/test'] as $key) {
            $this->assertContains('throttle:user-secrets', $this->routes('api', true)[$key]->gatherMiddleware(), "$key carries the secret of a mailbox or connects to its server and needs a stricter limit (milestone 30, T13).");
        }
        foreach (['POST api/admin/mail-accounts/{mailAccount}/microsoft/start', 'POST api/admin/mail-accounts/microsoft/complete'] as $key) {
            $this->assertContains('throttle:user-secrets', $this->routes('api', true)[$key]->gatherMiddleware(), "$key starts or completes the sign-in with Microsoft 365, which stores a token and connects, and needs a stricter limit (milestone 33, T9).");
        }

        $this->assertContains('throttle:uploads', $this->routes('api', true)['POST api/documents/{document}/files']->gatherMiddleware(), 'Uploads need their own stricter limit.');
        $this->assertContains('throttle:report-csv', $this->routes('api', true)['GET|HEAD api/admin/reports/{module}/{report}/csv']->gatherMiddleware(), 'A CSV export holds a process of the web service for up to 30 s (milestone 20).');
        $this->assertContains('throttle:filter-assistant', $this->routes('api', true)['POST api/documents/filter-assistant']->gatherMiddleware(), 'A question to the filter assistant holds a process of the web service for up to 20 s (milestone 23).');
        foreach (['POST api/documents/{document}/summary-proposal', 'POST api/documents/{document}/questions'] as $key) {
            $this->assertContains('throttle:document-assistant', $this->routes('api', true)[$key]->gatherMiddleware(), "$key holds a process of the web service for up to 60 s and sends a document to the AI module (milestone 25).");
        }
        $this->assertNotContains('throttle:document-assistant', $this->routes('api', true)['PUT api/documents/{document}/summary']->gatherMiddleware(), 'Saving a summary asks no module (milestone 25).');
        foreach ($this->routes('api', true) as $key => $route) {
            if (str_starts_with($route->uri(), 'api/document-batches')) {
                $this->assertContains('throttle:app', $route->gatherMiddleware(), "$key is a route of the bulk changes for every signed-in user (milestone 31, T13).");
                $this->assertSame($route->methods() !== ['GET', 'HEAD'], in_array('throttle:document-batches', $route->gatherMiddleware(), true), "$key: the routes of the bulk changes that may write or read many documents have the limit document-batches, the reads only throttle:app (milestone 31, T13).");
            }
        }
        $this->assertContains('throttle:document-batches', $this->routes('api', true)['POST api/document-batches/preview']->gatherMiddleware(), 'A dry run reads up to 1 000 documents (milestone 31, T13).');
        $this->assertContains('throttle:document-batches', $this->routes('api', true)['POST api/document-batches']->gatherMiddleware(), 'A start changes documents (milestone 31, T13).');
        $this->assertContains('throttle:document-batches', $this->routes('api', true)['POST api/document-batches/{documentBatch}/stop']->gatherMiddleware(), 'A stop writes the pending documents of a change (milestone 31, T11, T13).');
        $this->assertContains('throttle:document-batches', $this->routes('api', true)['POST api/document-batches/{documentBatch}/undo']->gatherMiddleware(), 'An undo changes documents (milestone 31, T12, T13).');
        foreach (['GET|HEAD api/document-batches', 'GET|HEAD api/document-batches/{documentBatch}', 'GET|HEAD api/document-batches/{documentBatch}/items'] as $key) {
            $this->assertNotContains('throttle:document-batches', $this->routes('api', true)[$key]->gatherMiddleware(), "$key only reads; the page reads the progress every 2 s under throttle:app (milestone 31, T10).");
        }
    }

    public function test_p10_reports_are_for_administrators_only(): void
    {
        foreach ($this->routes('api', true) as $key => $route) {
            if (str_starts_with($route->uri(), 'api/admin/reports')) {
                $this->assertContains('admin', $route->gatherMiddleware(), "$key: reports are for administrators only (milestone 20, P-10).");
                $this->assertContains('throttle:admin', $route->gatherMiddleware(), $key);
            }
        }
        $web = $this->routes('', false)['GET|HEAD reports'];
        $this->assertSame(['web', 'auth', 'account', 'admin'], $web->gatherMiddleware());
        $this->assertStringNotContainsString('reports_available', (string) file_get_contents(app_path('Http/Resources/UserResource.php')), 'The flag is meta of /api/me for administrators, not a field of every user.');
    }

    public function test_p10_counterparties_are_merged_and_their_identifiers_changed_by_administrators_only(): void
    {
        $routes = $this->routes('api', true);
        foreach (['POST api/admin/counterparties/{counterparty}/merge', 'POST api/admin/counterparties/{counterparty}/identifiers', 'DELETE api/admin/counterparties/{counterparty}/identifiers/{identifier}'] as $key) {
            $this->assertContains('admin', $routes[$key]->gatherMiddleware(), "$key: a merge and identifiers are for administrators only (milestone 22, part A6, P-10).");
            $this->assertContains('throttle:admin', $routes[$key]->gatherMiddleware(), $key);
        }
        foreach (['GET|HEAD api/counterparties', 'GET|HEAD api/counterparties/{counterparty}', 'PUT api/counterparties/{counterparty}'] as $key) {
            $this->assertNotContains('admin', $routes[$key]->gatherMiddleware(), "$key: whoever sees a counterparty reads and names it (milestone 22, part A6).");
            $this->assertContains('throttle:app', $routes[$key]->gatherMiddleware(), $key);
        }
        foreach ($routes as $key => $route) {
            if (str_contains($route->uri(), '{counterparty}')) {
                $this->assertSame('[0-9]+', $route->wheres['counterparty'] ?? null, "$key: {counterparty} is a number read through Counterparties::visibleFor, never an implicit binding.");
                $this->assertSame([], array_filter($route->signatureParameters(), fn (\ReflectionParameter $parameter) => $parameter->getName() === 'counterparty' && ! ($parameter->getType() instanceof \ReflectionNamedType && $parameter->getType()->isBuiltin())), "$key: no model binding of {counterparty}.");
            }
        }
    }

    public function test_p3_login_route_is_throttled(): void
    {
        $login = $this->routes('api', true)['POST api/login'];

        $this->assertContains('throttle:login', $login->gatherMiddleware());
        $this->assertContains('throttle:login', $this->routes('api', true)['POST api/setup']->gatherMiddleware());
    }

    public function test_p9_dashboard_is_protected_by_server_side_auth_middleware(): void
    {
        $dashboard = $this->routes('', false)['GET|HEAD dashboard'];

        $this->assertContains('auth', $dashboard->gatherMiddleware(), 'Access control must be enforced on the server (P-9).');
    }

    public function test_p9_only_login_the_first_setup_logout_and_the_return_from_microsoft_are_public_web_routes(): void
    {
        $this->assertContains('first-setup', $this->routes('', false)['GET|HEAD setup']->gatherMiddleware(), 'The first setup closes with the first account.');
        $this->assertSame(['web'], $this->routes('', false)['GET|HEAD inbox/import/microsoft']->gatherMiddleware(), 'The return from Microsoft 365 is outside auth, so an expired session shows its message instead of the sign-in page (milestone 33, T9).');
        foreach ($this->routes('', false) as $route) {
            if (in_array($route->uri(), ['login', 'setup', 'logout', '/', 'inbox/import/microsoft'], true)) {
                continue;
            }
            $this->assertContains('auth', $route->gatherMiddleware(), $route->uri().' must require authentication (P-9).');
        }
    }

    public function test_p9_views_do_not_store_credentials_in_browser_storage(): void
    {
        foreach ($this->files('resources/views', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $this->assertStringNotContainsString('sessionStorage', $code, basename($file).' must not keep tokens in browser storage (P-9).');
            $this->assertStringNotContainsString('localStorage', $code, basename($file).' must not keep tokens in browser storage (P-9).');
        }
    }

    public function test_p9_api_uses_stateful_sanctum_for_the_browser_client(): void
    {
        $apiMiddleware = app('router')->getMiddlewareGroups()['api'];

        $this->assertContains(EnsureFrontendRequestsAreStateful::class, $apiMiddleware);
    }

    public function test_api_routes_point_to_api_controllers(): void
    {
        foreach ($this->routes('api', true) as $route) {
            $this->assertStringStartsWith('App\\Http\\Controllers\\Api\\', $route->getActionName());
        }
    }

    public function test_web_routes_point_to_web_controllers_or_redirect(): void
    {
        foreach ($this->routes('', false) as $route) {
            $action = $route->getActionName();
            $this->assertTrue(
                str_starts_with($action, 'App\\Http\\Controllers\\Web\\') || str_contains($action, 'RedirectController'),
                $route->uri()." has unexpected action $action",
            );
        }
    }

    public function test_p3_p7_sensitive_model_attributes_are_hidden(): void
    {
        $user = new User;

        $this->assertContains('password', $user->getHidden());
        $this->assertContains('remember_token', $user->getHidden());
        $this->assertSame('hashed', $user->getCasts()['password']);
    }

    public function test_p5_no_out_of_scope_classes_or_files(): void
    {
        $forbidden = '/(Ldap|Mfa|TwoFactor|Retention|Shredding|S3|Marketplace|Sandbox|OAuth)/i';

        foreach ([...$this->files('app', 'php'), ...$this->files('database/migrations', 'php'), ...$this->files('routes', 'php'), ...$this->files('resources/views', 'php')] as $file) {
            $this->assertDoesNotMatchRegularExpression($forbidden, basename($file), "$file is out of scope (modules came in milestone 9).");
        }
    }

    public function test_p5_documents_cannot_be_deleted_and_the_audit_log_is_read_only(): void
    {
        $readOnly = ['api/audit', 'api/audit/{auditEvent}', 'api/documents/{document}/history', 'api/documents/{document}/audit', 'api/activity', 'audit'];

        foreach ([...array_values($this->routes('api', true)), ...array_values($this->routes('', false))] as $route) {
            $this->assertNotSame('DELETE api/documents/{document}', implode('|', $route->methods()).' '.$route->uri(), 'Deleting documents belongs to retention (out of scope).');

            if (str_contains($route->uri(), 'audit') || str_ends_with($route->uri(), '/history') || $route->uri() === 'api/activity') {
                $this->assertContains($route->uri(), $readOnly);
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri().': the audit log is read only (P-16).');
            }
        }

        foreach (['GET|HEAD api/audit', 'GET|HEAD api/audit/{auditEvent}', 'GET|HEAD api/documents/{document}/audit'] as $key) {
            $this->assertContains('admin', $this->routes('api', true)[$key]->gatherMiddleware(), "$key is admin only.");
        }
    }

    public function test_p14_document_routes_resolve_documents_only_through_the_visibility_scope(): void
    {
        $provider = (string) file_get_contents(app_path('Providers/AppServiceProvider.php'));
        $controller = (string) file_get_contents(app_path('Http/Controllers/Api/DocumentController.php'));
        $criteria = (string) file_get_contents(app_path('Documents/DocumentListCriteria.php'));

        $this->assertMatchesRegularExpression("/Route::bind\\('document',.*?visibleTo/s", $provider);
        $this->assertStringContainsString('->listedFor(Document::query()', $criteria);
        $this->assertStringNotContainsString('Document::', $controller);

        foreach ($this->routes('api', true) as $route) {
            if (str_starts_with($route->uri(), 'api/documents')) {
                $this->assertContains('auth:sanctum', $route->gatherMiddleware());
            }
            if (str_contains($route->uri(), '{file}')) {
                $this->assertTrue($route->enforcesScopedBindings(), $route->uri().' must resolve the file through its document');
            }
        }
    }

    public function test_p15_attachments_live_on_a_private_disk_used_only_through_the_storage_abstraction(): void
    {
        $disk = config('filesystems.disks.documents');
        $root = realpath((string) $disk['root']) ?: (string) $disk['root'];

        $this->assertSame('local', $disk['driver']);
        $this->assertFalse($disk['serve']);
        $this->assertArrayNotHasKey('url', $disk);
        $this->assertFalse(str_starts_with($root, public_path()), 'The documents disk must live outside the web root.');
        $this->assertNotContains($disk['root'], config('filesystems.links'));
        $this->assertFalse(config('filesystems.disks.local.serve'), 'No disk may be served through the storage/{path} route.');
        $thumbnails = config('filesystems.disks.'.config('contexico.thumbnails.disk'));
        $this->assertSame(['local', false, 'private'], [$thumbnails['driver'], $thumbnails['serve'], $thumbnails['visibility']], 'Thumbnails are private and reached only through ThumbnailController (milestone 17).');
        $this->assertFalse(str_starts_with(realpath((string) $thumbnails['root']) ?: (string) $thumbnails['root'], public_path()), 'The thumbnails disk lives outside the web root.');
        $this->assertFalse(Route::getRoutes()->hasNamedRoute('storage.local'));

        foreach ($this->files('app', 'php') as $file) {
            if (str_ends_with($file, 'Providers/AppServiceProvider.php')) {
                continue;
            }
            $this->assertStringNotContainsString('Storage::', (string) file_get_contents($file), basename($file).' must use the DocumentStorage abstraction (P-15).');
        }
    }

    public function test_p16_audit_events_are_written_only_by_the_audit_log_and_never_changed(): void
    {
        foreach ([...$this->files('app', 'php'), ...$this->files('routes', 'php'), ...$this->files('database/seeders', 'php')] as $file) {
            $code = (string) file_get_contents($file);
            if (str_ends_with($file, 'Audit/AuditLog.php') || str_ends_with($file, 'Models/AuditEvent.php')) {
                $this->assertDoesNotMatchRegularExpression('/->(update|delete|forceDelete|truncate|save)\\(/', $code, basename($file).' must only append audit events (P-16).');

                continue;
            }
            if (str_ends_with($file, 'Audit/AuditFeed.php')) {
                $this->assertDoesNotMatchRegularExpression('/->(update|delete|forceDelete|truncate|save|insert|create|forceFill)\\(|AuditEvent::(create|insert)/', $code, 'AuditFeed only reads the audit log (P-16).');

                continue;
            }
            $this->assertStringNotContainsString('AuditEvent::', $code, basename($file).' must write audit events through AuditLog (P-16).');
            $this->assertStringNotContainsString('audit_events', $code, basename($file).' must not touch the audit table directly (P-16).');
        }
    }

    public function test_p17_document_status_changes_only_through_the_state_machine(): void
    {
        foreach ($this->files('app', 'php') as $file) {
            $code = (string) file_get_contents($file);
            if (str_ends_with($file, 'Approvals/DocumentStateMachine.php')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/forceFill\\(\\[[^\\]]*DocumentStatus/s', $code, basename($file).' must not set the document status (P-17).');
            $this->assertDoesNotMatchRegularExpression('/->status\\s*=[^=]/', $code, basename($file).' must not assign ->status (P-17).');
            $this->assertDoesNotMatchRegularExpression("/(update|create|fill|forceFill)\\(\\[[^\\]]*'status' => (DocumentStatus|'(draft|in_approval|approved|rejected)')/s", $code, basename($file).' must not write the document status (P-17).');
        }

        $this->assertNotContains('status', (new Document)->getFillable());
    }

    public function test_p17_decision_and_submission_routes_are_protected_on_the_server(): void
    {
        $routes = $this->routes('api', true);

        foreach (['POST api/documents/{document}/submit', 'GET|HEAD api/documents/{document}/approval', 'POST api/documents/{document}/approval/steps/{stepId}/approve', 'POST api/documents/{document}/approval/steps/{stepId}/reject', 'GET|HEAD api/approvals/pending'] as $key) {
            $this->assertContains('auth:sanctum', $routes[$key]->gatherMiddleware(), $key);
            $this->assertNotContains('admin', $routes[$key]->gatherMiddleware(), "$key is decided by step membership, not by the admin role (P-17).");
        }
        foreach (['GET|HEAD api/departments/{department}/workflow', 'PUT api/departments/{department}/workflow', 'POST api/documents/{document}/approval/steps/{stepId}/approvers'] as $key) {
            $this->assertContains('admin', $routes[$key]->gatherMiddleware(), $key);
        }
    }

    public function test_p17_authorization_uses_the_document_policy(): void
    {
        $this->assertInstanceOf(DocumentPolicy::class, Gate::getPolicyFor(Document::class));
        $this->assertStringContainsString("Gate::authorize('submit'", (string) file_get_contents(app_path('Http/Controllers/Api/ApprovalController.php')));
        $this->assertStringContainsString("can('update'", (string) file_get_contents(app_path('Documents/DocumentEditRules.php')));
        $this->assertStringContainsString("can('update'", (string) file_get_contents(app_path('Http/Requests/Api/UploadDocumentFileRequest.php')));
        $this->assertStringContainsString("Gate::authorize('update'", (string) file_get_contents(app_path('Http/Controllers/Api/DocumentFileController.php')));
    }

    /**
     * Milestone 31, part A (T2, T20): the form of the detail (and the external PUT, which inherits it) takes every rule
     * of changing a document from DocumentEditRules, which the bulk change uses too: the refusal (policy, then state),
     * the department, the metadata rules with the references kept from the stored metadata, the field names, the
     * unknown keys and the normalization. The form keeps no copy: no schema, no rule of the department, no policy or
     * state of its own.
     */
    public function test_p32_the_edit_form_takes_its_rules_from_document_edit_rules(): void
    {
        $form = (string) file_get_contents(app_path('Http/Requests/Api/UpdateDocumentRequest.php'));
        foreach (['refusal($user, $document)', 'departmentRule($document)', 'metadataRules($document)', 'attributes($document)', "rejectUnknownKeys(\$document, \$validator, \$this->input('metadata'))", 'normalize($document, $metadata)'] as $call) {
            $this->assertStringContainsString('$this->editRules()->'.$call, $form, "UpdateDocumentRequest takes $call from DocumentEditRules (milestone 31, T2).");
        }
        $this->assertDoesNotMatchRegularExpression('/MetadataSchema|Rule::exists|->isEditable\(|->can\(|departments/', $form, 'UpdateDocumentRequest keeps no copy of the rules of DocumentEditRules (milestone 31, T2).');
        $this->assertSame(UpdateDocumentRequest::class, get_parent_class(UpdateClientDocumentRequest::class), 'The external PUT inherits the rules of the form.');
        $this->assertStringNotContainsString('function rules(', (string) file_get_contents(app_path('Http/Requests/Ext/UpdateClientDocumentRequest.php')), 'The external PUT has no rules of its own.');

        $rules = (string) file_get_contents(app_path('Documents/DocumentEditRules.php'));
        foreach (["\$user->can('update', \$document)", "\$user->can('counterparty', \$document)", '$document->isEditable()', '$schema->referencedDepartmentIds($document->metadata)', '$schema->referencedUserIds($document->metadata)'] as $piece) {
            $this->assertStringContainsString($piece, $rules, "DocumentEditRules holds $piece (milestone 31, T2).");
        }
    }

    /**
     * Milestone 31, part B (T4, T5, T20, P-32): the files of the bulk changes (every PHP file under app/ whose name has
     * DocumentBatch) read documents only through DocumentBatches, the only one of them in P23_ALLOWED, which chooses
     * them through listedFor() and DocumentListCriteria and locks one already chosen without writing anything. None
     * names MetadataSchema, the table of the business partners of documents or the table of documents, none checks a
     * document by Rule::exists, and none saves a document itself: the rules of a document come from DocumentEditRules
     * and Counterparties, the dry run checks every document by the one check of DocumentBatchRules, and the selection
     * by a filter runs the whole fromParams() of the criteria layer.
     */
    public function test_p32_the_bulk_changes_read_documents_in_one_place_and_take_their_rules_from_the_services(): void
    {
        $code = function (string $source): string {
            $code = '';
            foreach (token_get_all($source) as $token) {
                $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
            }

            return $code;
        };
        $foreign = fn (string $source): array => array_values(array_diff(self::writeReceivers($source), self::P32_WRITE_RECEIVERS));
        foreach ([
            '$document->update([\'department_id\' => 1])', '$locked->save()', '$lockedDocument->forceFill([])->save()', '$document->fill([])', '$Document->delete()',
            '$doc = $document; $doc->forceFill([\'name\' => \'x\'])->save()', '$this->document->save()', '$row->update([])', '$documents[0]->touch()', '(new Document)->forceFill([])->save()',
            'Document::query()->whereKey(1)->update([])', "DB::table('documents')->where('id', 1)->update([])", 'Document::create([])', 'app(Document::class)->newQuery()->delete()',
            '$this->documents->first()?->increment(\'version\')', '$documentBatch->update([])', '$item->document->save()', '$batch->items()->delete()',
        ] as $canary) {
            $this->assertNotSame([], $foreign('<?php '.$canary.';'), "The rule must catch a write of a file of the bulk changes on anything but its own rows: $canary");
        }
        foreach ([
            '$this->updater->update($request, $locked, $locked->name, 1, null, $context)', '$batch->forceFill([])->save()', '$item->save()', '$current->touch()',
            "DocumentBatchItem::query()->whereKey(1)->where('outcome', 'pending')->update([])", 'DocumentBatch::query()->whereKey(1)->update([])', "DB::table('settings')->where('key', 'x')->delete()",
            '$this->links->chooseCounterpartiesWithResult($request, $actor, $locked, [1], $context)', '$document->update', '// $document->save()',
        ] as $other) {
            $this->assertSame([], $foreign('<?php '.$other.';'), "Not a document saved by the bulk change: $other");
        }
        $this->assertSame(['$doc', '$doc', '$this->document', 'new Document', 'new Document', 'Document::query()', "DB::table('documents')", 'Document::', 'app(Document::class)'], self::writeReceivers('<?php $doc->forceFill([])->save(); $this->document->save(); (new Document)->forceFill([])->save(); Document::query()->whereKey(1)->update([]); DB::table(\'documents\')->update([]); Document::create([]); app(Document::class)->newQuery()->delete();'), 'The receiver is the root of the chain of the write.');

        $files = array_values(array_filter($this->files('app', 'php'), fn (string $file) => str_contains(basename($file), 'DocumentBatch')));
        $readers = [];
        foreach ($files as $file) {
            $relative = substr($file, strlen(base_path()) + 1);
            $source = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/MetadataSchema|document_counterparties|\bDB::table\(\s*[\'"]documents[\'"]|Rule::exists\(\s*[\'"]documents[\'"]|->narrow\(/', $code($source), "$relative takes the rules of a document from DocumentEditRules and Counterparties and the documents from DocumentBatches (P-32).");
            $this->assertSame([], $foreign($source), "$relative writes on a receiver outside P32_WRITE_RECEIVERS; a document changes only through DocumentUpdater and DocumentLinks, a file of the bulk changes writes only the rows of the change and its items (P-32).");
            $this->assertDoesNotMatchRegularExpression('/Preview/', basename($file), "$relative: the dry run is no Preview (P-18).");
            if (self::documentQueries($source) !== []) {
                $readers[] = $relative;
            }
        }
        $this->assertContains('app/Documents/DocumentBatchRules.php', array_map(fn (string $file) => substr($file, strlen(base_path()) + 1), $files));
        $processorWrites = self::writeReceivers((string) file_get_contents(app_path('Documents/DocumentBatchProcessor.php')));
        foreach (['$item', '$current', '$this->updater', 'DocumentBatchItem::query()'] as $receiver) {
            $this->assertContains($receiver, $processorWrites, "The rule sees the writes of the processing: $receiver.");
        }
        $this->assertSame(['app/Documents/DocumentBatches.php'], $readers, 'Among the files of the bulk changes only DocumentBatches reads documents (T4).');

        $batches = $code((string) file_get_contents(app_path('Documents/DocumentBatches.php')));
        $this->assertDoesNotMatchRegularExpression('/->(?:save|update|delete|insert|insertOrIgnore|upsert|increment|decrement|forceFill|fill|forceDelete)\(/', $batches, 'DocumentBatches reads and locks documents and writes nothing.');
        $this->assertSame(3, substr_count($batches, '$this->access->listedFor(Document::query()'), 'The ticked ids, the documents of the dry run and the check of a locked document go through listedFor().');
        $this->assertSame(1, substr_count($batches, 'Document::query()->lockForUpdate()'), 'One locked read of a document already chosen.');
        $this->assertStringContainsString('$criteria->query()', $batches, 'A filter chooses through the query of the criteria, which starts with listedFor().');

        $rules = $code((string) file_get_contents(app_path('Documents/DocumentBatchRules.php')));
        foreach (['$this->rules->refusal(', '$this->rules->counterpartyRefusal(', '$this->rules->validateChange(', '$this->rules->validateValue(', '$this->rules->departmentAllowed(', '$this->rules->activeDepartment(', '$this->rules->fieldOf(', '$this->rules->currentField(', '$this->rules->holds(', '$this->counterparties->wouldChange(', '$this->counterparties->manualChoice(', '$this->counterparties->hasManualChoice(', '$this->counterparties->checkChoice('] as $call) {
            $this->assertStringContainsString($call, $rules, "DocumentBatchRules takes $call from the services of the detail (T2, T3, T5).");
        }
        $this->assertDoesNotMatchRegularExpression('/->can\(|isEditable\(|Validator|Rule::/', $rules, 'DocumentBatchRules keeps no copy of the policy, the state or the validation (T2).');
        $this->assertStringContainsString('$this->rules->check($user, $document, $action)', $code((string) file_get_contents(app_path('Documents/DocumentBatchDryRun.php'))), 'The dry run checks every document by the one check of a document (T5).');
        $this->assertStringContainsString('$criteria = self::fromParams($params, $user, $tz);', (string) file_get_contents(app_path('Documents/DocumentListCriteria.php')), 'forBatch() runs the whole fromParams() (T4).');
    }

    /**
     * Milestone 31, part B (T6, T7, T8, T15, T20, P-32): the start and the processing of a bulk change. The processing
     * checks every document by the one check of DocumentBatchRules on the row it locked (DocumentBatches::lockForChange)
     * and changes it only through the services of the detail: DocumentUpdater with the metadata the check validated
     * through DocumentEditRules, DocumentLinks for the business partners, with batch_id in the context; it validates,
     * converts and compares nothing itself, so it names DocumentEditRules only through the check. Each document is one
     * DB::transaction with three attempts inside the loop over the items (never one around the loop), locking the
     * change, the item and the document in this order, and the item becomes changed inside the same transaction; a
     * skip after an exception is a conditional write of a pending item. The documents are saved by no batch file
     * itself (every save, update, forceFill and the like of a batch file has a receiver of P32_WRITE_RECEIVERS, whatever
     * its variable is called: test_p32_the_bulk_changes_read_documents_in_one_place_and_take_their_rules_from_the_services,
     * whose canaries prove it); only the rows of the change and of its items ($batch, $current, $item) are written by
     * the batch files. The
     * selection is evaluated once, before the start, which takes the one lock of the start around the check of the
     * active change and the write; nothing is ShouldBeUnique or forceRelease, the selection is never evaluated again by
     * the start or the processing, the audit is not read for a change, and the one event of a change is written only by
     * the processing, for administrators only.
     */
    public function test_p32_the_processing_changes_one_document_per_transaction_through_the_services_of_the_detail(): void
    {
        $code = function (string $file): string {
            $code = '';
            foreach (token_get_all((string) file_get_contents(app_path($file))) as $token) {
                $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
            }

            return $code;
        };
        $method = function (string $source, string $name): string {
            $this->assertSame(1, preg_match('/function '.$name.'\(.*?\n    \}\n/s', $source, $body), "The method $name exists.");

            return $body[0];
        };
        $processor = $code('Documents/DocumentBatchProcessor.php');
        $one = $method($processor, 'one');
        $this->assertDoesNotMatchRegularExpression('/DB::transaction/', $method($processor, 'process'), 'No transaction around the loop over the documents (R6).');
        $this->assertStringContainsString('$outcome = $this->one($batch, (int) $itemId, $actor, $request, $rules, $action);', $method($processor, 'process'), 'The loop takes one document at a time.');
        $this->assertSame(1, preg_match('/return DB::transaction\(function \(\) use \(.*?\}, 3\);/s', $one, $unit), 'One document is one transaction with three attempts.');
        $unit = $unit[0] ?? '';
        $positions = array_map(fn (string $piece) => strpos($unit, $piece), ['DocumentBatch::query()->lockForUpdate()->find($batch->id)', 'DocumentBatchItem::query()->lockForUpdate()->find($itemId)', '$this->batches->lockForChange($actor, $item->document_id)', '$rules->check($actor, $document, $action)', '$this->apply(', "'outcome' => DocumentBatchItem::CHANGED", '$current->touch()']);
        $this->assertNotContains(false, $positions, 'The unit locks, checks, changes and writes the item.');
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'The change, the item, the document, the check of the locked row, the service, then the item in the same transaction.');
        $this->assertStringContainsString("\$context = \$current->isUndo() ? ['batch_id' => \$current->id, 'batch_undo_of' => \$current->undo_of] : ['batch_id' => \$current->id];", $unit, 'The audit of every document carries batch_id, of an undo also batch_undo_of (T3, T15).');
        $this->assertStringContainsString('$this->apply($request, $actor, $document, $action, $verdict, $context)', $unit);
        $apply = $method($processor, 'apply');
        foreach (['$this->updater->update($request, $document, $document->name, $department, $metadata, $context)', '$verdict->metadata', '$this->links->restoreCounterpartiesWithResult($request, $document, $context)', '$this->links->chooseCounterpartiesWithResult($request, $actor, $document, $action->counterpartyIds(), $context)'] as $call) {
            $this->assertStringContainsString($call, $apply, "The document changes through the services of the detail: $call (T7).");
        }
        $this->assertStringContainsString("->where('outcome', DocumentBatchItem::PENDING)->update(", $method($processor, 'afterFailure'), 'A skip after an exception is written only over a pending item (T7).');
        $this->assertStringContainsString('$this->concurrency->causedByConcurrencyError($failure) => DocumentBatchReason::Conflict', $processor);
        $this->assertStringContainsString('BatchActor::request($actor, $batch->ip_address)', $processor, 'The actor is the author with the address of the start (T8).');
        $this->assertDoesNotMatchRegularExpression('/Validator|Rule::|->can\(|isEditable\(|->validate|->normalize\(|->holds\(|wouldChange|manualChoice/', $processor, 'The processing keeps no copy of the rules: the check of DocumentBatchRules decides.');

        $writers = $events = $subjects = [];
        foreach ($this->files('app', 'php') as $file) {
            $relative = substr($file, strlen(base_path()) + 1);
            $source = $code(substr($file, strlen(app_path()) + 1));
            if (str_contains($source, '->recordBatch(')) {
                $writers[] = $relative;
            }
            if (str_contains($source, 'AuditEventType::DocumentBatch') || str_contains($source, "'document_batch.")) {
                $events[] = $relative;
            }
            if (str_contains($source, 'SUBJECT_DOCUMENT_BATCH')) {
                $subjects[] = $relative;
            }
            if (! str_contains(basename($file), 'DocumentBatch')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/ShouldBeUnique|forceRelease|#\[Queue|onQueue\(|AuditFeed|AuditEvent::|audit_events/', $source, "$relative: one change at a time by the state in the database, never a unique job; the audit is never read for a change (P-32).");
            if (! in_array($relative, ['app/Http/Controllers/Api/DocumentBatchController.php', 'app/Http/Requests/Api/DocumentBatchRequest.php', 'app/Documents/DocumentBatches.php'], true)) {
                $this->assertDoesNotMatchRegularExpression('/selectIds\(|selectFilter\(|DocumentListCriteria|->criteria\(\)/', $source, "$relative evaluates no selection: the items are the selection (T4).");
            }
        }
        sort($events);
        sort($subjects);
        $this->assertSame(['app/Documents/DocumentBatchProcessor.php'], $writers, 'The one event of a change is written at its end by the processing (T15).');
        $this->assertSame(['app/Audit/AuditFeed.php', 'app/Documents/DocumentBatchProcessor.php', 'app/Enums/AuditEventType.php'], $events, 'Only the processing names an event of a change (the enum defines them, the feed names their prefix): no other file writes one through record() or write() (T15).');
        $this->assertSame(['app/Audit/AuditLog.php', 'app/Audit/AuditPresenter.php'], $subjects, 'The subject of a change is written only by recordBatch() and read only by the presenter (T15).');
        $this->assertContains('document_batch.', AuditFeed::ADMIN_ONLY_PREFIXES, 'Only administrators see the events of the changes (T15).');

        $starter = $code('Documents/DocumentBatchStarter.php');
        $this->assertSame('contexico:document-batch-start', DocumentBatchStarter::START_LOCK);
        $start = $method($starter, 'open');
        foreach (['start', 'startUndo'] as $entry) {
            $this->assertSame(1, substr_count($method($starter, $entry), 'return $this->open('), "$entry writes the change through the one writer under the lock of the start (T6, T12).");
        }
        $positions = array_map(fn (string $piece) => strpos($start, $piece), ['Cache::lock(self::START_LOCK, 30)', '! $lock->get()', '$this->active()', '$this->processor->fail($active, \'interrupted\')', '$ready()', 'return DB::transaction(', 'DocumentBatchItem::query()->insert($rows)', 'ApplyDocumentBatch::dispatch($batch->id)', '$lock->release()']);
        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Under the lock of the start: the active change, a dead one failed, then the change and its items in one transaction (T6).');
        $this->assertStringContainsString("\$queue = \$this->queues->snapshot()['default'];", $starter, 'A change is dead only when nothing waits or runs in the queue default (T6).');

        $store = $method($code('Http/Controllers/Api/DocumentBatchController.php'), 'store');
        $positions = array_map(fn (string $piece) => strpos($store, $piece), ['$rules->guard(', '$starter->ensureIdle(', '$this->selection(', '$rules->action(', 'selection_changed', '$starter->start(', '$processor->runInRequest(']);
        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'The order of T13; the selection is evaluated once, before the lock of the start (T4, T6).');
        $this->assertSame(1, substr_count($store, '$this->selection('), 'The selection is evaluated once at the start.');
        $this->assertStringContainsString('DocumentBatches::fingerprint($selection->ids, $action->subject())', $store, 'The start compares the fingerprint, not only the count (T4).');
    }

    /**
     * Milestone 31, part C (T6, T7, T9, T11, T20, P-32): the parts of a bulk change in the queue and the stop.
     * ApplyDocumentBatch runs in the queue default (no Queue attribute, no onQueue), is queued after the commit, is never
     * unique, has three attempts, a timeout under the 330 s of the worker and failed(), which fails the change through
     * the processing; its handle() does nothing for a change no longer queued or running and queues exactly one
     * successor (self::dispatch once) only while its part left items and the change is still active, otherwise it
     * ends the change. Outside the job a part is queued only by the start of a large change and by the hand-over of a
     * small one, each once and the hand-over only under the lock of the row of the change. The job writes nothing
     * itself; the processing ends a change, also by a stop, under the lock of its row first, skips only pending items
     * for a stop and writes the one event of the change. A small change runs in the request for sync_seconds, and the
     * wait for a lock is short while documents are processed and put back afterwards, also after an exception. No
     * address of the bulk changes says cancel or withdraw and no class of them is called Cancel… (P-17).
     */
    public function test_p32_the_parts_run_in_the_queue_default_with_one_successor_and_a_stop_ends_a_change_under_its_lock(): void
    {
        $code = function (string $file): string {
            $code = '';
            foreach (token_get_all((string) file_get_contents(app_path($file))) as $token) {
                $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
            }

            return $code;
        };
        $method = function (string $source, string $name): string {
            $this->assertSame(1, preg_match('/function '.$name.'\(.*?\n    \}\n/s', $source, $body), "The method $name exists.");

            return $body[0];
        };
        $inOrder = function (string $source, array $pieces, string $message): void {
            $positions = array_map(fn (string $piece) => strpos($source, $piece), $pieces);
            $this->assertNotContains(false, $positions, $message.' '.json_encode(array_combine($pieces, $positions)));
            $sorted = $positions;
            sort($sorted);
            $this->assertSame($sorted, $positions, $message);
        };

        $job = $code('Jobs/ApplyDocumentBatch.php');
        $class = new \ReflectionClass(ApplyDocumentBatch::class);
        $this->assertSame([], $class->getAttributes(QueueAttribute::class), 'The parts run in the queue default (P-29).');
        $this->assertDoesNotMatchRegularExpression('/#\[Queue|onQueue\(|ShouldBeUnique|forceRelease/', $job, 'No queue of its own and never unique: one change at a time is kept by the state in the database.');
        $this->assertTrue($class->implementsInterface(ShouldQueueAfterCommit::class), 'A part is queued only after the commit of the transaction that queues it.');
        $part = new ApplyDocumentBatch(1);
        $this->assertSame([3, 300, 30], [$part->tries, $part->timeout, $part->backoff]);
        $this->assertContains('--timeout=330', (array) config('contexico.services.list.queue.command'), 'The timeout of a part stays under the timeout of the worker.');
        $this->assertSame(1, substr_count($job, 'self::dispatch('), 'A part queues at most one successor.');
        $this->assertSame([], self::writeReceivers((string) file_get_contents(app_path('Jobs/ApplyDocumentBatch.php'))), 'The job writes nothing itself.');
        $inOrder($method($job, 'handle'), ['! $batch->isActive()', 'return;', '$processor->begin($batch)', "\$processor->process(\$batch, \$rules->stored(\$batch), (float) config('contexico.document_batches.part_seconds'), max(1, (int) config('contexico.document_batches.part_size')))", '$processor->close($batch)', '$batch->refresh()->isActive()', 'self::dispatch($this->batchId)'], 'Nothing for an inactive change, then running, one part, and the end or one successor while the change is active (T9).');
        $this->assertStringContainsString("app(DocumentBatchProcessor::class)->fail(\$batch, 'exception')", $method($job, 'failed'), 'After the last attempt the change fails through the processing (T9).');

        $dispatchers = [];
        foreach ($this->files('app', 'php') as $file) {
            $count = substr_count($code(substr($file, strlen(app_path()) + 1)), 'ApplyDocumentBatch::dispatch(');
            if ($count > 0) {
                $dispatchers[substr($file, strlen(base_path()) + 1)] = $count;
            }
        }
        ksort($dispatchers);
        $this->assertSame(['app/Documents/DocumentBatchProcessor.php' => 1, 'app/Documents/DocumentBatchStarter.php' => 1], $dispatchers, 'The first part comes from the start of a large change or the hand-over of a small one, once each.');

        $processor = $code('Documents/DocumentBatchProcessor.php');
        $inOrder($method($processor, 'handOver'), ['DocumentBatch::query()->lockForUpdate()->find($batch->id)', '! $current->isActive()', "'status' => DocumentBatch::QUEUED", 'ApplyDocumentBatch::dispatch($current->id)', '}, 3);'], 'The hand-over queues a part only for a change still active under its lock (T6).');
        $inOrder($method($processor, 'runInRequest'), ["config('contexico.document_batches.sync_seconds')", 'catch (Throwable $failure)', 'report($failure)', '$this->close($batch)', '$this->handOver($batch)'], 'A small change runs for sync_seconds and hands the rest over, also after an exception (P0-T2, T7).');
        $inOrder($method($processor, 'process'), ["\$wait = \$this->lockWait((int) config('contexico.document_batches.lock_wait_seconds'));", 'try {', 'foreach ($pending as $itemId)', '} finally {', '$this->lockWait($wait);'], 'The short wait for a lock covers the documents and is put back afterwards.');
        $finish = $method($processor, 'finish');
        $inOrder($finish, ['DocumentBatch::query()->lockForUpdate()->find($batch->id)', '! $current->isActive()', "DocumentBatchItem::query()->where('document_batch_id', \$current->id)->where('outcome', DocumentBatchItem::PENDING)->update(['outcome' => DocumentBatchItem::SKIPPED, 'reason' => DocumentBatchReason::Stopped->value", '$current->itemCounts()', "'stopped_by' => \$stopper?->id", 'AuditEventType::DocumentBatchStopped', '$this->audit->recordBatch($request ??'], 'A stop locks the change first, skips only the pending items, counts from the items and writes the one event (T11, H17).');
        $this->assertStringContainsString('return $this->finish($batch, DocumentBatch::STOPPED, null, $stopper, $request);', $method($processor, 'stop'));
        $stop = $method($code('Http/Controllers/Api/DocumentBatchController.php'), 'stop');
        $this->assertStringContainsString('$processor->stop($documentBatch, $user, $request)', $stop);
        $this->assertStringContainsString("new DocumentBatchException('not_active', 409)", $stop);

        foreach ($this->routes('api', true) as $key => $route) {
            if (str_contains($route->uri(), 'document-batches')) {
                $this->assertDoesNotMatchRegularExpression('/cancel|withdraw|bulk|audit|history/i', $route->uri(), "$key (P-17, P-19, P-16).");
            }
        }
        foreach ($this->files('app', 'php') as $file) {
            if (str_contains(basename($file), 'DocumentBatch')) {
                $this->assertDoesNotMatchRegularExpression('/Cancel[A-Z]/', basename($file), basename($file).' (P-17).');
            }
        }
    }

    /**
     * Milestone 31, part C (T12, T20, P-32): the undo of a bulk change compares values. Every document of an undo goes
     * through the one check of a document with its own action, built by DocumentBatchAction::backTo() from the values
     * of its item (in the dry run from the changed items of the undone change, in the processing from the locked item
     * of the undo, whose values are those of the change swapped), and through the services of the detail; nothing an
     * undo decides by reads updated_at or the audit, and only the check gives the reason changed_since. The check of a
     * manual choice locks its counterparties (wouldChange()) before it reads the rows of the document for what the
     * change wrote (hasManualChoice()), the order of merge(), and finds a document unchanged before changed_since. The
     * dry run and the start of an undo first ask DocumentBatch::undoableBy(), the rule of can_undo, the start again
     * under the lock of the start; the start compares the fingerprint of the undo, writes undo_of and active_undo_of
     * and evaluates no selection and no limit. A part of an undo in the queue rebuilds the action of the undone change
     * as an undo.
     */
    public function test_p32_an_undo_compares_values_through_the_one_check_and_the_services_of_the_detail(): void
    {
        $code = function (string $file): string {
            $code = '';
            foreach (token_get_all((string) file_get_contents(app_path($file))) as $token) {
                $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
            }

            return $code;
        };
        $method = function (string $source, string $name): string {
            $this->assertSame(1, preg_match('/function '.$name.'\(.*?\n    \}\n/s', $source, $body), "The method $name exists.");

            return $body[0];
        };
        $inOrder = function (string $source, array $pieces, string $message): void {
            $positions = array_map(fn (string $piece) => strpos($source, $piece), $pieces);
            $this->assertNotContains(false, $positions, $message.' '.json_encode(array_combine($pieces, $positions)));
            $sorted = $positions;
            sort($sorted);
            $this->assertSame($sorted, $positions, $message);
        };

        foreach (['Documents/DocumentBatchRules.php', 'Documents/DocumentBatchAction.php', 'Documents/DocumentBatchUndo.php', 'Documents/DocumentBatchDryRun.php'] as $file) {
            $this->assertDoesNotMatchRegularExpression('/updated_at|AuditFeed|AuditEvent|audit_events|->touch\(/', $code($file), "$file: an undo compares the values of a document, never its updated_at or the audit (T12, P-16).");
        }
        $namers = [];
        foreach ($this->files('app', 'php') as $file) {
            if (str_contains($code(substr($file, strlen(app_path()) + 1)), 'DocumentBatchReason::ChangedSince')) {
                $namers[] = substr($file, strlen(base_path()) + 1);
            }
        }
        $this->assertSame(['app/Documents/DocumentBatchRules.php'], $namers, 'Only the check of a document finds a document changed since the change (T12).');

        $processor = $code('Documents/DocumentBatchProcessor.php');
        $one = $method($processor, 'one');
        $inOrder($one, ['DocumentBatchItem::query()->lockForUpdate()->find($itemId)', '$action = $base->isUndo() ? $base->backTo($item->written_value, $item->previous_value) : $base;', '$this->batches->lockForChange($actor, $item->document_id)', '$rules->check($actor, $document, $action)', '$this->apply($request, $actor, $document, $action, $verdict, $context)'], 'An undo gives every document its own action from its locked item, checked and changed like any change (T7, T12).');
        $this->assertStringContainsString('return $this->afterFailure($batch, $itemId, $failure, $rules, $action);', $one, 'A refusal of a service is read with the action of the document (required_field of an undo).');

        $dryRun = $code('Documents/DocumentBatchDryRun.php');
        $this->assertStringContainsString('fn (Document $document) => $undo->actionFor($document->id)', $method($dryRun, 'undo'), 'The dry run of an undo checks every document by its own action.');
        $this->assertStringContainsString('$undo->fingerprint()', $method($dryRun, 'undo'));
        $this->assertStringContainsString('$this->rules->check($user, $document, $action)', $method($dryRun, 'tally'));

        $undo = $code('Documents/DocumentBatchUndo.php');
        $this->assertStringContainsString("->where('outcome', DocumentBatchItem::CHANGED)->orderBy('position')", $undo, 'An undo takes the documents the change changed, in its order.');
        $this->assertStringContainsString("\$this->action->backTo(\$this->values[\$documentId]['before'], \$this->values[\$documentId]['written'])", $undo);
        $this->assertStringContainsString("'previous_value' => \$this->values[\$id]['written'], 'written_value' => \$this->values[\$id]['before']", $undo, 'The items of an undo swap the values of the items of the change (T12).');
        $this->assertStringContainsString('DocumentBatches::fingerprint($this->ids, $this->subject())', $undo, 'The fingerprint of an undo covers the ids and the undone change (T12).');

        $rules = $code('Documents/DocumentBatchRules.php');
        $inOrder($method($rules, 'checkCounterparties'), ['$this->counterparties->wouldChange($document, $ids)', 'DocumentBatchVerdict::unchanged()', '$this->stillWritten($document, $action->expected())'], 'The counterparties of a choice are locked before the rows of the document are read for what the change wrote (the order of merge()); unchanged comes before changed_since (T12).');
        $this->assertStringContainsString('return $this->stored($batch->original()->firstOrFail())->undoing();', $method($rules, 'stored'), 'A part of an undo rebuilds the action of the undone change as an undo (T9, T12).');
        $this->assertStringContainsString('DocumentBatchUndo::of($original, $this->stored($original)->undoing())', $method($rules, 'undo'));

        $undoable = $method($code('Models/DocumentBatch.php'), 'undoableBy');
        foreach (['$reader->isAdmin() || $this->user_id === $reader->id', 'in_array($this->status, self::OVER, true)', '! $this->isUndo()', "['changed'] ?? 0) > 0", '$this->activeUndoId() === null'] as $piece) {
            $this->assertStringContainsString($piece, $undoable, "can_undo and the start of an undo share one rule: $piece (T10, T12).");
        }
        $this->assertSame([DocumentBatch::DONE, DocumentBatch::STOPPED, DocumentBatch::FAILED], DocumentBatch::OVER);
        $this->assertStringContainsString("'can_undo' => \$batch->undoableBy(\$reader)", $method($code('Documents/DocumentBatchPresenter.php'), 'row'));

        $controller = $code('Http/Controllers/Api/DocumentBatchController.php');
        $start = $method($controller, 'undo');
        $inOrder($start, ['self::ensureUndoable($documentBatch, $user)', '$rules->guard($documentBatch->action)', '$starter->ensureIdle($user)', '$rules->undo($documentBatch)', 'hash_equals($undo->fingerprint(), $request->fingerprint())', 'selection_changed', '$starter->startUndo($user, $request->ip(), $undo)', '$processor->runInRequest($batch, $undo->action)'], 'The order of T13 for an undo (T12).');
        $this->assertDoesNotMatchRegularExpression('/->selection\(|settings|limit\(|selectIds|selectFilter/', $start, 'An undo evaluates no selection and no limit of the settings (T12).');
        $inOrder($method($controller, 'preview'), ['$request->undoOf()', 'DocumentBatch::query()->readableBy($user)->findOrFail($undoOf)', 'self::ensureUndoable($original, $user)', '$rules->guard($original->action)', '->undo($user, $rules->undo($original))', '$rules->guard($request->action())'], 'The dry run of an undo: 404, 409 undo_not_allowed, 409 our_company_missing (T12, T13).');
        $this->assertStringContainsString("new DocumentBatchException('undo_not_allowed', 409)", $method($controller, 'ensureUndoable'));

        $starter = $code('Documents/DocumentBatchStarter.php');
        $inOrder($method($starter, 'startUndo'), ["'undo_of' => \$original->id, 'active_undo_of' => \$original->id", '$undo->items()', '$original->refresh()->undoableBy($user)', "new DocumentBatchException('undo_not_allowed', 409)"], 'The start of an undo writes undo_of and active_undo_of and asks again under the lock of the start whether it may undo (T12).');
    }

    public function test_p17_decisions_lock_rows_and_run_in_a_transaction(): void
    {
        $service = (string) file_get_contents(app_path('Approvals/ApprovalService.php'));

        $this->assertStringContainsString('DB::transaction', $service);
        $this->assertSame(3, substr_count($service, 'Document::query()->lockForUpdate()'), 'submit, decide and addApprover lock the document row.');
        $this->assertStringContainsString('->lockForUpdate()', $service);
    }

    public function test_p17_milestone_4_has_no_notifications_delegation_or_conditions(): void
    {
        $forbidden = '/(Notification|Notify|Delegat|Escalat|Deputy|Substitut|Reopen|Cancel[A-Z]|Parallel|(?<!Rule)Condition(?!Source|Operator))/';

        foreach ([...$this->files('app', 'php'), ...$this->files('database/migrations', 'php'), ...$this->files('routes', 'php'), ...$this->files('resources/views', 'php')] as $file) {
            $this->assertDoesNotMatchRegularExpression($forbidden, basename($file), "$file is out of scope for milestone 4 (webhooks for modules came in milestone 9)");
        }
        foreach ($this->routes('api', true) as $route) {
            $this->assertDoesNotMatchRegularExpression('/(notif|delegat|escalat|reopen|cancel|withdraw)/i', $route->uri(), $route->uri().' is out of scope for milestone 4');
        }
    }

    public function test_p17_workflow_and_approval_tables_have_no_conditions_by_type_or_amount(): void
    {
        foreach (['workflow_levels', 'workflow_level_approvers', 'approval_instances', 'approval_steps', 'approval_step_approvers'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertDoesNotMatchRegularExpression('/(amount|document_type|condition|threshold)/', $column, "$table.$column predicts a later milestone.");
            }
        }
    }

    public function test_p18_search_never_uses_like_on_indexed_columns(): void
    {
        foreach ($this->files('app', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression("/(content|name|search_text)[`'\"]?\\s*,?\\s*['\"]?\\s*(not\\s+)?like/i", $code, basename($file).' must use MATCH … AGAINST (P-18).');
            $this->assertDoesNotMatchRegularExpression("/whereLike|orWhereLike|'like'|\"like\"|\\bLIKE\\s+'%/i", $code, basename($file).' must not search with LIKE (P-18).');
        }
    }

    public function test_p18_external_tools_run_without_a_shell(): void
    {
        foreach ([...$this->files('app', 'php'), ...$this->files('bin', 'php')] as $file) {
            $code = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\b(shell_exec|exec|passthru|system|proc_open|popen|pcntl_exec)\s*\(|fromShellCommandline|`[^`]*\$/', $code, basename($file).' must run tools through Process with an argument array (P-18).');
        }

        $this->assertMatchesRegularExpression('/new Process\(\[\$path, \.\.\.\$arguments\]\)/', (string) file_get_contents(app_path('Extraction/ToolRunner.php')));
        $this->assertStringContainsString('finally', (string) file_get_contents(app_path('Extraction/StoredFileExtraction.php')));
        $this->assertStringContainsString('->extraction->extract(', (string) file_get_contents(app_path('Extraction/FileTextProcessor.php')), 'Attachments and incoming items share the extraction core.');
        $this->assertStringContainsString('->extraction->extract(', (string) file_get_contents(app_path('Extraction/InboxTextProcessor.php')));
    }

    public function test_p18_office_packages_are_read_only_by_the_reader_in_its_subprocess(): void
    {
        $sources = [...$this->files('app', 'php'), ...$this->files('bin', 'php')];
        $using = fn (string $pattern) => array_values(array_map('basename', array_filter($sources, fn (string $file) => preg_match($pattern, (string) file_get_contents($file)) === 1)));

        $this->assertEqualsCanonicalizing(['PackageType.php', 'PackageText.php'], $using('/\bZipArchive\b/'), 'Only the reader and the fallback recognition of milestone 27 open a ZIP.');
        $this->assertEqualsCanonicalizing(['FileInspector.php', 'PackageType.php'], $using('/\bPackageType\b/'), 'Only FileInspector decides the type of a file (P-19, T9).');
        $this->assertSame(['SafeXml.php'], $using('/\bXMLReader\b/'), 'SafeXml is the only way to XML (T5).');
        $this->assertSame([], $using('/extractTo\(|getFromName\(|getFromIndex\(|LIBXML_NOENT|LIBXML_DTDLOAD|LIBXML_DTDATTR|LIBXML_DTDVALID|SUBST_ENTITIES|LOADDTD|setParserProperty/'), 'Nothing is unpacked to the disk or read past the counting stream, no entity or DTD is loaded (T4, T5).');

        $extractor = (string) file_get_contents(app_path('Extraction/PackageTextExtractor.php'));
        $runner = (string) file_get_contents(app_path('Extraction/ToolRunner.php'));
        $this->assertStringNotContainsString('new Process', $extractor, 'Reading and --check run through ToolRunner (T3).');
        $this->assertStringContainsString('new ToolRunner(', $extractor);
        $this->assertStringContainsString("resolve('nice')", $runner);
        $this->assertMatchesRegularExpression('/new Process\(\[\$path, \.\.\.\$arguments\]\)/', $runner);
        $this->assertStringNotContainsString("'-n'", $extractor, 'PHP of the reader keeps its php.ini (xmlreader).');

        foreach (['Extraction/PackageText.php', 'Documents/PackageType.php', 'Extraction/SafeXml.php', 'Extraction/CountingStream.php', 'Extraction/TextLayout.php'] as $name) {
            $code = (string) file_get_contents(app_path($name));
            $this->assertDoesNotMatchRegularExpression('/\bconfig\(|\bapp\(|Illuminate\\\\|Facades\\\\|base_path\(|storage_path\(/', $code, "$name runs without Laravel (T1).");
        }

        $script = (string) file_get_contents(base_path('bin/package-text.php'));
        $this->assertStringContainsString("require dirname(__DIR__).'/vendor/autoload.php';", $script);
        $this->assertDoesNotMatchRegularExpression('/bootstrap\/app\.php|Illuminate\\\\|\becho\b|\bprint\b|STDOUT|php:\/\/output/', $script, 'The script loads no Laravel and writes the text only to its output file (T1, T3).');
        $this->assertSame(['bin/package-text.php'], array_map(fn (string $file) => substr($file, strlen(base_path()) + 1), $this->files('bin', 'php')));
    }

    public function test_p18_extracted_text_is_read_only_by_the_search_snippets_and_written_only_by_the_processor(): void
    {
        foreach ($this->files('app', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $name = basename($file);
            if (in_array($name, ['DocumentSearch.php', 'DocumentDates.php', 'ReferenceExtractor.php', 'FileTextProcessor.php', 'DocumentFileText.php', 'InboxTextProcessor.php', 'InboxItemText.php', 'StoredFileExtraction.php', 'DocumentAssistantText.php'], true)) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression("/->content\\b(?!_truncated)|'content' => (?!null)|pluck\\('content'/", $code, "$name must not read or write the extracted text (P-18).");
        }

        $resources = (string) file_get_contents(app_path('Http/Resources/DocumentFileResource.php')).file_get_contents(app_path('Http/Resources/SearchHitResource.php'));
        $this->assertDoesNotMatchRegularExpression("/'content'\\s*=>/", $resources);
    }

    public function test_p26_links_and_the_register_of_numbers_are_written_only_by_the_linking_service(): void
    {
        $writers = ['DocumentLinks.php', 'ModuleReferences.php'];
        foreach ($this->files('app', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $name = basename($file);
            if (in_array($name, [...$writers, 'DocumentLink.php', 'DocumentReference.php'], true)) {
                continue;
            }
            if ($name === 'ReferenceExtractor.php') {
                $this->assertDoesNotMatchRegularExpression('/->(insert|update|delete|upsert|create|forceFill)\(/', $code, 'The extractor only reads the register (P-26).');

                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/document_links|document_references|DocumentLink::|DocumentReference::query/', $code, "$name must leave links and the register of numbers to DocumentLinks (P-26).");
        }
    }

    public function test_p26_identifiers_of_documents_are_written_and_read_only_by_the_linking_service(): void
    {
        foreach ([...$this->files('app', 'php'), ...$this->files('scripts', 'php')] as $file) {
            $name = basename($file);
            if (in_array($name, ['DocumentLinks.php', 'DocumentIdentifier.php'], true)) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/document_identifiers|DocumentIdentifier::(?!FROM_)|->identifiers\\(\\)/', (string) file_get_contents($file), "$name must leave the identifiers of documents to DocumentLinks (milestone 19, P-26).");
        }
        $links = (string) file_get_contents(app_path('Documents/DocumentLinks.php'));
        $this->assertSame(1, substr_count($links, "DB::table('document_identifiers')->insert("), 'Identifiers are inserted only by the recomputation.');
        $this->assertStringContainsString("DB::table('document_identifiers')->where('document_file_id', \$fileId)->delete()", $links, 'forgetFile removes the identifiers of the removed attachment.');
        $this->assertStringNotContainsString('CompanyIdentifiers', (string) file_get_contents(app_path('Documents/ReferenceNumbers.php')), 'The reader of identifiers is not labelMatches.');
        $this->assertDoesNotMatchRegularExpression('/\bDB::|Http::|->content\b|metadata/', (string) file_get_contents(app_path('Documents/CompanyIdentifiers.php')), 'The reader of identifiers is pure.');
    }

    public function test_p26_hints_of_documents_and_their_rejections_are_written_and_read_only_by_the_linking_service(): void
    {
        foreach ([...$this->files('app', 'php'), ...$this->files('scripts', 'php')] as $file) {
            $name = basename($file);
            if (in_array($name, ['DocumentLinks.php', 'DocumentRelationHint.php', 'DocumentHintRejection.php'], true)) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/document_relation_hints|document_hint_rejections|DocumentRelationHint::|DocumentHintRejection::/', (string) file_get_contents($file), "$name must leave the hints of documents and their rejections to DocumentLinks (milestone 19, part B2, P-26).");
        }
        $links = (string) file_get_contents(app_path('Documents/DocumentLinks.php'));
        $this->assertSame(1, substr_count($links, "DB::table('document_relation_hints')->insert("), 'Hints are inserted only when an item is filed.');
        $this->assertStringContainsString("DB::table('document_relation_hints')->where('document_file_id', \$fileId)->delete()", $links, 'forgetFile removes the hints of the removed attachment.');
        $this->assertDoesNotMatchRegularExpression('/function (copyHints|hintsFor|hintsPreview|rejectHintCandidate)\b[^{]*\{(?:(?!\n    \}).)*?(createAutomatic|->link\()/s', $links, 'A hint never creates a link by itself.');
        $this->assertMatchesRegularExpression("/function linkFromHint\b[^{]*\{\s*return \\\$this->link\(\\\$request, \\\$user, \\\$document, \\\$candidate, \['kind' => DocumentLink::BASIS_HINT, 'quote' => \\\$hint->quote\]\);/", $links, 'Propojit at a hint is a link of the person with the quote of the stored hint.');
        $this->assertStringContainsString('->forgetHintsOfModule(', (string) file_get_contents(app_path('Providers/AppServiceProvider.php')), 'Deactivating a module removes its hints.');
        $this->assertStringContainsString('$this->links->copyHints($locked, $file, $document->document_type_id)', (string) file_get_contents(app_path('Http/Controllers/Api/InboxController.php')), 'Hints are copied in the transaction of the filing.');
    }

    public function test_p26_remembered_names_are_written_only_by_the_linking_service(): void
    {
        foreach ([...$this->files('app', 'php'), ...$this->files('scripts', 'php')] as $file) {
            $name = basename($file);
            if (in_array($name, ['DocumentLinks.php', 'RememberedName.php', 'scenario-cleanup.php'], true)) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression("/'remembered_names'|RememberedName::(?!MAX\\b)/", (string) file_get_contents($file), "$name must leave the remembered names of counterparties to DocumentLinks (milestone 19, part B3, P-26).");
        }
        $links = (string) file_get_contents(app_path('Documents/DocumentLinks.php'));
        $this->assertSame(1, substr_count($links, 'RememberedName::query()->createOrFirst('), 'Names are stored only by storeName (proposed by an author or created by an administrator).');
        $this->assertMatchesRegularExpression('/function approveName\b[^{]*\{(?:(?!\n    \}).)*?\$this->recomputeNaming\(/s', $links, 'Approving a name recomputes the documents with it.');
        $this->assertDoesNotMatchRegularExpression('/function (rememberOffer|proposeName)\b[^{]*\{(?:(?!\n    \}).)*?(approved_at|recomputeNaming)/s', $links, 'An author only proposes: the name gives nothing until an administrator approves it.');
        $cleanup = (string) file_get_contents(base_path('scripts/scenario-cleanup.php'));
        $this->assertStringContainsString("\$scenario('remembered_names')", $cleanup, 'The scenario cleanup removes only the names with the run code (P-26 exception).');
        $this->assertSame(3, substr_count($cleanup, 'remembered_names'), 'The cleanup only picks the names of the run, deletes them and reads which counterparties a name that stays keeps (milestone 22, part C).');
        $this->assertSame(1, preg_match_all("/DB::table\('remembered_names'\)->whereIn\('counterparty_id', \\\$candidates\)->whereNotIn\('id', \\\$names\)->pluck\('counterparty_id'\)/", $cleanup), 'The only new query on the names reads them.');
        $this->assertStringContainsString("DB::table('remembered_names')->whereIn('id', \$names)->delete();", $cleanup);
        $this->assertMatchesRegularExpression("/->foreignId\('remembered_name_id'\)->nullable\(\)->after\('document_file_id'\)->constrained\('remembered_names'\)->cascadeOnDelete\(\)/", (string) file_get_contents(database_path('migrations/2026_11_08_100000_create_remembered_names_table.php')), 'The identifiers a name gave go with it.');
    }

    /**
     * Milestone 22, part A2 (P-26): the only files that may access the tables of counterparties — the one service, its
     * three models, the migrations and the scenario cleanup. A directory entry ends with a slash.
     */
    private const P26_COUNTERPARTY_ACCESS = [
        'app/Documents/Counterparties.php',
        'app/Models/Counterparty.php',
        'app/Models/CounterpartyIdentifier.php',
        'app/Models/DocumentCounterparty.php',
        'database/migrations/',
        'scripts/scenario-cleanup.php',
    ];

    /**
     * Every access to the tables counterparties, counterparty_identifiers and document_counterparties in PHP code,
     * comments left out: a table in table/from/join, a raw query or a validation rule, a static call on one of the three
     * models (its constants and ::class are no access), a new instance and a relation to one of them. The switch
     * document_types.counterparties and the API key of the same name are no access.
     *
     * @return list<string>
     */
    private static function counterpartyAccesses(string $source): array
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($token[1], "\n")) : $token[1]) : $token;
        }
        $tables = 'counterparties|counterparty_identifiers|document_counterparties';
        preg_match_all('/\b(?:Counterparty|CounterpartyIdentifier|DocumentCounterparty)\s+as\s+(\w+)\s*[;,}]/', $code, $aliases);
        $models = implode('|', array_map(fn (string $name) => preg_quote($name, '/'), ['Counterparty', 'CounterpartyIdentifier', 'DocumentCounterparty', ...$aliases[1]]));
        $patterns = [
            '/\b(?:table|from|join|leftJoin|rightJoin|crossJoin|joinSub|leftJoinSub|exists|unique)\(\s*[\'"](?:'.$tables.')(?:\s+as\s+\w+)?[\'"]/i',
            '/\b(?:from|join|update|into)\s+`?(?:'.$tables.')\b`?/i',
            '/\b(?:exists|unique):(?:'.$tables.')\b/',
            '/(?<![\w$])(?:'.$models.')::(?!class\b|[A-Z][A-Z0-9_]*\b)\w+/',
            '/\bnew\s+(?:\\\\?App\\\\Models\\\\)?(?:'.$models.')\b/',
            '/\b(?:hasOne|hasMany|belongsTo|belongsToMany|hasOneThrough|hasManyThrough)\(\s*(?:\\\\?App\\\\Models\\\\)?(?:'.$models.')::class|\bbelongsToMany\([^)]*[\'"](?:'.$tables.')[\'"]/',
        ];
        $found = [];
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $code, $matches);
            array_push($found, ...$matches[0]);
        }

        return $found;
    }

    public function test_p26_counterparties_are_accessed_only_by_their_service_models_migrations_and_cleanup(): void
    {
        foreach ([
            "DB::table('counterparties')->get()", 'DB::table("document_counterparties as dc")->delete()', "DB::query()->from('counterparty_identifiers')->get()",
            "Document::query()->join('document_counterparties', 'document_counterparties.document_id', '=', 'documents.id')", "\$query->leftJoin('counterparties as c', 'c.id', '=', 'x')",
            "DB::select('SELECT id FROM counterparties')", 'DB::statement("update `document_counterparties` set source = 1")', "Rule::exists('counterparties', 'id')", "['counterparty_ids.*' => 'exists:counterparties,id']",
            'Counterparty::query()->find(1)', "\\App\\Models\\CounterpartyIdentifier::where('kind', 'vat')->delete()", 'DocumentCounterparty::insertOrIgnore([])', '(new Counterparty)->forceFill([])->save()',
            "\$this->belongsToMany(Counterparty::class, 'document_counterparties')", '$this->hasMany(DocumentCounterparty::class)',
        ] as $canary) {
            $this->assertNotSame([], self::counterpartyAccesses("<?php\nclass CanaryController\n{\n    public function index() { return $canary; }\n}\n"), "The rule must catch a planted access: $canary");
        }
        $this->assertNotSame([], self::counterpartyAccesses("<?php\nuse App\\Models\\Counterparty as Party;\nParty::query()->get();\n"), 'An alias of a model is caught too.');
        foreach ([
            "'counterparties' => ['sometimes', 'boolean']", "'counterparties' => \$this->counterparties", "DB::table('document_types')->where('counterparties', true)->pluck('id')",
            "DocumentType::query()->where('counterparties', true)->exists()", "->join('document_types', 'document_types.id', '=', 'documents.document_type_id')->where('document_types.counterparties', true)",
            "DB::table('documents')->whereIn('id', \$ids)->update(['counterparties_refreshed_at' => \$now])", '$type->counterparties', 'Counterparty::class', 'DocumentCounterparty::MANUAL', 'Counterparty::MAX',
            'app(Counterparties::class)->visibleFor($user, 1)', "__('dms.counterparties.title')", "route('counterparties.index')",
        ] as $other) {
            $this->assertSame([], self::counterpartyAccesses("<?php\n$other;\n// DB::table('counterparties')->get() in a comment\n/** Counterparty::query() */\n"), "No access to the counterparties: $other");
        }

        foreach (['app', 'routes', 'database', 'scripts', 'config', 'bootstrap'] as $dir) {
            foreach ($this->files($dir, 'php') as $file) {
                $relative = substr($file, strlen(base_path()) + 1);
                if (str_starts_with($relative, 'bootstrap/cache/') || ($accesses = self::counterpartyAccesses((string) file_get_contents($file))) === []) {
                    continue;
                }
                $listed = array_filter(self::P26_COUNTERPARTY_ACCESS, fn (string $entry) => str_ends_with($entry, '/') ? str_starts_with($relative, $entry) : $entry === $relative);
                $this->assertNotSame([], $listed, "$relative accesses the counterparties (".implode(', ', array_unique($accesses)).'); leave them to App\Documents\Counterparties (milestone 22, P-26).');
            }
        }
        $service = app_path('Documents/Counterparties.php');
        $this->assertFileExists($service);
        $this->assertDoesNotMatchRegularExpression('/document_identifiers|remembered_names/', (string) file_get_contents($service), 'Counterparties gets the identifiers of documents and the remembered names from DocumentLinks (P-26).');
    }

    /**
     * P-27 (milestone 23): the criteria of the Dokumenty list live in one layer — DocumentListCriteria and its helpers
     * app/Documents/List*.php. Only that layer (and the summary statistics of the external API) puts JSON conditions on
     * documents.metadata and names the new parameters of the list; it never copies the visibility, and narrow() is only
     * called where listedFor() is.
     */
    public function test_p27_the_criteria_of_the_list_live_in_one_layer(): void
    {
        $json = '/JSON_(?:EXTRACT|UNQUOTE|TYPE|VALUE)\s*\(\s*(?:JSON_EXTRACT\s*\(\s*)?`?(?:documents`?\.`?)?metadata\b/i';
        $keys = ['/\bcreated_(?:period|from|to)\b/', '/[\'"]fields\[/', '/[\'"]fields\.(?!\*)[a-z]/'];
        foreach (['JSON_VALUE(documents.metadata, ?)', 'JSON_TYPE(JSON_EXTRACT(documents.metadata, ?))', "json_unquote(json_extract(metadata, '$.x'))"] as $canary) {
            $this->assertMatchesRegularExpression($json, $canary, "The rule must catch $canary.");
        }
        $this->assertDoesNotMatchRegularExpression($json, "JSON_VALUE(context, '$.related_document_id')", 'JSON over another column is no condition on the metadata.');
        $planted = "\$rules = ['fields.due_date.from' => 'x'];";
        $this->assertNotSame([], array_filter($keys, fn (string $rule) => preg_match($rule, $planted) === 1), 'The rule must catch a planted key of a field filter.');
        foreach (['$fields[$key]', "'fields.*'", "'fields.*.key'", "'fields'", '"fields.$key"'] as $other) {
            $this->assertSame([], array_filter($keys, fn (string $rule) => preg_match($rule, $other) === 1), "Not a parameter of the list: $other");
        }

        $layer = fn (string $relative) => $relative === 'app/Documents/DocumentListCriteria.php' || preg_match('#^app/Documents/List\w*\.php$#', $relative) === 1;
        foreach ($this->files('app', 'php') as $file) {
            $relative = substr($file, strlen(base_path()) + 1);
            $code = (string) file_get_contents($file);
            if ($layer($relative)) {
                $this->assertDoesNotMatchRegularExpression('/approval_step_approvers|typeIds|sees_all_documents/', $code, "$relative copies the visibility; it belongs to DocumentAccess::listedFor() (P-23, P-27).");

                continue;
            }
            if (! str_starts_with($relative, 'app/ExtApi/Stats/')) {
                $this->assertDoesNotMatchRegularExpression($json, $code, "$relative puts a JSON condition on documents.metadata; the filters of fields live in the criteria of the list (P-27).");
            }
            foreach ($keys as $rule) {
                $this->assertDoesNotMatchRegularExpression($rule, $code, "$relative names a parameter of the list; only DocumentListCriteria and app/Documents/List*.php do (P-27).");
            }
            if (str_contains($code, '->narrow(')) {
                $this->assertStringContainsString('listedFor(', $code, "$relative narrows a query that did not go through DocumentAccess::listedFor() (P-27).");
            }
        }
        $criteria = (string) file_get_contents(app_path('Documents/DocumentListCriteria.php'));
        $this->assertStringContainsString('$this->narrow(app(DocumentAccess::class)->listedFor(Document::query(), $this->user))', $criteria, 'query() joins listedFor() and narrow() in one expression.');
    }

    public function test_p28_personal_filters_are_written_only_by_the_library(): void
    {
        $routes = array_filter($this->routes('api', true), fn (LaravelRoute $route) => str_contains($route->uri(), '{documentFilter}'));
        $keys = array_keys($routes);
        sort($keys);
        $this->assertSame(['DELETE api/document-filters/{documentFilter}', 'GET|HEAD api/document-filters/{documentFilter}', 'PUT api/document-filters/{documentFilter}'], $keys, 'Exactly three routes take the id of a personal filter (milestone 26, P-28).');
        foreach ($routes as $key => $route) {
            $this->assertSame('[0-9]+', $route->wheres['documentFilter'] ?? null, "$key: {documentFilter} is a number (whereNumber), P-28.");
        }
        $this->assertNotNull(app('router')->getBindingCallback('documentFilter'), '{documentFilter} has its own binding of the owner (Route::bind), never the implicit binding of the model.');
        $this->assertMatchesRegularExpression('/Route::bind\(\'documentFilter\', function \(string \$value\) \{\s*\$user = request\(\)->user\(\);\s*return DocumentFilter::query\(\)->where\(\'user_id\', \$user instanceof User \? \$user->id : 0\)->findOrFail\(\$value\);\s*\}\);/', (string) file_get_contents(app_path('Providers/AppServiceProvider.php')), 'The binding looks the filter up only among the filters of the signed-in user (P-28).');
        foreach ([...$this->routes('api', true), ...$this->routes('', false)] as $key => $route) {
            foreach ($route->signatureParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof \ReflectionNamedType && $type->getName() === DocumentFilter::class) {
                    $this->assertSame('documentFilter', $parameter->getName(), "$key: a filter comes only through the binding of {documentFilter}, no implicit binding of another parameter (P-28).");
                    $this->assertStringContainsString('{documentFilter}', $route->uri(), $key);
                }
            }
            $this->assertStringNotContainsString('saved', $route->uri(), "$key: the personal filters are document-filters, never saved-* (P-28).");
        }

        $strip = function (string $source): string {
            $code = '';
            foreach (token_get_all($source) as $token) {
                $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
            }

            return $code;
        };
        $accesses = function (string $source) use ($strip): string {
            $code = $strip($source);
            $found = [];
            foreach ([
                '/[\'"]document_filters[\'"](?!\s*=>)/',
                '/\b(?:from|join|update|into)\s+`?document_filters\b/i',
                '/\b(?:exists|unique):document_filters\b/',
                '/(?<![\w$])DocumentFilter::(?!class\b|[A-Z][A-Z0-9_]*\b)\w+/',
                '/\bnew\s+\\\\?(?:App\\\\Models\\\\)?DocumentFilter\b/',
                '/\b(?:hasOne|hasMany|belongsTo|belongsToMany|hasOneThrough|hasManyThrough)\(\s*\\\\?(?:App\\\\Models\\\\)?DocumentFilter::class/',
            ] as $pattern) {
                preg_match_all($pattern, $code, $matches);
                array_push($found, ...$matches[0]);
            }
            preg_match_all('/\bDocumentFilter\s+\$(\w+)/', $code, $typed);
            foreach (array_unique($typed[1]) as $variable) {
                preg_match_all('/\$'.$variable.'->(?:(?:save|saveQuietly|saveOrFail|delete|deleteQuietly|deleteOrFail|forceDelete|update|updateQuietly|updateOrFail|forceFill|fill|increment|decrement|touch|push|setAttribute)\(|\w+\s*=(?![=>]))/', $code, $writes);
                array_push($found, ...$writes[0]);
            }

            return implode(', ', $found);
        };
        foreach ([
            'DocumentFilter::query()->whereKey(1)->delete()', '\App\Models\DocumentFilter::create([])', "DB::table('document_filters')->insert([])", "DB::statement('update document_filters set name = 1')",
            '(new DocumentFilter)->forceFill([])->save()', '$this->hasMany(DocumentFilter::class)', "['ids.*' => 'exists:document_filters,id']",
            'function a(DocumentFilter $documentFilter) { $documentFilter->delete(); }', "function a(DocumentFilter \$filter) { \$filter->name = 'x'; }", 'function a(?DocumentFilter $filter) { $filter->update([]); }',
        ] as $canary) {
            $this->assertNotSame('', $accesses("<?php\n$canary;\n"), "The rule must catch a planted write: $canary");
        }
        foreach ([
            'DocumentFilter::class', 'DocumentFilterLibrary::LIMIT', "__('dms.document_filters.errors.nothing')", "['document_filters' => \$filters->forUser(\$user)]", 'function a(DocumentFilter $documentFilter) { return $this->filters->delete($user, $documentFilter); }',
            "function a(DocumentFilter \$filter) { return \$filter->name === 'x' ? ['criteria' => \$filter->criteria] : []; }", '$this->filters->update($user, $documentFilter, [], null, null)', '// DocumentFilter::query()->delete()',
        ] as $other) {
            $this->assertSame('', $accesses("<?php\n$other;\n"), "No write of a personal filter: $other");
        }

        $allowed = ['app/Documents/DocumentFilterLibrary.php', 'app/Models/DocumentFilter.php', 'database/migrations/'];
        foreach (['app', 'routes', 'database', 'scripts', 'config', 'bootstrap'] as $dir) {
            foreach ($this->files($dir, 'php') as $file) {
                $relative = substr($file, strlen(base_path()) + 1);
                $found = $accesses((string) file_get_contents($file));
                if (str_starts_with($relative, 'bootstrap/cache/') || $found === '' || array_filter($allowed, fn (string $entry) => str_ends_with($entry, '/') ? str_starts_with($relative, $entry) : $entry === $relative) !== []) {
                    continue;
                }
                $expected = match ($relative) {
                    'app/Providers/AppServiceProvider.php' => 'DocumentFilter::query',
                    'scripts/scenario-cleanup.php' => "'document_filters', 'document_filters'",
                    default => '',
                };
                $this->assertSame($expected, $found, "$relative touches the personal filters ($found); leave them to App\\Documents\\DocumentFilterLibrary (milestone 26, P-28).");
            }
        }
        $cleanup = (string) file_get_contents(base_path('scripts/scenario-cleanup.php'));
        $this->assertStringContainsString("\$filters = \$scenario('document_filters');", $cleanup, 'The scenario cleanup picks only the filters with the run code (T8, the one exception of P-28).');
        $this->assertStringContainsString("DB::table('document_filters')->whereIn('id', \$filters)->delete();", $cleanup);

        $reads = '/(?<![\w$])Document::|\\\\Models\\\\Document\b|[\'"]documents[\'"]|\b(?:from|join|FROM|JOIN)\s+`?documents\b|DocumentAccess|listedFor\(|visibleTo\(|AuditLog|AuditEvent|audit_events/';
        foreach (['Document::query()->count()', '\App\Models\Document::whereKey(1)->exists()', "DB::table('documents')->count()", 'app(AuditLog::class)->record($event)', "DB::table('audit_events')->insert([])"] as $canary) {
            $this->assertMatchesRegularExpression($reads, $canary, "The rule must catch $canary.");
        }
        foreach (['DocumentListCriteria::problems($filter->criteria, $user)', 'use App\Models\DocumentFilter;', 'use App\Documents\DocumentFilterLibrary;'] as $other) {
            $this->assertDoesNotMatchRegularExpression($reads, $other, "No document and no audit: $other");
        }
        foreach (['Documents/DocumentFilterLibrary.php', 'Http/Controllers/Api/DocumentFilterController.php'] as $file) {
            $this->assertDoesNotMatchRegularExpression($reads, $strip((string) file_get_contents(app_path($file))), "$file reads no document and writes no audit (milestone 26, decision 7, P-28).");
        }
        foreach ([...$this->files('app', 'php'), ...$this->files('database', 'php'), ...$this->files('routes', 'php')] as $file) {
            $this->assertDoesNotMatchRegularExpression('/SavedSearch|saved_filters/', (string) file_get_contents($file), basename($file).': no SavedSearch* names and no table saved_filters (P-28).');
        }
    }

    public function test_p18_extraction_audit_events_never_carry_text(): void
    {
        $processor = (string) file_get_contents(app_path('Extraction/FileTextProcessor.php'));

        preg_match_all('/recordSystem\((.*?)\]\);/s', $processor, $calls);
        $this->assertCount(2, $calls[1]);
        foreach ($calls[1] as $call) {
            $call = str_replace('strlen($content)', 'BYTES', $call);
            $this->assertDoesNotMatchRegularExpression("/'(content|text|snippet)'\\s*=>|\\\$content\\b(?!\\s*===)/", $call);
        }
        $this->assertStringNotContainsString('AuditLog', (string) file_get_contents(app_path('Http/Controllers/Api/SearchController.php')), 'Searching is not audited.');
    }

    public function test_p18_search_uses_the_same_visibility_scope_as_documents(): void
    {
        $search = (string) file_get_contents(app_path('Search/DocumentSearch.php'));

        $this->assertStringContainsString('$this->access->listedFor(Document::query(), $user)', $search);
        $this->assertDoesNotMatchRegularExpression('/created_by|approval_step_approvers|isAdmin/', $search, 'Visibility conditions are not copied into the search.');
    }

    public function test_p18_search_has_no_ai_vectors_or_ocr_alternatives(): void
    {
        $forbidden = '/(Vector|Embedding|Semantic|Ai[A-Z]|OpenAi|Llm|Stemm|Lemma|Fuzzy|SavedSearch|Watch|Tag|Preview|Language[A-Z]?Detect)/';

        foreach ([...$this->files('app', 'php'), ...$this->files('database/migrations', 'php'), ...$this->files('routes', 'php')] as $file) {
            $this->assertDoesNotMatchRegularExpression($forbidden, basename($file), "$file is out of scope for milestone 5");
        }
        foreach ($this->routes('api', true) as $route) {
            $this->assertDoesNotMatchRegularExpression('/(text$|content|saved|vector|ai\b)/i', $route->uri(), $route->uri().' is out of scope for milestone 5');
        }
    }

    public function test_p18_new_endpoints_are_protected_and_throttled_on_the_server(): void
    {
        $routes = $this->routes('api', true);

        $this->assertContains('auth:sanctum', $routes['GET|HEAD api/search']->gatherMiddleware());
        $this->assertContains('throttle:search', $routes['GET|HEAD api/search']->gatherMiddleware());
        foreach (['GET|HEAD api/admin/indexing', 'POST api/admin/indexing/retry-failed', 'POST api/admin/indexing/requeue-stuck', 'POST api/documents/{document}/files/{file}/reindex'] as $key) {
            $this->assertContains('admin', $routes[$key]->gatherMiddleware(), $key);
            $this->assertContains('throttle:indexing', $routes[$key]->gatherMiddleware(), $key);
        }
        $this->assertContains('auth:sanctum', $routes['GET|HEAD api/documents/{document}/files']->gatherMiddleware());
    }

    public function test_p19_source_files_are_deleted_only_by_the_mover_and_only_after_verification(): void
    {
        foreach ($this->files('app', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $name = basename($file);
            if (! in_array($name, ['LocalInboxFilesystem.php', 'ToolExtractor.php', 'PackageTextExtractor.php'], true)) {
                $this->assertDoesNotMatchRegularExpression('/\bunlink\s*\(/', $code, "$name must not delete files directly (P-19; the extractors remove only their own scratch files).");
            }
            if (str_contains($file, '/Inbox/') && $name !== 'InboxMover.php') {
                $this->assertStringNotContainsString('->delete(', $code, "$name must not delete files of the watched folder (P-19).");
            }
        }

        $mover = (string) file_get_contents(app_path('Inbox/InboxMover.php'));
        $this->assertLessThan(strrpos($mover, '$this->files->delete($source)'), strpos($mover, '$this->files->sha256($source)'), 'The source is deleted only after size and SHA-256 of the copy match (P-19).');
        $this->assertStringContainsString("fopen(\$to, 'xb')", (string) file_get_contents(app_path('Inbox/LocalInboxFilesystem.php')), 'A copy never overwrites an existing file.');
    }

    public function test_p19_take_over_and_filing_reuse_the_shared_document_services(): void
    {
        $importer = (string) file_get_contents(app_path('Inbox/InboxImporter.php'));
        $this->assertStringContainsString('FileInspector', $importer);
        $this->assertStringContainsString('->attachments->store(', $importer);
        $this->assertStringContainsString('FileInspector::class', (string) file_get_contents(app_path('Http/Requests/Api/UploadDocumentFileRequest.php')));
        $this->assertStringContainsString('->attachments->store(', (string) file_get_contents(app_path('Http/Controllers/Api/DocumentFileController.php')));
        $this->assertStringContainsString('->creator->create(', (string) file_get_contents(app_path('Http/Controllers/Api/DocumentController.php')));
        $this->assertStringContainsString('->creator->create(', (string) file_get_contents(app_path('Http/Controllers/Api/InboxController.php')));
        $this->assertSame(StoreDocumentRequest::class, get_parent_class(new ConvertInboxItemRequest), 'Filing uses exactly the validation of POST /api/documents.');

        foreach ($this->files('app', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $name = basename($file);
            if ($name !== 'DocumentCreator.php') {
                $this->assertDoesNotMatchRegularExpression('/Document::(create|forceCreate|insert)\(|new Document\b/', $code, "$name must create documents through DocumentCreator (P-19).");
            }
            if ($name !== 'AttachmentStore.php') {
                $this->assertDoesNotMatchRegularExpression('/files\(\)->(create|forceCreate)\(|DocumentFile::(create|forceCreate)\(/', $code, "$name must create attachments through AttachmentStore (P-19).");
                $this->assertStringNotContainsString('->storage->put(', $code, "$name must store files through AttachmentStore (P-19).");
            }
        }
    }

    public function test_p19_inbox_never_follows_links_and_takes_paths_only_from_configuration(): void
    {
        $filesystem = (string) file_get_contents(app_path('Inbox/LocalInboxFilesystem.php'));
        $this->assertStringContainsString('lstat(', $filesystem);
        $this->assertDoesNotMatchRegularExpression('/\b(is_file|file_exists|is_link|filesize|filemtime)\s*\(/', $filesystem, 'Type and size come from lstat, links are never followed.');

        $scanner = (string) file_get_contents(app_path('Inbox/InboxScanner.php'));
        $this->assertStringContainsString("\$entry['type'] !== 'file'", $scanner);
        $this->assertStringContainsString('realPath(', $scanner);

        foreach ($this->files('app/Inbox', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\$request|request\(\)|Request\b/', $code, basename($file).' must take paths only from the configuration (P-19).');
            $this->assertDoesNotMatchRegularExpression('/\b(shell_exec|exec|passthru|system|proc_open|popen)\s*\(|Process\b/', $code, basename($file).' must not run external programs (P-19).');
        }

        $this->assertDoesNotMatchRegularExpression("/'(archive_path|source_name|storage_key|path)'\s*=>/", (string) file_get_contents(app_path('Http/Resources/InboxItemResource.php')));
        foreach (['Inbox/InboxImporter.php', 'Http/Controllers/Api/InboxController.php', ...array_map(fn (string $file) => substr($file, strlen(app_path()) + 1), $this->files('app/MailImport', 'php'))] as $source) {
            preg_match_all('/recordInbox\((.*?)\);/s', (string) file_get_contents(app_path($source)), $calls);
            foreach ($calls[1] as $call) {
                $this->assertDoesNotMatchRegularExpression('/path|source_name|storage_key|content/', $call, "$source: audit of incoming items never carries paths or contents (P-19).");
            }
        }
    }

    public function test_p19_user_content_is_never_rendered_as_html(): void
    {
        foreach ($this->files('resources/views', 'php') as $file) {
            $this->assertStringNotContainsString('x-html', (string) file_get_contents($file), basename($file).' must render user content as text (P-19).');
        }
    }

    public function test_p19_inbox_endpoints_are_protected_and_throttled_on_the_server(): void
    {
        $routes = $this->routes('api', true);

        foreach (['GET|HEAD api/admin/inbox/status', 'POST api/admin/inbox/scan'] as $key) {
            $this->assertContains('admin', $routes[$key]->gatherMiddleware(), $key);
            $this->assertContains('throttle:inbox-admin', $routes[$key]->gatherMiddleware(), $key);
        }
        foreach ($routes as $key => $route) {
            if (str_starts_with($route->uri(), 'api/inbox')) {
                $this->assertContains('auth:sanctum', $route->gatherMiddleware(), $key);
                $this->assertContains(str_ends_with($route->uri(), '/thumbnail') ? 'throttle:thumbnails' : 'throttle:app', $route->gatherMiddleware(), $key);
                $this->assertNotContains('DELETE', $route->methods(), 'Deleting files belongs to retention (out of scope).');
            }
        }
        $this->assertContains('admin', $this->routes('', false)['GET|HEAD inbox/import']->gatherMiddleware());
        $this->assertMatchesRegularExpression("/Route::bind\\('inboxItem',.*?visibleTo/s", (string) file_get_contents(app_path('Providers/AppServiceProvider.php')));
    }

    public function test_p19_milestone_6_has_no_recursion_mail_archives_or_classification(): void
    {
        $forbidden = '/(Zip|Recursive|Inotify|FileWatch|Detect|Ocr[A-Z]Metadata|Retention|Shred|Purge)/';

        foreach ([...$this->files('app', 'php'), ...$this->files('database/migrations', 'php'), ...$this->files('routes', 'php')] as $file) {
            $this->assertDoesNotMatchRegularExpression($forbidden, basename($file), "$file is out of scope for milestone 6");
        }
        $this->assertDoesNotMatchRegularExpression('/RecursiveDirectoryIterator|ZipArchive|inotify_/', implode('', array_map('file_get_contents', $this->files('app/Inbox', 'php'))));
        $this->assertSame(['bulk' => false], ['bulk' => collect($this->routes('api', true))->keys()->contains(fn (string $key) => str_contains($key, 'bulk'))]);
    }

    /**
     * Milestone 30 (T9, T18, H1): the import from email shares only the end of the take-over with the watched folder.
     * Its files never name the mover, the file system, the archive names or the paths of the folder and never copy
     * the checks or the storage of a file; the recovery, the take-over by fingerprint, resume and the manual retry of
     * the folder leave items from email alone.
     */
    public function test_p19_the_import_from_email_shares_only_the_end_of_the_take_over(): void
    {
        foreach ($this->files('app/MailImport', 'php') as $file) {
            $code = (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents($file));
            foreach (['InboxMover', 'InboxFilesystem', 'ArchiveNamer', 'InboxConfig', 'InboxScanner', 'processedPath', 'inboxPath', 'rejectedPath', '->inspect(', '->store(', 'AttachmentStore', 'storage->put('] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $code, basename($file)." must take items over only through InboxImporter::intake() and markFailed() (T9): $forbidden");
            }
        }
        $fetch = (string) file_get_contents(app_path('MailImport/MailboxFetch.php'));
        $this->assertStringContainsString('$this->importer->intake($item, $path, $bytes, [\'mail_account_id\' => $this->account->id])', $fetch);
        $this->assertStringContainsString('$this->importer->markFailed($item, $error, [\'mail_account_id\' => $this->account->id]);', $fetch);

        $scanner = (string) file_get_contents(app_path('Inbox/InboxScanner.php'));
        $recover = substr($scanner, (int) strpos($scanner, 'private function recover('), 400);
        $this->assertStringContainsString("->where('source_kind', InboxItem::SOURCE_FOLDER)", $recover, 'The recovery of the folder never resumes an item from email (H1).');
        $importer = (string) file_get_contents(app_path('Inbox/InboxImporter.php'));
        $takeOver = substr($importer, (int) strpos($importer, 'public function takeOver('), 500);
        $this->assertStringContainsString("->where('source_kind', InboxItem::SOURCE_FOLDER)", $takeOver, 'The fingerprint of a file is looked for only among items of the folder.');
        $resume = substr($importer, (int) strpos($importer, 'public function resume('), 300);
        $this->assertStringContainsString('if ($item->source_kind !== InboxItem::SOURCE_FOLDER) {', $resume, 'resume() refuses an item from email.');
        $this->assertStringContainsString('&& $item->source_kind === InboxItem::SOURCE_FOLDER)', (string) file_get_contents(app_path('Jobs/RetryInboxItem.php')));
        $this->assertStringContainsString('abort_if($locked->source_kind !== InboxItem::SOURCE_FOLDER, 409', (string) file_get_contents(app_path('Http/Controllers/Api/InboxController.php')));
    }

    public function test_p17_four_eyes_rule_is_an_admin_setting_applied_on_the_server(): void
    {
        $routes = $this->routes('api', true);
        foreach (['GET|HEAD api/admin/settings', 'PUT api/admin/settings'] as $key) {
            $this->assertContains('admin', $routes[$key]->gatherMiddleware(), $key);
            $this->assertContains('throttle:admin', $routes[$key]->gatherMiddleware(), $key);
        }
        $this->assertContains('admin', $this->routes('', false)['GET|HEAD settings']->gatherMiddleware());

        $service = (string) file_get_contents(app_path('Approvals/ApprovalService.php'));
        $this->assertSame(3, substr_count($service, '$this->settings->fourEyes()'), 'Submission, decision and adding an approver all honour the setting.');
        $this->assertStringContainsString('fourEyes()', (string) file_get_contents(app_path('Http/Resources/ApprovalResource.php')));
        $this->assertSame([AppSettings::FOUR_EYES => true, AppSettings::THEME => 'teal', AppSettings::OUR_COMPANY => [], AppSettings::DEFAULT_LOCALE => null], app(AppSettings::class)->all(), 'The four-eyes rule is on unless an admin switches it off; the theme is Tyrkys; Naše firma is empty (milestone 19); the default language follows the installation (milestone 21).');
    }

    public function test_p20_classification_never_calls_the_network(): void
    {
        $sources = [...$this->files('app/Classification', 'php'), app_path('Extraction/InboxTextProcessor.php'), app_path('Extraction/StoredFileExtraction.php'), app_path('Http/Controllers/Api/ClassificationTestController.php'), app_path('Http/Controllers/Api/InboxSuggestionController.php'), app_path('Jobs/ClassifyInboxItem.php'), app_path('Jobs/RecomputeSuggestions.php'), app_path('Jobs/ExtractInboxItemText.php')];

        foreach ($sources as $file) {
            $code = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/Facades\\\\Http\b|Http::|Guzzle|curl_|fsockopen|stream_socket|socket_create|gethostbyname|dns_get_record|file_get_contents\s*\(\s*[\'"]https?:|SoapClient|openai|anthropic|llm/i', $code, basename($file).' must not call the network (P-20).');
        }
    }

    public function test_p20_suggestions_go_through_the_provider_interface_and_never_create_documents(): void
    {
        $this->assertContains(SuggestionProvider::class, (array) class_implements(RulesSuggestionProvider::class));
        $this->assertContains(SuggestionProvider::class, (array) class_implements(ExternalSuggestionProvider::class));
        $this->assertSame([RulesSuggestionProvider::class, ExternalSuggestionProvider::class], config('contexico.classification.providers'), 'Rules first, then suggestions of modules (milestone 9).');
        $this->assertInstanceOf(SuggestionService::class, app(SuggestionService::class));

        foreach ([...$this->files('app/Classification', 'php'), app_path('Jobs/ClassifyInboxItem.php'), app_path('Jobs/RecomputeSuggestions.php')] as $file) {
            $this->assertDoesNotMatchRegularExpression('/DocumentCreator|AttachmentStore|Document::|DocumentFile::/', (string) file_get_contents($file), basename($file).' must never create a document (P-20).');
        }
        $this->assertStringContainsString('$locked->assigned_to === null', (string) file_get_contents(app_path('Classification/InboxClassifier.php')), 'An automatic assignment only for unassigned items.');
    }

    public function test_p20_text_preview_leaves_the_server_only_through_the_test_tool(): void
    {
        foreach ($this->files('app', 'php') as $file) {
            if (basename($file) === 'ClassificationTestController.php') {
                continue;
            }
            $this->assertStringNotContainsString('text_preview', (string) file_get_contents($file), basename($file).' must not expose extracted text (P-20).');
        }
        $this->assertStringNotContainsString('->content', (string) file_get_contents(app_path('Http/Controllers/Api/ClassificationTestController.php')));
        $this->assertStringNotContainsString('Log::', (string) file_get_contents(app_path('Http/Controllers/Api/ClassificationTestController.php')), 'Sample text is never logged.');
        $this->assertStringNotContainsString('AuditLog', (string) file_get_contents(app_path('Http/Controllers/Api/ClassificationTestController.php')), 'Sample text is never audited.');
    }

    public function test_p20_user_regular_expressions_run_only_through_safe_regex(): void
    {
        foreach ([...$this->files('app/Classification', 'php'), ...$this->files('app/Http/Requests', 'php')] as $file) {
            if (basename($file) === 'SafeRegex.php') {
                continue;
            }
            $code = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/preg_\w+\([^;]*->(value|pattern)\b/', $code, basename($file).' must evaluate user expressions through SafeRegex (P-20).');
        }
        $safe = (string) file_get_contents(app_path('Classification/SafeRegex.php'));
        $this->assertStringContainsString("ini_set('pcre.jit', '0')", $safe);
        $this->assertStringContainsString("ini_set('pcre.backtrack_limit'", $safe);
    }

    public function test_p20_classification_endpoints_are_admin_only_except_reading_suggestions(): void
    {
        $routes = $this->routes('api', true);

        foreach ($routes as $key => $route) {
            if (str_contains($route->uri(), 'classification') || str_ends_with($route->uri(), '/extraction-rules')) {
                $this->assertContains('admin', $route->gatherMiddleware(), $key);
            }
        }
        $this->assertContains('throttle:classification-test', $routes['POST api/classification/test']->gatherMiddleware());
        foreach (['GET|HEAD api/inbox/{inboxItem}/suggestion', 'GET|HEAD api/inbox/{inboxItem}/field-suggestions', 'POST api/inbox/{inboxItem}/reclassify'] as $key) {
            $this->assertNotContains('admin', $routes[$key]->gatherMiddleware(), "$key resolves the item through its visibility first (404) and then the policy (403).");
        }
        $this->assertContains('admin', $this->routes('', false)['GET|HEAD classification-rules']->gatherMiddleware());
    }

    public function test_p20_milestone_7_has_no_machine_learning_barcodes_or_rule_sharing(): void
    {
        $forbidden = '/(Learn|Train|Neural|Model[A-Z]?Score|Confidence|Barcode|Qr[A-Z]|Isdoc|RuleImport|RuleExport|Fuzzy|Ai[A-Z]|OpenAi|Llm)/';

        foreach ([...$this->files('app', 'php'), ...$this->files('database/migrations', 'php'), ...$this->files('routes', 'php')] as $file) {
            $this->assertDoesNotMatchRegularExpression($forbidden, basename($file), "$file is out of scope for milestone 7");
        }
        foreach ($this->routes('api', true) as $route) {
            $this->assertDoesNotMatchRegularExpression('/(import|export|confidence|barcode|qr)/i', str_replace('inbox', '', $route->uri()), $route->uri());
        }
    }

    public function test_p11_ui_texts_of_milestone_2_come_from_translation_files_in_every_locale(): void
    {
        $reference = Arr::dot(self::translations(self::REFERENCE_LOCALE, 'dms.php'));
        $this->assertNotEmpty($reference);
        foreach (self::FORMATS as $format) {
            $this->assertArrayHasKey("locale.format.$format", $reference, "Locales::format() reads dms.locale.format.$format (milestone 21).");
        }

        foreach (self::configuredLocales() as $code) {
            $translations = Arr::dot(self::translations($code, 'dms.php'));
            $this->assertSame(array_keys($reference), array_keys($translations), "lang/$code/dms.php must have the keys of lang/cs/dms.php in the same order (P-12).");
            $this->assertSame([], self::placeholderDifferences($reference, $translations), "lang/$code/dms.php must use the placeholders of lang/cs/dms.php (P-12).");

            foreach (self::FORMATS as $format) {
                $this->assertIsString($translations["locale.format.$format"]);
                $this->assertNotSame('', $translations["locale.format.$format"], "dms.locale.format.$format of $code");
            }
            $this->assertNotSame(Locales::format('decimal', $code), Locales::format('thousands', $code), "The decimal and the thousands separator of $code must differ.");
            $date = Locales::date('2026-10-15', $code);
            foreach (['2026', '10', '15'] as $part) {
                $this->assertStringContainsString($part, $date, "The date pattern of $code must show the day, the month and the year.");
            }
        }
    }

    public function test_p12_validation_and_dms_translations_have_the_same_keys_in_every_locale(): void
    {
        $folders = array_values(array_diff(array_map('basename', glob(lang_path('*'), GLOB_ONLYDIR) ?: []), ['vendor']));
        sort($folders);
        $this->assertSame($folders, self::configuredLocales(), 'Every folder of lang is a language of config/contexico.php and the other way round, so no translation escapes the parity (milestone 21).');

        $files = self::langFiles(self::REFERENCE_LOCALE);
        $this->assertContains('validation.php', $files);
        $reference = self::translations(self::REFERENCE_LOCALE, 'validation.php')['attributes'] ?? null;
        $this->assertIsArray($reference);
        $this->assertNotEmpty($reference);

        foreach (self::configuredLocales() as $code) {
            $this->assertSame($files, self::langFiles($code), "lang/$code must have the files of lang/cs (P-12).");
            $attributes = self::translations($code, 'validation.php')['attributes'] ?? null;
            $this->assertIsArray($attributes, "lang/$code/validation.php must name the fields in attributes (P-12).");
            $this->assertSame(array_keys($reference), array_keys($attributes), "validation.attributes of $code must have the keys of cs in the same order (P-12).");
            $this->assertSame([], self::placeholderDifferences(Arr::dot($reference), Arr::dot($attributes)), "validation.attributes of $code must use the placeholders of cs (P-12).");
        }
    }

    public function test_p12_czech_validation_file_covers_every_rule_used_by_form_requests(): void
    {
        $messages = require base_path('lang/cs/validation.php');
        $ignored = ['nullable', 'sometimes', 'bail', 'filled'];

        $requests = [
            'LoginRequest' => new LoginRequest,
            'SetupRequest' => new SetupRequest,
            'ActiveFilterRequest' => new ActiveFilterRequest,
            'DepartmentRequest' => new DepartmentRequest,
            'DocumentTypeRequest' => new DocumentTypeRequest,
            'ShowDocumentTypeRequest' => new ShowDocumentTypeRequest,
            'ListDocumentsRequest' => new ListDocumentsRequest,
            'StoreDocumentRequest' => new StoreDocumentRequest,
            'StoreRelatedDocumentRequest' => new StoreRelatedDocumentRequest,
            'HintCandidateRequest' => new HintCandidateRequest,
            'ProposeRememberedNameRequest' => new ProposeRememberedNameRequest,
            'StoreRememberedNameRequest' => new StoreRememberedNameRequest,
            'UpdateDocumentRequest' => new UpdateDocumentRequest,
            'UploadDocumentFileRequest' => new UploadDocumentFileRequest,
            'WorkflowRequest' => new WorkflowRequest,
            'ApproveStepRequest' => new ApproveStepRequest,
            'RejectStepRequest' => new RejectStepRequest,
            'AddApproverRequest' => new AddApproverRequest,
            'ListPendingApprovalsRequest' => new ListPendingApprovalsRequest,
            'SearchRequest' => new SearchRequest,
            'ListInboxRequest' => new ListInboxRequest,
            'AssignInboxItemRequest' => new AssignInboxItemRequest,
            'ConvertInboxItemRequest' => new ConvertInboxItemRequest,
            'ClassificationRuleRequest' => new ClassificationRuleRequest,
            'ReorderClassificationRulesRequest' => new ReorderClassificationRulesRequest,
            'FieldExtractionRulesRequest' => new FieldExtractionRulesRequest,
            'ClassificationTestRequest' => new ClassificationTestRequest,
            'FieldSuggestionsRequest' => new FieldSuggestionsRequest,
            'UpdateSettingsRequest' => new UpdateSettingsRequest,
            'StoreUserRequest' => new StoreUserRequest,
            'UpdateUserRequest' => new UpdateUserRequest,
            'ListUsersRequest' => new ListUsersRequest,
            'RoleRequest' => new RoleRequest,
            'DocumentGroupRequest' => new DocumentGroupRequest,
            'ReorderDocumentGroupsRequest' => new ReorderDocumentGroupsRequest,
            'DocumentFilterRequest' => new DocumentFilterRequest,
            'DocumentBatchRequest' => new DocumentBatchRequest,
            'DocumentBatchItemsRequest' => new DocumentBatchItemsRequest,
            'DocumentBatchSettingsRequest' => new DocumentBatchSettingsRequest,
            'DocumentBatchUndoRequest' => new DocumentBatchUndoRequest,
            'ReorderDocumentFiltersRequest' => new ReorderDocumentFiltersRequest,
            'ChangePasswordRequest' => new ChangePasswordRequest,
            'UpdateLocaleRequest' => new UpdateLocaleRequest,
            'AuditListRequest' => new AuditListRequest,
            'MailAccountRequest' => new MailAccountRequest,
            'MailAccountTestRequest' => new MailAccountTestRequest,
            'ClientSearchRequest' => new ClientSearchRequest,
            'StoreClientDocumentRequest' => new StoreClientDocumentRequest,
            'UpdateClientDocumentRequest' => new UpdateClientDocumentRequest,
            'UploadClientFileRequest' => new UploadClientFileRequest,
        ];

        $this->assertCount(count($requests), $this->files('app/Http/Requests', 'php'), 'A new FormRequest must be added to this test (P-12).');

        $metadataFields = collect(FieldType::cases())->map(fn (FieldType $type) => new DocumentTypeField(['key' => $type->value, 'name' => $type->value, 'data_type' => $type, 'required' => true, 'options' => ['a']]));
        $ruleSets = [
            ...array_map(fn (FormRequest $request) => $request->rules(), $requests),
            'MetadataSchema' => (new MetadataSchema($metadataFields))->rules(),
            'DocumentListCriteria' => DocumentListCriteria::rules(true),
            'DocumentListCriteria (not admin)' => DocumentListCriteria::rules(false),
        ];

        foreach ($ruleSets as $label => $ruleSet) {
            foreach ($ruleSet as $rules) {
                foreach ((array) $rules as $rule) {
                    $name = match (true) {
                        $rule instanceof RequiredIf => 'required',
                        is_object($rule) => lcfirst((new \ReflectionClass($rule))->getShortName()),
                        default => strtolower(explode(':', (string) $rule)[0]),
                    };
                    if (in_array($name, $ignored, true)) {
                        continue;
                    }
                    $this->assertArrayHasKey($name, $messages, "lang/cs/validation.php lacks a translation for rule '$name' used in $label");
                }
            }
        }
    }

    public function test_p12_views_and_placeholder_config_contain_no_hardcoded_czech_text(): void
    {
        $sources = [...$this->files('resources/views', 'php'), base_path('config/contexico.php')];

        foreach ($sources as $file) {
            $code = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($file));
            $this->assertDoesNotMatchRegularExpression('/[áčďéěíňóřšťúůýž]/iu', $code, basename($file).' contains hardcoded Czech text; use lang files (P-12).');
        }
    }

    public function test_p12_layout_language_attribute_follows_the_locale(): void
    {
        $layout = (string) file_get_contents(resource_path('views/layouts/base.blade.php'));

        $this->assertStringNotContainsString('lang="cs"', $layout);
        $this->assertStringContainsString('app()->getLocale()', $layout);
    }

    public function test_p12_every_configured_language_has_its_folder_and_its_own_name(): void
    {
        $this->assertNotSame([], Locales::codes());

        foreach (Locales::codes() as $code) {
            $this->assertMatchesRegularExpression('/^[a-z]{2}$/', $code, 'Two-letter codes only (milestone 21).');
            $this->assertDirectoryExists(lang_path($code), "lang/$code is missing for a language of config/contexico.php.");
            $this->assertTrue(trans()->hasForLocale('dms.locale.self_name', $code), "dms.locale.self_name is missing in lang/$code, Locales::name() would show the name of the fallback language.");
        }
    }

    public function test_p12_the_language_is_set_by_one_middleware_right_after_the_authentication(): void
    {
        $kernel = app(HttpKernel::class);
        $this->assertInstanceOf(Kernel::class, $kernel);
        $groups = app('router')->getMiddlewareGroups();

        foreach (['web', 'api'] as $group) {
            $this->assertContains(SetRequestLocale::class, $groups[$group], "SetRequestLocale must run in the $group group.");
        }
        $priority = $kernel->getMiddlewarePriority();
        $authentication = array_search(AuthenticatesRequests::class, $priority, true);
        $this->assertIsInt($authentication);
        $this->assertSame($authentication + 1, array_search(SetRequestLocale::class, $priority, true), 'A token has its language before the account check, the limits and the model bindings.');
        $this->assertTrue((new EncryptCookies(app('encrypter')))->isDisabled(Locales::COOKIE), 'The cookie is written by the browser and must not be encrypted.');
    }

    public function test_p12_the_language_of_the_browser_is_never_read(): void
    {
        foreach ($this->files('app', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/accept[-_]language|getPreferredLanguage|getLanguages/i', $code, basename($file).' must not read the language of the browser (milestone 21).');
        }

        foreach ([...$this->files('resources/views', 'php'), ...$this->files('public/js', 'js')] as $file) {
            $this->assertStringNotContainsString('navigator.language', (string) file_get_contents($file), basename($file).' must not read the language of the browser (milestone 21).');
        }
    }

    public function test_p12_the_language_cookie_is_written_only_by_the_browser_after_a_choice_or_a_sign_in(): void
    {
        $touching = [];
        $writing = [];
        foreach ([...$this->files('resources/views', 'php'), ...$this->files('public/js', 'js')] as $file) {
            $code = (string) file_get_contents($file);
            $relative = substr($file, strlen(base_path()) + 1);
            if (str_contains($code, 'document.cookie')) {
                $touching[] = $relative;
            }
            if (str_contains($code, 'setLocaleCookie(')) {
                $writing[] = $relative;
            }
        }
        sort($writing);
        $this->assertSame(['resources/views/layouts/base.blade.php'], $touching, 'Only the helpers of window.dms touch document.cookie (milestone 21).');
        $this->assertSame(['resources/views/layouts/app.blade.php', 'resources/views/layouts/base.blade.php', 'resources/views/login.blade.php', 'resources/views/setup.blade.php'], $writing, 'The cookie is written only after a choice in the top bar, on the sign-in page or in the first setup and after a sign-in, never when a page loads (milestone 21).');

        foreach ([...$this->files('app', 'php'), ...$this->files('routes', 'php'), ...$this->files('config', 'php'), base_path('bootstrap/app.php')] as $file) {
            $code = (string) file_get_contents($file);
            $relative = substr($file, strlen(base_path()) + 1);
            if ($relative !== 'app/Settings/Locales.php') {
                $this->assertStringNotContainsString(Locales::COOKIE, $code, "$relative names the language cookie directly; use Locales::COOKIE.");
            }
            preg_match_all('/^.*Locales::COOKIE.*$/m', $code, $uses);
            foreach ($uses[0] as $line) {
                $this->assertMatchesRegularExpression('/->cookie\(Locales::COOKIE\)|encryptCookies\(except: \[Locales::COOKIE\]\)/', $line, "$relative: the server only reads the language cookie, the browser writes it (milestone 21).");
            }
        }
    }

    /**
     * Files allowed to name the configured language of the installation ('app.locale', APP_LOCALE), each with its
     * reason. In the middle of a request config('app.locale') already holds the language of the user (App::setLocale),
     * so the default language of the instance comes from AppSettings::defaultLocale() and the language of the
     * installation from Locales::installLocale() (milestone 21).
     *
     * @var array<string, string>
     */
    private const P12_INSTALL_LOCALE_READERS = [
        'app/Settings/Locales.php' => "installLocale(): the value SetRequestLocale kept in the request first, config('app.locale') only outside a request (CLI, queues).",
    ];

    /**
     * The places that name the configured language of the installation directly: the key 'app.locale' or the variable
     * APP_LOCALE as a whole quoted string, comments left out (PHP comments by the tokenizer, Blade comments in templates).
     *
     * @param  'php'|'template'  $kind
     * @return list<string>
     */
    private static function installLocaleReads(string $source, string $kind): array
    {
        if ($kind === 'template') {
            preg_match_all('/([\'"])(?:app\.locale|APP_LOCALE)\1/', (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source), $matches);

            return $matches[0];
        }
        $found = [];
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && in_array(substr($token[1], 1, -1), ['app.locale', 'APP_LOCALE'], true)) {
                $found[] = $token[1];
            }
        }

        return $found;
    }

    public function test_p12_the_language_of_the_installation_is_read_only_through_locales(): void
    {
        foreach (["config('app.locale')", 'config("app.locale")', "Config::get('app.locale')", "config()->get('app.locale', 'en')", "app('config')->get('app.locale')", "\\Illuminate\\Support\\Facades\\Config::get('app.locale')", "env('APP_LOCALE')"] as $canary) {
            $this->assertNotSame([], self::installLocaleReads("<?php\nclass CanaryController\n{\n    public function index() { return $canary; }\n}\n", 'php'), "The rule must catch a planted read: $canary");
        }
        foreach (["{{ config('app.locale') }}", '@php($code = config("app.locale"))', "<html lang=\"{{ Config::get('app.locale') }}\">"] as $canary) {
            $this->assertNotSame([], self::installLocaleReads($canary, 'template'), "The rule must catch a planted read: $canary");
        }
        foreach (['App::getLocale()', 'app()->getLocale()', "config('app.fallback_locale')", "config('contexico.locales')", "__('Set APP_LOCALE in .env')", '$settings->defaultLocale()', 'Locales::installLocale()'] as $other) {
            $this->assertSame([], self::installLocaleReads("<?php\n$other;\n// config('app.locale') in a comment\n/** env('APP_LOCALE') */\n", 'php'), "Not a read of the language of the installation: $other");
        }
        $this->assertSame([], self::installLocaleReads("{{-- config('app.locale') --}}<html lang=\"{{ str_replace('_', '-', app()->getLocale()) }}\">", 'template'), 'A Blade comment and the language of the request are fine.');

        $sources = [[base_path('bootstrap/app.php'), 'php']];
        foreach ([['app', 'php'], ['routes', 'php'], ['resources/views', 'template']] as [$directory, $kind]) {
            foreach ($this->files($directory, 'php') as $file) {
                $sources[] = [$file, $kind];
            }
        }
        $found = [];
        foreach ($sources as [$file, $kind]) {
            $relative = substr($file, strlen(base_path()) + 1);
            $reads = self::installLocaleReads((string) file_get_contents($file), $kind);
            if ($reads !== []) {
                $found[$relative] = $reads;
                $this->assertArrayHasKey($relative, self::P12_INSTALL_LOCALE_READERS, "$relative reads the language of the installation directly (".implode(', ', array_unique($reads))."); in a request config('app.locale') already holds the language of the user. Use AppSettings::defaultLocale() for the default language of the instance or Locales::installLocale() (milestone 21).");
            }
        }
        $this->assertSame([], array_keys(array_diff_key(self::P12_INSTALL_LOCALE_READERS, $found)), 'These files are in P12_INSTALL_LOCALE_READERS but no longer read the language of the installation: remove them from the list.');
        $this->assertSame(["'app.locale'"], $found['app/Settings/Locales.php'] ?? null, "Locales reads config('app.locale') in one place only.");
        $this->assertMatchesRegularExpression('/function installLocale\b[^{]*\{(?:(?!\n    \}).)*?\?\? self::normalized\(config\(\'app\.locale\'\)\);/s', (string) file_get_contents(app_path('Settings/Locales.php')), "installLocale() falls back to config('app.locale') only after the language kept in the request.");
    }

    /**
     * Places where a template or a script keeps the language in browser storage (localStorage, sessionStorage, Alpine
     * $persist and the helper dmsNav.read / dmsNav.write over localStorage), comments left out: a line that touches the
     * storage and names a language ("lang", "locale"), and in a script that touches the storage any key-like string
     * that names a language, since the key may sit in a variable or be passed to a helper. Templates never touch
     * localStorage or sessionStorage at all (P-9), so a line is enough, unless a template passes dmsNav a key that is
     * not a quoted string: then its key-like strings are checked as in a script.
     *
     * @param  'template'|'script'  $kind
     * @return list<string>
     */
    private static function storedLanguage(string $code, string $kind): array
    {
        $code = (string) preg_replace(['/\{\{--.*?--\}\}/s', '#/\*.*?\*/#s', '#(?<![:\'"\w])//[^\n]*#'], '', $code);
        $storage = '(?:\b(?:localStorage|sessionStorage)\b|\$persist\b|\bdmsNav\.(?:read|write)\b)';
        preg_match_all('/^.*'.$storage.'.*$/m', $code, $lines);
        $found = array_values(array_filter($lines[0], fn (string $line) => preg_match('/lang|locale/i', $line) === 1));
        $scanKeys = $kind === 'script'
            ? preg_match('/'.$storage.'/', $code) === 1
            : preg_match('/\bdmsNav\.(?:read|write)\s*\((?!\s*([\'"])[\w.:\/-]*\1\s*,)/', $code) === 1;
        if ($scanKeys) {
            preg_match_all('/([\'"`])[\w.:\/-]*(?:lang|locale)[\w.:\/-]*\1/i', $code, $keys);
            array_push($found, ...$keys[0]);
        }

        return $found;
    }

    public function test_p12_the_language_is_never_kept_in_browser_storage(): void
    {
        foreach (["localStorage.setItem('contexico.locale', code)", 'sessionStorage.setItem("lang", code)', "window.localStorage['ui-language'] = code", 'localStorage.locale = code', "localStorage.setItem('x', document.documentElement.lang)", "const key = 'contexico_lang';\nlocalStorage.setItem(key, code);", "nav.write('contexico.locale', code);\nfunction write(k, v) { localStorage.setItem(k, v); }", "const KEY = `lang`;\nsessionStorage.setItem(KEY, code);", "dmsNav.write('contexico.locale', code);", "const key = 'contexico.ui.lang';\ndmsNav.write(key, true);"] as $canary) {
            $this->assertNotSame([], self::storedLanguage($canary, 'script'), "The rule must catch a planted language in browser storage: $canary");
        }
        foreach (['<div x-init="localStorage.setItem(\'locale\', code)">', '<div x-data="{ lang: $persist(\'cs\') }">', "<script>sessionStorage.lang = 'en'</script>", '<button @click="dmsNav.write(\'contexico.ui.lang\', \'en\')">', "cards: dmsNav.read('contexico.locale', 'cs'),", "<script>const key = 'contexico.locale.en';</script>\n<button @click=\"dmsNav.write(key, true)\">"] as $canary) {
            $this->assertNotSame([], self::storedLanguage($canary, 'template'), "The rule must catch a planted language in browser storage: $canary");
        }
        foreach (["localStorage.setItem('contexico.nav.collapsed', value ? '1' : '0')", "// the language is never kept in localStorage\nconst value = localStorage.getItem('contexico.nav.documents');", "/* localStorage holds no language */\nconst lang = document.documentElement.lang;", "dms.setLocaleCookie(code); const url = 'https://example.test/lang';"] as $other) {
            $this->assertSame([], self::storedLanguage($other, 'script'), "Not a language in browser storage: $other");
        }
        $this->assertSame([], self::storedLanguage("{{-- localStorage keeps no locale --}}<html lang=\"{{ \$code }}\" data-locale=\"{{ \$code }}\"><p>{{ __('dms.locale.menu') }}</p>", 'template'), 'The language of the page and a translation key are not browser storage.');
        $this->assertSame([], self::storedLanguage("<p>{{ __('dms.locale.menu') }}</p>\n<div x-data=\"{ cards: dmsNav.read('contexico.documents.cards', false) }\" @click=\"dmsNav.write('contexico.documents.cards', cards)\">", 'template'), 'A dmsNav key that names no language is not a language in browser storage.');

        foreach ([['resources/views', 'php', 'template'], ['public/js', 'js', 'script'], ['resources/js', 'js', 'script']] as [$directory, $extension, $kind]) {
            foreach ($this->files($directory, $extension) as $file) {
                $relative = substr($file, strlen(base_path()) + 1);
                if (str_ends_with($relative, '.min.js')) {
                    continue;
                }
                $stored = self::storedLanguage((string) file_get_contents($file), $kind);
                $this->assertSame([], $stored, "$relative keeps the language in browser storage (".implode(', ', array_unique($stored)).'); the language lives in the account (PUT /api/me/locale) and in the cookie written by dms.setLocaleCookie (milestone 21).');
            }
        }
    }

    public function test_p12_currency_translation_files_have_the_same_codes_and_complete_entries(): void
    {
        $reference = self::translations(self::REFERENCE_LOCALE, 'currencies.php');
        $this->assertSame('CZK', array_key_first($reference));

        foreach (self::configuredLocales() as $locale) {
            $translations = self::translations($locale, 'currencies.php');
            $this->assertSame(array_keys($reference), array_keys($translations), "lang/$locale/currencies.php must have the codes of cs in the same order (P-12).");
            $this->assertSame([], self::placeholderDifferences(Arr::dot($reference), Arr::dot($translations)), "lang/$locale/currencies.php must use the placeholders of cs (P-12).");

            foreach ($translations as $code => $entry) {
                $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $code);
                $this->assertIsArray($entry);
                $this->assertSame(['name', 'symbol'], array_keys($entry), "$code must define name and symbol");
                $this->assertNotSame('', $entry['name']);
                $this->assertNotSame('', $entry['symbol']);
            }
        }
    }

    public function test_p4_no_rbac_tables_or_packages(): void
    {
        $composer = (string) file_get_contents(base_path('composer.json'));

        $this->assertStringNotContainsString('spatie/laravel-permission', $composer);
        $this->assertStringNotContainsString('silber/bouncer', $composer);
    }

    public function test_no_debug_statements_left_in_code(): void
    {
        $sources = [...$this->files('app', 'php'), ...$this->files('routes', 'php'), ...$this->files('resources/views', 'php'), ...$this->files('database', 'php')];

        foreach ($sources as $file) {
            $code = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\b(dd|dump|var_dump|print_r|ray|error_log)\s*\(/', $code, "$file contains a debug statement");
            $this->assertStringNotContainsString('console.log', $code, "$file contains console.log");
            $this->assertDoesNotMatchRegularExpression('/\b(TODO|FIXME|XXX)\b/', $code, "$file contains an unresolved TODO");
        }
    }

    public function test_p7_env_example_contains_no_secrets_and_env_is_ignored(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression('/^DB_PASSWORD=$/m', $example);
        $this->assertMatchesRegularExpression('/^ADMIN_PASSWORD=$/m', $example);
        $this->assertMatchesRegularExpression('/^APP_KEY=$/m', $example);
        $this->assertMatchesRegularExpression('/^DB_CONNECTION=mariadb$/m', $example);
        $this->assertMatchesRegularExpression('/^\.env$/m', (string) file_get_contents(base_path('.gitignore')));
    }

    public function test_p12_a_new_installation_is_in_english_unless_another_language_is_chosen(): void
    {
        $this->assertMatchesRegularExpression('/^APP_LOCALE=en$/m', (string) file_get_contents(base_path('.env.example')), 'Manual installation and Docker copy .env.example.');
        $this->assertStringContainsString("env('APP_LOCALE', 'en')", (string) file_get_contents(config_path('app.php')), 'Without APP_LOCALE in .env the installation is in English.');

        $script = (string) file_get_contents(base_path('scripts/install.sh'));
        $this->assertMatchesRegularExpression('/^url=\'\' url_given=\'\' locale=en /m', $script, 'The installation script installs in English without --locale.');
        $this->assertStringContainsString('(APP_LOCALE), default en', $script);
        $this->assertStringContainsString('set_env .env.install APP_LOCALE "$locale"', $script, 'The script writes the chosen language into the new .env.');
    }

    public function test_p7_env_example_has_all_database_variables(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));

        foreach (['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'ADMIN_NAME', 'ADMIN_EMAIL', 'ADMIN_PASSWORD'] as $key) {
            $this->assertMatchesRegularExpression('/^'.$key.'=/m', $example, "$key missing in .env.example");
        }
    }

    public function test_no_hardcoded_secrets_in_tracked_sources(): void
    {
        $sources = [...$this->files('app', 'php'), ...$this->files('config', 'php'), ...$this->files('routes', 'php'), ...$this->files('database', 'php'), ...$this->files('resources', 'php')];
        $env = (string) file_get_contents(base_path('.env'));
        preg_match_all('/^(?:DB_PASSWORD|ADMIN_PASSWORD)=\'?([^\'\r\n]+)\'?$/m', $env, $matches);

        foreach ($sources as $file) {
            foreach ($matches[1] as $secret) {
                $this->assertStringNotContainsString($secret, (string) file_get_contents($file), "$file contains a secret from .env");
            }
        }
    }

    public function test_every_php_file_declares_namespace_or_is_a_script(): void
    {
        foreach ([...$this->files('app', 'php'), ...$this->files('tests', 'php')] as $file) {
            $this->assertStringContainsString('namespace ', (string) file_get_contents($file), "$file has no namespace");
        }
    }

    public function test_readme_and_changelog_exist_and_document_key_steps(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));

        foreach (['composer install', 'php artisan contexico:install', 'php artisan serve', 'docs/administration.md', 'CONTRIBUTING.md'] as $needle) {
            $this->assertStringContainsString($needle, $readme);
        }
        $this->assertStringNotContainsString('ADMIN_PASSWORD', $readme, 'No predefined credentials in the installation guide (milestone 10).');
        $this->assertStringContainsString('/api/login', (string) file_get_contents(base_path('CONTRIBUTING.md')));
        $this->assertFileExists(base_path('CHANGELOG.md'));
    }

    /**
     * P-23: the only files that may select documents directly. Everything else chooses documents for a user
     * through App\Documents\DocumentAccess. A directory entry ends with a slash.
     */
    private const P23_ALLOWED = [
        // The one class that decides which documents a user sees (visibleTo, listedFor, canView, forModule).
        'app/Documents/DocumentAccess.php',
        // Creates a new document; selects nothing.
        'app/Documents/DocumentCreator.php',
        // Re-reads the document the {document} binding already authorized, under a row lock.
        'app/Documents/DocumentUpdater.php',
        // Re-reads the authorized document under a row lock for submit, decide and addApprover.
        'app/Approvals/ApprovalService.php',
        // Re-reads the document of the {document} binding (visibleTo) under a row lock for uploads and removals.
        'app/Http/Controllers/Api/DocumentFileController.php',
        // Locks the document it has just created from the incoming item.
        'app/Http/Controllers/Api/InboxController.php',
        // The list, the menu groups, M26 and M31: the query always starts with DocumentAccess::listedFor().
        'app/Documents/DocumentListCriteria.php',
        // Bulk changes (milestone 31, T4): chooses documents through listedFor() and DocumentListCriteria and locks a
        // document already chosen; the only batch file that reads documents.
        'app/Documents/DocumentBatches.php',
        // Activity: the document events are filtered through DocumentAccess::visibleTo().
        'app/Http/Controllers/Api/AuditController.php',
        // The activity feed is limited by DocumentAccess::visibleTo().
        'app/Audit/AuditFeed.php',
        // Reads the names of the documents whose events the feed already chose.
        'app/Audit/AuditPresenter.php',
        // Links between documents (milestone 18): the matching runs as the system over every document; what a user
        // sees goes through DocumentAccess::visibleTo() (detail) and listedFor() (lists, counts, filters).
        'app/Documents/DocumentLinks.php',
        // Counterparties (milestone 22): the system synchronization reads documents directly, because
        // DocumentAccess::listedFor(…, null) is 1 = 0; what a user sees goes through DocumentAccess::listedFor().
        'app/Documents/Counterparties.php',
        // Search: listedFor() (forModule() for the external API), then reads the chosen ids and joins only the hits.
        'app/Search/DocumentSearch.php',
        // Dates of a document for search (milestone 28, T13): locks the row of the document saved just before, as the
        // system, to rebuild its dates; chooses nothing for a user.
        'app/Search/DocumentDates.php',
        // The {document} route binding through DocumentAccess::visibleTo(): an invisible document answers 404.
        'app/Providers/AppServiceProvider.php',
        // Ke schválení: only the active steps where the user is an approver, a participant who may open the document.
        'app/Http/Controllers/Api/ApprovalController.php',
        // Administrace → Indexace, administrator only: the administrator sees every document.
        'app/Http/Controllers/Api/IndexingController.php',
        // Stuck approvals in Administrace → Uživatelé, administrator only.
        'app/Http/Controllers/Api/StuckApprovalController.php',
        // Stav systému and contexico:doctor, administrator only: the number of documents.
        'app/System/SystemStatus.php',
        // contexico:demo-seed: refuses a non-empty instance and creates the demo documents.
        'app/System/DemoData.php',
        // contexico:index, an administrator command over every document.
        'app/Console/Commands/IndexFiles.php',
        // External API: a client with the scope sees the whole system, roles do not apply (docs/modules.md, forModule).
        'app/Http/Controllers/Ext/DocumentReadController.php',
        // External API: the approval and the file download of any document for the scope (as forModule).
        'app/Http/Controllers/Ext/DocumentExtrasController.php',
        // External API: replays an idempotent create and locks the document the client itself created.
        'app/Http/Controllers/Ext/DocumentWriteController.php',
        // External API: resolves only documents the calling client created.
        'app/Http/Middleware/ResolveClientDocument.php',
        // External API, summary statistics (stats:read, milestone 20): counts and ids over every document through
        // DocumentAccess::forModule(); the module shows them only to the administrator (Reporty).
        'app/ExtApi/Stats/',
        // Reporty (milestone 20), administrator only: names the documents of a report through DocumentAccess::listedFor().
        'app/Reports/ReportNames.php',
        // Schema and data migrations, run by the administrator.
        'database/migrations/',
        // Test, e2e and benchmark data.
        'database/seeders/',
        // Model factories of the tests.
        'database/factories/',
        // Removes only the data of the scenario runs (RUN tag) after the user tests.
        'scripts/scenario-cleanup.php',
        // Search benchmark on the separate test database.
        'scripts/search-benchmark.php',
        // Reports benchmark on the separate test database (milestone 20).
        'scripts/report-benchmark.php',
        // Measurement of the list filters on the separate test database (milestone 23).
        'scripts/filter-benchmark.php',
        // Linking test set (CP-83), an administrator tool: files through the screen's API, verifies and removes only
        // the documents of its own department.
        'scripts/linking-test-set.php',
    ];

    /**
     * Milestone 31 (P-32): the only receivers on which a file of the bulk changes may call a method that writes (see
     * writeReceivers()): the rows of the change and of its items, the queries of their models, the setting of the
     * limit, and DocumentUpdater, the service of the detail that changes a document. A new receiver is added here
     * deliberately (part C: the stop, the undo, the job).
     */
    private const P32_WRITE_RECEIVERS = ['$batch', '$current', '$item', '$this->updater', 'DocumentBatch::query()', 'DocumentBatchItem::query()', "DB::table('settings')"];

    /**
     * Milestone 31 (P-32): the receiver of every call of a method that writes a model, a relation or a table (save,
     * update, forceFill, insert, delete, create and the like) in the PHP source, as the root of its chain: a variable
     * ($item), a property of $this ($this->updater), a static call with its arguments (DocumentBatchItem::query(),
     * DB::table('settings')), the class of a static write (Document::), a new object (new Document) or a call of a
     * function (app(Document::class)). A property on the way belongs to the receiver ($item->document); after a
     * variable a call does too ($batch->items()), unless it writes the same model ($item->forceFill([])->save() is a
     * write on $item). The name of a variable proves nothing, so the receiver is what a rule checks. Comments are
     * ignored.
     *
     * @return list<string>
     */
    private static function writeReceivers(string $source): array
    {
        $writes = ['save', 'savequietly', 'saveorfail', 'update', 'updatequietly', 'updateorfail', 'updateorcreate', 'updateorinsert', 'forcefill', 'fill', 'delete', 'deletequietly', 'deleteorfail', 'forcedelete', 'forcedeletequietly', 'push', 'pushquietly', 'touch', 'touchquietly', 'increment', 'decrement', 'incrementquietly', 'decrementquietly', 'incrementeach', 'decrementeach', 'insert', 'insertorignore', 'insertgetid', 'insertusing', 'upsert', 'create', 'createquietly', 'forcecreate', 'forcecreatequietly', 'firstorcreate', 'createorfirst', 'restore', 'truncate', 'sync', 'syncwithoutdetaching', 'attach', 'detach', 'toggle'];
        $tokens = array_values(array_filter(token_get_all($source), fn (mixed $token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)));
        $kind = function (int $i) use ($tokens): int|string {
            $token = $tokens[$i] ?? '';

            return is_array($token) ? $token[0] : $token;
        };
        $text = function (int $i) use ($tokens): string {
            $token = $tokens[$i] ?? '';

            return is_array($token) ? $token[1] : $token;
        };
        $join = function (int $from, int $to) use ($text): string {
            $joined = '';
            for ($i = $from; $i <= $to; $i++) {
                $piece = $text($i);
                $joined .= ($joined !== '' && preg_match('/[\w$]$/', $joined) === 1 && preg_match('/^[\w$]/', $piece) === 1 ? ' ' : '').$piece;
            }

            return $joined;
        };
        $pairs = [')' => '(', ']' => '[', '}' => '{'];
        $match = function (int $at, int $step) use ($kind, $pairs): int {
            $depth = 0;
            for ($i = $at; $i >= 0 && $i < PHP_INT_MAX; $i += $step) {
                $k = $kind($i);
                if ($k === '') {
                    break;
                }
                $depth += in_array($k, $step < 0 ? array_keys($pairs) : array_values($pairs), true) ? 1 : (in_array($k, $step < 0 ? array_values($pairs) : array_keys($pairs), true) ? -1 : 0);
                if ($depth === 0) {
                    return $i;
                }
            }

            return $at;
        };
        $arrows = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
        $names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC];
        $receivers = [];
        foreach (array_keys($tokens) as $at) {
            if ($kind($at) !== T_STRING || ! in_array(strtolower($text($at)), $writes, true) || $kind($at + 1) !== '(') {
                continue;
            }
            if ($kind($at - 1) === T_DOUBLE_COLON) {
                $receivers[] = $text($at - 2).'::';

                continue;
            }
            if (! in_array($kind($at - 1), $arrows, true)) {
                continue;
            }
            $i = $at - 2;
            $segments = [];
            while (true) {
                $k = $kind($i);
                if (isset($pairs[$k])) {
                    $open = $match($i, -1);
                    if (in_array($kind($open - 1), [T_VARIABLE, ...$names], true) || isset($pairs[$kind($open - 1)])) {
                        $i = $open - 1;

                        continue;
                    }
                    $root = $join($open + 1, $i - 1);
                    break;
                }
                if (in_array($k, $names, true) && in_array($kind($i - 1), $arrows, true)) {
                    array_unshift($segments, [$text($i), $kind($i + 1) === '(']);
                    $i -= 2;

                    continue;
                }
                if (in_array($k, $names, true) && $kind($i - 1) === T_DOUBLE_COLON) {
                    $root = $join($i - 2, $kind($i + 1) === '(' ? $match($i + 1, 1) : $i);
                    break;
                }
                if (in_array($k, $names, true)) {
                    $root = $kind($i - 1) === T_NEW ? 'new '.$text($i) : $join($i, $kind($i + 1) === '(' ? $match($i + 1, 1) : $i);
                    break;
                }
                $root = $text($i);
                break;
            }
            $variable = str_starts_with($root, '$');
            foreach ($segments as [$name, $call]) {
                $root .= ! $call ? '->'.$name : ($variable && ! in_array(strtolower($name), $writes, true) ? '->'.$name.'()' : '');
            }
            $receivers[] = $root;
        }

        return $receivers;
    }

    /**
     * Every direct query on the Document model or the documents table in PHP code, comments left out.
     *
     * @return list<string>
     */
    private static function documentQueries(string $source): array
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($token[1], "\n")) : $token[1]) : $token;
        }
        preg_match_all('/\bDocument\s+as\s+(\w+)\s*[;,}]/', $code, $aliases);
        $models = implode('|', array_map(fn (string $name) => preg_quote($name, '/'), ['Document', ...$aliases[1]]));
        $patterns = [
            '/(?<![\w$])(?:'.$models.')::(?!class\b)\w*/',
            '/\b(?:table|from|join|leftJoin|rightJoin|crossJoin|joinSub|exists|unique)\(\s*[\'"]documents(?:\s+as\s+\w+)?[\'"]/i',
            '/->documents\b|\b(?:with|withCount|withExists|withSum|has|whereHas|orWhereHas|doesntHave|whereDoesntHave|load|loadCount|loadMissing|whereRelation)\(\s*\[?\s*[\'"]documents\b/',
            '/\b(?:from|join|update|into)\s+`?documents\b`?/i',
        ];
        $found = [];
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $code, $matches);
            array_push($found, ...$matches[0]);
        }

        return $found;
    }

    /**
     * Stylesheets, templates and scripts allowed to name a colour outside public/css/tokens.css (P-24), each with its
     * reason.
     *
     * @var array<string, string>
     */
    private const P24_ALLOWED = [];

    private const CSS_NAMED_COLOURS = 'aliceblue antiquewhite aqua aquamarine azure beige bisque black blanchedalmond blue blueviolet brown burlywood cadetblue chartreuse chocolate coral cornflowerblue cornsilk crimson cyan darkblue darkcyan darkgoldenrod darkgray darkgreen darkgrey darkkhaki darkmagenta darkolivegreen darkorange darkorchid darkred darksalmon darkseagreen darkslateblue darkslategray darkslategrey darkturquoise darkviolet deeppink deepskyblue dimgray dimgrey dodgerblue firebrick floralwhite forestgreen fuchsia gainsboro ghostwhite gold goldenrod gray green greenyellow grey honeydew hotpink indianred indigo ivory khaki lavender lavenderblush lawngreen lemonchiffon lightblue lightcoral lightcyan lightgoldenrodyellow lightgray lightgreen lightgrey lightpink lightsalmon lightseagreen lightskyblue lightslategray lightslategrey lightsteelblue lightyellow lime limegreen linen magenta maroon mediumaquamarine mediumblue mediumorchid mediumpurple mediumseagreen mediumslateblue mediumspringgreen mediumturquoise mediumvioletred midnightblue mintcream mistyrose moccasin navajowhite navy oldlace olive olivedrab orange orangered orchid palegoldenrod palegreen paleturquoise palevioletred papayawhip peachpuff peru pink plum powderblue purple rebeccapurple red rosybrown royalblue saddlebrown salmon sandybrown seagreen seashell sienna silver skyblue slateblue slategray slategrey snow springgreen steelblue tan teal thistle tomato turquoise violet wheat white whitesmoke yellow yellowgreen';

    /**
     * Colours written outside the design tokens. CSS: hex, colour functions and named colours in declaration values (not
     * in selectors), %23-encoded hex and colours in SVG data URIs. Scripts: hex, colour functions and named-colour strings,
     * writes to the colour, border, outline and shadow properties of element.style (also cssText, setAttribute and
     * Object.assign). Templates: everything forbidden in scripts anywhere in the template (Alpine directives and
     * <script> blocks included; link targets and entities are not colours), a style attribute (quoted or not, an Alpine
     * :style binding, Blade @style, $attributes->style/merge) or a <style> block that sets or names a colour, and a
     * presentation attribute (fill, stroke, color …) with a colour. The theme is chosen by the administrator, so
     * nothing may follow prefers-color-scheme or offer both colour schemes.
     *
     * @param  'css'|'template'|'script'  $kind
     * @return list<string>
     */
    private static function hardColours(string $code, string $kind): array
    {
        $hex = '(?<![\w&])#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})\b';
        $function = '\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\s*\(';
        $named = '(?<![\w-])(?:'.str_replace(' ', '|', self::CSS_NAMED_COLOURS).')(?![\w-])';
        $scheme = 'prefers-color-scheme|\blight-dark\s*\(|color-scheme\s*:[^;}"\']*\b(?:light\b[^;}"\']*\bdark|dark\b[^;}"\']*\blight)\b';
        $colour = '/'.$hex.'|'.$function.'|'.$named.'/i';
        if ($kind === 'css') {
            $code = (string) preg_replace('#/\*.*?\*/#s', '', $code);
            preg_match_all('/%23[0-9a-fA-F]{3,8}\b|'.$scheme.'/i', $code, $found);
            preg_match_all('/url\(\s*(?:"(data:image\/svg\+xml[^"]*)"|\'(data:image\/svg\+xml[^\']*)\'|(data:image\/svg\+xml[^)]*))\s*\)/i', $code, $images);
            foreach (array_merge($images[1], $images[2], $images[3]) as $image) {
                array_push($found[0], ...self::hardColours(rawurldecode($image), 'template'));
            }
            preg_match_all('/[-\w]+\s*:\s*([^;{}]+)(?=[;}])/', $code, $declarations);
            foreach ($declarations[1] as $value) {
                preg_match_all('/'.$hex.'|'.$function.'/i', $value, $literals);
                preg_match_all('/'.$named.'/i', (string) preg_replace('/url\([^)]*\)|"[^"]*"|\'[^\']*\'/', '', $value), $names);
                array_push($found[0], ...$literals[0], ...$names[0]);
            }

            return $found[0];
        }
        if ($kind === 'script') {
            $property = '[a-z]*color|background|fill|stroke|border[a-z]*|outline[a-z]*|box-?shadow|text-?shadow|css-?text';
            preg_match_all('/'.$hex.'|'.$function.'|[\'"`]\s*'.$named.'\s*[\'"`]|'.$scheme.'|\.style\.(?:'.$property.')\s*=(?!=)|\.style\[\s*[\'"](?:'.$property.')[\'"]\s*\]\s*=(?!=)|\.setProperty\(\s*[\'"](?:'.$property.')[\'"]|\.setAttribute\(\s*[\'"](?:style|fill|stroke|color)[\'"]|Object\.assign\(\s*[\w.$]*\.style\s*,/i', $code, $found);

            return $found[0];
        }
        $code = (string) preg_replace('/\s(?:xlink:)?href\s*=\s*(?:"[^"]*"|\'[^\']*\')|&#x?[0-9a-fA-F]+;/', ' ', $code);
        preg_match_all('/[\s:]style\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>"\']+)|<style\b[^>]*>.*?<\/style>|@style\s*\((?:[^()]|\([^()]*\))*\)|->style\s*\((?:[^()]|\([^()]*\))*\)|[\'"]style[\'"]\s*=>\s*(?:"[^"]*"|\'[^\']*\'|[^,\])]+)/is', $code, $styles);
        preg_match_all('/(?<![\w.-])(?:fill|stroke|stop-color|flood-color|lighting-color|color|bgcolor)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>"\']+)/i', $code, $attributes);
        preg_match_all('/<meta\b[^>]*\bcolor-scheme\b[^>]*\bcontent\s*=\s*["\'][^"\']*\b(?:light\b[^"\']*\bdark|dark\b[^"\']*\blight)\b[^>]*>/i', $code, $schemes);

        return array_values(array_merge(
            self::hardColours($code, 'script'),
            array_filter($styles[0], fn (string $style) => preg_match($colour, $style) === 1
                || preg_match('/(?:^|[\s;"\'`{,(\[])[\'"]?(?:[a-z-]*color|background|fill|stroke)[\'"]?\s*:/i', $style) === 1
                || preg_match('/(?:border(?:-[a-z]+)*|outline|box-shadow|text-shadow|text-decoration|column-rule)\s*:[^;"\'}]*var\(/i', $style) === 1),
            array_filter($attributes[0], fn (string $attribute) => preg_match($colour, $attribute) === 1),
            $schemes[0],
        ));
    }

    public function test_p24_colours_only_from_design_tokens(): void
    {
        foreach (['a{color:#12a79d}', '.x{background:rgba(0,0,0,.4)}', '.y{border-color:hsl(10 50% 50%)}', '.z{box-shadow:0 0 1px #fff}', '.a{color:red}', '.b{background:White}', '.c{border:1px solid rebeccapurple}', '.d{color:oklch(70% .1 200)}', '.e{--x:navy}', '.f{outline:2px solid hwb(0 0% 0%)}', '@media print{.g{color:black}}', '@media (prefers-color-scheme: dark){.h{color:var(--x)}}', '.i{background:url("data:image/svg+xml,%3Csvg%3E%3Cpath fill=\'%236f8189\'/%3E%3C/svg%3E")}', '.j{background-image:url(data:image/svg+xml;utf8,<svg fill="red"></svg>)}', ':root{color-scheme:light dark}', '.k{color:light-dark(var(--a),var(--b))}'] as $canary) {
            $this->assertNotSame([], self::hardColours($canary, 'css'), "The rule must catch a planted colour: $canary");
        }
        foreach (['<p style="color:red">x</p>', "<div style='background: var(--x)'>", '<span style="border-left-color:blue">', '<style>p{color:#000}</style>', '<p style="margin:0;fill:black">', '<b :style="{ color: \'#fff\' }">', '<p style="border:1px solid red">', '<p style="border-left:2px solid var(--color-primary)">', '<b :style="{ backgroundColor: tone }">', '<svg><path fill="#fff"/></svg>', "<rect stroke='black'/>", '<x-icon color="tomato" />', '<script>el.style.color = \'red\'</script>', '<script>ctx.fillStyle = \'#123456\'</script>', '<div x-data="{ tone: \'#ff0000\' }">', '<span x-init="$el.style.background = pick(name)">', '<button @click="$el.style.cssText = css">', '<span @style([\'color: red\' => $error])>', '<span {{ $attributes->merge([\'style\' => \'color:red\']) }}>', '<p :style="`color: ${tone}`">', '<p style=color:red>', '<td bgcolor=red>', '<link rel="stylesheet" href="dark.css" media="(prefers-color-scheme: dark)">', '<meta name="theme-color" content="#0e3b43">', '<meta name="color-scheme" content="light dark">'] as $canary) {
            $this->assertNotSame([], self::hardColours($canary, 'template'), "The rule must catch a planted colour: $canary");
        }
        foreach (['el.style.background = tone', "document.body.style.setProperty('color', tone)", "const shade = 'rgb(0 0 0)'", "matchMedia('(prefers-color-scheme: dark)')", "el.style.boxShadow = '0 0 0 3px #12a79d55'", "el.setAttribute('style', css)", "const palette = ['tomato', 'teal']", "el.style['color'] = tone", 'Object.assign(el.style, {color: tone})', 'el.style.cssText = css'] as $canary) {
            $this->assertNotSame([], self::hardColours($canary, 'script'), "The rule must catch a planted colour: $canary");
        }
        $this->assertSame([], self::hardColours('.a{color:var(--color-text)} /* #ffffff in a comment */', 'css'));
        $this->assertSame([], self::hardColours('.gold,.red-flag,#add-field{margin:0}a:hover{color:transparent;border-color:currentColor;font-family:"Snow Sans",sans-serif;transition:color .2s;background:url(white.png)}@media (max-width:1100px){.x{color:var(--y)}}[data-theme="dark"]{color-scheme:dark}', 'css'), 'Selectors (also an id that looks like hex), keywords, quoted names, file names and one colour scheme per theme are fine.');
        $this->assertSame([], self::hardColours('<a href="#faded" style="margin-top:1rem">x</a>', 'template'), 'An anchor and a style without a colour are fine.');
        $this->assertSame([], self::hardColours('<html data-theme="{{ $theme }}"><svg fill="currentColor" stroke="none"><use href="#add"/></svg><p style="background-image:url(x.png)">&#8203;</p><x-icon color="primary" /><div x-data="{ open: false }" @click="open = !open"><meta name="color-scheme" content="dark">', 'template'), 'A theme name, currentColor, a fragment, an entity, a role name and plain Alpine state are not colours.');
        $this->assertSame([], self::hardColours("document.documentElement.dataset.theme = name; el.classList.toggle('active'); el.style.width = '50%'", 'script'));

        $found = [];
        foreach ([['public/css', 'css', 'css'], ['resources/css', 'css', 'css'], ['resources/views', 'php', 'template'], ['public/js', 'js', 'script'], ['resources/js', 'js', 'script']] as [$directory, $extension, $kind]) {
            foreach ($this->files($directory, $extension) as $file) {
                $relative = substr($file, strlen(base_path()) + 1);
                $colours = $relative === 'public/css/tokens.css' || str_ends_with($relative, '.min.js') ? [] : self::hardColours((string) file_get_contents($file), $kind);
                if ($colours !== []) {
                    $found[$relative] = $colours;
                }
            }
        }
        foreach ($found as $relative => $colours) {
            $this->assertArrayHasKey($relative, self::P24_ALLOWED, "$relative names a colour outside the design tokens (".implode(', ', array_unique($colours)).'); use a variable from public/css/tokens.css (P-24) or add the file to P24_ALLOWED with its reason.');
        }
        $this->assertSame([], array_keys(array_diff_key(self::P24_ALLOWED, $found)), 'These files are in P24_ALLOWED but no longer name a colour: remove them from the list.');
    }

    public function test_p23_documents_for_a_user_are_chosen_only_through_document_access(): void
    {
        $this->assertFalse(method_exists(Document::class, 'scopeVisibleTo'), 'Visibility lives only in DocumentAccess (P-23).');

        foreach ([
            "Document::query()->where('created_by', 1)->get()", "\\App\\Models\\Document::where('id', 1)->first()", 'Document::all()', 'Document::find(1)',
            "DB::table('documents')->get()", 'DB::table("documents as d")->get()', "DB::query()->from('documents')->get()", "ApprovalStep::query()->join('documents as d', 'd.id', '=', 'x')",
            '$department->documents()->get()', '$type->documents', "User::query()->withCount('documents')->get()", "Department::query()->with(['documents'])->get()",
            "DB::select('SELECT * FROM documents')", 'DB::select("select id from `documents` where 1")', "Rule::exists('documents', 'id')",
        ] as $canary) {
            $this->assertNotSame([], self::documentQueries("<?php\nclass CanaryController\n{\n    public function index() { return $canary; }\n}\n"), "The rule must catch a planted query: $canary");
        }
        $this->assertNotSame([], self::documentQueries("<?php\nuse App\\Models\\Document as Record;\nRecord::query()->get();\n"), 'An alias of the model is caught too.');
        foreach (['Document::class', "Storage::disk('documents')", "__('dms.documents.title')", "route('documents.index')", 'DocumentType::query()', '$documentType->documentFiles'] as $other) {
            $this->assertSame([], self::documentQueries("<?php\n$other;\n// Document::query()->get() in a comment\n/** DB::table('documents') */\n"), "Not a query on documents: $other");
        }

        $allowed = self::P23_ALLOWED;
        $found = [];
        foreach (['app', 'routes', 'database', 'scripts', 'config', 'bootstrap'] as $dir) {
            foreach ($this->files($dir, 'php') as $file) {
                $relative = substr($file, strlen(base_path()) + 1);
                if (str_starts_with($relative, 'bootstrap/cache/') || ($queries = self::documentQueries((string) file_get_contents($file))) === []) {
                    continue;
                }
                $found[] = $relative;
                $listed = array_filter($allowed, fn (string $entry) => str_ends_with($entry, '/') ? str_starts_with($relative, $entry) : $entry === $relative);
                $this->assertNotSame([], $listed, "$relative selects documents directly (".implode(', ', array_unique($queries)).'); choose them for a user through DocumentAccess (P-23), or add the file to P23_ALLOWED with its reason.');
            }
        }
        foreach ($allowed as $entry) {
            $this->assertTrue(str_ends_with($entry, '/') ? is_dir(base_path($entry)) : in_array($entry, $found, true), "$entry is in P23_ALLOWED but no longer selects documents: remove it from the list.");
        }

        $this->assertStringContainsString('DocumentAccess::class)->visibleTo(Document::query()', (string) file_get_contents(app_path('Providers/AppServiceProvider.php')), 'The {document} binding answers 404 for an invisible document.');
    }

    public function test_p21_account_secrets_stay_in_their_two_places(): void
    {
        foreach ($this->files('app', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $name = basename($file);

            $this->assertDoesNotMatchRegularExpression('/Log::\w+\([^;]*(password|token)/i', $code, "$name must not log passwords or tokens (P-21).");
            $this->assertDoesNotMatchRegularExpression('/record\w*\([^;]*\[[^;]*[\'"](password|temporary_password|token)[\'"]\s*=>/i', $code, "$name must not audit passwords or tokens (P-21).");

            if (! in_array($name, ['UserAdminController.php', 'UserAccounts.php'], true)) {
                $this->assertStringNotContainsString('temporary_password', $code, "$name: only the creating responses return a temporary password (P-21).");
            }

            if (! in_array($name, ['UserAccounts.php', 'PasswordPolicy.php', 'User.php', 'AuthController.php', 'ChangePasswordRequest.php', 'StoreUserRequest.php', 'LoginRequest.php', 'SetupRequest.php', 'UserAdminController.php', 'ImapEngineClient.php'], true)) {
                $this->assertDoesNotMatchRegularExpression('/[\'"]password[\'"]\s*=>/', $code, "$name must not set or return passwords (P-21).");
            }
        }

        foreach (['UserResource', 'AdminUserResource', 'UserSummaryResource'] as $resource) {
            $this->assertDoesNotMatchRegularExpression("/'(password|remember_token)'/", (string) file_get_contents(app_path("Http/Resources/$resource.php")), "$resource never exposes the hash.");
        }
    }

    public function test_p21_every_signed_in_route_checks_the_account_on_each_request(): void
    {
        foreach ($this->routes('api', true) as $route) {
            if (in_array('auth:sanctum', $route->gatherMiddleware(), true)) {
                $this->assertContains('account', $route->gatherMiddleware(), $route->uri().' must check the account state (P-21).');
            }
        }

        foreach ($this->routes('', false) as $route) {
            if (in_array('auth', $route->gatherMiddleware(), true)) {
                $this->assertContains('account', $route->gatherMiddleware(), $route->uri().' must check the account state (P-21).');
            }
        }

        $this->assertDoesNotMatchRegularExpression('/User::[^;]*->delete\(|->users\(\)->delete|DB::table\(\'users\'\)[^;]*->delete/', implode("\n", array_map(fn (string $file) => (string) file_get_contents($file), $this->files('app', 'php'))), 'Users are never deleted, only deactivated.');
    }

    public function test_p29_fewer_attachment_workers_never_block_the_supervisor(): void
    {
        $supervisor = (string) file_get_contents(app_path('System/ServiceSupervisor.php'));

        $this->assertDoesNotMatchRegularExpression('/->stop\((?!0\))/', $supervisor, 'The supervisor never waits in Process::stop(): a retired worker gets SIGTERM and the pass goes on, switching off waits once for all (P-29).');
        $this->assertMatchesRegularExpression('/private function retire\(.*?\$this->signal\(\$process, SIGTERM\).*?\n    }\n/s', $supervisor, 'A worker no longer needed finishes its attachment (P-29).');
        $this->assertDoesNotMatchRegularExpression('/private function retire\([^\n]*\n(?:(?!\n    }\n).)*(sleep|usleep|->wait\(|->stop\()/s', $supervisor, 'retire() never waits (P-29).');
        $this->assertSame(1, substr_count($supervisor, 'usleep('), 'One shared wait, in stopTogether() (P-29).');
    }

    public function test_p29_only_the_attachment_jobs_and_the_archive_batches_declare_a_queue_and_always_the_attachment_queue(): void
    {
        $declared = [];
        foreach ($this->files('app', 'php') as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match_all('/#\[\s*(?:\\\\?Illuminate\\\\Queue\\\\Attributes\\\\)?Queue\s*\(([^)]*)\)/', $source, $matches) > 0) {
                $declared[substr($file, strlen(base_path()) + 1)] = $matches[1];
            }
        }
        ksort($declared);

        $expected = [];
        foreach ([...Queues::EXTRACTION_JOBS, ...Queues::ARCHIVE_JOBS] as $job) {
            $expected['app/Jobs/'.class_basename($job).'.php'] = ['Queues::EXTRACTION'];
        }
        ksort($expected);

        $this->assertSame(['app/Jobs/ArchiveCheckBatch.php', 'app/Jobs/ExtractFileText.php', 'app/Jobs/ExtractInboxItemText.php', 'app/Jobs/GenerateThumbnail.php'], array_keys($expected));
        $this->assertSame($expected, $declared, 'A job gets its queue only from the Queue attribute of its class, and only the work on attachments and the batches of the archive check leave the default queue (P-29 as changed by milestone 29, T7).');
        $this->assertSame([], array_intersect(Queues::EXTRACTION_JOBS, Queues::ARCHIVE_JOBS), 'A batch of the archive check is no attachment job: it never stamps the start of the attachment queue.');
    }

    public function test_p29_no_place_chooses_the_queue_when_dispatching(): void
    {
        $forbidden = [
            '/->onQueue\(|::onQueue\(/' => 'onQueue()',
            '/allOnQueue\(/' => 'allOnQueue()',
            '/onConnection\(/' => 'onConnection()',
            '/->queue\s*=(?![=>])/' => 'an assignment to ->queue',
            '/(?:public|protected|private)\s+(?:\??[\w\\\\]+\s+)?\$queue\s*=/' => 'a $queue property with a value',
            '/Queue::push\(/' => 'Queue::push()',
            '/Queue::later\(/' => 'Queue::later()',
            '/pushOn\(/' => 'pushOn()',
            '/laterOn\(/' => 'laterOn()',
        ];

        foreach ($this->files('app', 'php') as $file) {
            $source = (string) file_get_contents($file);
            foreach ($forbidden as $pattern => $what) {
                $this->assertDoesNotMatchRegularExpression($pattern, $source, "$file uses $what: the queue comes only from the Queue attribute of the job class, which the dispatcher reads (P-29).");
            }
        }
    }

    public function test_p29_workers_lower_their_priority_in_one_place_and_the_tools_of_attachments_run_lower_with_one_thread(): void
    {
        $niced = array_values(array_map(fn (string $file) => substr($file, strlen(base_path()) + 1), array_filter($this->files('app', 'php'), fn (string $file) => str_contains((string) file_get_contents($file), 'proc_nice('))));
        $this->assertSame(['app/Providers/AppServiceProvider.php'], $niced, 'A worker lowers its priority once, when it starts (WorkerStarting, P-29).');

        foreach (['Extraction/ToolExtractor.php', 'Documents/Thumbnails.php'] as $name) {
            $source = (string) file_get_contents(app_path($name));
            $this->assertSame(1, preg_match_all('/new ToolRunner\(/', $source), "$name creates its runner in one place.");
            $this->assertMatchesRegularExpression("/new ToolRunner\\([^;]*config\\('contexico\\.(extraction|thumbnails)\\.nice'\\)[^;]*config\\('contexico\\.extraction\\.threads'\\)\\)/", $source, "$name runs its tools with lower priority and one OpenMP thread (P-29, P0-2).");
        }
    }

    /**
     * Milestone 29, part B (T17, P-30): the archive check only reads the storages — no Storage::, nothing written,
     * deleted or moved —; a move inside the document storage happens only in the quarantine (and the storage itself),
     * and only the command contexico:archive-check uses the quarantine: no route, controller or job reaches it.
     */
    public function test_p30_the_archive_check_only_reads_and_only_the_command_moves_files_into_the_quarantine(): void
    {
        $storageWrite = '/->(storage|thumbnails|disk)->(put|delete|move|writeStream)\(/';
        $code = fn (string $file) => (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents($file));
        foreach (['System/ArchiveCheck.php', 'System/ArchiveKeys.php', 'System/ArchiveCheckSummary.php', 'Extraction/StuckTexts.php', 'Jobs/ArchiveCheckBatch.php', 'System/ArchiveCheckSettings.php', 'Http/Controllers/Api/ArchiveCheckController.php', 'Documents/MissingThumbnails.php', 'Http/Controllers/Api/IndexingController.php'] as $file) {
            $source = $code(app_path($file));
            $this->assertStringNotContainsString('Storage::', $source, "$file reaches storages only through their interfaces (P-15).");
            $this->assertDoesNotMatchRegularExpression($storageWrite, $source, "$file only reads the storages (P-30).");
            $this->assertStringNotContainsString('ArchiveQuarantine', $source, "$file never moves files (P-30).");
        }
        foreach (['$this->storage->move($key, $target)', '$this->disk->delete($key)', '$this->thumbnails->put($path, $png)'] as $canary) {
            $this->assertMatchesRegularExpression($storageWrite, $canary, "The rule must catch $canary.");
        }

        $movers = [];
        $users = [];
        foreach ([...$this->files('app', 'php'), ...$this->files('routes', 'php')] as $file) {
            $relative = substr($file, strlen(base_path()) + 1);
            $source = $code($file);
            if (preg_match('/(storage|disk)->move\(/i', $source) === 1) {
                $movers[] = $relative;
            }
            if (str_contains($source, 'ArchiveQuarantine')) {
                $users[] = $relative;
            }
        }
        sort($movers);
        sort($users);
        $this->assertSame(['app/Storage/FilesystemDocumentStorage.php', 'app/System/ArchiveQuarantine.php'], $movers, 'Only the quarantine moves files of the document storage (T17).');
        $this->assertSame(['app/Console/Commands/CheckArchive.php', 'app/System/ArchiveQuarantine.php'], $users, 'Only the command uses the quarantine; no route, controller or job (T17).');
        foreach ($this->routes('api', true) + $this->routes('', false) as $key => $route) {
            $this->assertStringNotContainsStringIgnoringCase('quarantine', $key, "$key: the quarantine is never reached from the web.");
        }

        foreach (['Http/Controllers/Api/ArchiveCheckController.php', 'System/ArchiveCheckSummary.php', 'System/ArchiveCheckSettings.php', 'Jobs/ArchiveCheckBatch.php'] as $file) {
            $this->assertDoesNotMatchRegularExpression('/storage_key|archive_path|processedPath|->path\(/', $code(app_path($file)), "$file never answers or audits a storage key or a path (P-19, T17).");
        }
        $dispatchers = [];
        foreach ($this->files('app', 'php') as $file) {
            $source = $code($file);
            $this->assertDoesNotMatchRegularExpression('/Bus::(chain|batch)\(/', $source, "$file: the batches of the archive check are queued one by one (T7).");
            if (str_contains($source, 'ArchiveCheckBatch::dispatch(') || str_contains($source, 'self::dispatch(')) {
                $dispatchers[] = substr($file, strlen(base_path()) + 1);
            }
        }
        $this->assertContains('app/System/ArchiveCheck.php', $dispatchers);
        $this->assertSame(1, substr_count($code(app_path('Jobs/ArchiveCheckBatch.php')), 'self::dispatch('), 'A batch queues at most one successor (T7).');
        $this->assertSame(1, substr_count($code(app_path('System/ArchiveCheck.php')), 'ArchiveCheckBatch::dispatch('), 'Only the first batch of a check in the background is queued from outside a batch (T7).');
    }

    /**
     * Milestone 29, part D (refinement 9, T11, T12): the repairs from the screen release the unique lock of exactly the
     * job they queue right before they queue it, through its own key; nothing clears the locks or the queue wholesale
     * (cache:clear --locks also removes the mutexes of the scheduler).
     */
    public function test_p30_repairs_release_only_the_unique_lock_of_the_job_they_queue(): void
    {
        $code = fn (string $file) => (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents($file));
        $releasing = [];
        foreach ([...$this->files('app', 'php'), ...$this->files('routes', 'php')] as $file) {
            $source = $code($file);
            $relative = substr($file, strlen(base_path()) + 1);
            $this->assertDoesNotMatchRegularExpression('/cache:clear|queue:clear|queue:flush|Cache::(flush|clear)\(|->flushLocks\(/', $source, "$relative never clears the cache, its locks or a queue wholesale.");
            $all = preg_match_all('/forceRelease\(/', $source);
            $exact = preg_match_all('/Cache::lock\(UniqueLock::getKey\(new (self|ExtractFileText|ExtractInboxItemText|GenerateThumbnail)\([^;]*\)\)\)->forceRelease\(\);/', $source);
            $this->assertSame($all, $exact, "$relative releases a lock only through the key of one job.");
            if ($all > 0) {
                $releasing[] = $relative;
            }
        }
        sort($releasing);
        $this->assertSame(['app/Documents/MissingThumbnails.php', 'app/Extraction/StuckTexts.php', 'app/Jobs/ArchiveCheckBatch.php'], $releasing, 'Only the repairs and the start of a new check release a unique lock.');

        $stuck = $code(app_path('Extraction/StuckTexts.php'));
        foreach (['ExtractFileText($file->id)))->forceRelease();'."\n".'        $this->files->enqueue($file);', 'ExtractInboxItemText($item->id, false)))->forceRelease();'."\n".'        $this->inbox->enqueue($item, false);'] as $order) {
            $this->assertStringContainsString($order, $stuck, 'The lock is released right before the job is queued, and an incoming item is queued without automatic assignment.');
        }
        $this->assertStringContainsString('GenerateThumbnail($kind, (int) $row->id)))->forceRelease();'."\n".'                GenerateThumbnail::dispatch($kind, (int) $row->id);', $code(app_path('Documents/MissingThumbnails.php')));
    }

    /**
     * Milestone 30 (T4, T18, P0-T19, P-31): directorytree/imapengine is named only in its adapter, the adapter is
     * created only by the container binding of AppServiceProvider, and the pinned stream is the one anonymous subclass
     * inside the adapter.
     */
    public function test_p31_the_mail_library_lives_only_in_its_adapter(): void
    {
        $library = [];
        $adapter = [];
        foreach ([...$this->files('app', 'php'), ...$this->files('routes', 'php'), ...$this->files('config', 'php'), ...$this->files('database', 'php'), ...$this->files('bootstrap', 'php'), ...$this->files('resources/views', 'php')] as $file) {
            $relative = substr($file, strlen(base_path()) + 1);
            $source = (string) file_get_contents($file);
            if (str_contains($source, 'DirectoryTree\\ImapEngine')) {
                $library[] = $relative;
            }
            if (preg_match('/\bImapEngineClient\b/', (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $source)) === 1) {
                $adapter[] = $relative;
            }
        }
        sort($adapter);
        $this->assertSame(['app/MailImport/ImapEngineClient.php'], $library, 'Only the adapter names the IMAP library (T4).');
        $this->assertSame(['app/MailImport/ImapEngineClient.php', 'app/Providers/AppServiceProvider.php'], $adapter, 'Only AppServiceProvider creates the adapter (T18).');
        $this->assertStringContainsString('$this->app->bind(MailboxClient::class, ImapEngineClient::class);', (string) file_get_contents(app_path('Providers/AppServiceProvider.php')), 'A new adapter, and with it a new Mailbox, for every resolution; no test options in production.');

        $code = (string) file_get_contents(app_path('MailImport/ImapEngineClient.php'));
        $this->assertSame(1, preg_match_all('/\bclass\s+\w+/', $code), 'One named class in the adapter.');
        $this->assertSame(1, preg_match_all('/new class\(.*?\) extends ImapStream/', $code), 'The pinned stream is an anonymous subclass inside the adapter (T4).');
    }

    /**
     * Milestone 30 (T5, P-22): the list of files that may send requests out stays exactly the outbound paths, four since
     * milestone 33 (T15, the sign-in with Microsoft 365); widening it in the network rule of ExtApiContractTest changes
     * this test too.
     */
    public function test_p31_the_list_of_outbound_files_is_exactly_the_four_paths(): void
    {
        $source = (string) file_get_contents(base_path('tests/Architecture/ExtApiContractTest.php'));
        $this->assertStringContainsString("\$outbound = ['app/Webhooks/WebhookDispatcher.php', 'app/Webhooks/ModuleClient.php', 'app/MailImport/ImapEngineClient.php', 'app/MailImport/MicrosoftSignIn.php'];", $source);
        $this->assertSame(1, substr_count($source, '$outbound = ['), 'One list of outbound files.');
    }

    /**
     * Milestone 30 (T3, T4, T8, P0-T2, P0-T5, P0-T12, P0-T13, P0-T17, P0-T19, P-31): the adapter never deletes (no
     * expunge, no \Deleted flag, no replacement of a move), never marks a message read beyond \Seen, never reconnects
     * or waits for new messages, never reads without PEEK, never reads the network with fgets(), never switches the
     * logging of the library on and never weakens the check of certificates; failures carry only own codes.
     */
    public function test_p31_the_adapter_never_deletes_reconnects_or_weakens_tls(): void
    {
        $source = (string) file_get_contents(app_path('MailImport/ImapEngineClient.php'));
        $code = (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $source);

        foreach (['/expunge/i', '/debug/i', '/Deleted/', '/validate_cert/', '/markAsRead|markRead|markDeleted|unmarkSeen/'] as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $source, "The adapter must not even mention $pattern (P-31).");
        }
        foreach (['/(?<!function )\bfgets\(/', '/parent::read\(/'] as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $code, "The adapter must not call $pattern (P0-T5).");
        }
        $this->assertStringNotContainsString('BODY[', $code, 'A message is read only with BODY.PEEK, which leaves it unread (P0-T12).');
        preg_match_all("/'(BODY\.PEEK\[[A-Z]*\]?)/", $code, $peeks);
        $this->assertSame(['BODY.PEEK[HEADER]', 'BODY.PEEK['], array_values(array_unique($peeks[1])), 'The two reads of a message: the header and one part by its number.');
        foreach (['reconnect(', 'idle(', 'poll(', '->attachments(', 'isAttachment(', 'connection()->bodyPart(', 'peek: false', 'delete(', 'destroy(', '->copy(', 'connection()->move(', 'connection()->store(', 'Log::', 'getMessage(', 'allow_self_signed\' => true', 'verify_peer\' => false'] as $call) {
            $this->assertStringNotContainsString($call, $code, "The adapter must not call $call (P-31).");
        }
        foreach (['public function fgets(): string|false', 'return @fgets($this->stream);', '$line = fgets($stream);'] as $index => $canary) {
            $this->assertSame($index > 0, preg_match('/(?<!function )\bfgets\(/', $canary) === 1, "The rule about fgets() must judge $canary right.");
        }

        $this->assertSame(1, preg_match_all('/->move\(([^()]*)\)/', $code, $moves), 'One move, through the message of the library.');
        foreach ($moves[1] as $arguments) {
            $this->assertStringNotContainsString(',', $arguments, 'move() is called with the folder only, never with expunge (P0-T13).');
        }
        $this->assertStringContainsString("if (! in_array('MOVE', \$this->session(fn (Mailbox \$mailbox): array => \$mailbox->capabilities()), true)) {", $code, 'Without the exact capability MOVE the adapter never calls move(): the library would copy and flag the original.');

        foreach (["ini_set('zend.exception_ignore_args', '1');", "'verify_peer' => true,", "'verify_peer_name' => true,", "'allow_self_signed' => false,", "'min_proto_version' => STREAM_CRYPTO_PROTO_TLSv1_2,", '$tls = array_merge($this->extraTls, [', '$options[\'ssl\'] = array_merge($ssl, $this->tls);', 'STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true'] as $required) {
            $this->assertStringContainsString($required, $code, 'TLS is always verified and the keys of the check are written last (P0-T2, P0-T3).');
        }
        $this->assertSame(1, substr_count($code, "'password' =>"), 'The secret goes only into the configuration key of the library (P-21).');

        $constructor = (new ReflectionMethod(MailboxException::class, '__construct'))->getParameters();
        $this->assertSame(['error', 'addressClass'], array_map(fn ($parameter) => $parameter->getName(), $constructor), 'A MailboxException never keeps the exception of the library (T3).');
        $this->assertNull((new MailboxException('timeout'))->getPrevious());
    }

    /**
     * Milestone 30 (T13, H6): the routes of mailboxes are for administrators only and limited by throttle:admin, the
     * ones that carry a secret or connect also by throttle:user-secrets. None is under throttle:inbox-admin: the page
     * reads inbox/status every 2 s during a scan, and the section of mailboxes on the same page would get 429.
     */
    public function test_p31_mailbox_routes_are_admin_only_and_never_share_the_limit_of_the_folder_scan(): void
    {
        $routes = array_filter($this->routes('api', true), fn (LaravelRoute $route) => str_starts_with($route->uri(), 'api/admin/mail-accounts'));
        $this->assertCount(9, $routes, 'Six routes of part A and Fetch now of part B of milestone 30, the start and the completion of the sign-in with Microsoft 365 of milestone 33.');
        $this->assertSame(['admin', 'throttle:admin'], array_values(array_intersect($routes['POST api/admin/mail-accounts/{mailAccount}/fetch']->gatherMiddleware(), ['admin', 'throttle:admin', 'throttle:user-secrets', 'throttle:inbox-admin'])), 'Fetch now is only a stamp under the limit of the administration (T13, H6).');

        foreach ($routes as $key => $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('admin', $middleware, $key);
            $this->assertContains('throttle:admin', $middleware, $key);
            $this->assertNotContains('throttle:inbox-admin', $middleware, $key);
            $this->assertSame(in_array($key, ['POST api/admin/mail-accounts', 'PUT api/admin/mail-accounts/{mailAccount}', 'POST api/admin/mail-accounts/test', 'POST api/admin/mail-accounts/{mailAccount}/microsoft/start', 'POST api/admin/mail-accounts/microsoft/complete'], true), in_array('throttle:user-secrets', $middleware, true), $key);
        }
    }

    /**
     * Milestone 30 (T1): composer audit does not know GHSA-hx93-g529-299f (command injection up to 1.25.11), so the
     * lock file must hold directorytree/imapengine 1.25.12 or newer, required as ^1.27 and not only for development.
     */
    public function test_p31_imapengine_is_pinned_past_the_command_injection_advisory(): void
    {
        $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true);
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);
        $this->assertIsArray($lock);
        $this->assertIsArray($composer);
        $versions = array_column($lock['packages'], 'version', 'name');

        $this->assertArrayHasKey('directorytree/imapengine', $versions);
        $this->assertTrue(version_compare(ltrim((string) $versions['directorytree/imapengine'], 'v'), '1.25.12', '>='), 'directorytree/imapengine '.$versions['directorytree/imapengine'].' is vulnerable to GHSA-hx93-g529-299f.');
        $this->assertSame('^1.27', $composer['require']['directorytree/imapengine'] ?? null);
        $this->assertNotContains('directorytree/imapengine', array_column($lock['packages-dev'], 'name'));
    }

    public function test_p33_attachments_are_uploaded_only_through_the_shared_script_one_at_a_time(): void
    {
        $call = '/\bdms\.upload\s*\(/';
        $together = '/Promise\.(?:all|allSettled|any|race)\s*\([^;]*(?:[Uu]pload|\bup[A-Z]\w*\()/';
        foreach (['await Promise.all(files.map((file) => dms.upload(path, file)));', 'Promise.allSettled(this.up.items.map((item) => this.upSend(item)))', 'Promise.race([uploadOne(a), uploadOne(b)]);'] as $canary) {
            $this->assertMatchesRegularExpression($together, $canary, "The rule must catch concurrent uploads: $canary");
        }
        foreach (["const [type, departments] = await Promise.all([dms.request('GET', '/document-types'), dms.request('GET', '/departments')]);", 'await Promise.all([this.load(), this.loadTypes()]);', 'await Promise.all([this.update(), this.updateCount()]);'] as $other) {
            $this->assertDoesNotMatchRegularExpression($together, $other, "Not an upload: $other");
        }
        $this->assertMatchesRegularExpression($call, "const r = await dms.upload ('/documents/1/files', file);");
        $this->assertDoesNotMatchRegularExpression($call, 'upload(path, file, options = {}) {');

        $callers = [];
        $requests = [];
        foreach ([['resources/views', 'php'], ['public/js', 'js'], ['resources/js', 'js']] as [$directory, $extension]) {
            foreach ($this->files($directory, $extension) as $file) {
                $relative = substr($file, strlen(base_path()) + 1);
                if (str_ends_with($relative, '.min.js')) {
                    continue;
                }
                $source = (string) file_get_contents($file);
                if (preg_match($call, $source) === 1) {
                    $callers[] = $relative;
                }
                if (str_contains($source, 'XMLHttpRequest')) {
                    $requests[] = $relative;
                }
                $this->assertDoesNotMatchRegularExpression($together, $source, "$relative uploads attachments concurrently; the queue of documents/_upload-script sends one file after another (P-33).");
            }
        }
        sort($callers);
        $this->assertSame(['resources/views/documents/_upload-script.blade.php'], $callers, 'Only the shared script calls dms.upload (P-33).');
        $this->assertSame(['resources/views/layouts/base.blade.php'], $requests, 'Only dms.upload in the base layout creates an XMLHttpRequest (P-33).');

        $layout = (string) file_get_contents(resource_path('views/layouts/base.blade.php'));
        $this->assertSame(1, substr_count($layout, 'new XMLHttpRequest()'));
        foreach (['upload(path, file, options = {}) {', 'const body = new FormData();', "delete headers['Content-Type'];", 'xhr.onloadend = () => {', "xhr.getResponseHeader('Retry-After')", "if (xhr.status === 403 && data && data.code === 'password_change_required') window.location = this.passwordUrl;"] as $piece) {
            $this->assertStringContainsString($piece, $layout, "dms.upload keeps $piece (T4).");
        }

        $script = (string) file_get_contents(resource_path('views/documents/_upload-script.blade.php'));
        $this->assertSame(1, preg_match_all($call, $script), 'One call of dms.upload in the shared script.');
        $this->assertDoesNotMatchRegularExpression('/Promise\.(?:all|allSettled|any|race)\b/', $script);
        foreach (['if (this.up.busy) return;', "locked = (await this.upSend(item)) === 'locked';", 'const LIMIT_TRIES = 3;'] as $piece) {
            $this->assertStringContainsString($piece, $script, "The queue keeps $piece (T7).");
        }
        preg_match_all("/__\('dms\.validation\.([a-z_]+)'\)/", $script, $validation);
        $this->assertSame(['file_empty', 'file_too_large', 'file_type_not_allowed', 'too_many_files'], $validation[1], 'The check before sending uses the texts of the server (T6).');
        $this->assertSame(1, preg_match('/\n            upCheck\(file\) \{\n(.*?)\n            \},\n/s', $script, $check));
        preg_match_all('/return ([^;]+);/', $check[1] ?? '', $returns);
        $this->assertSame(['ut.empty', 'ut.tooBig', 'ut.typeNotAllowed', 'ut.tooMany', "''"], $returns[1], 'The check before sending answers only with the texts of the server (P-33).');

        $getter = '/^\s*get\s+\w+\s*\(/m';
        $this->assertMatchesRegularExpression($getter, "            get waiting() { return this.up.items.length; },\n");
        $this->assertDoesNotMatchRegularExpression($getter, "            upNext() { return this.up.items.find((item) => item.state === 'waiting') || null; },\n");
        $this->assertDoesNotMatchRegularExpression($getter, $script, 'The mixin has no getter: spreading it into the page would freeze its value (P-33).');

        $block = (string) file_get_contents(resource_path('views/documents/_upload.blade.php'));
        $this->assertSame(1, substr_count($block, 'class="hint"'), 'form.upload .hint stays one element (P-33).');
        $this->assertSame(1, substr_count($block, 'type="submit"'), 'form.upload has one submit button (P-33).');
        $this->assertStringContainsString('<ul class="upload-list"', $block);
        foreach (['<table', '<tbody', '<tr', 'files-table'] as $table) {
            $this->assertStringNotContainsString($table, $block, 'The list of waiting files is no table, so the tests keep counting the attachments (P-33).');
        }
        $this->assertSame(4, preg_match_all('#<button\b[^>]*>.*?</button>#s', $block, $buttons));
        foreach ($buttons[0] as $button) {
            if (str_contains($button, 'type="submit"')) {
                $this->assertStringContainsString('x-text="up.busy ? ut.uploading : ut.upload"', $button);

                continue;
            }
            $this->assertStringNotContainsString('x-text', $button, "Only the submit button takes its name from the script: $button");
            $this->assertGreaterThan(0, preg_match_all("/__\('([a-z_.]+)'\)/", $button, $keys), "Every button of the block is named by a translation: $button");
            foreach ($keys[1] as $key) {
                foreach (['cs', 'en'] as $locale) {
                    $name = __($key, [], $locale);
                    $this->assertIsString($name);
                    $this->assertDoesNotMatchRegularExpression('/nahr[aá]t|upload/iu', $name, "No other button of the block is named like the submit button ($key, $locale; P-33).");
                }
            }
        }

        $detail = (string) file_get_contents(resource_path('views/documents/show.blade.php'));
        foreach (["@include('documents._upload', ['wrapper' => 'form'])", "@include('documents._upload-script')", '...documentUpload({'] as $piece) {
            $this->assertSame(1, substr_count($detail, $piece), "The detail uses the shared block: $piece (T2).");
        }
        $form = (string) file_get_contents(resource_path('views/documents/form.blade.php'));
        foreach (["@include('documents._upload', ['wrapper' => 'div'])", "@include('documents._upload-script')", '...documentUpload({', 'await this.upSubmit();', 'this.uploadErrors = this.upFailures();'] as $piece) {
            $this->assertSame(1, substr_count($form, $piece), "The form of a new document uses the shared block and its queue: $piece (T2, upřesnění 7).");
        }
        foreach (['uploadFiles', 'type="file"', '$refs.files'] as $old) {
            $this->assertStringNotContainsString($old, $form, "The form keeps no own upload: $old (P-33).");
        }
    }

    /**
     * Milestone 33 (T3, T4, T5, P-21, P-35): only MailAccounts writes the secret of a mailbox, a run or a test rotates and
     * drops the token only through MicrosoftSignIn, and the sign-in follows no redirect, reads at most 64 KB, keeps no
     * arguments in exceptions and has no log, cache or session.
     */
    public function test_p35_one_writer_of_the_token_and_a_sign_in_that_keeps_it_nowhere(): void
    {
        $writes = '/->secret\s*=(?![=>])|(?:forceFill|fill|update|create|insert)\(\[[^;]*[\'"]secret[\'"]\s*=>/';
        foreach (['$account->secret = $token;', "\$account->forceFill(['secret' => null])", "DB::table('mail_accounts')->where('id', 1)->update(['secret' => \$encrypted])"] as $canary) {
            $this->assertMatchesRegularExpression($writes, $canary, "The rule must catch $canary.");
        }
        $this->assertDoesNotMatchRegularExpression($writes, "return ['module' => \$module, 'secret' => \$secret];", 'An answer is no write.');

        $writers = [];
        $swappers = [];
        foreach ($this->files('app', 'php') as $file) {
            $relative = substr($file, strlen(base_path()) + 1);
            $code = (string) file_get_contents($file);
            if (preg_match($writes, $code) === 1) {
                $writers[] = $relative;
            }
            if (preg_match('/MailAccounts::(rotateToken|dropToken)\(/', $code) === 1) {
                $swappers[] = $relative;
            }
        }
        $this->assertSame(['app/MailImport/MailAccounts.php'], $writers, 'Only the service of mailboxes writes their secret, the token of Microsoft 365 too (T4).');
        $this->assertSame(['app/MailImport/MicrosoftSignIn.php'], $swappers, 'Only the refresh of a run or a test rotates or drops the token (T4).');

        $accounts = (string) file_get_contents(app_path('MailImport/MailAccounts.php'));
        $this->assertSame(1, substr_count($accounts, "->where('secret', \$stored)->update(['secret' => \$encrypted])"), 'A rotation and a drop are one compare-and-set on the token read before the refresh (T4).');
        $this->assertStringContainsString('MailAccount::currentEncrypter()->encrypt($token, false)', $accounts, 'A rotated token is encrypted like the cast (T4).');

        $signIn = (string) file_get_contents(app_path('MailImport/MicrosoftSignIn.php'));
        foreach (["'allow_redirects' => false", 'new BoundedBody(self::MAX_RESPONSE_BYTES)', 'Http::asForm()', "'https://'.self::HOST.'/'"] as $required) {
            $this->assertStringContainsString($required, $signIn, "The sign-in keeps $required (T5).");
        }
        $this->assertSame(2, substr_count($signIn, "ini_set('zend.exception_ignore_args', '1');"), 'The exchange and the refresh keep no arguments in a trace (T5).');
        foreach (['Log::', 'Cache::', 'cache(', 'session(', 'Session::', 'client_secret', 'logger(', 'report('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $signIn, "The sign-in never uses $forbidden (P-21, T3).");
        }
        $this->assertSame(1, substr_count($signIn, 'getMessage()'), 'The text of an exception only tells a timeout apart, it never goes on (P-31).');
    }

    public function test_p35_the_mail_scenarios_never_sign_in_or_reach_a_mailbox_without_their_safety_catches(): void
    {
        $support = (string) file_get_contents(base_path('tests/scenarios/support.ts'));
        foreach ([
            'await context.route((url) => MICROSOFT_HOSTS.test(url.hostname), async (route) => {',
            'guardScenarioMailbox({ signIn });',
            'if (target.tenant !== undefined && target.tenant !== SCENARIO_MS_TENANT) {',
            "if (url === null || url.origin !== origin || url.pathname !== '/authorize' || !target.signIn.startsWith(`\${origin}/authorize?`)) {",
            'if (target !== SCENARIO_MAIL_HOST || port === undefined || !Number.isInteger(port) || !scenarioMailPorts.has(port)) {',
            "export const SCENARIO_MS_TENANT = 'scenario.test';",
            'port < 1024 || port > 65535',
        ] as $required) {
            $this->assertStringContainsString($required, $support, "The safety catches of the scenarios keep $required (U9, T16).");
        }
        $this->assertSame(2, substr_count($support, "await route.abort('blockedbyclient');"), 'The browser guard aborts a host of Microsoft and a start that leads elsewhere (U9).');
        $this->assertSame(1, preg_match('/^const MICROSOFT_HOSTS = (\/.+\/i);$/m', $support, $found), 'One list of the hosts of Microsoft (U9).');
        $hosts = $found[1] ?? '';
        foreach (['login.microsoftonline.com', 'login.microsoft.com', 'outlook.office365.com', 'login.live.com', 'login.windows.net', 'aadcdn.msftauth.net', 'outlook.cloud.microsoft', 'secure.aadcdn.microsoftonline-p.com'] as $host) {
            $this->assertMatchesRegularExpression($hosts, $host, "The browser of the scenarios never reaches $host (U9).");
        }
        foreach (['localhost', '127.0.0.1', 'scenario.test', 'firma.example.test'] as $host) {
            $this->assertDoesNotMatchRegularExpression($hosts, $host, "The scenarios still reach $host.");
        }

        $microsoft = (string) file_get_contents(base_path('tests/scenarios/44-microsoft-365.spec.ts'));
        foreach ([
            'guards.set(page, await guardScenarioSignIns(page.context()));',
            'for (const guard of guards.values()) guard.check();',
            'guardScenarioMailbox({ tenant: mailbox.ms_tenant });',
            "guardScenarioMailbox({ tenant: await section.locator('#mailbox-ms-tenant').inputValue() });",
            "guardScenarioMailbox({ tenant: SCENARIO_MS_TENANT });\n    const created = await api<{ data: { id: number } }>(page, 'POST', '/admin/mail-accounts', { name, auth: 'microsoft'",
        ] as $required) {
            $this->assertSame(1, substr_count($microsoft, $required), "File 44 keeps its safety catch: $required (U9).");
        }
        $this->assertSame(1, substr_count($microsoft, 'startScenarioMicrosoftServer({'), 'File 44 starts the test server of Microsoft 365 once (U9, T6).');
        $this->assertSame(substr_count($microsoft, 'browser.newContext('), substr_count($microsoft, 'await guardScenarioSignIns(context);'), 'Every own browser context of file 44 has the browser guard (U9).');
        $lines = explode("\n", $microsoft);
        $calls = 0;
        foreach ($lines as $number => $line) {
            if (! str_contains($line, 'await signIn(')) {
                continue;
            }
            $calls++;
            $before = implode("\n", array_slice($lines, max(0, $number - 3), min(3, $number)));
            $guarded = str_contains($before, 'await guardAccount(') || str_contains($before, 'await guardForm(') || str_contains($line, 'page.goto(`/inbox/import/microsoft?code=');
            $this->assertTrue($guarded, 'File 44, line '.($number + 1).': a sign-in starts only after guardAccount() or guardForm() (U9).');
        }
        $this->assertGreaterThanOrEqual(8, $calls, 'File 44 signs in through signIn().');

        $mail = (string) file_get_contents(base_path('tests/scenarios/41-mail-import.spec.ts'));
        foreach (['guardScenarioMailbox(mailbox.host, mailbox.port);', "guardScenarioMailbox(await section.locator('#mailbox-host').inputValue(), Number(await section.locator('#mailbox-port').inputValue()));", 'startScenarioMailServer('] as $required) {
            $this->assertStringContainsString($required, $mail, "File 41 keeps its safety catch: $required (T16).");
        }

        foreach ($this->files('tests/scenarios', 'ts') as $file) {
            $relative = substr($file, strlen(base_path()) + 1);
            if ($relative === 'tests/scenarios/44-microsoft-365.spec.ts') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression("/auth: 'microsoft'|ms_tenant|ms_client_id/", (string) file_get_contents($file), "$relative: only file 44 saves mailboxes of Microsoft 365, behind its safety catches (U9).");
        }

        $userTests = (string) file_get_contents(base_path('scripts/user-tests.sh'));
        $this->assertStringContainsString('elif ms_problem=$(microsoft_test_problem .env .env.scenarios "$url") && [ -n "$ms_problem" ]; then', $userTests, 'user-tests.sh checks the test addresses before the scenarios (U9).');
    }

    public function test_p37_the_text_of_incoming_items_leaves_for_modules_only_after_the_exclusions_of_the_module(): void
    {
        $readers = [];
        foreach ($this->files('app/Http/Controllers/Ext', 'php') as $file) {
            if (preg_match('/InboxTextProcessor|->texts->text\(/', (string) file_get_contents($file)) === 1) {
                $readers[] = basename($file);
            }
        }
        sort($readers);
        $this->assertSame(['InboxController.php', 'SuggestionController.php'], $readers, 'Only the text and the suggestion of an item read the text of incoming items for modules (P-37).');

        $source = function (string $class, string $method): string {
            $reflection = new ReflectionMethod($class, $method);

            return implode('', array_slice((array) file((string) $reflection->getFileName()), $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
        };
        $decision = '$refusal = $this->exclusions->refusal(ClientContext::module($request), $item, $text);';

        $text = $source(ExtInboxController::class, 'text');
        $this->assertSame(1, substr_count($text, $decision), 'GET /inbox/{id}/text decides through InboxExclusions (P-37).');
        $this->assertLessThan((int) strpos($text, "'text' => \$text"), (int) strpos($text, $decision), 'The text leaves only after the decision (T4).');
        $this->assertLessThan((int) strpos($text, $decision), (int) strpos($text, "'text_not_ready'"), 'A text that is not ready answers 409 before the decision (T4).');

        $show = $source(ExtInboxController::class, 'show');
        $this->assertSame(1, substr_count($show, '$this->rules->winner('), 'The detail evaluates the rules once (T4).');
        $this->assertStringContainsString('$refusal = $this->exclusions->refusalFor(ClientContext::module($request), $winner);', $show);
        $this->assertStringContainsString("'rule_suggestion' => \$this->rules->for(\$item, \$refusal === null ? \$text : null, \$winner)", $show, 'A refused item shows nothing computed from its text (T4).');

        $update = $source(ExtSuggestionController::class, 'update');
        $this->assertSame(1, substr_count($update, $decision), 'PUT /inbox/{id}/suggestion decides through InboxExclusions (T6).');
        $this->assertLessThan((int) strpos($update, '$request->validate('), (int) strpos($update, $decision), 'A suggestion is refused before its body is read (T6).');
        $this->assertSame(1, substr_count($update, '->texts->text('), 'The citations are checked against the text of the decision (T6).');

        $exclusions = (string) file_get_contents(app_path('ExtApi/InboxExclusions.php'));
        $this->assertSame(2, substr_count($exclusions, 'DocumentAssistantScope::listed('), 'Entries are compared only by listed() (P-37).');
        foreach (['TextFolder', 'RuleEngine', 'slug', 'ai-suggest'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $exclusions, "InboxExclusions never uses $forbidden (P-37).");
        }
        $settings = [];
        foreach ($this->files('app', 'php') as $file) {
            $code = (string) file_get_contents($file);
            $this->assertStringNotContainsString('ai-suggest', $code, basename($file).' never names the AI module (P-37).');
            if (str_contains($code, 'exclude_departments') || str_contains($code, 'exclude_types')) {
                $settings[] = substr($file, strlen(base_path()) + 1);
            }
        }
        sort($settings);
        $this->assertSame(['app/Documents/DocumentAssistantScope.php', 'app/ExtApi/InboxExclusions.php'], $settings, 'The exclusions are read only by the document assistant and the text of incoming items (P-22, P-37).');

        $manifest = json_decode((string) file_get_contents(base_path('modules/ai-suggest/manifest.json')), true);
        $fields = array_column(ModuleSettings::fields((new Module)->forceFill(['manifest' => is_array($manifest) ? $manifest : []])), 'type', 'key');
        foreach (['exclude_departments', 'exclude_types'] as $key) {
            $this->assertSame('text', $fields[$key] ?? null, "The manifest of the AI module declares $key, or the core stops enforcing it without a new approval (T10).");
        }
    }

    private static function scalarJs(string $argument): bool
    {
        if (preg_match("/^__\\(\\s*'([^']+)'\\s*(?:,.*)?\\)$/s", $argument, $key) === 1) {
            return is_string(__($key[1]));
        }

        return preg_match("/^(?:'(?:[^'\\\\]|\\\\.)*'|-?\\d+(?:\\.\\d+)?|true|false|null|\\((?:int|bool|string|float)\\)\\s*.+|(?:route|url|asset)\\(.*\\)|\\$\\w+(?:\\s*(?:===|!==)\\s*(?:'[^']*'|\\d+|true|false|null))?)$/s", $argument) === 1;
    }

    /** @return list<string> */
    private static function cspExpressionFindings(string $template): array
    {
        $code = (string) preg_replace('/\{\{--.*?--\}\}/s', ' ', $template);
        $code = (string) preg_replace('/(<script\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>).*?<\/script>/is', '$1</script>', $code);
        $code = (string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/s', '__blade', $code);
        $blanked = '';
        $length = strlen($code);
        for ($i = 0; $i < $length; $i++) {
            if ($code[$i] !== '@' || preg_match('/\G@([A-Za-z]+)\s*\(/', $code, $directive, 0, $i) !== 1) {
                $blanked .= $code[$i];

                continue;
            }
            $depth = 0;
            $quote = null;
            for ($j = $i + strlen($directive[0]) - 1; $j < $length; $j++) {
                $c = $code[$j];
                if ($quote !== null) {
                    if ($c === '\\') {
                        $j++;
                    } elseif ($c === $quote) {
                        $quote = null;
                    }
                } elseif ($c === '\'' || $c === '"') {
                    $quote = $c;
                } elseif ($c === '(') {
                    $depth++;
                } elseif ($c === ')' && --$depth === 0) {
                    break;
                }
            }
            $argument = trim(substr($code, $i + strlen($directive[0]), $j - $i - strlen($directive[0])));
            $blanked .= $directive[1] === 'json' || ($directive[1] === 'js' && ! self::scalarJs($argument)) ? '__bladeArray' : '__blade';
            $i = $j;
        }

        $findings = [];
        $rules = [
            'an arrow function' => '/=>/',
            'a ; between statements' => '/;/',
            'a spread' => '/\.\.\./',
            'a template string' => '/`/',
            '??' => '/\?\?/',
            '?.' => '/\?\.(?!\d)/',
            'a statement or keyword' => '/(?<![\w$.])(?:this|new|typeof|instanceof|in|function|return|const|let|var|if|else|for|while|do|switch|try|catch|throw|delete|void|await|async|yield|class|import)(?![\w$])(?!\s*:)/',
            'a global name' => '/(?<![\w$.])(?:String|Number|Boolean|Object|Array|JSON|Math|Date|Intl|RegExp|Promise|Symbol|URLSearchParams|CustomEvent|document|window|globalThis|navigator|localStorage|sessionStorage|setTimeout|setInterval|clearTimeout|clearInterval|requestAnimationFrame|queueMicrotask|encodeURIComponent|decodeURIComponent|encodeURI|decodeURI|parseInt|parseFloat|isNaN|isFinite|eval|Function|getComputedStyle|matchMedia|Alpine)(?![\w$])(?!\s*:)/',
            'a browser global used as one' => '/(?<![\w$.])(?:(?:history|location|console|self|top|parent|event|URL)\s*\.\s*(?:back|forward|go|pushState|replaceState|state|href|reload|assign|replace|pathname|search|hash|origin|host|protocol|log|warn|error|info|debug|createObjectURL|revokeObjectURL|preventDefault|stopPropagation|target|currentTarget|postMessage|frames|document|location|window)(?![\w$])|(?:alert|prompt|confirm|fetch|scrollTo|print)\s*\()/',
            'a name the parser refuses' => '/(?<![\w$])(?:constructor|prototype|__proto__|__defineGetter__|__defineSetter__|__lookupGetter__|__lookupSetter__|setHTML|setHTMLUnsafe|insertAdjacentHTML|insertAdjacentElement|insertAdjacentText|setAttribute|setAttributeNS|setAttributeNode|setAttributeNodeNS|createElement|createElementNS|createDocumentFragment|createContextualFragment|appendChild|insertBefore|replaceChild)(?![\w$])/',
            'statements on separate lines' => '/[\w$)\]]\s*\n\s*[A-Za-z_$]/',
            'dms. or dmsNav. without $' => '/(?<![\w$.])dms(?:Nav)?\s*\./',
            'a write to $el, $refs or $event.target' => '/(?:\$el|\$refs|\$event\s*\.\s*target)(?:\s*\.\s*[\w$]+|\s*\[[^\]]*\])*\s*(?:=(?![=>])|\+\+|--|[-+*\/%&|^]=)/',
            'a compound assignment' => '/(?:\*\*|<<|>>>?|&&|\|\||[-+*\/%&|^])=/',
            'a bitwise operator or **' => '/\*\*|<<|>>|(?<![&|])[&|^~](?![&|])/',
            'a method or getter in an object' => '/(?<![\w$.])get\s+[\w$]+\s*\(|[{,]\s*[\w$]+\s*\([^()]*\)\s*\{/',
            'a number the parser does not read' => '/(?<![\w$.])(?:0[xXbBoO]|\d+[eE][-+]?\d|\.\d)/',
            'a non-ASCII name' => '/[^\x00-\x7F]/',
            '@js with an array or object' => '/__bladeArray/',
        ];
        if (preg_match_all('/<([a-zA-Z][\w.:-]*+)((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/s', $blanked, $tags, PREG_SET_ORDER) === false) {
            return ['the template could not be read: '.preg_last_error_msg()];
        }
        foreach ($tags as [, $tag, $attributes]) {
            if (preg_match_all('/(?:^|\s)([^\s=\/>"\']++)\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\')/', $attributes, $pairs, PREG_SET_ORDER) === false) {
                return ["the attributes of <$tag> could not be read: ".preg_last_error_msg()];
            }
            foreach ($pairs as $pair) {
                $name = $pair[1];
                if (preg_match('/^(?:x-|:|@)/', $name) !== 1 || preg_match('/^x-(?:cloak|ref|transition|teleport|ignore)\b/', $name) === 1 || (str_starts_with(strtolower($tag), 'x-') && str_starts_with($name, ':'))) {
                    continue;
                }
                if (in_array(strtolower($tag), ['iframe', 'script'], true)) {
                    $findings[] = "$name on <$tag>";
                }
                if (str_starts_with($name, 'x-html')) {
                    $findings[] = 'x-html';
                }
                $expression = html_entity_decode(($pair[2] ?? '').($pair[3] ?? ''), ENT_QUOTES | ENT_HTML5);
                if (str_starts_with($name, 'x-for')) {
                    $expression = (string) preg_replace('/^.*?\s(?:in|of)\s/s', '', $expression);
                }
                preg_match_all('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', $expression, $strings);
                foreach ($strings[0] as $string) {
                    if (preg_match('/\\\\(?:x|u\{|[bfv0])/', $string) === 1) {
                        $findings[] = "$name=\"$expression\": an escape the parser reads wrongly";
                    }
                }
                $bare = (string) preg_replace('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', "''", $expression);
                foreach ($rules as $rule => $pattern) {
                    if (preg_match($pattern, $bare) === 1) {
                        $findings[] = "$name=\"$expression\": $rule";
                    }
                }
                $depth = 0;
                foreach (str_split($bare) as $c) {
                    $depth += match ($c) {
                        '(', '[', '{' => 1,
                        ')', ']', '}' => -1,
                        default => 0,
                    };
                    if ($c === ',' && $depth === 0) {
                        $findings[] = "$name=\"$expression\": statements separated by a comma";
                        break;
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * @param  array<string, string>  $templates
     * @return list<string>
     */
    private static function unregisteredComponents(array $templates): array
    {
        $registered = [];
        foreach ($templates as $code) {
            preg_match_all('/\bdms\.register\(\{([^}]*)\}\)/', $code, $calls);
            foreach ($calls[1] as $list) {
                foreach (explode(',', $list) as $entry) {
                    $name = trim(explode(':', $entry)[0]);
                    if ($name !== '') {
                        $registered[$name] = true;
                    }
                }
            }
        }
        $all = implode("\n", $templates);
        $missing = [];
        foreach (array_keys($registered) as $name) {
            if (preg_match('/\bfunction '.preg_quote((string) $name, '/').'\(/', $all) !== 1) {
                $missing[] = "dms.register names $name, but no template defines function $name()";
            }
        }
        foreach ($templates as $file => $code) {
            preg_match_all('/\sx-data\s*=\s*"\s*([A-Za-z_$][\w$]*)\s*(?:\(|")/', $code, $data);
            foreach ($data[1] as $name) {
                if (! isset($registered[$name])) {
                    $missing[] = "$file: x-data=\"$name\" is not registered with dms.register";
                }
            }
        }

        return $missing;
    }

    public function test_p38_alpine_expressions_stay_in_what_the_csp_build_evaluates(): void
    {
        foreach (['<li x-show="items.some(item => item.active)">', '<option :selected="String(a) === b">', '<use :href="dms.icon(\'add\')">', '<iframe x-show="open" src="a.pdf"></iframe>', '<iframe class="preview-frame" :src="url"></iframe>', '<script nonce="n" x-init="go()"></script>', '<button @click="page++; load()">', '<span x-text="this.name">', '<span x-text="new Date(at)">', '<span x-text="typeof a">', '<span x-text="a ?? b">', '<span x-text="a?.b">', '<span x-text="`a${b}`">', '<span x-text="document.title">', '<a :href="window.x">', '<span x-text="Math.max(a, 1)">', '<span x-text="JSON.stringify(a)">', '<a :href="encodeURIComponent(a)">', '<a x-init="dmsNav.tabText(a)">', '<input x-effect="$el.indeterminate = some">', '<input @input="$event.target.value = clean($event.target.value)">', '<div x-init="$refs.box.hidden = true">', '<div x-html="text">', '<div x-data="part(@js([1, 2]))">', '<div x-data="part(@json($list))">', '<span x-text="\'a\x41\'">', '<span x-text="\'\u{41}\'">', '<span x-text="a += 1">', '<div x-data="{ open() { return true } }">', '<div x-data="{ get open() { return true } }">', '<div x-data="{ ...base }">', '<span x-init="if (a) b()">', '<span x-text="1e3">', '<span x-text="a | b">', '<template x-for="row in rows.filter(r => r.on)"><i></i></template>', '<x-type-chip type="a" x-show="items.some(i => i)" />', '<div x-data="part(@js(__(\'dms.related.identifier_kinds\')))">', '<div x-data="part(@js($list->pluck(\'id\')))">', '<button @click="a = 1, b = 2">', "<button @click=\"a = 1\n b = 2\">", '<form @submit="event.preventDefault()">', '<a x-init="$el.setAttribute(\'href\', url)">', '<a x-text="$el.constructor.name">', '<button @click="alert(1)">', '<button @click="history.back()">', '<div'.str_repeat(' data-a="b"', 2000).' x-text="String(1)"></div>'] as $canary) {
            $this->assertNotSame([], self::cspExpressionFindings($canary), "P-38 must refuse: $canary");
        }
        $this->assertSame([], self::cspExpressionFindings('<a :href="link.document.url" x-text="$dms.icon(\'add\')" @click="turnTo(page - 1)" :class="{active: open, \'is-x\': a}" x-show="items.length > 0 && !busy" :value="a ? b : c" :aria-label="$dms.fill(t.remove, \'name\', chip.label)">'), 'Paths, calls, $dms, objects, ternaries and arithmetic are fine.');
        $this->assertSame([], self::cspExpressionFindings('<div x-data="part(@js($documentId), @js(__(\'dms.common.back\')), @js((int) config(\'contexico.x\')), @js(route(\'login\')), @js($active === \'documents\'))"><template x-for="event in events" :key="event"><i x-text="history.length + prompt" @click="open = false" @keydown.tab="close(false)"></i></template></div>'), 'A scalar @js, and data named like a browser global (event, history, prompt, open) are fine.');
        $this->assertSame([], self::cspExpressionFindings('<template x-for="(row, index) in linkRows()" :key="index"><input x-model="form.name" @input="field.type === \'secret\' ? settings.secrets[field.key] = $event.target.value : settings.values[field.key] = $event.target.value" @keydown.enter.prevent="$refs.input.focus()" @click="$dispatch(\'pick\', {id: row.id})" x-effect="$dms.frame($el, previewUrl)" :max="total || 1" @change="page = 1"></template>'), 'One assignment, also in a ternary, reading $event.target, calling $refs and $el as an argument are fine.');
        $this->assertSame([], self::cspExpressionFindings('<span x-text="\'a; b => c ?? d `e` this new String\'" :title="t.new && t.delete"></span><x-icon name="x" :label="__(\'dms.x\') . \' (\' . $n . \')\'" /><span {{ $attributes->merge([\'class\' => \'chip\']) }} :data-accent="{{ $type }} ? {{ $type }}.color : null"></span><div x-data="documentCounterparty(doc.id)" x-text="@js(__(\'dms.x\'))" @click="choose(@js($code))" x-cloak x-ref="box" x-transition:enter="a b"></div>{{-- <i x-text="a => b"></i> --}}<script nonce="{{ $cspNonce }}">const a = () => b; window.x = String(1); dms.icon(\'a\');</script>'), 'Strings, properties named like keywords, Blade (props of components, @js of a scalar, comments) and scripts are not Alpine expressions.');

        $found = [];
        foreach ($this->files('resources/views', 'php') as $file) {
            foreach (self::cspExpressionFindings((string) file_get_contents($file)) as $finding) {
                $found[] = substr($file, strlen(resource_path('views')) + 1).': '.$finding;
            }
        }
        $this->assertSame([], $found, 'Alpine attributes use only what the CSP build evaluates; logic beyond it belongs to a method of the component (P-38).');
    }

    public function test_p38_every_component_is_registered_and_templates_get_their_own_helpers(): void
    {
        $this->assertNotSame([], self::unregisteredComponents(['a.blade.php' => '<div x-data="ghostPage()"></div><script>function ghostPage() { return {}; }</script>']), 'An unregistered factory must be found.');
        $this->assertNotSame([], self::unregisteredComponents(['a.blade.php' => '<div x-data="ghostPage"></div><script>dms.register({ghostPage});</script>']), 'A registration without its factory must be found.');
        $this->assertSame([], self::unregisteredComponents(['a.blade.php' => '<div x-data="ghostPage(1)"></div><div x-data="{ open: false }"></div>', 'b.blade.php' => '<script>function ghostPage(id) { return {id}; } dms.register({ghostPage});</script>']));

        $templates = [];
        foreach ($this->files('resources/views', 'php') as $file) {
            $templates[substr($file, strlen(resource_path('views')) + 1)] = (string) file_get_contents($file);
        }
        $this->assertSame([], self::unregisteredComponents($templates), 'Every factory called from x-data is registered once with dms.register, so the CSP build never reads it from window (P-38).');

        $base = $templates['layouts/base.blade.php'];
        $this->assertStringContainsString("document.addEventListener('alpine:init', () => Object.entries(components).forEach(([name, factory]) => window.Alpine.data(name, factory)));", $base, 'dms.register registers through Alpine.data (P-38).');
        $this->assertStringContainsString("document.addEventListener('alpine:init', () => window.Alpine.magic('dms', () => dms.view));", $base, '$dms is dms.view, an object of its own, never window.dms (P-38).');
    }

    public function test_every_test_isolates_the_documents_disk_from_the_dev_instance(): void
    {
        $this->assertContains(IsolatesDocumentStorage::class, class_uses(TestCase::class), 'Tests\\TestCase fakes the documents disk for every test, so PHPUnit never writes into the document storage of the dev instance (M29, T1).');
    }
}
