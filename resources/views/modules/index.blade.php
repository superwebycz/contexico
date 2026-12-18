@extends('layouts.app')
@section('title', __('dms.modules.title'))
@section('active', 'modules')
@section('content')
<div x-data="modulesPage()">
    <div class="toolbar">
        <h2>{{ __('dms.modules.title') }}</h2>
        <button type="button" id="modules-refresh" :disabled="scanning || !info || !info.enabled" @click="scan()">{{ __('dms.modules.refresh') }}</button>
    </div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" id="modules-message" x-show="message" x-text="message" x-cloak></div>

    <template x-if="info">
        <div id="modules-status">
            <div class="soon" id="modules-disabled" x-show="!info.enabled">{{ __('dms.modules.disabled') }}</div>
            <template x-for="problem in shownProblems()" :key="problem"><div class="soon" data-problem x-text="t.problems[problem] || problem"></div></template>
            <p class="hint" x-show="info.last_scan" x-cloak><span>{{ __('dms.modules.last_scan') }}:</span> <span x-text="info.last_scan ? formatDateTime(info.last_scan.finished_at) : ''"></span></p>
        </div>
    </template>

    <div class="form-panel" id="module-secrets" x-show="secrets" x-cloak>
        <h3 x-text="secrets ? t.secretsTitle.replace(':name', secrets.name) : ''"></h3>
        <p class="hint">{{ __('dms.modules.secrets_note') }}</p>
        <template x-if="secrets && secrets.token">
            <p><strong>{{ __('dms.modules.token') }}:</strong> <code id="module-token" x-text="secrets.token"></code> <button type="button" class="small secondary" @click="copy(secrets.token)">{{ __('dms.modules.copy') }}</button></p>
        </template>
        <template x-if="secrets && secrets.secret">
            <p><strong>{{ __('dms.modules.webhook_secret') }}:</strong> <code id="module-webhook-secret" x-text="secrets.secret"></code> <button type="button" class="small secondary" @click="copy(secrets.secret)">{{ __('dms.modules.copy') }}</button></p>
        </template>
        <template x-if="secrets && secrets.token && secrets.secret">
            <div id="module-config-block">
                <p class="hint">{{ __('dms.modules.config_block_note') }}</p>
                <pre id="module-config" x-text="configBlock()"></pre>
                <button type="button" class="small" id="module-config-copy" @click="copy(configBlock())">{{ __('dms.modules.copy_config') }}</button>
            </div>
        </template>
        <span class="hint" x-show="copied" x-cloak>{{ __('dms.modules.copied') }}</span>
        <button type="button" class="small" @click="secrets = null">OK</button>
    </div>

    <template x-if="confirming">
        <div class="form-panel" id="module-activate-dialog">
            <h3 class="dialog-title" data-severity="warning"><x-icon name="warning" /><span x-text="(confirming.module.status === 'needs_review' ? t.reapproveTitle : t.confirmTitle).replace(':name', confirming.module.name)"></span></h3>
            <p class="hint">{{ __('dms.modules.confirm_note') }}</p>
            <p id="module-activate-description" x-show="confirming.module.description"><strong>{{ __('dms.modules.description') }}:</strong> <span x-text="confirming.module.description"></span></p>
            <p id="module-activate-origin">
                <span x-show="confirming.module.author"><strong>{{ __('dms.modules.origin_author') }}:</strong> <span x-text="confirming.module.author"></span></span>
                <template x-if="safeUrl(confirming.module.homepage)"><span> · <strong>{{ __('dms.modules.origin_homepage') }}:</strong> <a :href="confirming.module.homepage" target="_blank" rel="noopener noreferrer" x-text="confirming.module.homepage"></a></span></template>
            </p>
            <p class="hint" id="module-origin-unverified" x-show="!confirming.module.author || !safeUrl(confirming.module.homepage)">{{ __('dms.modules.origin_unverified') }}</p>
            <h4>{{ __('dms.modules.requested_scopes') }}</h4>
            <p x-show="confirming.module.requested_scopes.length === 0">{{ __('dms.modules.none') }}</p>
            <ul>
                <template x-for="item in confirming.module.requested_scopes" :key="item.scope">
                    <li :data-scope="item.scope"><code x-text="item.scope"></code> – <span x-text="t.scopeDescriptions[item.scope] || ''"></span> <span class="badge" :data-risk="item.risk" x-text="t.risk[item.risk]"></span></li>
                </template>
            </ul>
            <h4>{{ __('dms.modules.requested_events') }}</h4>
            <p x-show="confirming.module.requested_events.length === 0">{{ __('dms.modules.none') }}</p>
            <ul>
                <template x-for="event in confirming.module.requested_events" :key="event"><li :data-event="event"><code x-text="event"></code></li></template>
            </ul>
            <p x-show="confirming.module.requested_webhook_url"><strong>{{ __('dms.modules.webhook_url') }}:</strong> <code x-text="confirming.module.requested_webhook_url"></code></p>
            <label class="inline"><input type="checkbox" id="module-activate-confirm" x-model="confirming.confirmed"> {{ __('dms.modules.confirm_check') }}</label>
            <button type="button" id="module-activate-submit" :disabled="busy || !confirming.confirmed" @click="activate()" x-text="confirming.module.status === 'needs_review' ? t.reapprove : t.activate"></button>
            <button type="button" class="secondary" @click="confirming = null">{{ __('dms.users.cancel') }}</button>
        </div>
    </template>

    <p x-show="loading">{{ __('dms.common.loading') }}</p>
    <p id="modules-empty" x-show="!loading && modules.length === 0 && info && info.enabled" x-cloak>{{ __('dms.modules.empty') }}</p>
    <table id="modules-table" x-show="!loading && modules.length > 0" x-cloak>
        <thead><tr><th>{{ __('dms.modules.name') }}</th><th>{{ __('dms.modules.version') }}</th><th>{{ __('dms.modules.author') }}</th><th>{{ __('dms.modules.status') }}</th><th>{{ __('dms.modules.scopes') }}</th><th>{{ __('dms.modules.last_used') }}</th><th>{{ __('dms.modules.deliveries') }}</th><th></th></tr></thead>
        <tbody>
            <template x-for="module in modules" :key="module.slug">
                <tr :data-module="module.slug">
                    <td x-text="module.name"></td>
                    <td x-text="module.version || '–'"></td>
                    <td x-text="module.author || '–'"></td>
                    <td><span class="badge" :data-module-status="module.status" x-text="t.statuses[module.status]"></span></td>
                    <td x-text="module.granted_scopes.length ? module.granted_scopes.join(', ') : '–'"></td>
                    <td x-text="module.client && module.client.last_used_at ? formatDateTime(module.client.last_used_at) : t.never"></td>
                    <td data-deliveries>
                        <span x-show="module.status === 'invalid' || (module.status === 'inactive' && !module.deliveries.last_delivered_at)">–</span>
                        <span x-show="!(module.status === 'invalid' || (module.status === 'inactive' && !module.deliveries.last_delivered_at))" x-text="t.lastDelivered.replace(':time', module.deliveries.last_delivered_at ? formatDateTime(module.deliveries.last_delivered_at) : t.never)"></span>
                        <span x-show="module.deliveries.failed > 0" class="field-error" x-text="t.failedCount.replace(':count', module.deliveries.failed)"></span>
                        <div data-module-health x-show="module.health" :title="module.health ? (module.health.advice || '') : ''"><span class="badge" :data-check-status="module.health && module.health.status" x-text="module.health ? t.healthStatuses[module.health.status] : ''"></span> <span x-text="module.health ? module.health.message : ''"></span></div>
                    </td>
                    <td class="actions">
                        <button type="button" class="small secondary" @click="showDetail(module)">{{ __('dms.modules.detail') }}</button>
                        <button type="button" class="small" x-show="module.has_settings && module.status !== 'invalid'" @click="openSettings(module)">{{ __('dms.modules.settings') }}</button>
                        <button type="button" class="small secondary" x-show="module.granted_scopes.includes('usage:write')" @click="showUsage(module)">{{ __('dms.modules.usage') }}</button>
                        <button type="button" class="small" x-show="module.status === 'inactive'" @click="askActivate(module)">{{ __('dms.modules.activate') }}</button>
                        <button type="button" class="small" x-show="module.status === 'needs_review'" @click="askActivate(module)">{{ __('dms.modules.reapprove') }}</button>
                        <button type="button" class="small secondary" x-show="['active', 'needs_review', 'missing'].includes(module.status)" @click="rotate(module)">{{ __('dms.modules.rotate') }}</button>
                        <button type="button" class="small danger" x-show="['active', 'needs_review', 'missing'].includes(module.status)" @click="deactivate(module)">{{ __('dms.modules.deactivate') }}</button>
                        <button type="button" class="small secondary" x-show="module.status !== 'invalid'" @click="showDeliveries(module)">{{ __('dms.modules.delivery_log') }}</button>
                    </td>
                </tr>
            </template>
        </tbody>
    </table>

    <template x-if="settings">
        <div class="form-panel" id="module-settings">
            <h3 x-text="t.settingsTitle.replace(':name', settings.module.name)"></h3>
            <div class="soon" id="module-secrets-blocked" x-show="settings.secretsBlocked" x-text="t.secretsBlocked"></div>
            <div class="secret-target" id="module-secret-target" x-show="hasSecretFields()">
                <p class="hint" x-show="settings.target.remote" id="module-secret-remote" x-text="settings.target.https ? t.secretRemote : t.secretRemote + ' ' + t.secretRemoteHttp"></p>
                <label class="inline" x-show="!settings.acknowledged && settings.target.host"><input type="checkbox" id="module-secret-ack" x-model="settings.ack"> <span x-text="ackText()"></span></label>
                <button type="button" class="small" id="module-secret-confirm" x-show="settings.secretsBlocked && settings.target.host" @click="confirmAddress()" :disabled="busy || !settings.ack">{{ __('dms.modules.secrets_confirm') }}</button>
                <div class="field-error" x-show="settings.errors.acknowledge" x-text="(settings.errors.acknowledge || [''])[0]"></div>
            </div>
            <p class="hint" id="module-overridden-unknown" x-show="settings.overriddenUnknown" x-text="t.overriddenUnknown"></p>
            <template x-if="connectors().length > 0">
                <section id="module-connectors">
                    <h4>{{ __('dms.modules.connectors') }}</h4>
                    <p class="hint">{{ __('dms.modules.connectors_note') }}</p>
                    <template x-for="group in connectors()" :key="group.key">
                        <div class="connector" :data-group="group.key">
                            <div class="connector-head">
                                <span class="connector-icon" :data-icon="group.icon || 'key'" x-text="group.label.slice(0, 1)"></span>
                                <strong x-text="group.label"></strong>
                                <span class="badge connector-status" :data-connection-status="status(group.key)" x-text="t.connection[status(group.key)]"></span>
                            </div>
                            <p class="hint" x-show="group.description" x-text="group.description"></p>
                            <template x-for="field in fieldsOf(group.key)" :key="field.key">
                                <div class="connector-field" x-show="visible(field)" :data-field="field.key">
                                    <label :for="'setting-' + field.key" x-text="field.label + (field.required ? ' *' : '')"></label>
                                    <template x-if="locked(field.key)"><p class="locked" data-locked x-text="t.overridden"></p></template>
                                    <template x-if="!locked(field.key)">
                                        <input :id="'setting-' + field.key" :type="field.type === 'secret' ? 'password' : (field.type === 'number' ? 'number' : 'text')" :min="field.min" :max="field.max" :autocomplete="field.type === 'secret' ? 'new-password' : 'off'"
                                            :placeholder="field.type === 'secret' && isSet(field.key) ? '••••••••••••••••' : ''"
                                            :value="fieldValue(field)"
                                            @input="field.type === 'secret' ? settings.secrets[field.key] = $event.target.value : settings.values[field.key] = $event.target.value">
                                    </template>
                                    <p class="hint" x-show="field.help" x-text="field.help"></p>
                                    <button type="button" class="small secondary" x-show="field.type === 'secret' && isSet(field.key) && !locked(field.key)" @click="clearSecret(group, field)">{{ __('dms.modules.remove_secret') }}</button>
                                    <div class="field-error" x-show="settings.errors['values.' + field.key]" x-text="(settings.errors['values.' + field.key] || [''])[0]"></div>
                                </div>
                            </template>
                            <ul class="connector-checks" x-show="(settings.checks[group.key] || []).length">
                                <template x-for="check in settings.checks[group.key] || []" :key="check.message"><li :data-check="check.status" x-text="check.message"></li></template>
                            </ul>
                            <div class="connector-actions">
                                <p class="hint connector-target" data-target x-text="targetText(groupHasSecret(group.key))"></p>
                                <span class="connector-saved" data-saved x-show="settings.saved[group.key]" x-text="t.savedAt.replace(':time', settings.saved[group.key] || '')"></span>
                                <button type="button" class="small" @click="saveGroup(group)" :disabled="busy || editable(group.key).length === 0">{{ __('dms.modules.save_changes') }}</button>
                            </div>
                        </div>
                    </template>
                </section>
            </template>
            <section id="module-settings-form">
                <template x-for="field in fieldsOf(null)" :key="field.key">
                    <div class="setting" x-show="visible(field)" :data-field="field.key">
                        <template x-if="locked(field.key)">
                            <div><label x-text="field.label"></label><p class="locked" data-locked x-text="t.overridden"></p></div>
                        </template>
                        <template x-if="!locked(field.key) && field.type === 'boolean'">
                            <label class="inline"><input type="checkbox" :id="'setting-' + field.key" :checked="settings.values[field.key] === true" @change="settings.values[field.key] = $event.target.checked"> <span x-text="field.label"></span></label>
                        </template>
                        <template x-if="!locked(field.key) && field.type === 'select'">
                            <div>
                                <label :for="'setting-' + field.key" x-text="field.label + (field.required ? ' *' : '')"></label>
                                <div class="connector-row">
                                    <select :id="'setting-' + field.key" @change="settings.values[field.key] = $event.target.value">
                                        <option value="">–</option>
                                        <template x-for="option in choices(field)" :key="option.value"><option :value="option.value" :selected="settings.values[field.key] === option.value" x-text="option.label"></option></template>
                                    </select>
                                    <button type="button" class="small secondary" x-show="field.options_from_module" :id="'setting-load-' + field.key" @click="loadOptions(field)" :disabled="busy">{{ __('dms.modules.load_options') }}</button>
                                </div>
                            </div>
                        </template>
                        <template x-if="!locked(field.key) && !['boolean', 'select'].includes(field.type)">
                            <div>
                                <label :for="'setting-' + field.key" x-text="field.label + (field.required ? ' *' : '')"></label>
                                <input :id="'setting-' + field.key" :type="field.type === 'secret' ? 'password' : (field.type === 'number' ? 'number' : 'text')" :min="field.min" :max="field.max" :autocomplete="field.type === 'secret' ? 'new-password' : 'off'"
                                    :placeholder="field.type === 'secret' && isSet(field.key) ? '••••••••••••••••' : ''"
                                    :value="fieldValue(field)"
                                    @input="field.type === 'secret' ? settings.secrets[field.key] = $event.target.value : settings.values[field.key] = $event.target.value">
                                <p class="hint" data-target x-show="field.type === 'secret'" x-text="targetText(true)"></p>
                            </div>
                        </template>
                        <p class="hint" x-show="field.help" x-text="field.help"></p>
                        <div class="field-error" x-show="settings.errors['values.' + field.key]" x-text="(settings.errors['values.' + field.key] || [''])[0]"></div>
                    </div>
                </template>
                <div class="error" x-show="settings.optionsMessage" x-text="settings.optionsMessage"></div>
                <div class="actions">
                    <button type="button" id="module-settings-save" @click="saveSettings()" :disabled="busy">{{ __('dms.modules.save_settings') }}</button>
                    <button type="button" class="secondary" id="module-settings-check" @click="checkAll()" :disabled="busy">{{ __('dms.modules.check_settings') }}</button>
                    <button type="button" class="secondary" @click="settings = null">{{ __('dms.modules.close') }}</button>
                </div>
                <ul id="module-settings-checks" x-show="(settings.checks._all || []).length">
                    <template x-for="check in settings.checks._all || []" :key="check.message"><li :data-check="check.status" x-text="check.message"></li></template>
                </ul>
            </section>
        </div>
    </template>

    <template x-if="usage">
        <div class="form-panel" id="module-usage">
            <h3 x-text="t.usageTitle.replace(':name', usage.module.name)"></h3>
            <p class="hint">{{ __('dms.modules.usage_note') }}</p>
            <template x-if="!usage.data.reported_at">
                <div id="module-usage-empty"><p><strong>{{ __('dms.modules.usage_empty') }}</strong></p><p class="hint">{{ __('dms.modules.usage_empty_hint') }}</p></div>
            </template>
            <template x-if="usage.data.reported_at">
                <div>
                    <p id="module-usage-reported"><span>{{ __('dms.modules.usage_reported_at') }}:</span> <span x-text="formatDateTime(usage.data.reported_at)"></span></p>
                    <table id="module-usage-totals">
                        <thead><tr><th></th><th>{{ __('dms.modules.usage_today') }}</th><th>{{ __('dms.modules.usage_7_days') }}</th><th>{{ __('dms.modules.usage_30_days') }}</th></tr></thead>
                        <tbody>
                            <template x-for="counter in ['requests', 'failed', 'input_tokens', 'output_tokens']" :key="counter">
                                <tr :data-counter="counter">
                                    <th x-text="t.usageCounters[counter]"></th>
                                    <td data-period="today" x-text="number(usage.data.totals.today[counter])"></td>
                                    <td data-period="last_7_days" x-text="number(usage.data.totals.last_7_days[counter])"></td>
                                    <td data-period="last_30_days" x-text="number(usage.data.totals.last_30_days[counter])"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <table id="module-usage-rows">
                        <thead><tr><th>{{ __('dms.modules.usage_date') }}</th><th>{{ __('dms.modules.usage_provider') }}</th><th>{{ __('dms.modules.usage_model') }}</th><th x-text="t.usageCounters.requests"></th><th x-text="t.usageCounters.succeeded"></th><th x-text="t.usageCounters.failed"></th><th x-text="t.usageCounters.input_tokens"></th><th x-text="t.usageCounters.output_tokens"></th></tr></thead>
                        <tbody>
                            <template x-for="row in usage.data.rows" :key="row.date + row.provider + row.model">
                                <tr :data-usage-row="row.model">
                                    <td x-text="formatDay(row.date)"></td>
                                    <td x-text="row.provider"></td><td x-text="row.model"></td>
                                    <td x-text="number(row.requests)"></td><td x-text="number(row.succeeded)"></td><td x-text="number(row.failed)"></td>
                                    <td x-text="number(row.input_tokens)"></td><td x-text="number(row.output_tokens)"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </template>
            <button type="button" class="small" @click="usage = null">{{ __('dms.modules.close') }}</button>
        </div>
    </template>

    <template x-if="detail">
        <div class="form-panel" id="module-detail">
            <h3 x-text="detail.name"></h3>
            <dl class="details">
                <div class="details-row"><dt>{{ __('dms.modules.status') }}</dt><dd x-text="t.statuses[detail.status]"></dd></div>
                <div class="details-row" x-show="detail.status_reason"><dt>{{ __('dms.modules.reason') }}</dt><dd id="module-reason" x-text="t.reasons[detail.status_reason] || detail.status_reason"></dd></div>
                <div class="details-row"><dt>{{ __('dms.modules.version') }}</dt><dd x-text="detail.version || '–'"></dd></div>
                <div class="details-row"><dt>{{ __('dms.modules.author') }}</dt><dd x-text="detail.author || '–'"></dd></div>
                <div class="details-row"><dt>{{ __('dms.modules.description') }}</dt><dd x-text="detail.description || '–'"></dd></div>
                <div class="details-row"><dt>{{ __('dms.modules.license') }}</dt><dd x-text="detail.license || '–'"></dd></div>
                <div class="details-row"><dt>{{ __('dms.modules.homepage') }}</dt><dd>
                    <template x-if="safeUrl(detail.homepage)"><a :href="detail.homepage" target="_blank" rel="noopener noreferrer" x-text="detail.homepage"></a></template>
                    <span x-show="!safeUrl(detail.homepage)">–</span>
                </dd></div>
                <div class="details-row"><dt>{{ __('dms.modules.requested_scopes') }}</dt><dd>
                    <template x-for="item in detail.requested_scopes" :key="item.scope"><div :data-scope="item.scope"><code x-text="item.scope"></code> <span class="badge" :data-risk="item.risk" x-text="t.risk[item.risk]"></span></div></template>
                    <span x-show="detail.requested_scopes.length === 0">{{ __('dms.modules.none') }}</span>
                </dd></div>
                <div class="details-row"><dt>{{ __('dms.modules.requested_events') }}</dt><dd x-text="detail.requested_events.length ? detail.requested_events.join(', ') : t.none"></dd></div>
                <div class="details-row"><dt>{{ __('dms.modules.webhook_url') }}</dt><dd x-text="detail.requested_webhook_url || '–'"></dd></div>
                <div class="details-row" x-show="detail.warnings.length"><dt>{{ __('dms.modules.warnings') }}</dt><dd>
                    <template x-for="warning in detail.warnings" :key="warning"><div data-warning x-text="describeWarning(warning)"></div></template>
                </dd></div>
            </dl>
            <button type="button" class="small" @click="detail = null">{{ __('dms.modules.close') }}</button>
        </div>
    </template>

    <template x-if="deliveries">
        <div class="form-panel" id="module-deliveries">
            <h3 x-text="t.deliveryLog + ': ' + deliveries.module.name"></h3>
            <p x-show="deliveries.rows.length === 0">{{ __('dms.modules.delivery_empty') }}</p>
            <table x-show="deliveries.rows.length > 0">
                <thead><tr><th>{{ __('dms.modules.delivery_time') }}</th><th>{{ __('dms.modules.delivery_event') }}</th><th>{{ __('dms.modules.delivery_status') }}</th><th>{{ __('dms.modules.delivery_attempts') }}</th><th>{{ __('dms.modules.delivery_result') }}</th><th>{{ __('dms.modules.delivery_next') }}</th></tr></thead>
                <tbody>
                    <template x-for="row in deliveries.rows" :key="row.id">
                        <tr :data-delivery="row.id" :data-delivery-status="row.status">
                            <td x-text="formatDateTime(row.created_at)"></td>
                            <td><code x-text="row.event.type"></code></td>
                            <td x-text="t.deliveryStatuses[row.status] || row.status"></td>
                            <td x-text="row.attempts"></td>
                            <td x-text="deliveryResult(row)"></td>
                            <td x-text="row.next_attempt_at ? formatDateTime(row.next_attempt_at) : '–'"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
            <button type="button" class="small" @click="deliveries = null">{{ __('dms.modules.close') }}</button>
        </div>
    </template>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function modulesPage() {
        const t = @js([
            'statuses' => __('dms.modules.statuses'), 'problems' => __('dms.modules.problems'), 'risk' => __('dms.modules.risk'),
            'scopeDescriptions' => __('dms.modules.scope_descriptions'), 'reasons' => __('dms.modules.reasons'), 'unknownField' => __('dms.modules.unknown_field'), 'unknownCapability' => __('dms.modules.unknown_capability'),
            'deliveryStatuses' => __('dms.modules.delivery_statuses'), 'deliveryErrors' => __('dms.modules.delivery_errors'), 'deliveryLog' => __('dms.modules.delivery_log'),
            'never' => __('dms.modules.never'), 'none' => __('dms.modules.none'), 'lastDelivered' => __('dms.modules.last_delivered'), 'failedCount' => __('dms.modules.failed_count'), 'healthStatuses' => __('dms.system.statuses'),
            'activate' => __('dms.modules.activate'), 'reapprove' => __('dms.modules.reapprove'), 'confirmTitle' => __('dms.modules.confirm_title'), 'reapproveTitle' => __('dms.modules.reapprove_title'),
            'confirmDeactivate' => __('dms.modules.confirm_deactivate'), 'confirmRotate' => __('dms.modules.confirm_rotate'), 'secretsTitle' => __('dms.modules.secrets_title'),
            'activated' => __('dms.modules.activated'), 'reapproved' => __('dms.modules.reapproved'), 'deactivated' => __('dms.modules.deactivated'), 'rotated' => __('dms.modules.rotated'),
            'scanStarted' => __('dms.modules.scan_started'), 'scanDone' => __('dms.modules.scan_done'),
            'settingsTitle' => __('dms.modules.settings_title'), 'connection' => __('dms.modules.connection'), 'settingsSaved' => __('dms.modules.settings_saved'), 'noOptions' => __('dms.modules.no_options'),
            'appUrl' => rtrim((string) config('app.url'), '/'),
            'secretTarget' => __('dms.modules.secret_target'), 'secretTargetInactive' => __('dms.modules.secret_target_inactive'), 'settingsTarget' => __('dms.modules.settings_target'), 'settingsTargetInactive' => __('dms.modules.settings_target_inactive'),
            'secretRemote' => __('dms.modules.secret_remote'), 'secretRemoteHttp' => __('dms.modules.secret_remote_http'), 'secretAcknowledge' => __('dms.modules.secret_acknowledge'), 'secretsBlocked' => __('dms.modules.secrets_blocked'),
            'overridden' => __('dms.modules.overridden'), 'overriddenUnknown' => __('dms.modules.overridden_unknown'), 'savedAt' => __('dms.modules.saved_at'),
            'usageTitle' => __('dms.modules.usage_title'), 'usageCounters' => __('dms.modules.usage_counters'),
            'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        return {
            t, info: null, modules: [], detail: null, deliveries: null, confirming: null, secrets: null, copied: false, settings: null, usage: null,
            loading: true, busy: false, scanning: false, error: '', message: '', settingsLinkUsed: false,
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            safeUrl(value) { return typeof value === 'string' && /^https?:\/\//i.test(value); },
            describeWarning(warning) { return warning.startsWith('unknown_field:') ? t.unknownField.replace(':field', warning.slice(14)) : (warning.startsWith('unknown_capability:') ? t.unknownCapability.replace(':capability', warning.slice(19)) : warning); },
            async init() { await Promise.all([this.loadStatus(), this.load()]); },
            async loadStatus() {
                try {
                    const r = await dms.request('GET', '/admin/modules/status');
                    if (r.ok) this.info = r.data.data; else this.error = r.status === 403 ? t.forbidden : t.loadFailed;
                } catch (e) { this.error = t.network; }
            },
            async load() {
                try {
                    const r = await dms.request('GET', '/admin/modules');
                    if (r.ok) this.modules = r.data.data; else this.error = r.status === 403 ? t.forbidden : t.loadFailed;
                    const wanted = r.ok && !this.settingsLinkUsed ? new URLSearchParams(window.location.search).get('settings') : null;
                    const target = wanted ? this.modules.find((module) => module.slug === wanted && module.has_settings) : null;
                    this.settingsLinkUsed = true;
                    if (target) this.openSettings(target);
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async scan() {
                this.scanning = true; this.error = ''; this.message = t.scanStarted;
                const before = this.info && this.info.last_scan ? this.info.last_scan.finished_at : null;
                try {
                    const r = await dms.request('POST', '/admin/modules/scan');
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; this.message = ''; return; }
                    for (let i = 0; i < 30; i++) {
                        await new Promise(resolve => setTimeout(resolve, 1000));
                        await this.loadStatus();
                        if (this.info && this.info.last_scan && this.info.last_scan.finished_at !== before) break;
                    }
                    await this.load();
                    this.message = t.scanDone;
                } catch (e) { this.error = t.network; this.message = ''; } finally { this.scanning = false; }
            },
            async showDetail(module) {
                this.error = ''; this.deliveries = null; this.usage = null; this.settings = null;
                try {
                    const r = await dms.request('GET', '/admin/modules/' + module.slug);
                    if (r.ok) this.detail = r.data.data; else this.error = t.loadFailed;
                } catch (e) { this.error = t.network; }
            },
            async showDeliveries(module) {
                this.error = ''; this.detail = null; this.usage = null; this.settings = null;
                try {
                    const r = await dms.request('GET', '/admin/modules/' + module.slug + '/deliveries');
                    if (r.ok) this.deliveries = {module, rows: r.data.data}; else this.error = t.loadFailed;
                } catch (e) { this.error = t.network; }
            },
            askActivate(module) { this.error = ''; this.message = ''; this.secrets = null; this.confirming = {module, confirmed: false}; },
            async activate() {
                const module = this.confirming.module;
                const reapproval = module.status === 'needs_review';
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/admin/modules/' + module.slug + '/activate');
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return; }
                    this.confirming = null;
                    this.showSecrets(module, r.data.meta);
                    this.message = reapproval ? t.reapproved : t.activated;
                    await this.load();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async deactivate(module) {
                if (!(await dms.confirm(t.confirmDeactivate.replace(':name', module.name), 'warning'))) return;
                await this.post(module, 'deactivate', t.deactivated);
            },
            async rotate(module) {
                if (!(await dms.confirm(t.confirmRotate.replace(':name', module.name), 'warning'))) return;
                const r = await this.post(module, 'rotate', t.rotated);
                if (r) this.showSecrets(module, r.data.meta);
            },
            async post(module, action, success) {
                this.busy = true; this.error = ''; this.message = ''; this.secrets = null;
                try {
                    const r = await dms.request('POST', '/admin/modules/' + module.slug + '/' + action);
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return null; }
                    this.message = success;
                    await this.load();
                    return r;
                } catch (e) { this.error = t.network; return null; } finally { this.busy = false; }
            },
            showSecrets(module, meta) {
                this.copied = false;
                this.secrets = meta && (meta.token || meta.webhook_secret) ? {name: module.name, token: meta.token, secret: meta.webhook_secret} : null;
            },
            configBlock() {
                return this.secrets ? ['CONTEXICO_URL=' + t.appUrl, 'CONTEXICO_TOKEN=' + this.secrets.token, 'CONTEXICO_WEBHOOK_SECRET=' + this.secrets.secret].join('\n') : '';
            },
            number(value) { return Number(value || 0).toLocaleString(document.documentElement.lang); },
            async showUsage(module) {
                this.error = ''; this.detail = null; this.deliveries = null; this.settings = null;
                try {
                    const r = await dms.request('GET', '/admin/modules/' + module.slug + '/usage');
                    if (r.ok) this.usage = {module, data: r.data.data}; else this.error = t.loadFailed;
                } catch (e) { this.error = t.network; }
            },
            async openSettings(module) {
                this.error = ''; this.message = ''; this.detail = null; this.deliveries = null; this.usage = null;
                try {
                    const r = await dms.request('GET', '/admin/modules/' + module.slug + '/settings');
                    if (!r.ok) { this.error = t.loadFailed; return; }
                    const d = r.data.data;
                    this.settings = {module, groups: d.groups, fields: d.fields, values: {}, raw: d.values, secrets: {}, clear: [], errors: {}, options: {}, statuses: {}, checks: {}, optionsMessage: '',
                        target: d.target, acknowledged: d.acknowledged, secretsBlocked: d.secrets_blocked, ack: false, locked: [], answered: false, overriddenUnknown: false, lastKnownOverridden: d.overridden || [], saved: {}};
                    this.applyValues(d.values);
                    const probes = this.connectors().length ? this.connectors().map(g => this.check(g.key)) : [this.check(null, true)];
                    await Promise.all(probes);
                    if (!this.settings) return;
                    this.settings.overriddenUnknown = !this.settings.answered;
                    const known = [...this.settings.lastKnownOverridden].sort().join(','), now = [...this.settings.locked].sort().join(',');
                    if (this.settings.answered && known !== now) {
                        const again = await dms.request('GET', '/admin/modules/' + module.slug + '/settings');
                        if (again.ok && this.settings) { this.applyValues(again.data.data.values); this.settings.lastKnownOverridden = again.data.data.overridden || []; }
                    }
                } catch (e) { this.error = t.network; }
            },
            applyValues(values) {
                this.settings.raw = values;
                for (const field of this.settings.fields) {
                    if (field.type !== 'secret') this.settings.values[field.key] = values[field.key] ?? null;
                }
            },
            connectors() { return this.settings ? this.settings.groups.filter(g => g.connection) : []; },
            fieldsOf(group) {
                if (!this.settings) return [];
                const connectors = this.connectors().map(g => g.key);
                return this.settings.fields.filter(f => group === null ? !connectors.includes(f.group) : f.group === group);
            },
            editable(group) { return this.fieldsOf(group).filter(f => !this.locked(f.key)); },
            hasSecretFields() { return !!this.settings && this.settings.fields.some(f => f.type === 'secret'); },
            locked(key) { return !!this.settings && this.settings.locked.includes(key); },
            visible(field) { return !field.show_if || this.settings.values[field.show_if.key] === field.show_if.equals; },
            isSet(key) { return !!(this.settings.raw[key] && this.settings.raw[key].is_set); },
            status(group) { return this.settings.statuses[group] || 'not_configured'; },
            targetText(secret) {
                const target = this.settings.target;
                const text = target.host ? (secret ? t.secretTarget : t.settingsTarget) : (secret ? t.secretTargetInactive : t.settingsTargetInactive);
                return text.replace(':name', target.name).replace(':version', target.version || '–').replace(':host', target.host || '');
            },
            shownProblems() { return this.info.problems.filter(p => p !== 'disabled'); },
            fieldValue(field) { return field.type === 'secret' ? (this.settings.secrets[field.key] || '') : (this.settings.values[field.key] ?? ''); },
            groupHasSecret(group) { return this.fieldsOf(group).some(f => f.type === 'secret'); },
            formatDay(date) { return new Date(date + 'T00:00:00Z').toLocaleDateString(document.documentElement.lang, {timeZone: 'UTC'}); },
            deliveryResult(row) { return [row.last_status_code, row.last_error ? (t.deliveryErrors[row.last_error] || row.last_error) : null].filter(v => v !== null).join(' – ') || '–'; },
            ackText() { return t.secretAcknowledge.replace(':name', this.settings.target.name).replace(':host', this.settings.target.host || ''); },
            choices(field) {
                const list = field.options_from_module ? (this.settings.options[field.key] || []) : field.options;
                const current = this.settings.values[field.key];
                return current && !list.some(o => o.value === current) ? [{value: current, label: current}, ...list] : list;
            },
            body() {
                const values = {};
                for (const field of this.settings.fields) {
                    if (this.locked(field.key) || (!this.settings.answered && this.settings.lastKnownOverridden.includes(field.key))) continue;
                    if (field.type === 'secret') { if (this.settings.secrets[field.key]) values[field.key] = this.settings.secrets[field.key]; }
                    else values[field.key] = field.type === 'number' && this.settings.values[field.key] !== null && this.settings.values[field.key] !== '' ? String(this.settings.values[field.key]) : this.settings.values[field.key];
                }
                const body = {values, clear: this.settings.clear.filter(key => !this.locked(key))};
                if (this.settings.ack) body.acknowledge = true;
                return body;
            },
            afterSave(data) {
                this.settings.secrets = {}; this.settings.clear = [];
                this.settings.acknowledged = data.acknowledged; this.settings.secretsBlocked = data.secrets_blocked; this.settings.target = data.target;
                if (data.acknowledged) this.settings.ack = false;
                this.applyValues(data.values);
                this.message = data.warning ? t.settingsSaved + ' ' + data.warning : t.settingsSaved;
            },
            async saveSettings(only = null) {
                this.busy = true; this.error = ''; this.message = ''; this.settings.errors = {};
                try {
                    const body = this.body();
                    if (only) body.only = only.filter(key => !this.locked(key));
                    const r = await dms.request('PUT', '/admin/modules/' + this.settings.module.slug + '/settings', body);
                    if (r.status === 422) { this.settings.errors = r.data.errors || {}; return false; }
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return false; }
                    this.afterSave(r.data.data);
                    return true;
                } catch (e) { this.error = t.network; return false; } finally { this.busy = false; }
            },
            async confirmAddress() { if (await this.saveSettings([])) await Promise.all(this.connectors().map(g => this.check(g.key))); },
            async saveGroup(group) {
                if (!(await this.saveSettings(this.fieldsOf(group.key).map(f => f.key)))) return;
                this.settings.saved[group.key] = new Date().toLocaleTimeString(document.documentElement.lang, {hour: '2-digit', minute: '2-digit'});
                await this.check(group.key);
            },
            async clearSecret(group, field) { this.settings.clear.push(field.key); if (await this.saveSettings(this.fieldsOf(group.key).map(f => f.key))) this.settings.statuses[group.key] = 'not_configured'; },
            refusal(r) {
                if (r.status !== 422 || !r.data) return null;
                if (r.data.errors && r.data.errors.acknowledge) { this.settings.errors = {...this.settings.errors, acknowledge: r.data.errors.acknowledge}; return r.data.errors.acknowledge[0]; }
                return r.data.error ? r.data.error.message : (r.data.message || t.loadFailed);
            },
            async check(group, silent = false) {
                const key = group || '_all';
                this.settings.statuses[key] = 'checking';
                try {
                    const body = {group, values: this.body().values};
                    if (this.settings.ack) body.acknowledge = true;
                    const r = await dms.request('POST', '/admin/modules/' + this.settings.module.slug + '/settings/check', body);
                    if (!this.settings) return;
                    const refused = this.refusal(r);
                    if (refused !== null) { this.settings.statuses[key] = 'error'; this.settings.checks[key] = [{status: 'error', message: refused}]; return; }
                    this.settings.statuses[key] = r.ok ? r.data.data.status : 'error';
                    if (!silent) this.settings.checks[key] = r.ok ? r.data.data.checks : [];
                    if (r.ok && Array.isArray(r.data.data.overridden)) {
                        this.settings.answered = true;
                        this.settings.overriddenUnknown = false;
                        this.settings.locked = r.data.data.overridden;
                    }
                } catch (e) { if (this.settings) this.settings.statuses[key] = 'error'; }
            },
            async checkAll() { this.busy = true; try { await this.check(null); } finally { this.busy = false; } },
            async loadOptions(field) {
                this.busy = true; this.settings.optionsMessage = '';
                try {
                    const body = {field: field.key, values: this.body().values};
                    if (this.settings.ack) body.acknowledge = true;
                    const r = await dms.request('POST', '/admin/modules/' + this.settings.module.slug + '/settings/options', body);
                    const refused = this.refusal(r);
                    if (refused !== null) { this.settings.optionsMessage = refused; return; }
                    if (!r.ok) { this.settings.optionsMessage = (r.data && r.data.error && r.data.error.message) || t.loadFailed; return; }
                    this.settings.options[field.key] = r.data.data.options;
                    if (r.data.data.message) this.settings.optionsMessage = r.data.data.message;
                    else if (r.data.data.options.length === 0) this.settings.optionsMessage = t.noOptions;
                } catch (e) { this.settings.optionsMessage = t.network; } finally { this.busy = false; }
            },
            async copy(value) {
                try { await navigator.clipboard.writeText(value); this.copied = true; } catch (e) { this.copied = false; }
            },
        };
    }

    dms.register({modulesPage});
</script>
@endpush
