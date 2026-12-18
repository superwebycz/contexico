<?php

namespace App\Http\Controllers\Api;

use App\Audit\AuditLog;
use App\Documents\MissingThumbnails;
use App\Documents\Thumbnails;
use App\Enums\AuditEventType;
use App\Extraction\StuckTexts;
use App\Http\Controllers\Controller;
use App\Models\ArchiveCheckRun;
use App\Models\User;
use App\System\ArchiveCheck;
use App\System\ArchiveCheckSettings;
use App\System\ArchiveCheckSummary;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The archive check for administrators (milestone 29, T12): its state and findings for System status, a full check
 * started in the background, and the settings of the nightly check. Answers carry ids, names and numbers only, never a
 * storage key or a path; the audit only the kind of the check and the changed setting.
 */
class ArchiveCheckController extends Controller
{
    public function __construct(
        private readonly ArchiveCheck $check,
        private readonly ArchiveCheckSummary $summary,
        private readonly ArchiveCheckSettings $settings,
        private readonly StuckTexts $texts,
        private readonly MissingThumbnails $missingThumbnails,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Progress of a running check, the last finished one and its errors and warnings by pages (ids and numbers only).
     */
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000']]);

        return response()->json(['data' => [
            ...$this->summary->report((int) ($data['page'] ?? 1)),
            'texts' => $this->texts->counts(),
            'settings' => $this->settings->overview(),
        ]]);
    }

    /**
     * A full check (the content of every file) in the background; 409 while a check runs.
     */
    public function run(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $run = $this->check->startInBackground(ArchiveCheckRun::FULL, 'admin', null, $user->id);
        if ($run === null) {
            $active = $this->check->active();

            return response()->json(['message' => __('dms.system.archive.already_running'), 'code' => 'already_running', 'data' => ['run' => $active === null ? null : ArchiveCheckSummary::progress($active)]], 409);
        }

        $this->audit->recordSystemAdmin($request, AuditEventType::SystemArchiveCheckRequested, ['kind' => ArchiveCheckRun::FULL]);

        return response()->json(['data' => ['run' => ArchiveCheckSummary::progress($run->refresh())]], 202);
    }

    /**
     * Queues the missing thumbnails in the attachment queue (part D): at most retry_failed_limit a click, by id. 409
     * while thumbnails are switched off, and while an attachment job waits (new attachments never wait behind thousands
     * of thumbnails, and the next click takes the next ones). Only the count is audited.
     */
    public function thumbnails(Request $request): JsonResponse
    {
        if (! Thumbnails::enabled()) {
            return response()->json(['message' => __('dms.system.archive.thumbnails_off'), 'code' => 'thumbnails_off'], 409);
        }
        if ($this->texts->attachmentJobsWait()) {
            return response()->json(['message' => __('dms.system.archive.thumbnails_busy'), 'code' => 'queue_busy'], 409);
        }

        $result = $this->missingThumbnails->queue((int) config('contexico.extraction.retry_failed_limit'));
        $this->audit->recordSystemAdmin($request, AuditEventType::SystemArchiveThumbnailsRequested, ['count' => $result['queued']]);

        return response()->json(['data' => $result], 202);
    }

    /**
     * The nightly check settings with the server timezone, the automatic amount and the next run.
     */
    public function settings(): JsonResponse
    {
        return response()->json(['data' => $this->settings->overview()]);
    }

    /**
     * Changes the nightly check settings (on/off, time, fixed or automatic amount); audited only on a real change.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'required', 'boolean:strict'],
            'time' => ['sometimes', 'required', self::time(...)],
            'limit_gb' => ['sometimes', 'required', self::limit(...)],
        ], [
            'time.required' => __('dms.settings.archive_check.invalid_time'),
            'limit_gb.required' => __('dms.settings.archive_check.invalid_limit', ['max' => ArchiveCheckSettings::MAX_GB]),
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (array_key_exists('enabled', $data)) {
            $this->settings->setEnabled($request, $user, (bool) $data['enabled']);
        }
        if (array_key_exists('time', $data)) {
            $this->settings->setTime($request, $user, (string) $data['time']);
        }
        if (array_key_exists('limit_gb', $data)) {
            $this->settings->setLimit($request, $user, is_int($data['limit_gb']) ? $data['limit_gb'] : ArchiveCheckSettings::AUTOMATIC);
        }

        return $this->settings();
    }

    /**
     * A time of day HH:MM from 00:00 to 23:59.
     */
    private static function time(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match(ArchiveCheckSettings::TIME_PATTERN, $value) !== 1) {
            $fail(__('dms.settings.archive_check.invalid_time'));
        }
    }

    /**
     * Automatic or a whole number of GB from 1 to ArchiveCheckSettings::MAX_GB given as a JSON number ("3", 2.5 and
     * null are refused).
     */
    private static function limit(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== ArchiveCheckSettings::AUTOMATIC && (! is_int($value) || $value < 1 || $value > ArchiveCheckSettings::MAX_GB)) {
            $fail(__('dms.settings.archive_check.invalid_limit', ['max' => ArchiveCheckSettings::MAX_GB]));
        }
    }
}
