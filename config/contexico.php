<?php

use App\Classification\ExternalSuggestionProvider;
use App\Classification\RulesSuggestionProvider;

$attachmentMaxKb = (int) env('DOCUMENTS_MAX_FILE_SIZE_KB', 20480);

return [
    'admin' => [
        'name' => env('ADMIN_NAME', 'Administrator'),
        'email' => env('ADMIN_EMAIL', 'admin@example.com'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    'documents' => [
        'disk' => env('DOCUMENTS_DISK', 'documents'),
        'max_file_size_kb' => $attachmentMaxKb,
        'allowed_types' => array_values(array_filter(array_map('trim', explode(',', strtolower((string) env('DOCUMENTS_ALLOWED_TYPES', 'pdf,docx,xlsx,pptx,odt,ods,odp,png,jpg,txt')))))),
        'max_files' => (int) env('DOCUMENTS_MAX_FILES', 20),
        'uploads_per_minute' => (int) env('DOCUMENTS_UPLOADS_PER_MINUTE', 20),
        'per_page' => 25,
        'max_per_page' => 100,
        'filter_statement_seconds' => 5,
        'filter_fields_per_minute' => (int) env('FILTER_FIELDS_PER_MINUTE', 60),
        'filter_assistant_per_minute' => (int) env('FILTER_ASSISTANT_PER_MINUTE', 10),
        'document_assistant_per_minute' => (int) env('DOCUMENT_ASSISTANT_PER_MINUTE', 10),
    ],

    'extraction' => [
        'enabled' => (bool) env('EXTRACTION_ENABLED', true),
        'ocr_enabled' => (bool) env('OCR_ENABLED', true),
        'pdftotext' => env('PDFTOTEXT_BIN', 'pdftotext'),
        'pdftoppm' => env('PDFTOPPM_BIN', 'pdftoppm'),
        'tesseract' => env('TESSERACT_BIN', 'tesseract'),
        'ocr_languages' => env('OCR_LANGUAGES', 'ces+eng'),
        'ocr_max_pages' => (int) env('OCR_MAX_PAGES', 50),
        'ocr_max_pixels' => (int) env('OCR_MAX_PIXELS', 50000000),
        'timeout' => (int) env('EXTRACTION_TIMEOUT_SECONDS', 300),
        'max_text_bytes' => (int) env('EXTRACTION_MAX_TEXT_BYTES', 2097152),
        'min_chars_per_page' => 20,
        'tries' => 3,
        'temp_dir' => storage_path('app/tmp/extraction'),
        'retry_failed_limit' => 500,
        'failed_list_limit' => 50,
        'nice' => 10,
        'threads' => 1,
        'php' => env('PHP_CLI_BIN') ?: (in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? PHP_BINARY : PHP_BINDIR.'/php'),
        'package' => [
            'entries' => 10000,
            'unpacked_bytes' => 100 * 1024 * 1024,
            'ratio_threshold_bytes' => 10 * 1024 * 1024,
            'ratio' => 100,
            'cells' => 1000000,
            'timeout' => 120,
            'memory_mb' => 256,
            'address_space_mb' => 512,
            'nice' => 10,
        ],
    ],

    'thumbnails' => [
        'enabled' => (bool) env('THUMBNAILS_ENABLED', true),
        'disk' => env('THUMBNAILS_DISK', 'thumbnails'),
        'convert' => env('CONVERT_BIN', 'convert'),
        'width' => 480,
        'height' => 680,
        'timeout' => (int) env('THUMBNAILS_TIMEOUT_SECONDS', 30),
        'memory_mb' => (int) env('THUMBNAILS_MEMORY_MB', 512),
        'per_minute' => (int) env('THUMBNAILS_PER_MINUTE', 600),
        'nice' => 10,
    ],

    'queue' => [
        'nice' => 5,
    ],

    'archive_check' => [
        'batch_seconds' => 60,
    ],

    'document_batches' => [
        'sync_max' => 50,
        'sync_seconds' => 5,
        'part_size' => 50,
        'part_seconds' => 15,
        'dead_after_seconds' => 900,
        'lock_wait_seconds' => 10,
        'samples' => 20,
        'per_minute' => 30,
    ],

    'inbox' => [
        'enabled' => (bool) env('INBOX_ENABLED', false),
        'path' => (string) env('INBOX_PATH', ''),
        'processed_path' => (string) env('INBOX_PROCESSED_PATH', ''),
        'rejected_path' => (string) env('INBOX_REJECTED_PATH', ''),
        'processed_dir' => '_zpracovano',
        'rejected_dir' => '_odmitnuto',
        'archive_depth' => env('INBOX_ARCHIVE_DEPTH', 'month'),
        'settle_seconds' => (int) env('INBOX_SETTLE_SECONDS', 30),
        'batch_size' => (int) env('INBOX_BATCH_SIZE', 100),
        'stability_check_ms' => 1000,
        'max_attempts' => 3,
        'stale_minutes' => 10,
        'lock_seconds' => 900,
        'retry_lock_wait_seconds' => 30,
        'failed_list_limit' => 50,
        'per_page' => 25,
        'max_per_page' => 100,
        'admin_per_minute' => (int) env('INBOX_ADMIN_PER_MINUTE', 30),
    ],

    /*
     * Import from email (milestone 30, T4): fixed limits without a variable of .env (R1), except the test addresses of
     * the sign-in with Microsoft 365 (milestone 33, T6); mailboxes and their options are set in the administration. An
     * attachment is limited like an upload (documents.max_file_size_kb); a message is limited by its size on the
     * server, where attachments are encoded (base64), so the limit of a message is derived from it (attachment limit x
     * 1.4 + 2 MiB, 30 MiB for 20 MB; refinement 3).
     */
    'mail' => [
        'fetch_minutes' => 5,
        'messages_per_run' => 50,
        'message_max_bytes' => intdiv(max(0, $attachmentMaxKb) * 1024 * 14, 10) + 2 * 1024 * 1024,
        'attachments_per_message' => 20,
        'mime_depth' => 10,
        'connect_timeout' => 30,
        'test_timeout' => 10,
        'test_total_seconds' => 20,
        'run_seconds' => 240,
        'lookback_days' => 7,
        'temp_dir' => storage_path('app/tmp/mail'),
        'folders_max' => 500,
        'token_timeout' => 15,
        'ms_test' => [
            'authorize_url' => (string) env('MAIL_MS_TEST_AUTHORIZE_URL', ''),
            'token_url' => (string) env('MAIL_MS_TEST_TOKEN_URL', ''),
            'imap' => (string) env('MAIL_MS_TEST_IMAP', ''),
        ],
        /*
         * The memory a process may hold while it reads the answer of a mail server, when PHP runs without
         * memory_limit (-1); with a memory_limit the ceiling is 75 % of it. Above the ceiling the connection ends with
         * server_error instead of the process.
         */
        'memory_ceiling_bytes' => 512 * 1024 * 1024,
    ],

    'app_per_minute' => max(1, (int) env('API_PER_MINUTE', 300)),

    'login_per_minute' => max(1, (int) env('LOGIN_PER_MINUTE', 5)),

    'version' => '0.34.4',

    'locales' => ['cs', 'en'],

    'modules' => [
        'enabled' => (bool) env('MODULES_ENABLED', false),
        'path' => (string) env('MODULES_PATH', ''),
        'manifest_max_bytes' => max(1024, (int) env('MODULES_MANIFEST_MAX_BYTES', 65536)),
        'allow_private_network' => (bool) env('MODULES_ALLOW_PRIVATE_NETWORK', false),
        'webhook_timeout_seconds' => max(1, (int) env('MODULES_WEBHOOK_TIMEOUT_SECONDS', 10)),
        'webhook_backoff_seconds' => array_values(array_filter(array_map('intval', explode(',', (string) env('MODULES_WEBHOOK_BACKOFF_SECONDS', '60,300,1800,7200,43200'))), fn (int $s) => $s > 0)),
        'webhook_retention_days' => max(1, (int) env('MODULES_WEBHOOK_RETENTION_DAYS', 30)),
        'scan_lock_seconds' => 300,
        'linking_words_timeout_seconds' => 30,
        'reports_timeout_seconds' => 10,
        'filter_assistant_timeout_seconds' => 20,
        'document_assistant_timeout_seconds' => 60,
    ],

    /*
     * Summary statistics of the external API for modules with stats:read (milestone 20) and the Reporty page.
     */
    'stats' => [
        'per_minute' => 60,
        'statement_seconds' => 5,
        'max_rows' => 1000,
    ],

    'reports' => [
        'csv_per_minute' => 6,
        'csv_max_rows' => 10000,
        'csv_seconds' => 30,
    ],

    'ext_api' => [
        'per_minute' => max(1, (int) env('EXT_API_PER_MINUTE', 600)),
        'suggestion_evidence_max' => max(1, (int) env('EXT_SUGGESTION_EVIDENCE_MAX', 200)),
        'page_default' => 50,
        'page_max' => 100,
    ],

    'users' => [
        'temp_password_length' => max(12, (int) env('TEMP_PASSWORD_LENGTH', 16)),
        'password_min_length' => 10,
        'per_page' => 25,
        'max_per_page' => 100,
        'secrets_per_minute' => max(1, (int) env('USER_SECRETS_PER_MINUTE', 10)),
        'password_change_per_minute' => 5,
    ],

    'audit' => [
        'page_default' => 50,
        'page_max' => max(1, (int) env('AUDIT_PAGE_MAX', 100)),
        'history_default' => 20,
        'activity' => 10,
        'max_range_days' => 366,
    ],

    'classification' => [
        'enabled' => (bool) env('CLASSIFY_ENABLED', true),
        'max_rules' => (int) env('CLASSIFY_MAX_RULES', 200),
        'max_conditions' => (int) env('CLASSIFY_MAX_CONDITIONS', 10),
        'text_limit' => (int) env('CLASSIFY_TEXT_LIMIT', 50000),
        'regex_backtrack_limit' => (int) env('CLASSIFY_REGEX_BACKTRACK_LIMIT', 100000),
        'line_gap' => max(2, (int) env('CLASSIFY_LINE_GAP', 3)),
        'max_field_rules' => 100,
        'recompute_limit' => 2000,
        'preview_chars' => 5000,
        'test_per_minute' => (int) env('CLASSIFY_TEST_PER_MINUTE', 30),
        'providers' => [RulesSuggestionProvider::class, ExternalSuggestionProvider::class],
    ],

    'search' => [
        'max_query_length' => 200,
        'per_page' => 20,
        'max_per_page' => 100,
        'per_minute' => (int) env('SEARCH_PER_MINUTE', 60),
        'indexing_per_minute' => (int) env('INDEXING_PER_MINUTE', 30),
        'snippet_length' => 160,
        'max_token_size' => 84,
        'summary_weight' => (float) env('SEARCH_SUMMARY_WEIGHT', 2),
    ],

    'workflow' => [
        'max_levels' => (int) env('WORKFLOW_MAX_LEVELS', 5),
        'max_approvers_per_level' => (int) env('WORKFLOW_MAX_APPROVERS_PER_LEVEL', 10),
        'comment_max' => 2000,
        'reject_comment_min' => 5,
        'level_name_max' => 255,
    ],

    /*
     * Services started at boot by `php artisan contexico:services` (one @reboot entry in the crontab, see the
     * administrator guide). The administrator only switches them on and off in Settings. Built-in services are
     * listed here; other ones (modules, local models) are described by JSON files in SERVICES_PATH, which only the
     * server administrator writes. {php} is the PHP binary that runs the supervisor, cwd is relative to the project.
     */
    'services' => [
        'poll_seconds' => max(1, (int) env('SERVICES_POLL_SECONDS', 5)),
        'path' => env('SERVICES_PATH', storage_path('services')),
        'status_file' => storage_path('framework/services-status.json'),
        'lock_file' => storage_path('framework/services.lock'),
        'list' => [
            'queue' => [
                'command' => ['{php}', 'artisan', 'queue:work', '--queue=default', '--name=default', '--sleep=3', '--timeout=330', '--tries=3', '--max-time=3600'], 'cwd' => '', 'default' => true,
                'detect' => '/(^|\x00)artisan\x00queue:(listen|work)(?![^\n]*\x00--once)(?![^\n]*\x00--queue(=|\x00)(?!([^,\x00]*,)*default(,|\x00|$)))/',
                'workers' => [
                    'command' => ['{php}', 'artisan', 'queue:work', '--queue=extraction', '--name=extraction-{n}', '--sleep=3', '--timeout=330', '--tries=3', '--max-time=3600'],
                    'detect' => '/(^|\x00)artisan\x00queue:work(?![^\n]*\x00--once)(?=[^\n]*\x00--name(=|\x00)extraction-{n}(\x00|$))/',
                    'max' => 4,
                ],
            ],
            'scheduler' => ['command' => ['{php}', 'artisan', 'schedule:work'], 'cwd' => '', 'default' => true, 'detect' => '/(^|\x00)artisan\x00schedule:work/'],
            'web' => ['command' => ['{php}', 'artisan', 'serve', '--host=127.0.0.1', '--port='.(int) env('SERVICES_WEB_PORT', 8000), '--no-reload'], 'cwd' => '', 'default' => false, 'detect' => '/(^|\x00)artisan\x00serve/', 'env' => ['PHP_CLI_SERVER_WORKERS' => (string) max(1, (int) env('SERVICES_WEB_WORKERS', 2))]],
        ],
    ],

    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),
];
