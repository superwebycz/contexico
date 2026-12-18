<?php

namespace App\Providers;

use App\Classification\SuggestionService;
use App\Documents\DocumentAccess;
use App\Documents\DocumentLinks;
use App\Enums\DeliveryStatus;
use App\Extraction\TextExtractor;
use App\Extraction\ToolExtractor;
use App\Inbox\InboxFilesystem;
use App\Inbox\LocalInboxFilesystem;
use App\Jobs\ClassifyInboxItem;
use App\Jobs\Queues;
use App\MailImport\ImapEngineClient;
use App\MailImport\MailboxClient;
use App\Models\ApiClient;
use App\Models\Document;
use App\Models\DocumentBatch;
use App\Models\DocumentFilter;
use App\Models\InboxItem;
use App\Models\InboxItemExternalSuggestion;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Modules\ModuleDeactivated;
use App\Settings\AppSettings;
use App\Storage\DocumentStorage;
use App\Storage\FilesystemDocumentStorage;
use App\Storage\ThumbnailStorage;
use App\System\DateTimeBlueprint;
use App\System\QueueHealth;
use Closure;
use ErrorException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Lowers the priority of the running process by the given increment, like proc_nice(); null = proc_nice() itself.
     * A seam for tests, which must never lower the priority of the test process.
     *
     * @var (Closure(int): bool)|null
     */
    public static ?Closure $lowerPriority = null;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Blueprint::class, DateTimeBlueprint::class);
        $this->app->bind(TextExtractor::class, ToolExtractor::class);
        $this->app->bind(DocumentStorage::class, fn () => new FilesystemDocumentStorage(Storage::disk((string) config('contexico.documents.disk'))));
        $this->app->bind(InboxFilesystem::class, LocalInboxFilesystem::class);
        $this->app->bind(MailboxClient::class, ImapEngineClient::class);
        $this->app->bind(ThumbnailStorage::class, fn () => new ThumbnailStorage(Storage::disk((string) config('contexico.thumbnails.disk'))));
        $this->app->bind(SuggestionService::class, fn ($app) => new SuggestionService(array_values(array_map(fn (string $provider) => $app->make($provider), (array) config('contexico.classification.providers')))));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::share('cspNonce', '');
        View::composer('layouts.base', fn (ViewContract $view) => $view->with('theme', $this->app->make(AppSettings::class)->presentation(request())['theme']));
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute((int) config('contexico.login_per_minute'))->by(strtolower(is_string($request->input('email')) ? $request->input('email') : '').'|'.$request->ip()));
        RateLimiter::for('admin', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('app', fn (Request $request) => Limit::perMinute((int) config('contexico.app_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('thumbnails', fn (Request $request) => Limit::perMinute((int) config('contexico.thumbnails.per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('search', fn (Request $request) => Limit::perMinute((int) config('contexico.search.per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('indexing', fn (Request $request) => Limit::perMinute((int) config('contexico.search.indexing_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('system-status', fn (Request $request) => Limit::perMinute(30)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('inbox-admin', fn (Request $request) => Limit::perMinute((int) config('contexico.inbox.admin_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('classification-test', fn (Request $request) => Limit::perMinute((int) config('contexico.classification.test_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('user-secrets', fn (Request $request) => Limit::perMinute((int) config('contexico.users.secrets_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('password-change', fn (Request $request) => Limit::perMinute((int) config('contexico.users.password_change_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('ext-api', fn (Request $request) => Limit::perMinute((int) config('contexico.ext_api.per_minute'))->by('client:'.(($request->attributes->get('api_client') instanceof ApiClient ? $request->attributes->get('api_client')->id : $request->ip()))));
        RateLimiter::for('ext-stats', fn (Request $request) => Limit::perMinute((int) config('contexico.stats.per_minute'))->by('token:'.hash('sha256', $request->bearerToken() ?? (string) $request->ip())));
        RateLimiter::for('report-csv', fn (Request $request) => Limit::perMinute((int) config('contexico.reports.csv_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute((int) config('contexico.documents.uploads_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('filter-fields', fn (Request $request) => $request->query('fields') === null ? Limit::none() : Limit::perMinute((int) config('contexico.documents.filter_fields_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('list-search', fn (Request $request) => is_string($text = $request->query('q')) && trim($text) !== '' ? Limit::perMinute((int) config('contexico.search.per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()) : Limit::none());
        RateLimiter::for('filter-assistant', fn (Request $request) => Limit::perMinute((int) config('contexico.documents.filter_assistant_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('document-assistant', fn (Request $request) => Limit::perMinute((int) config('contexico.documents.document_assistant_per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('document-batches', fn (Request $request) => Limit::perMinute((int) config('contexico.document_batches.per_minute'))->by($request->user()?->getAuthIdentifier() ?? $request->ip()));

        Event::listen(ModuleDeactivated::class, function (ModuleDeactivated $event): void {
            $suggestions = InboxItemExternalSuggestion::query()->whereIn('api_client_id', ApiClient::query()->where('module_id', $event->moduleId)->select('id'));
            $items = (clone $suggestions)->pluck('inbox_item_id')->unique();
            $suggestions->delete();
            $items->each(fn (int $item) => ClassifyInboxItem::dispatch($item, false)->afterCommit());
        });
        Event::listen(ModuleDeactivated::class, fn (ModuleDeactivated $event) => $this->app->make(DocumentLinks::class)->forgetHintsOfModule($event->moduleId));
        Event::listen(ModuleDeactivated::class, fn (ModuleDeactivated $event) => WebhookDelivery::query()->where('module_id', $event->moduleId)->where('status', DeliveryStatus::Pending->value)->update(['status' => DeliveryStatus::Cancelled->value, 'next_attempt_at' => null]));
        Event::listen(WorkerStarting::class, fn () => self::lowerWorkerPriority());
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $this->recordAttachmentJobStart($event));

        DevCommands::artisan('serve', 'server');
        DevCommands::artisan('queue:listen --queue=default,extraction --timeout=330 --tries=3', 'queue');
        DevCommands::artisan('schedule:work', 'scheduler');
        DevCommands::only('server', 'queue', 'scheduler');

        TrustProxies::flushState();
        $proxies = config('contexico.trusted_proxies');
        if (is_array($proxies) && $proxies !== []) {
            TrustProxies::at($proxies);
        }

        Route::bind('document', function (string $value) {
            $user = request()->user();

            return app(DocumentAccess::class)->visibleTo(Document::query(), $user instanceof User ? $user : null)->findOrFail($value);
        });

        Route::bind('relatedDocument', function (string $value) {
            $user = request()->user();

            return app(DocumentAccess::class)->visibleTo(Document::query(), $user instanceof User ? $user : null)->findOrFail($value);
        });

        Route::bind('documentFilter', function (string $value) {
            $user = request()->user();

            return DocumentFilter::query()->where('user_id', $user instanceof User ? $user->id : 0)->findOrFail($value);
        });

        Route::bind('documentBatch', function (string $value) {
            $user = request()->user();

            return DocumentBatch::query()->readableBy($user instanceof User ? $user : null)->findOrFail($value);
        });

        Route::bind('inboxItem', function (string $value) {
            $user = request()->user();

            return InboxItem::query()->visibleTo($user instanceof User ? $user : null)->findOrFail($value);
        });
    }

    /**
     * Every queue worker lowers its own priority once when it starts (milestone 28, clarification 1), under the
     * built-in services, systemd and supervisor alike, so the web and the database go first; the tools of attachments
     * run lower still. queue:work --once (the children of queue:listen) raises no WorkerStarting. A failure (no
     * proc_nice, not permitted) is ignored and the worker runs at its normal priority: a failing proc_nice() warns, and
     * Laravel turns the warning into an ErrorException.
     */
    public static function lowerWorkerPriority(): void
    {
        $increment = (int) config('contexico.queue.nice');
        if ($increment <= 0 || (self::$lowerPriority === null && ! function_exists('proc_nice'))) {
            return;
        }

        try {
            (self::$lowerPriority ?? proc_nice(...))($increment);
        } catch (ErrorException) {
        }
    }

    /**
     * The start of the last attachment job, for the warning "the attachment queue is stuck" (milestone 28, T8). A
     * failure is only logged: an exception of a JobProcessing listener would count as a failure of the job itself.
     */
    private function recordAttachmentJobStart(JobProcessing $event): void
    {
        try {
            if ($event->job->getQueue() === Queues::EXTRACTION && in_array($event->job->resolveName(), Queues::EXTRACTION_JOBS, true)) {
                $this->app->make(QueueHealth::class)->recordStart();
            }
        } catch (Throwable $exception) {
            Log::warning('The start of an attachment job was not recorded.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);
        }
    }
}
