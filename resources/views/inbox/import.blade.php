@extends('layouts.app')
@section('title', __('dms.inbox.import.title'))
@section('active', 'inbox-import')
@section('content')
<div x-data="inboxImport()">
    <div class="toolbar">
        <h2>{{ __('dms.inbox.import.title') }}</h2>
    </div>

    <section class="import-part" id="import-folder">
        <div class="toolbar">
            <h3>{{ __('dms.inbox.import.folder_part') }}</h3>
            <button type="button" id="inbox-scan" :disabled="busy" @click="scan()">{{ __('dms.inbox.import.scan') }}</button>
        </div>
        <div class="error" x-show="error" x-text="error" x-cloak></div>
        <div class="success" x-show="message" x-text="message" x-cloak></div>
        <div class="soon" id="inbox-scan-progress" x-show="pending" x-cloak x-text="queueStalled ? t.queueStalled : t.scanRunning"></div>
        <p x-show="loading">{{ __('dms.common.loading') }}</p>

        <template x-if="info">
            <div>
                <dl class="details">
                    <dt>{{ __('dms.inbox.import.path') }}</dt><dd><code id="inbox-path" x-text="info.path || '–'"></code></dd>
                    <dt>{{ __('dms.inbox.import.last_run') }}</dt>
                    <dd id="inbox-last-run">
                        <span x-show="!info.last_run">{{ __('dms.inbox.import.never_run') }}</span>
                        <span x-show="info.last_run" x-text="info.last_run && (formatDateTime(info.last_run.finished_at) + ' – ' + (t.results[info.last_run.result] || info.last_run.result) + ': ' + summary(info.last_run))"></span>
                    </dd>
                </dl>
                <div class="indexing-warnings" id="inbox-config">
                    <div class="soon" x-show="!info.enabled">{{ __('dms.inbox.import.disabled') }}</div>
                    <template x-for="problem in info.problems" :key="problem.target + problem.code"><div class="soon" data-problem x-text="describe(problem)"></div></template>
                    <template x-for="warning in info.warnings" :key="warning.target + warning.code"><div class="soon" data-warning x-text="describe(warning)"></div></template>
                    <div class="success" x-show="info.enabled && info.problems.length === 0">{{ __('dms.inbox.import.config_ok') }}</div>
                </div>
            </div>
        </template>
    </section>

    <section class="import-part" id="mailboxes" x-data="mailboxes()">
        <div class="toolbar">
            <h3>{{ __('dms.inbox.import.mailboxes.title') }}</h3>
            <button type="button" id="mailbox-new" :disabled="editor !== null" @click="startCreate()"><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon('add')"></use></svg>{{ __('dms.inbox.import.mailboxes.add') }}</button>
        </div>
        <p class="hint">{{ __('dms.inbox.import.mailboxes.intro') }}</p>
        <p class="hint" id="mailbox-limits" x-show="limits" x-text="limitsText()" x-cloak></p>
        <div class="error" id="mailbox-error" role="alert" x-show="error" x-text="error" x-cloak></div>
        <div class="hint warning" id="mailbox-error-hint" role="status" x-show="error && errorHint" x-text="errorHint" x-cloak></div>
        <div class="success" id="mailbox-message" role="status" x-show="message" x-text="message" x-cloak></div>
        <div class="soon" id="mailbox-scheduler" role="status" x-show="schedulerStalled()" x-cloak x-text="t.schedulerStalled"></div>
        <div class="soon" id="mailbox-fetch-waiting" role="status" x-show="waitedOut && anyPending()" x-cloak x-text="t.fetchWaiting"></div>
        <div class="soon" id="mailbox-ms-https" x-show="microsoftShown() && !redirectAllowed" x-cloak x-text="t.errors.ms_https_required"></div>
        <div class="soon" id="mailbox-ms-origin" x-show="microsoftShown() && redirectAllowed && wrongOrigin()" x-cloak><span id="mailbox-ms-origin-text" x-text="originText()"></span> <a id="mailbox-ms-origin-link" :href="originUrl()">{{ __('dms.inbox.import.mailboxes.microsoft.open_origin') }}</a></div>
        <div id="mailbox-ms-result" role="status" aria-live="polite">
            <template x-if="returned">
                <div :class="{connected: 'success', connected_off: 'soon', error: 'error'}[returned.kind]" :data-result="returned.kind">
                    <div id="mailbox-ms-result-text" x-text="returned.text"></div>
                    <div id="mailbox-ms-result-code" x-show="returned.aadsts" x-text="returned.aadsts ? t.ms.support_code.replace(':code', returned.aadsts) : ''"></div>
                </div>
            </template>
        </div>
        <p id="mailbox-ms-result-actions" x-show="returnedAccount()" x-cloak>
            <button type="button" class="small" id="mailbox-ms-result-reconnect" :disabled="busy || !canConnect()" @click="connect(returnedAccount())"><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon('link')"></use></svg>{{ __('dms.inbox.import.mailboxes.microsoft.reconnect') }}</button>
        </p>

        <template x-if="editor">
            <form class="form-panel" id="mailbox-editor" novalidate @submit.prevent="submit()">
                <h4 x-text="editor.id ? t.editTitle : t.new"></h4>
                <div class="error" id="mailbox-form-error" role="alert" x-show="formError" x-text="formError"></div>
                <div class="hint warning" id="mailbox-form-hint" role="status" x-show="formError && formHint" x-text="formHint"></div>

                <label for="mailbox-name">{{ __('dms.inbox.import.mailboxes.fields.name') }}</label>
                <input type="text" id="mailbox-name" maxlength="120" autocomplete="off" x-model="editor.name">
                <div class="field-error" x-show="errors.name" x-text="errors.name && errors.name[0]"></div>

                <label for="mailbox-auth">{{ __('dms.inbox.import.mailboxes.fields.auth') }}</label>
                <select id="mailbox-auth" x-model="editor.auth" @change="chooseAuth($event.target.value)" :aria-describedby="disconnecting() ? 'mailbox-ms-disconnect-hint' : null">
                    @foreach (['password', 'microsoft'] as $auth)
                        <option value="{{ $auth }}">{{ __('dms.inbox.import.mailboxes.fields.auths.'.$auth) }}</option>
                    @endforeach
                </select>
                <div class="field-error" x-show="errors.auth" x-text="errors.auth && errors.auth[0]"></div>
                <p class="hint warning" id="mailbox-ms-disconnect-hint" x-show="disconnecting()">{{ __('dms.inbox.import.mailboxes.microsoft.disconnect_warning') }}</p>

                <div id="mailbox-server" x-show="!isMicrosoft()">
                    <label for="mailbox-host">{{ __('dms.inbox.import.mailboxes.fields.host') }}</label>
                    <input type="text" id="mailbox-host" maxlength="255" autocomplete="off" spellcheck="false" x-model="editor.host">
                    <div class="field-error" x-show="errors.host" x-text="errors.host && errors.host[0]"></div>

                    <label for="mailbox-encryption">{{ __('dms.inbox.import.mailboxes.fields.encryption') }}</label>
                    <select id="mailbox-encryption" x-model="editor.encryption" @change="defaultPort($event.target.value)">
                        @foreach (['ssl', 'starttls', 'none'] as $encryption)
                            <option value="{{ $encryption }}">{{ __('dms.inbox.import.mailboxes.fields.encryptions.'.$encryption) }}</option>
                        @endforeach
                    </select>
                    <div class="field-error" x-show="errors.encryption" x-text="errors.encryption && errors.encryption[0]"></div>

                    <label for="mailbox-port">{{ __('dms.inbox.import.mailboxes.fields.port') }}</label>
                    <input type="number" id="mailbox-port" min="1" max="65535" x-model="editor.port">
                    <div class="field-error" x-show="errors.port" x-text="errors.port && errors.port[0]"></div>

                    <label class="check"><input type="checkbox" id="mailbox-private-network" x-model="editor.private_network"> {{ __('dms.inbox.import.mailboxes.fields.private_network') }}</label>
                    <p class="hint">{{ __('dms.inbox.import.mailboxes.fields.private_network_hint') }}</p>
                </div>

                <div id="mailbox-microsoft" x-show="isMicrosoft()">
                    <label for="mailbox-ms-client-id">{{ __('dms.inbox.import.mailboxes.microsoft.client_id') }}</label>
                    <input type="text" id="mailbox-ms-client-id" maxlength="64" autocomplete="off" spellcheck="false" x-model="editor.ms_client_id" :aria-invalid="errors.ms_client_id ? 'true' : null" :aria-describedby="errors.ms_client_id ? 'mailbox-ms-client-id-error mailbox-ms-client-id-hint' : 'mailbox-ms-client-id-hint'">
                    <div class="field-error" id="mailbox-ms-client-id-error" x-show="errors.ms_client_id" x-text="errors.ms_client_id && errors.ms_client_id[0]"></div>
                    <p class="hint" id="mailbox-ms-client-id-hint">{{ __('dms.inbox.import.mailboxes.microsoft.client_id_hint') }}</p>

                    <label for="mailbox-ms-tenant">{{ __('dms.inbox.import.mailboxes.microsoft.tenant') }}</label>
                    <input type="text" id="mailbox-ms-tenant" maxlength="255" autocomplete="off" spellcheck="false" x-model="editor.ms_tenant" :aria-invalid="errors.ms_tenant ? 'true' : null" :aria-describedby="errors.ms_tenant ? 'mailbox-ms-tenant-error mailbox-ms-tenant-hint' : 'mailbox-ms-tenant-hint'">
                    <div class="field-error" id="mailbox-ms-tenant-error" x-show="errors.ms_tenant" x-text="errors.ms_tenant && errors.ms_tenant[0]"></div>
                    <p class="hint" id="mailbox-ms-tenant-hint">{{ __('dms.inbox.import.mailboxes.microsoft.tenant_hint') }}</p>

                    <label for="mailbox-ms-mailbox">{{ __('dms.inbox.import.mailboxes.microsoft.mailbox') }}</label>
                    <input type="text" id="mailbox-ms-mailbox" maxlength="255" autocomplete="off" spellcheck="false" x-model="editor.ms_mailbox" :aria-invalid="errors.username ? 'true' : null" :aria-describedby="errors.username ? 'mailbox-ms-mailbox-error mailbox-ms-mailbox-hint' : 'mailbox-ms-mailbox-hint'">
                    <div class="field-error" id="mailbox-ms-mailbox-error" x-show="errors.username" x-text="errors.username && errors.username[0]"></div>
                    <p class="hint" id="mailbox-ms-mailbox-hint">{{ __('dms.inbox.import.mailboxes.microsoft.mailbox_hint') }}</p>

                    <label for="mailbox-redirect-uri">{{ __('dms.inbox.import.mailboxes.microsoft.redirect_uri') }}</label>
                    <div class="copy-field">
                        <input type="text" id="mailbox-redirect-uri" readonly spellcheck="false" :value="redirectUri" aria-describedby="mailbox-redirect-uri-hint">
                        <button type="button" class="small secondary" id="mailbox-redirect-copy" :disabled="!redirectUri" @click="copyRedirect()">{{ __('dms.inbox.import.mailboxes.microsoft.copy') }}</button>
                        <span class="hint" id="mailbox-redirect-copied" role="status" aria-live="polite" x-text="copied"></span>
                    </div>
                    <p class="hint" id="mailbox-redirect-uri-hint">{{ __('dms.inbox.import.mailboxes.microsoft.redirect_uri_hint') }}</p>
                </div>

                <div id="mailbox-password-login" x-show="!isMicrosoft()">
                    <label for="mailbox-username">{{ __('dms.inbox.import.mailboxes.fields.username') }}</label>
                    <input type="text" id="mailbox-username" maxlength="255" autocomplete="off" spellcheck="false" x-model="editor.username">
                    <div class="field-error" x-show="errors.username" x-text="errors.username && errors.username[0]"></div>

                    <label for="mailbox-secret">{{ __('dms.inbox.import.mailboxes.fields.secret') }}</label>
                    <input type="password" id="mailbox-secret" maxlength="1024" autocomplete="new-password" x-model="editor.secret" :placeholder="editor.secret_set ? '••••••••••••' : ''">
                    <p class="hint" id="mailbox-secret-state" x-text="secretState()"></p>
                    <div class="field-error" x-show="errors.secret" x-text="errors.secret && errors.secret[0]"></div>
                </div>

                <p x-show="editorTestable()">
                    <button type="button" class="secondary" id="mailbox-test" :disabled="busy" @click="testEditor()"><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon('sync')"></use></svg>{{ __('dms.inbox.import.mailboxes.test') }}</button>
                </p>
                <div id="mailbox-test-result" role="status" x-show="check" x-cloak :class="check && check.ok === true ? 'success' : (check && check.ok === false ? 'error' : 'soon')" x-text="check && check.text"></div>
                <div class="hint warning" id="mailbox-test-hint" role="status" x-show="check && check.hint" x-cloak x-text="check && check.hint"></div>

                <label for="mailbox-folder">{{ __('dms.inbox.import.mailboxes.fields.folder') }}</label>
                <input type="text" id="mailbox-folder" maxlength="255" autocomplete="off" list="mailbox-folders" x-model="editor.folder">
                <datalist id="mailbox-folders"><template x-for="folder in folders" :key="folder"><option :value="folder"></option></template></datalist>
                <p class="hint">{{ __('dms.inbox.import.mailboxes.fields.folder_hint') }}</p>
                <div class="field-error" x-show="errors.folder" x-text="errors.folder && errors.folder[0]"></div>

                <fieldset class="picker" id="mailbox-after-action">
                    <legend>{{ __('dms.inbox.import.mailboxes.fields.after_action') }}</legend>
                    <label class="check"><input type="radio" id="mailbox-after-move" name="mailbox-after-action" value="move" x-model="editor.after_action"> {{ __('dms.inbox.import.mailboxes.fields.after_actions.move') }}</label>
                    <label class="check"><input type="radio" id="mailbox-after-seen" name="mailbox-after-action" value="seen" x-model="editor.after_action"> {{ __('dms.inbox.import.mailboxes.fields.after_actions.seen') }}</label>
                    <p class="hint">{{ __('dms.inbox.import.mailboxes.fields.after_action_hint') }}</p>
                </fieldset>
                <div x-show="editor.after_action === 'move'">
                    <label for="mailbox-processed-folder">{{ __('dms.inbox.import.mailboxes.fields.processed_folder') }}</label>
                    <input type="text" id="mailbox-processed-folder" maxlength="255" autocomplete="off" list="mailbox-folders" placeholder="Contexico/Processed" x-model="editor.processed_folder">
                    <p class="hint">{{ __('dms.inbox.import.mailboxes.fields.processed_folder_hint') }}</p>
                </div>
                <div class="field-error" x-show="errors.processed_folder" x-text="errors.processed_folder && errors.processed_folder[0]"></div>

                <ul class="hint" id="mailbox-help" x-show="!isMicrosoft()">
                    <li>{{ __('dms.inbox.import.mailboxes.help.gmail') }}</li>
                    <li>{{ __('dms.inbox.import.mailboxes.help.seznam') }}</li>
                    <li>{{ __('dms.inbox.import.mailboxes.help.own') }}</li>
                </ul>
                <div id="mailbox-ms-help" x-show="isMicrosoft()">
                    <ol class="hint" id="mailbox-ms-steps">
                        <li>{{ __('dms.inbox.import.mailboxes.microsoft.steps.register') }}</li>
                        <li>{{ __('dms.inbox.import.mailboxes.microsoft.steps.ids') }}</li>
                        <li>{{ __('dms.inbox.import.mailboxes.microsoft.steps.connect') }}</li>
                    </ol>
                    <p class="hint" id="mailbox-ms-manual">{{ __('dms.inbox.import.mailboxes.microsoft.manual') }}</p>
                </div>

                <button type="submit" id="mailbox-save" x-show="!newMicrosoft() || !canConnect()" :disabled="busy">{{ __('dms.inbox.import.mailboxes.save') }}</button>
                <button type="submit" id="mailbox-save-connect" x-show="newMicrosoft()" :disabled="busy || !canConnect()"><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon('link')"></use></svg>{{ __('dms.inbox.import.mailboxes.microsoft.save_connect') }}</button>
                <button type="button" class="secondary" @click="cancel()">{{ __('dms.inbox.import.mailboxes.cancel') }}</button>
            </form>
        </template>

        <p x-show="loading">{{ __('dms.common.loading') }}</p>
        <p class="hint" id="mailboxes-empty" x-show="!loading && accounts.length === 0" x-cloak>{{ __('dms.inbox.import.mailboxes.empty') }}</p>
        <table id="mailboxes-table" x-show="accounts.length > 0" x-cloak>
            <thead><tr><th>{{ __('dms.inbox.import.mailboxes.columns.mailbox') }}</th><th>{{ __('dms.inbox.import.mailboxes.columns.state') }}</th><th>{{ __('dms.inbox.import.mailboxes.columns.last_run') }}</th><th></th></tr></thead>
            <tbody>
                <template x-for="account in accounts" :key="account.id">
                    <tr :data-mailbox="account.id">
                        <td>
                            <strong data-mailbox-name x-text="account.name"></strong>
                            <div class="hint" data-mailbox-target x-text="target(account)"></div>
                            <div class="hint" data-mailbox-account x-show="accountLine(account)" x-text="accountLine(account)"></div>
                        </td>
                        <td>
                            <span class="chip mailbox-state" data-mailbox-state :data-state="state(account)"><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon(stateIcon(account))"></use></svg><span x-text="t.states[state(account)]"></span></span>
                            <div class="hint warning" data-mailbox-connection x-show="connectionHint(account)" x-text="connectionHint(account)"></div>
                            <div class="hint warning" data-mailbox-last-error x-show="account.last_error && !repeatsConnection(account)" x-text="lastError(account)"></div>
                            <div class="hint warning" data-mailbox-hint x-show="account.last_error && account.last_error_hint" x-text="t.hints[account.last_error_hint] || ''"></div>
                            <div class="hint warning" data-mailbox-secret x-show="!isMicrosoftAccount(account) && account.secret_state === 'unreadable'" x-text="t.errors.secret_unreadable"></div>
                            <div class="hint warning" data-mailbox-notice x-show="account.notice" x-text="t.notices[account.notice] || account.notice"></div>
                            <div class="hint" data-mailbox-importing x-show="account.importing > 0" x-text="t.importing.replace(':count', account.importing)"></div>
                            <div class="hint" data-mailbox-fetching role="status" x-show="pending(account)" x-text="t.fetching"></div>
                        </td>
                        <td data-mailbox-last-run x-text="lastRun(account)"></td>
                        <td class="actions">
                            <span class="row-actions">
                                <button type="button" class="small secondary" data-action="edit" :aria-label="rowLabel('edit', account)" :disabled="busy || editor !== null" @click="startEdit(account)">{{ __('dms.inbox.import.mailboxes.edit') }}</button>
                                <button type="button" class="small secondary" data-action="test" :aria-label="rowLabel('test', account)" x-show="testable(account)" :disabled="busy" @click="testRow(account)">{{ __('dms.inbox.import.mailboxes.test') }}</button>
                                <button type="button" class="small" data-action="connect" :aria-label="rowLabel(connectAction(account), account)" x-show="isMicrosoftAccount(account)" :disabled="busy || !canConnect()" @click="connect(account)" x-text="connectAction(account) === 'connect' ? t.ms.connect : t.ms.reconnect"></button>
                                <button type="button" class="small" data-action="fetch" :aria-label="rowLabel('fetch', account)" x-show="account.enabled" :disabled="busy || pending(account)" @click="fetchNow(account)">{{ __('dms.inbox.import.mailboxes.fetch') }}</button>
                                <button type="button" class="small" data-action="enable" :aria-label="rowLabel('enable', account)" x-show="!account.enabled && switchable(account)" :disabled="busy" @click="setEnabled(account, true)">{{ __('dms.inbox.import.mailboxes.enable') }}</button>
                                <button type="button" class="small secondary" data-action="disable" :aria-label="rowLabel('disable', account)" x-show="account.enabled" :disabled="busy" @click="setEnabled(account, false)">{{ __('dms.inbox.import.mailboxes.disable') }}</button>
                                <button type="button" class="small danger" data-action="delete" :aria-label="rowLabel('delete', account)" :disabled="busy" @click="remove(account)">{{ __('dms.inbox.import.mailboxes.delete') }}</button>
                            </span>
                            <div data-test-result role="status" x-show="results[account.id]" :class="results[account.id] && results[account.id].ok === true ? 'success' : (results[account.id] && results[account.id].ok === false ? 'error' : 'soon')" x-text="results[account.id] && results[account.id].text"></div>
                            <div class="hint warning" data-test-hint role="status" x-show="results[account.id] && results[account.id].hint" x-text="results[account.id] && results[account.id].hint"></div>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </section>

    <section class="import-part" id="import-items">
        <template x-if="info">
            <div>
                <h3>{{ __('dms.inbox.import.items_part') }}</h3>
                <div class="soon" id="inbox-inactive" x-show="info.active === false" x-cloak>{{ __('dms.inbox.import.inactive') }}</div>
                <h4>{{ __('dms.inbox.import.counts') }}</h4>
                <div class="cards counts">
                    <template x-for="(count, status) in info.counts" :key="status">
                        <div class="card" :data-count="status"><div class="label" x-text="t.statuses[status]"></div><div class="value" x-text="count"></div></div>
                    </template>
                </div>

                <h4>{{ __('dms.inbox.import.failed') }}</h4>
                <p x-show="info.failed.length === 0">{{ __('dms.inbox.import.no_failed') }}</p>
                <table x-show="info.failed.length > 0" x-cloak id="inbox-failed">
                    <thead><tr><th>{{ __('dms.inbox.file_name') }}</th><th>{{ __('dms.indexing.error') }}</th><th>{{ __('dms.inbox.import.source') }}</th><th>{{ __('dms.inbox.import.archive') }}</th><th>{{ __('dms.indexing.attempts') }}</th><th></th></tr></thead>
                    <tbody>
                        <template x-for="row in info.failed" :key="row.id">
                            <tr :data-item="row.id">
                                <td><a :href="showUrl(row.id)" x-text="row.original_name"></a></td>
                                <td><code x-text="row.error_code"></code> <span x-text="t.errors[row.error_code] || ''"></span></td>
                                <td data-source :data-source-kind="row.source.kind" x-text="sourceName(row.source)"></td>
                                <td data-origin x-text="origin(row)"></td>
                                <td x-text="row.attempts"></td>
                                <td><button type="button" class="small" x-show="row.retryable" :disabled="busy" @click="retry(row)">{{ __('dms.inbox.retry') }}</button></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </template>
    </section>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function inboxImport() {
        const t = @js([
            'statuses' => __('dms.inbox.statuses'), 'errors' => __('dms.inbox.errors'), 'results' => __('dms.inbox.import.results'), 'summary' => __('dms.inbox.import.summary'),
            'archives' => __('dms.inbox.import.archives'), 'problem' => __('dms.inbox.import.problem'), 'targets' => __('dms.inbox.import.targets'), 'codes' => __('dms.inbox.import.codes'),
            'sources' => __('dms.inbox.import.sources'),
            'scanStarted' => __('dms.inbox.import.scan_started'), 'alreadyRunning' => __('dms.inbox.import.already_running'), 'retryStarted' => __('dms.inbox.retry_started'),
            'scanRunning' => __('dms.inbox.import.scan_running'), 'scanFinished' => __('dms.inbox.import.scan_finished'), 'queueStalled' => __('dms.inbox.import.queue_stalled'),
            'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        const showTemplate = @js(route('inbox.show', ['itemId' => '__ID__']));
        return {
            t, info: null, loading: true, busy: false, error: '', message: '', pending: false, queueStalled: false, polling: false,
            showUrl(itemId) { return showTemplate.replace('__ID__', itemId); },
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            describe(problem) { return t.problem.replace(':target', t.targets[problem.target] || problem.target).replace(':message', t.codes[problem.code] || problem.code); },
            summary(run) { return t.summary.replace(':imported', run.imported).replace(':rejected', run.rejected).replace(':skipped', run.skipped).replace(':failed', run.failed).replace(':pending', run.pending); },
            sourceName(source) { return source.kind === 'mail' ? (source.mailbox ? source.mailbox.name : t.sources.mail) : t.sources.folder; },
            origin(row) {
                if (row.source.kind !== 'mail') return row.archive ? t.archives[row.archive] : '–';
                return [row.source.from.address || row.source.from.name, row.source.subject].filter(Boolean).join(' · ') || '–';
            },
            async init() { await this.load(); if (this.pending) this.watch(); },
            async load() {
                try {
                    const r = await dms.request('GET', '/admin/inbox/status');
                    if (r.ok) { this.info = r.data.data; this.track(); } else this.error = r.status === 403 ? t.forbidden : t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            track() {
                const requested = this.info.scan_requested_at ? new Date(this.info.scan_requested_at) : null;
                const started = this.info.scan_started_at ? new Date(this.info.scan_started_at) : null;
                const finished = this.info.scan_finished_at ? new Date(this.info.scan_finished_at) : null;
                const wasPending = this.pending;
                this.pending = requested !== null && (finished === null || finished < requested);
                this.queueStalled = this.pending && (started === null || started < requested) && Date.now() - requested.getTime() > 60000;
                if (wasPending && !this.pending) this.message = t.scanFinished;
            },
            async watch() {
                if (this.polling) return;
                this.polling = true;
                try {
                    while (this.pending) {
                        await new Promise(resolve => setTimeout(resolve, 2000));
                        await this.load();
                    }
                } finally { this.polling = false; }
            },
            async scan() {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/admin/inbox/scan');
                    if (!r.ok) { this.error = r.status === 403 ? t.forbidden : t.loadFailed; return; }
                    this.message = r.data.data.result === 'already_running' ? t.alreadyRunning : t.scanStarted;
                    await this.load();
                    this.watch();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async retry(row) {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/inbox/' + row.id + '/retry');
                    if (!r.ok) { this.error = t.loadFailed; return; }
                    this.message = t.retryStarted;
                    await this.load();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    const microsoftReturn = (() => {
        const query = new URLSearchParams(window.location.search);
        if (!['ms_result', 'ms_mailbox', 'ms_aadsts', 'ms_test'].some((name) => query.has(name))) return null;
        window.history.replaceState(null, '', window.location.pathname);
        const known = @js([...array_keys((array) __('dms.inbox.import.mailboxes.errors')), 'mailbox_gone', 'mailbox_changed', 'test_running', 'too_many']);
        const result = query.get('ms_result');
        const test = query.get('ms_test');
        const mailbox = query.get('ms_mailbox');
        const aadsts = query.get('ms_aadsts');
        if (result === null) return null;
        const connected = result === 'connected';
        return {
            result: connected || known.includes(result) ? result : 'ms_sign_in_failed',
            test: connected && test !== null ? (known.includes(test) ? test : 'server_error') : null,
            mailbox: mailbox !== null && /^[1-9][0-9]{0,9}$/.test(mailbox) ? Number(mailbox) : null,
            aadsts: !connected && aadsts !== null && /^[1-9][0-9]{0,8}$/.test(aadsts) ? aadsts : null,
        };
    })();

    function mailboxes() {
        const t = @js([
            'new' => __('dms.inbox.import.mailboxes.new'), 'editTitle' => __('dms.inbox.import.mailboxes.edit_title'), 'limits' => __('dms.inbox.import.mailboxes.limits'),
            'states' => __('dms.inbox.import.mailboxes.states'), 'errors' => __('dms.inbox.import.mailboxes.errors'), 'notices' => __('dms.inbox.import.mailboxes.notices'), 'hints' => __('dms.inbox.import.mailboxes.hints'),
            'errorAt' => __('dms.inbox.import.mailboxes.error_at'), 'neverRun' => __('dms.inbox.import.mailboxes.never_run'), 'summary' => __('dms.inbox.import.mailboxes.summary'),
            'importing' => __('dms.inbox.import.mailboxes.importing'), 'testing' => __('dms.inbox.import.mailboxes.testing'), 'connected' => __('dms.inbox.import.mailboxes.connected'),
            'secretSet' => __('dms.inbox.import.mailboxes.fields.secret_set'), 'secretHint' => __('dms.inbox.import.mailboxes.fields.secret_hint'),
            'created' => __('dms.inbox.import.mailboxes.created'), 'saved' => __('dms.inbox.import.mailboxes.saved'), 'enabledOk' => __('dms.inbox.import.mailboxes.enabled_ok'),
            'disabledOk' => __('dms.inbox.import.mailboxes.disabled_ok'), 'deleted' => __('dms.inbox.import.mailboxes.deleted'), 'deleteConfirm' => __('dms.inbox.import.mailboxes.delete_confirm'),
            'tooMany' => __('dms.inbox.import.mailboxes.too_many'), 'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'rowLabels' => __('dms.inbox.import.mailboxes.row_labels'),
            'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
            'fetching' => __('dms.inbox.import.mailboxes.fetching'), 'fetchRequested' => __('dms.inbox.import.mailboxes.fetch_requested'), 'fetchFinished' => __('dms.inbox.import.mailboxes.fetch_finished'),
            'fetchWaiting' => __('dms.inbox.import.mailboxes.fetch_waiting'), 'schedulerStalled' => __('dms.inbox.import.mailboxes.scheduler_stalled'),
            'errorsMicrosoft' => __('dms.inbox.import.mailboxes.errors_microsoft'), 'auths' => __('dms.inbox.import.mailboxes.fields.auths'), 'ms' => __('dms.inbox.import.mailboxes.microsoft'),
            'requestCodes' => ['mailbox_gone' => __('dms.inbox.import.mailboxes.mailbox_gone'), 'mailbox_changed' => __('dms.inbox.import.mailboxes.mailbox_changed'), 'test_running' => __('dms.inbox.import.mailboxes.test_running'), 'too_many' => __('dms.inbox.import.mailboxes.too_many')],
        ]);
        const ports = {ssl: 993, starttls: 143, none: 143};
        const FETCH_POLL_MS = 5000;
        const FETCH_WAIT_MS = 180000;
        const MICROSOFT = 'microsoft';
        const blank = () => ({id: null, name: '', auth: 'password', host: '', port: 993, encryption: 'ssl', private_network: false, username: '', secret: '', secret_set: false,
            ms_client_id: '', ms_tenant: '', ms_mailbox: '', ms_account: null, connection: null, stored: null, folder: 'INBOX', after_action: 'move', processed_folder: ''});
        const same = (a, b) => String(a || '').trim().toLowerCase() === String(b || '').trim().toLowerCase();
        return {
            t, accounts: [], limits: null, scheduler: 'ok', loading: true, busy: false, error: '', errorHint: '', message: '', editor: null, errors: {}, formError: '', formHint: '', check: null, folders: [], results: {},
            watching: false, waitedOut: false, redirectUri: '', redirectAllowed: true, appOrigin: null, copied: '', returned: null, halted: false, inFlight: 0,
            async init() {
                window.addEventListener('pageshow', (event) => { if (event.persisted) this.resume(); });
                await this.load();
                this.showReturn();
                this.watchRecent();
            },
            watchRecent() {
                if (this.accounts.some(account => this.pending(account) && Date.now() - new Date(account.fetch_requested_at).getTime() < FETCH_WAIT_MS)) this.watch();
            },
            async resume() {
                if (!this.halted) return;
                this.busy = false; this.halted = false; this.message = '';
                await this.load();
                this.watchRecent();
            },
            async load() {
                this.inFlight++;
                try {
                    const r = await dms.request('GET', '/admin/mail-accounts');
                    if (r.ok) {
                        const meta = r.data.meta;
                        this.accounts = r.data.data; this.limits = meta.limits; this.scheduler = meta.scheduler;
                        this.redirectUri = typeof meta.redirect_uri === 'string' ? meta.redirect_uri : ''; this.redirectAllowed = meta.redirect_allowed !== false; this.appOrigin = typeof meta.app_origin === 'string' ? meta.app_origin : null;
                    } else this.error = r.status === 403 ? t.forbidden : t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; this.inFlight--; }
            },
            pending(account) { return !!account.enabled && !!account.fetch_requested_at && (!account.last_run_at || new Date(account.last_run_at) < new Date(account.fetch_requested_at)); },
            anyPending() { return this.accounts.some(account => this.pending(account)); },
            schedulerStalled() { return this.scheduler !== 'ok' && this.anyPending(); },
            async watch() {
                if (this.watching) return;
                this.watching = true; this.waitedOut = false;
                const started = Date.now();
                try {
                    while (!this.halted && this.anyPending() && Date.now() - started < FETCH_WAIT_MS) {
                        await new Promise(resolve => setTimeout(resolve, FETCH_POLL_MS));
                        if (!this.halted) await this.load();
                    }
                    if (this.halted) return;
                    if (this.anyPending()) this.waitedOut = true; else if (this.message === t.fetchRequested) this.message = t.fetchFinished;
                } finally { this.watching = false; }
            },
            async fetchNow(account) {
                this.busy = true; this.error = ''; this.errorHint = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/admin/mail-accounts/' + account.id + '/fetch');
                    if (r.status === 202) {
                        this.accounts = this.accounts.map(row => row.id === account.id ? r.data.data : row);
                        this.message = t.fetchRequested;
                        this.watch();
                    } else { this.error = this.refusal(r, account); if (this.stale(r)) await this.load(); }
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            limitsText() {
                const l = this.limits;
                if (!l) return '';
                return t.limits.replace(':minutes', l.fetch_minutes).replace(':messages', l.messages_per_run).replace(':attachments', l.attachments_per_message)
                    .replace(':depth', l.mime_depth).replace(':attachment_mb', l.attachment_mb).replace(':message_mb', l.message_mb);
            },
            rowLabel(action, account) { return t.rowLabels[action].replace(':name', () => account.name); },
            isMicrosoftAccount(account) { return !!account && account.auth === MICROSOFT; },
            shared(account) { return this.isMicrosoftAccount(account) && !!account.ms_account && !!account.username && !same(account.username, account.ms_account); },
            state(account) {
                if (this.isMicrosoftAccount(account) && account.connection === 'not_connected') return 'not_connected';
                if (this.isMicrosoftAccount(account) && account.connection === 'reconnect_required') return 'reconnect';
                return !account.enabled ? 'off' : (account.last_error ? 'error' : 'on');
            },
            stateIcon(account) { return {on: 'check_circle', off: 'block', error: 'error', not_connected: 'link_off', reconnect: 'warning'}[this.state(account)]; },
            target(account) { return this.isMicrosoftAccount(account) ? [t.auths.microsoft, account.username].filter(Boolean).join(' · ') : account.username + ' · ' + account.host + ':' + account.port; },
            accountLine(account) {
                if (!this.isMicrosoftAccount(account) || account.connection !== 'connected' || !account.ms_account) return '';
                return this.shared(account) ? t.ms.shared.replace(':mailbox', () => account.username).replace(':account', () => account.ms_account) : t.ms.account.replace(':account', () => account.ms_account);
            },
            connectionHint(account) {
                if (!this.isMicrosoftAccount(account)) return '';
                if (account.connection === 'not_connected') return t.ms.not_connected;
                if (account.connection !== 'reconnect_required') return '';
                const reason = t.ms.reasons[account.reconnect_reason] || t.ms.reasons.expired;
                return this.shared(account) ? reason + ' ' + t.ms.shared_anyone.replace(':account', () => account.ms_account) : reason;
            },
            repeatsConnection(account) { return this.isMicrosoftAccount(account) && account.last_error === 'reconnect_required' && account.connection !== 'connected'; },
            connectAction(account) { return account.connection === 'not_connected' ? 'connect' : 'reconnect'; },
            testable(account) { return !this.isMicrosoftAccount(account) || account.connection === 'connected'; },
            switchable(account) { return !this.isMicrosoftAccount(account) || account.connection === 'connected'; },
            errorText(code, account) {
                if (code === 'ms_access_denied' && this.shared(account)) return t.ms.shared_denied.replace(':account', () => account.ms_account).replace(':mailbox', () => account.username);
                return (this.isMicrosoftAccount(account) && t.errorsMicrosoft[code]) || t.errors[code] || t.requestCodes[code] || code;
            },
            secretState() { return this.editor.secret_set ? t.secretSet : t.secretHint; },
            lastError(account) { return t.errorAt.replace(':error', () => this.errorText(account.last_error, account)).replace(':time', () => this.formatDateTime(account.last_error_at)); },
            lastRun(account) {
                if (!account.last_run_at) return t.neverRun;
                const s = account.last_summary || {};
                return this.formatDateTime(account.last_run_at) + ' – ' + t.summary.replace(':messages', s.messages ?? 0).replace(':items', s.items ?? 0).replace(':failed', s.failed ?? 0);
            },
            microsoftShown() { return (!!this.editor && this.isMicrosoft()) || this.accounts.some(account => this.isMicrosoftAccount(account)) || !!this.returned; },
            wrongOrigin() { return this.appOrigin !== null && window.location.origin.toLowerCase() !== this.appOrigin; },
            canConnect() { return this.redirectAllowed && !this.wrongOrigin(); },
            originText() { return this.appOrigin === null ? '' : t.ms.wrong_origin.replace(':origin', () => this.appOrigin); },
            originUrl() { return this.appOrigin === null ? null : this.appOrigin + window.location.pathname; },
            isMicrosoft() { return !!this.editor && this.editor.auth === MICROSOFT; },
            newMicrosoft() { return this.isMicrosoft() && !this.editor.id; },
            signInChanged() {
                const e = this.editor, s = e && e.stored;
                return !!s && (e.auth !== s.auth || (e.auth === MICROSOFT && (!same(e.ms_client_id, s.ms_client_id) || !same(e.ms_tenant, s.ms_tenant))));
            },
            disconnecting() { return !!this.editor && !!this.editor.id && this.signInChanged() && (this.editor.stored.secret || this.editor.stored.enabled); },
            editorTestable() { return !this.isMicrosoft() || (!!this.editor.id && this.editor.connection === 'connected' && !this.signInChanged()); },
            chooseAuth(auth) {
                const e = this.editor;
                e.auth = auth === MICROSOFT ? MICROSOFT : 'password';
                this.errors = {}; this.formError = ''; this.formHint = ''; this.check = null;
                if (e.id || e.auth !== MICROSOFT || e.ms_client_id || e.ms_tenant) return;
                const last = this.accounts.filter(account => this.isMicrosoftAccount(account) && account.ms_client_id && account.ms_tenant).sort((a, b) => b.id - a.id)[0];
                if (last) { e.ms_client_id = last.ms_client_id; e.ms_tenant = last.ms_tenant; }
            },
            reset() { this.errors = {}; this.formError = ''; this.formHint = ''; this.check = null; this.folders = []; this.error = ''; this.errorHint = ''; this.message = ''; this.copied = ''; },
            startCreate() { this.reset(); this.editor = blank(); },
            startEdit(account) {
                this.reset();
                this.editor = {...blank(), id: account.id, name: account.name, auth: account.auth === MICROSOFT ? MICROSOFT : 'password', host: account.host, port: account.port, encryption: account.encryption, private_network: account.private_network,
                    username: account.auth === MICROSOFT ? '' : account.username, secret_set: account.secret_set, ms_client_id: account.ms_client_id || '', ms_tenant: account.ms_tenant || '',
                    ms_mailbox: account.auth === MICROSOFT ? account.username || '' : '', ms_account: account.ms_account, connection: account.connection,
                    stored: {auth: account.auth, ms_client_id: account.ms_client_id, ms_tenant: account.ms_tenant, secret: account.secret_state !== 'none', enabled: account.enabled},
                    folder: account.folder, after_action: account.after_action, processed_folder: account.processed_folder || ''};
            },
            cancel() { this.editor = null; this.errors = {}; this.formError = ''; this.formHint = ''; this.check = null; this.copied = ''; },
            defaultPort(encryption) {
                const port = Number(this.editor.port);
                if (!port || Object.values(ports).includes(port)) this.editor.port = ports[encryption];
            },
            body() {
                const e = this.editor;
                const common = {auth: e.auth, folder: e.folder, after_action: e.after_action, processed_folder: e.processed_folder === '' ? null : e.processed_folder};
                if (e.auth === MICROSOFT) return {...common, ms_client_id: e.ms_client_id, ms_tenant: e.ms_tenant, username: e.ms_mailbox === '' ? null : e.ms_mailbox};
                const body = {...common, host: e.host, encryption: e.encryption, private_network: e.private_network, username: e.username};
                if (Number(e.port)) body.port = Number(e.port);
                if (e.secret !== '') body.secret = e.secret;
                return body;
            },
            refusal(r, account) {
                if (r.status === 429) return r.data && r.data.error ? r.data.error.message : t.tooMany;
                if (r.status === 403) return t.forbidden;
                if (r.status === 422 && r.data && r.data.error && r.data.error.code === 'ms_access_denied' && this.shared(account)) return this.errorText('ms_access_denied', account);
                if (r.status === 422 && r.data) return r.data.error ? r.data.error.message : r.data.message;
                if ((r.status === 409 || r.status === 404) && r.data && r.data.error) return r.data.error.message;
                return t.saveFailed;
            },
            stale(r) { return r.status === 409 || r.status === 404; },
            refusalHint(r) { return r.status === 422 && r.data && r.data.error && r.data.error.hint_message ? r.data.error.hint_message : ''; },
            async submit() {
                if (!this.newMicrosoft() || !this.canConnect()) { await this.save(); return; }
                const saved = await this.save();
                if (saved) await this.connect(saved, true);
            },
            async save() {
                this.busy = true; this.errors = {}; this.formError = ''; this.formHint = ''; this.message = ''; this.copied = '';
                try {
                    const id = this.editor.id;
                    const editing = {...this.editor};
                    const r = await dms.request(id ? 'PUT' : 'POST', '/admin/mail-accounts' + (id ? '/' + id : ''), {...this.body(), name: this.editor.name});
                    if (r.ok) {
                        const saved = r.data.data;
                        const microsoft = this.isMicrosoftAccount(saved);
                        this.editor = null; this.check = null;
                        if (!id) this.message = microsoft ? t.ms.created : t.created;
                        else if (r.data.meta && r.data.meta.disconnected) this.message = microsoft ? t.ms.disconnected : t.created;
                        else this.message = t.saved;
                        await this.load();
                        return saved;
                    }
                    if (r.status === 422 && r.data) this.errors = r.data.errors || {};
                    this.formError = this.refusal(r, editing);
                    this.formHint = this.refusalHint(r);
                    if (this.stale(r)) await this.load();
                } catch (e) { this.formError = t.network; } finally { this.busy = false; }
                return null;
            },
            async connect(account, created = false) {
                if (!account || !this.canConnect()) return;
                this.busy = true; this.error = ''; this.errorHint = ''; this.message = t.ms.connecting; this.halted = true;
                let leaving = false;
                try {
                    while (this.inFlight > 0) await new Promise(resolve => setTimeout(resolve, 50));
                    const r = await dms.request('POST', '/admin/mail-accounts/' + account.id + '/microsoft/start');
                    const url = r.ok && r.data && r.data.data ? r.data.data.url : null;
                    if (typeof url === 'string' && /^https?:\/\//i.test(url)) {
                        leaving = true;
                        window.location.assign(url);
                        return;
                    }
                    this.message = created ? t.ms.created : '';
                    const code = r.status === 422 && r.data && r.data.error ? r.data.error.code : null;
                    if (code === 'ms_wrong_origin' && typeof r.data.error.app_origin === 'string') this.appOrigin = r.data.error.app_origin;
                    if (code === 'ms_https_required') this.redirectAllowed = false;
                    this.error = r.ok ? t.saveFailed : this.refusal(r, account);
                    if (this.stale(r)) await this.load();
                } catch (e) { this.message = created ? t.ms.created : ''; this.error = t.network; } finally {
                    if (!leaving) { this.busy = false; this.halted = false; }
                }
            },
            showReturn() {
                const back = microsoftReturn;
                if (!back) return;
                const account = back.mailbox === null ? null : this.accounts.find(row => row.id === back.mailbox) || null;
                if (back.result === 'connected') {
                    const name = account && account.ms_account ? account.ms_account : null;
                    if (back.test === null) {
                        this.returned = {kind: 'connected', text: name ? t.ms.connected.replace(':account', () => name) : t.ms.connected_plain, aadsts: null, mailbox: null};
                    } else {
                        const reason = this.errorText(back.test, account || {auth: MICROSOFT});
                        this.returned = {kind: 'connected_off', text: (name ? t.ms.connected_off.replace(':account', () => name) : t.ms.connected_off_plain).replace(':reason', () => reason), aadsts: null, mailbox: null};
                    }
                    return;
                }
                const reason = back.result === 'too_many' ? t.tooMany : this.errorText(back.result, account || {auth: MICROSOFT});
                this.returned = {kind: 'error', text: reason, aadsts: back.aadsts, mailbox: this.isMicrosoftAccount(account) ? account.id : null};
            },
            returnedAccount() { return this.returned && this.returned.mailbox !== null ? this.accounts.find(row => row.id === this.returned.mailbox && this.isMicrosoftAccount(row)) || null : null; },
            async copyRedirect() {
                const value = this.redirectUri;
                this.copied = '';
                await this.$nextTick();
                let done = false;
                try {
                    if (window.isSecureContext && navigator.clipboard) { await navigator.clipboard.writeText(value); done = true; }
                } catch (e) { done = false; }
                if (!done) {
                    const input = document.getElementById('mailbox-redirect-uri');
                    if (input) { input.focus(); input.select(); try { done = document.execCommand('copy'); } catch (e) { done = false; } }
                }
                this.copied = done ? t.ms.copied : t.ms.copy_failed;
            },
            async runTest(body, account) {
                try {
                    const r = await dms.request('POST', '/admin/mail-accounts/test', body);
                    if (r.ok) {
                        const data = r.data.data;
                        if (data.ok) return {ok: true, text: t.connected.replace(':folders', () => data.folders.join(', ')), folders: data.folders};
                        const text = data.error === 'ms_access_denied' && this.shared(account) ? this.errorText(data.error, account) : data.message;
                        return {ok: false, text, hint: data.hint_message || '', folders: data.folders || null};
                    }
                    return {ok: false, text: this.refusal(r, account), errors: r.status === 422 && r.data ? r.data.errors || {} : null};
                } catch (e) { return {ok: false, text: t.network}; }
            },
            async testEditor() {
                this.busy = true; this.errors = {}; this.formError = ''; this.formHint = ''; this.check = {ok: null, text: t.testing};
                try {
                    const result = await this.runTest({...this.body(), ...(this.editor.id ? {id: this.editor.id} : {})}, this.editor);
                    this.check = result;
                    if (result.folders) this.folders = result.folders;
                    if (result.errors) this.errors = result.errors;
                } finally { this.busy = false; }
            },
            async testRow(account) {
                this.busy = true; this.error = ''; this.errorHint = ''; this.message = '';
                this.results = {...this.results, [account.id]: {ok: null, text: t.testing}};
                try {
                    const result = await this.runTest({id: account.id}, account);
                    this.results = {...this.results, [account.id]: result};
                } finally { this.busy = false; }
            },
            async setEnabled(account, enabled) {
                this.busy = true; this.error = ''; this.errorHint = ''; this.message = '';
                try {
                    const r = await dms.request('PUT', '/admin/mail-accounts/' + account.id, {enabled});
                    if (r.ok) { this.message = enabled ? t.enabledOk : t.disabledOk; await this.load(); } else { this.error = this.refusal(r, account); this.errorHint = this.refusalHint(r); if (this.stale(r)) await this.load(); }
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async remove(account) {
                if (!(await dms.confirm((this.isMicrosoftAccount(account) ? t.ms.delete_confirm : t.deleteConfirm).replace(':name', () => account.name), 'danger'))) return;
                this.busy = true; this.error = ''; this.errorHint = ''; this.message = '';
                try {
                    const r = await dms.request('DELETE', '/admin/mail-accounts/' + account.id);
                    if (!r.ok) { this.error = this.refusal(r, account); if (this.stale(r)) await this.load(); return; }
                    if (this.editor && this.editor.id === account.id) this.cancel();
                    this.message = t.deleted;
                    await this.load();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({inboxImport, mailboxes});
</script>
@endpush
