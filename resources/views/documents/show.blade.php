@extends('layouts.app')
@section('title', __('dms.documents.detail'))
@section('active', 'documents')
@section('content')
<div x-data="documentDetail(@js($documentId))" @dms-me.window="groups = $event.detail.data.navigation ? $event.detail.data.navigation.document_groups : []" @document-related.window="relatedCount = $event.detail.count">
    <nav class="breadcrumb" aria-label="{{ __('dms.nav.breadcrumb') }}" x-show="doc" x-cloak>
        <a href="{{ route('documents.index') }}">{{ __('dms.nav.documents') }}</a><x-icon name="chevron_right" />
        <a :href="crumbUrl()" x-show="crumbGroup" x-text="crumbGroup && crumbGroup.name"></a>
        <span x-show="!crumbGroup" x-text="doc && doc.document_type ? doc.document_type.name : ''"></span>
    </nav>
    <div class="toolbar doc-header">
        <div class="doc-heading">
            <template x-if="doc"><span class="type-avatar large" :data-accent="doc.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(doc.document_type.icon || 'description')"></use></svg></span></template>
            <div class="doc-heading-text">
                <h2 x-text="doc ? doc.name : t.title"></h2>
                <template x-if="doc">
                    <dl class="details doc-chips">
                        <div><dt class="visually-hidden">{{ __('dms.documents.type') }}</dt><dd><x-type-chip type="doc.document_type" /></dd></div>
                        <div><dt class="visually-hidden">{{ __('dms.documents.department') }}</dt><dd><x-department-chip name="doc.department.name" /></dd></div>
                        <div><dt class="visually-hidden">{{ __('dms.documents.status') }}</dt><dd><x-status-chip status="doc.status" label="t.statuses[doc.status] || doc.status" /></dd></div>
                        <div><dt class="visually-hidden">{{ __('dms.documents.author') }}</dt><dd><span class="chip author-chip"><x-icon name="person" /><span x-text="doc.author.name" :title="doc.author.name"></span></span></dd></div>
                        <div x-show="relatedCount > 0" x-cloak><dt class="visually-hidden">{{ __('dms.related.title') }}</dt><dd><a class="chip related-chip" id="related-chip" href="#related-panel"><x-icon name="link" /><span x-text="relatedLabel()"></span></a></dd></div>
                    </dl>
                </template>
            </div>
        </div>
        <span class="row-actions">
            <a class="btn" x-show="doc && canEdit" :href="editUrl" x-cloak><x-icon name="edit" />{{ __('dms.common.edit') }}</a>
            @if (auth()->user()?->isAdmin())
                <button type="button" class="secondary" id="document-audit-open" x-show="doc" x-cloak @click="$dispatch('document-audit-open')"><x-icon name="history" />{{ __('dms.audit.document_button') }}</button>
            @endif
            <a class="btn secondary" id="document-back" href="{{ route('documents.index') }}" x-data="returnToList()"><x-icon name="arrow_back" />{{ __('dms.common.back') }}</a>
        </span>
    </div>
    <div class="error" id="document-error" x-show="error" x-text="error" x-cloak></div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>
    @if (auth()->user()?->isAdmin())
        <div x-data="documentAudit(@js($documentId))" @document-audit-open.window="show()" @keydown.escape.window="open = false">
            <div class="modal-backdrop" x-show="open" x-cloak @click.self="open = false">
                <div class="modal" id="document-audit" role="dialog" aria-modal="true" aria-labelledby="document-audit-title">
                    <div class="modal-header">
                        <h3 id="document-audit-title">{{ __('dms.audit.document_title') }}</h3>
                        <button type="button" class="small secondary" id="document-audit-close" @click="open = false">{{ __('dms.audit.close') }}</button>
                    </div>
                    <div class="error" x-show="error" x-text="error" x-cloak></div>
                    <p x-show="loaded && rows.length === 0" x-cloak>{{ __('dms.audit.history_empty') }}</p>
                    <template x-for="row in rows" :key="row.id">
                        <div class="audit-entry" :data-event="row.event">
                            <div class="audit-entry-head">
                                <span class="activity-icon" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon($dms.eventIcon(row.event))"></use></svg></span>
                                <span class="avatar small" :data-accent="$dms.accent($dms.actorName(row))" x-text="$dms.initials($dms.actorName(row))" :title="$dms.actorName(row)" aria-hidden="true"></span>
                                <strong x-text="row.sentence"></strong>
                                <template x-if="row.batch"><span class="chip batch-chip" :data-batch="row.batch.id" x-text="row.batch.undo ? @js(__('dms.document_batches.ui.label_undo')) : @js(__('dms.document_batches.ui.label'))"></span></template>
                            </div>
                            <div class="meta"><span x-text="formatDateTime(row.created_at)"></span> · <span x-text="$dms.actorName(row)"></span> · IP <span x-text="row.ip_address || '–'"></span> · <code x-text="row.event"></code></div>
                            <template x-if="row.changes && row.changes.length > 0">
                                <table class="audit-changes">
                                    <thead><tr><th>{{ __('dms.audit.field') }}</th><th>{{ __('dms.audit.action') }}</th><th>{{ __('dms.audit.before') }}</th><th>{{ __('dms.audit.after') }}</th></tr></thead>
                                    <tbody>
                                        <template x-for="(change, i) in row.changes" :key="i">
                                            <tr :data-field="change.field"><td x-text="change.field"></td><td :class="'action-' + change.action" x-text="t.actions[change.action]"></td><td><del x-show="change.from !== ''" x-text="change.from"></del></td><td x-text="change.to"></td></tr>
                                        </template>
                                    </tbody>
                                </table>
                            </template>
                            <p class="hint" x-show="row.unrecorded && row.unrecorded.length > 0" x-text="t.unrecorded + ' ' + (row.unrecorded || []).join(', ')"></p>
                            <template x-if="!row.changes && row.context && row.context.length > 0">
                                <dl class="details audit-details">
                                    <template x-for="pair in row.context" :key="pair.key"><div class="details-row"><dt x-text="pair.key"></dt><dd x-text="pair.value"></dd></div></template>
                                </dl>
                            </template>
                        </div>
                    </template>
                    <button type="button" class="secondary" id="document-audit-older" x-show="next" x-cloak :disabled="busy" @click="load()">{{ __('dms.audit.load_older') }}</button>
                </div>
            </div>
        </div>
    @endif

    <template x-if="doc">
        <div class="doc-layout">
            <div class="doc-main">
            <div class="form-panel" id="document-info">
                <h3 class="section-title"><x-icon name="info" />{{ __('dms.documents.info') }}</h3>
                <dl class="details">
                    <dt>{{ __('dms.documents.created_at') }}</dt><dd x-text="formatDateTime(doc.created_at)"></dd>
                    <dt>{{ __('dms.documents.updated_at') }}</dt><dd x-text="formatDateTime(doc.updated_at)"></dd>
                </dl>
                <p class="hint" x-text="t.versionNotice.replace(':version', doc.type_version)"></p>
            </div>

            <div class="form-panel" id="document-summary" x-show="doc.summary || canSummarize" x-cloak>
                <h3 class="section-title"><x-icon name="short_text" />{{ __('dms.documents.summary') }}</h3>
                <p x-show="doc.summary" x-text="doc.summary"></p>
                <template x-if="canSummarize">
                    <div class="summary-assistant" id="document-summary-assistant">
                        <div class="row-actions">
                            <button type="button" class="secondary" id="document-summary-propose" :disabled="summaryAi.busy || summaryAi.saving || aiReason !== null" :aria-describedby="aiReason !== null ? 'document-summary-reason' : null" @click="proposeSummary()"><x-icon name="auto_awesome" />{{ __('dms.documents.document_assistant.ui.summarize') }}</button>
                        </div>
                        <div class="hint" id="document-summary-reason" x-show="aiReason !== null" x-text="aiReasonText" x-cloak></div>
                        <div class="hint" id="document-summary-working" x-show="summaryAi.busy" x-cloak>{{ __('dms.documents.document_assistant.ui.summarizing') }}</div>
                        <div class="visually-hidden" id="document-summary-status" role="status" x-text="summaryAi.status"></div>
                        <div class="field-error" id="document-summary-error" role="alert" x-show="summaryAi.error" x-text="summaryAi.error" x-cloak></div>
                        <section class="ai-proposal" id="document-summary-proposal" x-show="summaryAi.proposal" x-cloak aria-labelledby="document-summary-proposal-title">
                            <h4 class="ai-proposal-title" id="document-summary-proposal-title" tabindex="-1"><x-icon name="auto_awesome" />{{ __('dms.documents.document_assistant.ui.proposal') }}</h4>
                            <div class="ai-proposal-text" id="document-summary-proposal-text" x-text="summaryAi.proposal ? summaryAi.proposal.summary : ''"></div>
                            <div class="hint ai-note" id="document-summary-partial" x-show="summaryAi.proposal && !summaryAi.proposal.complete">{{ __('dms.documents.document_assistant.ui.partial') }}</div>
                            <div class="hint ai-leaves" id="document-summary-leaves" x-text="leavesText(summaryAi.proposal)"></div>
                            <div class="hint" id="document-summary-replaces" x-show="doc.summary">{{ __('dms.documents.document_assistant.ui.replaces') }}</div>
                            <div class="row-actions">
                                <button type="button" id="document-summary-save" :disabled="summaryAi.saving || summaryAi.busy" @click="saveSummary()"><x-icon name="check" />{{ __('dms.documents.document_assistant.ui.save') }}</button>
                                <button type="button" class="secondary" id="document-summary-discard" :disabled="summaryAi.saving" @click="discardSummary()"><x-icon name="close" />{{ __('dms.documents.document_assistant.ui.discard') }}</button>
                            </div>
                        </section>
                    </div>
                </template>
            </div>

            <div class="form-panel" id="document-metadata">
                <h3 class="section-title"><x-icon name="list" />{{ __('dms.documents.metadata') }}</h3>
                <p class="hint" x-show="fields.length === 0">{{ __('dms.documents.no_metadata') }}</p>
                <dl class="details">
                    <template x-for="field in fields" :key="field.key">
                        <div class="details-row"><dt x-text="field.name"></dt><dd x-text="display(field)"></dd></div>
                    </template>
                </dl>
            </div>

            <template x-if="canAsk">
                <section class="form-panel" id="document-assistant" aria-labelledby="document-assistant-title">
                    <h3 class="section-title" id="document-assistant-title"><x-icon name="auto_awesome" />{{ __('dms.documents.document_assistant.ui.title') }}</h3>
                    <div class="ai-notice" id="document-assistant-warning"><x-icon name="warning" /><span>{{ __('dms.documents.document_assistant.ui.warning') }}</span></div>
                    <div class="hint" id="document-assistant-privacy">{{ __('dms.documents.document_assistant.ui.privacy') }}</div>
                    <div class="hint" id="document-assistant-data-only" x-show="aiReason === 'no_text' || aiReason === 'text_pending'" x-cloak>{{ __('dms.documents.document_assistant.ui.data_only') }}</div>
                    <div id="document-assistant-live" aria-live="polite">
                    <ol class="ai-exchanges" id="document-assistant-exchanges" aria-label="{{ __('dms.documents.document_assistant.ui.conversation') }}" x-show="chat.exchanges.length > 0 || chat.pending !== ''" x-cloak>
                        <template x-for="exchange in chat.exchanges" :key="exchange.key">
                            <li class="ai-exchange" :data-found="exchange.found ? 'true' : 'false'">
                                <div class="ai-question" x-text="exchange.question"></div>
                                <div class="ai-answer" x-show="exchange.found" x-text="exchange.answer"></div>
                                <div class="ai-answer ai-not-found" x-show="!exchange.found" x-text="exchange.complete ? t.ai.not_found : t.ai.not_found_part"></div>
                                <ul class="ai-citations" aria-label="{{ __('dms.documents.document_assistant.ui.citations') }}" x-show="exchange.found && exchange.citations.length > 0">
                                    <template x-for="(citation, index) in exchange.citations" :key="index">
                                        <li>
                                            <template x-if="citationFile(citation)">
                                                <button type="button" class="chip ai-citation" :data-file="citation.file_id" :title="citationLabel(citation)" :aria-label="$dms.fill(t.ai.show_citation, 'name', citation.file_name || '') + ': ' + citation.quote" @click="showCitation(citation)"><x-icon name="attach_file" /><span x-text="citationLabel(citation)"></span></button>
                                            </template>
                                            <template x-if="!citationFile(citation)">
                                                <span class="chip ai-citation" :data-file="citation.file_id === null ? 'data' : citation.file_id" :title="citationLabel(citation)"><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon(citation.file_id === null ? 'list' : 'attach_file')"></use></svg><span x-text="citationLabel(citation)"></span></span>
                                            </template>
                                        </li>
                                    </template>
                                </ul>
                                <div class="hint ai-note" data-note="no-citation" x-show="exchange.found && exchange.citations.length === 0">{{ __('dms.documents.document_assistant.ui.no_citation') }}</div>
                                <div class="hint ai-note" data-note="partial" x-show="exchange.found && !exchange.complete">{{ __('dms.documents.document_assistant.ui.partial') }}</div>
                                <div class="hint ai-leaves" x-text="leavesText(exchange)"></div>
                            </li>
                        </template>
                        <li class="ai-exchange ai-pending" id="document-assistant-pending" x-show="chat.pending !== ''">
                            <div class="ai-question" x-text="chat.pending"></div>
                            <div class="hint" id="document-assistant-working"><x-icon name="hourglass_empty" />{{ __('dms.documents.document_assistant.ui.working') }}</div>
                        </li>
                    </ol>
                    </div>
                    <div class="field-error" id="document-assistant-error" role="alert" x-show="chat.error" x-text="chat.error" x-cloak></div>
                    <form class="ai-ask" id="document-assistant-form" @submit.prevent="ask()">
                        <label for="document-assistant-question">{{ __('dms.documents.document_assistant.ui.question') }}</label>
                        <textarea id="document-assistant-question" rows="2" maxlength="{{ \App\Documents\DocumentAssistant::MAX_QUESTION }}" autocomplete="off" x-model="chat.question" aria-describedby="document-assistant-hint document-assistant-warning document-assistant-privacy" @keydown.enter="questionKey($event)"></textarea>
                        <div class="hint" id="document-assistant-hint">{{ __('dms.documents.document_assistant.ui.question_hint', ['max' => \App\Documents\DocumentAssistant::MAX_QUESTION]) }}</div>
                        <div class="row-actions">
                            <button type="submit" id="document-assistant-send" :disabled="chat.busy || chat.question.trim() === ''"><x-icon name="send" />{{ __('dms.documents.document_assistant.ui.send') }}</button>
                            <button type="button" class="secondary" id="document-assistant-cancel" x-show="chat.busy" x-cloak @click="cancelQuestion()"><x-icon name="close" />{{ __('dms.documents.document_assistant.ui.cancel') }}</button>
                            <button type="button" class="secondary" id="document-assistant-new" x-show="chat.exchanges.length > 0 || chat.busy" x-cloak @click="newConversation()"><x-icon name="refresh" />{{ __('dms.documents.document_assistant.ui.new_conversation') }}</button>
                        </div>
                    </form>
                </section>
            </template>

            @include('documents._counterparty')

            @include('documents._related')

            <div class="form-panel" id="approval-panel">
                <h3 class="section-title"><x-icon name="assignment_turned_in" />{{ __('dms.approval.title') }}</h3>
                <template x-for="message in approvalErrors"><div class="field-error" x-text="message"></div></template>
                <button type="button" x-show="approval && approval.permissions.submit" :disabled="busy" @click="submit()" x-cloak>{{ __('dms.approval.submit') }}</button>
                <p x-show="approval && approval.rounds.length === 0">{{ __('dms.approval.none') }}</p>
                <template x-for="(round, index) in rounds" :key="round.round">
                    <div class="approval-round" :data-round="round.round">
                        <template x-if="index === 1"><h4 class="approval-history-title">{{ __('dms.approval.history') }}</h4></template>
                        <h4>
                            <span x-text="t.round.replace(':round', round.round)"></span>
                            <span class="badge" :data-round-status="round.status" x-text="t.instanceStatuses[round.status]"></span>
                        </h4>
                        <p class="hint">{{ __('dms.approval.submitted_by') }}: <span x-text="round.submitted_by.name"></span>, <span x-text="formatDateTime(round.submitted_at)"></span></p>
                        <ol class="approval-steps" role="list" :style="'--steps: ' + round.steps.length">
                            <template x-for="(step, si) in round.steps" :key="step.id">
                                <li class="approval-step" role="listitem" :data-status="step.status" :style="'--step: ' + (si + 1)">
                                    <span class="step-track" aria-hidden="true"><span class="step-marker"><svg class="icon" focusable="false"><use :href="$dms.icon($dms.stepIcon(step.status))"></use></svg></span></span>
                                    <strong class="step-name" x-text="step.level_order + '. ' + step.name"></strong>
                                    <span class="badge" x-text="t.stepStatuses[step.status]"></span>
                                    <div class="hint">{{ __('dms.approval.approvers') }}: <span class="approval-approvers" x-text="$dms.names(step.approvers)"></span></div>
                                    <div class="step-decision" x-show="step.decided_by" x-cloak>
                                        {{ __('dms.approval.decided_by') }}: <span x-text="step.decided_by && step.decided_by.name"></span>, <time :datetime="step.decided_at" x-text="step.decided_at && formatDateTime(step.decided_at)"></time>
                                        <div class="approval-comment" x-show="step.comment" x-text="step.comment"></div>
                                    </div>
                                    <div class="step-act" x-show="step.can_decide || (approval.permissions.add_approver && step.status === 'active')" x-cloak>
                                        <p class="step-act-title" x-text="t.stepAct.replace(':step', step.level_order + '. ' + step.name)"></p>
                                        <div x-show="step.can_decide">
                                            <label :for="'comment-' + step.id">{{ __('dms.approval.comment') }}</label>
                                            <textarea :id="'comment-' + step.id" rows="2" maxlength="2000" x-model="decision['c' + step.id]"></textarea>
                                            <p class="hint">{{ __('dms.approval.reject_hint', ['min' => config('contexico.workflow.reject_comment_min')]) }}</p>
                                            <button type="button" :disabled="busy" @click="decide(step, true)">{{ __('dms.approval.approve') }}</button>
                                            <button type="button" class="danger" :disabled="busy" @click="decide(step, false)">{{ __('dms.approval.reject') }}</button>
                                        </div>
                                        <div x-show="approval.permissions.add_approver && step.status === 'active'">
                                            <label :for="'approver-' + step.id">{{ __('dms.approval.add_approver') }}</label>
                                            <select :id="'approver-' + step.id" x-model="newApprover['s' + step.id]">
                                                <option value="">{{ __('dms.approval.choose_user') }}</option>
                                                <template x-for="person in activeUsers" :key="person.id"><option :value="person.id" x-text="person.name"></option></template>
                                            </select>
                                            <button type="button" class="secondary" :disabled="busy || !newApprover['s' + step.id]" @click="addApprover(step)">{{ __('dms.approval.add_approver') }}</button>
                                        </div>
                                    </div>
                                </li>
                            </template>
                        </ol>
                    </div>
                </template>
            </div>

            <div class="form-panel" id="document-files-panel">
                <h3 class="section-title"><x-icon name="attach_file" />{{ __('dms.files.title') }}</h3>
                <p x-show="doc.files.length === 0">{{ __('dms.files.empty') }}</p>
                <table class="files-table" x-show="doc.files.length > 0">
                    <thead><tr><th>{{ __('dms.files.name') }}</th><th>{{ __('dms.files.text') }}</th></tr></thead>
                    <tbody>
                        <template x-for="file in doc.files" :key="file.id">
                            <tr :data-file="file.id">
                                <td class="file-name">
                                    <div class="file-cell">
                                        <span class="file-thumb" aria-hidden="true">
                                            <template x-if="file.has_thumbnail && !failedThumbs[file.id]"><img :src="$dms.thumbnailUrl(doc.id, file.id)" alt="" loading="lazy" width="32" height="45" x-on:error="failedThumbs[file.id] = true"></template>
                                            <template x-if="!file.has_thumbnail || failedThumbs[file.id]"><svg class="icon" focusable="false"><use :href="$dms.icon($dms.fileIcon(file.mime_type))"></use></svg></template>
                                        </span>
                                        <span class="file-name-text"><span x-text="file.name"></span><span class="hint file-meta"><span class="file-size" :title="t.size" x-text="formatSize(file.size)"></span> · <time :datetime="file.created_at" :title="t.uploadedAt" x-text="formatDateTime(file.created_at)"></time></span></span>
                                    </div>
                                    <div class="file-actions">
                                        <a class="btn small secondary" :href="downloadUrl(file)" @click.prevent="download(file)"><x-icon name="file_download" />{{ __('dms.files.download') }}</a>
                                        <button type="button" class="small secondary" x-show="canReindex(file)" :disabled="busy" @click="reindex(file)" x-cloak><x-icon name="sync" />{{ __('dms.files.reindex') }}</button>
                                        <button type="button" class="small danger" x-show="canEdit" @click="remove(file)"><x-icon name="delete" />{{ __('dms.files.remove') }}</button>
                                    </div>
                                </td>
                                <td class="text-status" :data-text-status="file.text_status || 'none'">
                                    <span class="badge" :data-text-status="file.text_status || 'none'"><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon(textIcon(file))"></use></svg><span x-text="textLabel(file)"></span></span>
                                    <span class="hint" x-show="file.content_truncated" x-text="t.textTruncated"></span>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                <p class="hint" x-show="!canEdit" x-cloak>{{ __('dms.approval.not_editable') }}</p>
                @include('documents._upload', ['wrapper' => 'form'])
            </div>
            <div class="form-panel" id="history-panel" x-data="documentHistory(doc.id)" @document-files-changed.window="reload()" @document-related-changed.window="reload()" @document-counterparty-changed.window="reload()" @document-summary-changed.window="reload()">
                <h3 class="section-title"><x-icon name="history" />{{ __('dms.audit.history') }}</h3>
                <p x-show="loaded && rows.length === 0" x-cloak>{{ __('dms.audit.history_empty') }}</p>
                <ul class="history timeline">
                    <template x-for="row in rows" :key="row.id">
                        <li :data-event="row.event">
                            <span class="activity-icon" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon($dms.eventIcon(row.event))"></use></svg></span>
                            <span class="avatar small" :data-accent="$dms.accent($dms.actorName(row))" x-text="$dms.initials($dms.actorName(row))" :title="$dms.actorName(row)" aria-hidden="true"></span>
                            <span class="timeline-body"><span class="timeline-text" x-text="row.sentence"></span><template x-if="row.batch"><span class="chip batch-chip" :data-batch="row.batch.id" x-text="row.batch.undo ? @js(__('dms.document_batches.ui.label_undo')) : @js(__('dms.document_batches.ui.label'))"></span></template><time class="hint" :datetime="row.created_at" :title="row.created_at" x-text="formatDateTime(row.created_at)"></time></span>
                        </li>
                    </template>
                </ul>
                <button type="button" class="small secondary" id="history-older" x-show="next" x-cloak :disabled="busy" @click="load()">{{ __('dms.audit.load_older') }}</button>
            </div>
            </div>
            <aside class="preview-panel" id="preview-panel">
                <div class="preview-toolbar">
                    <div class="preview-title">
                        <select id="preview-file" x-show="doc.files.length > 1" x-model="previewId" @change="selectPreview(previewId)" aria-label="{{ __('dms.files.preview_file') }}">
                            <template x-for="file in doc.files" :key="file.id"><option :value="file.id" x-text="file.name"></option></template>
                        </select>
                        <strong x-show="doc.files.length === 1" x-text="doc.files[0] && doc.files[0].name"></strong>
                        <span x-show="doc.files.length === 0">{{ __('dms.files.preview_title') }}</span>
                    </div>
                    <div class="preview-actions">
                        <a class="btn secondary small" x-show="previewFile" :href="previewFile && downloadUrl(previewFile)" :download="previewFile && previewFile.name" @click.prevent="download(previewFile)">{{ __('dms.files.download') }}</a>
                    </div>
                </div>
                <div class="preview-body">
                    <p class="preview-message" x-show="doc.files.length === 0">{{ __('dms.files.preview_empty') }}</p>
                    <p class="preview-message" x-show="previewFile && previewKind === 'none'" x-cloak>{{ __('dms.files.preview_unsupported') }}</p>
                    <p class="preview-message" x-show="previewLoading" x-cloak>{{ __('dms.common.loading') }}</p>
                    <p class="preview-message error" x-show="previewError" x-text="previewError" x-cloak></p>
                    <div class="preview-frame-box" x-show="previewKind === 'pdf' && previewUrl" x-effect="$dms.frame($el, previewKind === 'pdf' ? previewUrl : null)" x-cloak><iframe class="preview-frame" id="preview-pdf" title="{{ __('dms.files.preview_title') }}"></iframe></div>
                    <img class="preview-image" id="preview-image" x-show="previewKind === 'image' && previewUrl" :src="previewKind === 'image' ? previewUrl : null" :alt="previewFile && previewFile.name" x-cloak>
                </div>
            </aside>
        </div>
    </template>
</div>
@endsection
@push('scripts')
@include('documents._upload-script')
<script nonce="{{ $cspNonce }}">
    function documentDetail(id) {
        const t = @js(['inactiveUser' => __('dms.users.inactive_suffix'), 
            'title' => __('dms.documents.detail'), 'statuses' => __('dms.documents.statuses'), 'versionNotice' => __('dms.documents.version_notice'),
            'upload' => __('dms.files.upload'), 'uploading' => __('dms.files.uploading'), 'confirmRemove' => __('dms.files.confirm_remove'),
            'uploadFailed' => __('dms.files.upload_failed'), 'tooLarge' => __('dms.files.too_large'), 'storage' => __('dms.files.storage_unavailable'),
            'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'),
            'notFound' => __('dms.documents.not_found'), 'notDraft' => __('dms.documents.not_draft'), 'forbidden' => __('dms.common.forbidden'), 'previewFailed' => __('dms.files.preview_failed'),
            'textStatuses' => __('dms.files.text_statuses'), 'errorCodes' => __('dms.files.error_codes'), 'textTruncated' => __('dms.files.text_truncated'), 'reindexFailed' => __('dms.files.reindex_failed'),
            'round' => __('dms.approval.round'), 'stepStatuses' => __('dms.approval.step_statuses'), 'instanceStatuses' => __('dms.approval.instance_statuses'), 'conflict' => __('dms.approval.conflict'),
            'uploadedAt' => __('dms.files.uploaded_at'), 'size' => __('dms.files.size'), 'stepAct' => __('dms.approval.step_act'),
            'related' => [trans_choice('dms.related.chip', 1), trans_choice('dms.related.chip', 2, ['count' => ':count']), trans_choice('dms.related.chip', 5, ['count' => ':count'])],
            'ai' => __('dms.documents.document_assistant.ui'), 'aiFailed' => __('dms.documents.document_assistant.errors.module_error'),
            'aiReasons' => ['no_text' => __('dms.documents.document_assistant.errors.no_text'), 'text_pending' => __('dms.documents.document_assistant.errors.text_pending')],
        ]);
        const editUrl = @js(route('documents.edit', ['documentId' => $documentId]));
        const groupId = (new URLSearchParams(window.location.search).get('group') || '').replace(/\D/g, '');
        const aiLimits = @js(['history' => \App\Documents\DocumentAssistant::MAX_HISTORY, 'answer' => \App\Documents\DocumentAssistant::MAX_HISTORY_ANSWER]);
        const freshChat = () => ({question: '', pending: '', exchanges: [], busy: false, error: ''});
        let askToken = 0, askAbort = null, summaryToken = 0, exchangeKey = 0;
        return {
            ...documentUpload({
                id: () => id,
                existing: (vm) => vm.doc ? vm.doc.files.map((file) => file.id) : [],
                editable: (vm) => vm.canEdit,
                done: (vm, locked) => vm.filesUploaded(locked),
                texts: {upload: t.upload, uploading: t.uploading, uploadFailed: t.uploadFailed, tooLarge: t.tooLarge, storage: t.storage, network: t.network},
            }),
            t, editUrl, groups: [], failedThumbs: {}, relatedCount: 0, doc: null, fields: [], departments: [], users: [], me: null, approval: null, approvalErrors: [], previewId: '', previewUrl: '', previewKind: '', previewLoading: false, previewError: '', previewToken: 0, decision: {}, newApprover: {}, loading: true, busy: false, error: '',
            summaryAi: {busy: false, saving: false, error: '', proposal: null, status: ''}, chat: freshChat(),
            crumbUrl() { return this.crumbGroup ? @js(route('documents.index')) + '?group=' + encodeURIComponent(this.crumbGroup.id) : null; },
            get activeUsers() { return this.users.filter((user) => user.active !== false); },
            get crumbGroup() { return groupId === '' ? null : this.groups.find((group) => String(group.id) === groupId) || null; },
            get previewFile() { return this.doc ? this.doc.files.find(file => String(file.id) === String(this.previewId)) || null : null; },
            kindOf(file) {
                const extension = file.name.split('.').pop().toLowerCase();
                return extension === 'pdf' ? 'pdf' : (['png', 'jpg', 'jpeg'].includes(extension) ? 'image' : 'none');
            },
            clearPreview() {
                if (this.previewUrl) URL.revokeObjectURL(this.previewUrl);
                this.previewUrl = ''; this.previewKind = ''; this.previewError = '';
            },
            async syncPreview() {
                if (this.doc.files.length === 0) { this.previewId = ''; this.clearPreview(); return; }
                if (!this.previewFile) await this.selectPreview(this.doc.files[0].id);
            },
            async selectPreview(fileId) {
                this.previewId = String(fileId);
                this.clearPreview();
                const file = this.previewFile;
                if (!file) return;
                this.previewKind = this.kindOf(file);
                if (this.previewKind === 'none') return;
                const token = ++this.previewToken;
                this.previewLoading = true;
                try {
                    const r = await fetch(this.downloadUrl(file), {headers: {Accept: '*/*'}});
                    if (token !== this.previewToken) return;
                    if (!r.ok) {
                        const message = await dms.previewFailure(r);
                        if (token === this.previewToken) { this.previewError = message; this.previewKind = ''; }
                        return;
                    }
                    const blob = await r.blob();
                    if (token === this.previewToken) this.previewUrl = URL.createObjectURL(blob);
                } catch (e) { if (token === this.previewToken) { this.previewError = t.previewFailed; this.previewKind = ''; } } finally { if (token === this.previewToken) this.previewLoading = false; }
            },
            get canEdit() { return !!this.approval && this.approval.permissions.edit; },
            get ai() {
                const state = this.doc ? this.doc.assistant : null;
                return this.documentAssistant === true && state && state.reason !== 'excluded' ? state : null;
            },
            get aiReason() { return this.ai && this.ai.reason ? this.ai.reason : null; },
            get aiReasonText() { return this.aiReason !== null ? t.aiReasons[this.aiReason] || '' : ''; },
            get canSummarize() { return !!this.ai && this.ai.summary === true; },
            get canAsk() { return !!this.ai && this.ai.questions === true; },
            leavesText(result) { return result && t.ai.leaves[result.leaves] ? t.ai.leaves[result.leaves] : ''; },
            aiFailure(r) {
                if (r.status === 429) return t.ai.too_many;
                const failure = r.data && r.data.error ? r.data.error : null;
                if (failure && failure.code === 'excluded') { this.hideAssistant(); return ''; }
                if (failure && typeof failure.message === 'string' && failure.message !== '') return failure.message;
                if (r.status === 422 && r.data && r.data.errors) return Object.values(r.data.errors).flat()[0];
                if (r.status === 403) return t.forbidden;
                if (r.status === 404) return t.notFound;
                return t.aiFailed;
            },
            hideAssistant() {
                summaryToken++;
                this.stopQuestion();
                this.summaryAi = {busy: false, saving: false, error: '', proposal: null, status: ''};
                this.chat = freshChat();
                if (this.doc) this.doc.assistant = {summary: false, questions: false, reason: 'excluded'};
            },
            async proposeSummary() {
                if (!this.canSummarize || this.aiReason !== null || this.summaryAi.busy || this.summaryAi.saving) return;
                const token = ++summaryToken;
                this.summaryAi.busy = true; this.summaryAi.error = ''; this.summaryAi.proposal = null; this.summaryAi.status = t.ai.summarizing;
                try {
                    const r = await dms.request('POST', '/documents/' + id + '/summary-proposal');
                    if (token !== summaryToken) return;
                    const owns = this.ownsFocus('document-summary');
                    if (r.ok && r.data && r.data.data && typeof r.data.data.summary === 'string') {
                        this.summaryAi.proposal = r.data.data;
                        this.summaryAi.status = owns ? '' : t.ai.proposal_ready;
                        if (owns) this.moveFocus('document-summary-proposal-title');
                    } else this.summaryFailed(this.aiFailure(r), owns, 'document-summary-propose');
                } catch (e) { if (token === summaryToken) this.summaryFailed(t.network, this.ownsFocus('document-summary'), 'document-summary-propose'); } finally { if (token === summaryToken) this.summaryAi.busy = false; }
            },
            summaryFailed(message, owns, focusId) {
                this.summaryAi.error = message; this.summaryAi.status = '';
                if (owns) this.moveFocus(focusId);
            },
            discardSummary() {
                const owns = this.ownsFocus('document-summary');
                this.summaryAi.proposal = null; this.summaryAi.error = ''; this.summaryAi.status = '';
                if (owns) this.moveFocus('document-summary-propose');
            },
            async saveSummary() {
                const proposal = this.summaryAi.proposal;
                if (!proposal || this.summaryAi.saving || this.summaryAi.busy) return;
                this.summaryAi.saving = true; this.summaryAi.error = ''; this.summaryAi.status = '';
                try {
                    const r = await dms.request('PUT', '/documents/' + id + '/summary', {summary: proposal.summary});
                    const owns = this.ownsFocus('document-summary');
                    if (r.ok && r.data && r.data.data) {
                        const saved = r.data.data;
                        this.doc.summary = saved.summary; this.doc.updated_at = saved.updated_at; this.doc.assistant = saved.assistant;
                        this.summaryAi.proposal = null; this.summaryAi.status = t.ai.saved;
                        if (owns) this.moveFocus('document-summary-propose');
                        window.dispatchEvent(new CustomEvent('document-summary-changed'));
                    } else this.summaryFailed(r.status === 422 && r.data && r.data.errors ? Object.values(r.data.errors).flat()[0] : (r.status === 403 ? t.forbidden : (r.status === 404 ? t.notFound : t.saveFailed)), owns, 'document-summary-save');
                } catch (e) { this.summaryFailed(t.network, this.ownsFocus('document-summary'), 'document-summary-save'); } finally { this.summaryAi.saving = false; }
            },
            focusLost() {
                const active = document.activeElement;
                return !active || active === document.body || active.disabled === true || active.getClientRects().length === 0;
            },
            ownsFocus(panelId) {
                const panel = document.getElementById(panelId);
                return this.focusLost() || (!!panel && panel.contains(document.activeElement));
            },
            moveFocus(targetId, onlyIfLost = false) {
                this.$nextTick(() => (document.visibilityState === 'visible' ? requestAnimationFrame : setTimeout)(() => {
                    const target = document.getElementById(targetId);
                    if (target && (!onlyIfLost || this.focusLost())) target.focus({preventScroll: onlyIfLost});
                }));
            },
            aiHistory() {
                return this.chat.exchanges.slice(-aiLimits.history).map(exchange => ({question: exchange.question, answer: Array.from(exchange.answer).slice(0, aiLimits.answer).join('')}));
            },
            questionKey(event) {
                if (event.shiftKey || event.isComposing) return;
                event.preventDefault();
                this.ask();
            },
            async ask() {
                const question = this.chat.question.trim();
                if (!this.canAsk || question === '' || this.chat.busy) return;
                const history = this.aiHistory();
                const token = ++askToken;
                const controller = new AbortController();
                askAbort = controller;
                const fromSend = document.activeElement === document.getElementById('document-assistant-send');
                this.chat.busy = true; this.chat.error = ''; this.chat.pending = question; this.chat.question = '';
                if (fromSend) this.focusQuestion();
                try {
                    const r = await dms.request('POST', '/documents/' + id + '/questions', {question, history}, controller.signal);
                    if (token !== askToken) return;
                    const data = r.ok && r.data ? r.data.data : null;
                    if (data && typeof data.answer === 'string') {
                        this.chat.exchanges.push({key: ++exchangeKey, question, answer: data.answer, found: data.found === true, complete: data.complete !== false, leaves: data.leaves, citations: Array.isArray(data.citations) ? data.citations : []});
                    } else {
                        this.chat.error = this.aiFailure(r);
                        this.restoreQuestion(question);
                    }
                } catch (e) {
                    if (token === askToken) { this.chat.error = t.network; this.restoreQuestion(question); }
                } finally {
                    if (token === askToken) {
                        const owns = this.ownsFocus('document-assistant');
                        askAbort = null; this.chat.busy = false; this.chat.pending = '';
                        if (owns) this.moveFocus('document-assistant-question', true);
                    }
                }
            },
            restoreQuestion(question) { if (this.chat.question.trim() === '') this.chat.question = question; },
            stopQuestion() {
                askToken++;
                if (askAbort) askAbort.abort();
                askAbort = null;
            },
            focusQuestion() { this.$nextTick(() => { const field = document.getElementById('document-assistant-question'); if (field) field.focus(); }); },
            cancelQuestion() {
                const question = this.chat.pending;
                this.stopQuestion();
                this.chat.busy = false; this.chat.pending = '';
                this.restoreQuestion(question);
                this.focusQuestion();
            },
            newConversation() {
                const draft = this.chat.question;
                this.stopQuestion();
                this.chat = freshChat();
                this.chat.question = draft;
                this.focusQuestion();
            },
            citationFile(citation) {
                return citation.file_id === null || !this.doc ? null : this.doc.files.find(file => file.id === citation.file_id) || null;
            },
            citationLabel(citation) { return (citation.file_id === null ? t.ai.document_data : (citation.file_name || '')) + ': ' + citation.quote; },
            showCitation(citation) {
                const file = this.citationFile(citation);
                if (!file) return;
                if (String(this.previewId) !== String(file.id) || (!this.previewUrl && !this.previewLoading)) this.selectPreview(file.id);
                this.$nextTick(() => { const panel = document.getElementById('preview-panel'); if (panel) panel.scrollIntoView({block: 'nearest'}); });
            },
            async refreshAssistant() {
                try {
                    const r = await dms.request('GET', '/documents/' + id);
                    if (r.ok && this.doc && r.data && r.data.data) this.doc.assistant = r.data.data.assistant;
                } catch (e) {}
            },
            relatedLabel() { const n = this.relatedCount; return (n === 1 ? t.related[0] : (n < 5 ? t.related[1] : t.related[2])).replace(':count', n); },
            get rounds() { return this.approval ? [...this.approval.rounds].reverse() : []; },
            lang() { return document.documentElement.lang; },
            formatDateTime(value) { return new Date(value).toLocaleString(this.lang()); },
            formatSize(bytes) { return bytes < 1024 ? bytes + ' B' : (bytes < 1048576 ? (bytes / 1024).toFixed(1) + ' kB' : (bytes / 1048576).toFixed(1) + ' MB'); },
            downloadUrl(file) { return dms.api + '/documents/' + id + '/files/' + file.id; },
            async download(file) {
                if (!file) return;
                this.error = '';
                try { this.error = await dms.download(this.downloadUrl(file), file.name); } catch (e) { this.error = t.network; }
                if (this.error) dms.reveal('document-error');
            },
            display(field) {
                const v = this.doc.metadata[field.key];
                if (v === undefined || v === null) return '–';
                if (field.data_type === 'amount') return Number(v.value).toLocaleString(this.lang()) + ' ' + v.currency;
                if (field.data_type === 'number') return Number(v).toLocaleString(this.lang());
                if (field.data_type === 'date') return new Date(v + 'T00:00:00').toLocaleDateString(this.lang());
                if (field.data_type === 'department_ref') { const d = this.departments.find(x => x.id === v); return d ? d.name : '#' + v; }
                if (field.data_type === 'user_ref') { const u = this.users.find(x => x.id === v); return u ? u.name + (u.active === false ? ' ' + t.inactiveUser : '') : '#' + v; }
                return String(v);
            },
            async init() {
                try {
                    await this.load();
                    if (!this.doc) return;
                    const [type, departments, users, approval, me] = await Promise.all([
                        dms.request('GET', '/document-types/' + this.doc.document_type.id + '?version=' + this.doc.type_version), dms.request('GET', '/departments'), dms.request('GET', '/users?include_inactive=1'), dms.request('GET', '/documents/' + id + '/approval'), dms.request('GET', '/me'),
                    ]);
                    if (me.ok) this.me = me.data.data;
                    if (approval.ok) this.approval = approval.data.data;
                    if (!type.ok) { this.error = t.loadFailed; return; }
                    this.fields = type.data.data.fields;
                    if (departments.ok) this.departments = departments.data.data;
                    if (users.ok) this.users = users.data.data;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async load() {
                const r = await dms.request('GET', '/documents/' + id);
                if (r.ok) { this.doc = r.data.data; this.watchTexts(); await this.syncPreview(); } else this.error = r.status === 404 ? t.notFound : t.loadFailed;
            },
            textTimer: null,
            watchTexts() {
                clearTimeout(this.textTimer);
                if (!this.doc || !this.doc.files.some(f => ['pending', 'processing'].includes(f.text_status))) return;
                this.textTimer = setTimeout(async () => {
                    try {
                        const r = await dms.request('GET', '/documents/' + id + '/files');
                        if (r.ok && this.doc) {
                            const fresh = Object.fromEntries(r.data.data.map(f => [f.id, f]));
                            this.doc.files = this.doc.files.map(f => fresh[f.id] ? {...f, ...fresh[f.id]} : f);
                        }
                    } catch (e) {}
                    if (this.aiReason === 'text_pending' && !this.doc.files.some(f => ['pending', 'processing'].includes(f.text_status))) await this.refreshAssistant();
                    this.watchTexts();
                }, 4000);
            },
            errorsOf(r) {
                if (r.status === 422 && r.data && r.data.errors) return Object.values(r.data.errors).flat();
                if (r.status === 409) return [t.conflict];
                if (r.status === 403) return [t.forbidden];
                return [t.saveFailed];
            },
            async act(path, body) {
                this.busy = true; this.approvalErrors = []; this.error = '';
                try {
                    const r = await dms.request('POST', '/documents/' + id + path, body);
                    if (r.ok) { this.approval = r.data.data; this.decision = {}; this.newApprover = {}; await this.load(); }
                    else this.approvalErrors = this.errorsOf(r);
                } catch (e) { this.approvalErrors = [t.network]; } finally { this.busy = false; }
            },
            submit() { return this.act('/submit'); },
            decide(step, approve) { return this.act('/approval/steps/' + step.id + (approve ? '/approve' : '/reject'), {comment: this.decision['c' + step.id] || null}); },
            addApprover(step) { return this.act('/approval/steps/' + step.id + '/approvers', {user_id: Number(this.newApprover['s' + step.id])}); },
            textIcon(file) {
                return {done: 'check_circle', pending: 'schedule', processing: 'sync', failed: 'error', skipped: 'block', removed: 'delete'}[file.text_status] || 'help';
            },
            textLabel(file) {
                if (!file.text_status) return '–';
                if (file.text_status === 'done') return file.has_text ? t.textStatuses.done : t.textStatuses.done_empty;
                if (file.text_status === 'failed') return t.textStatuses.failed + ': ' + (t.errorCodes[file.error_code] || file.error_code);
                if (file.text_status === 'skipped') return t.errorCodes[file.error_code] || t.textStatuses.skipped;
                return t.textStatuses[file.text_status] || file.text_status;
            },
            canReindex(file) {
                return !!this.me && this.me.is_admin && ['done', 'failed', 'skipped'].includes(file.text_status);
            },
            async reindex(file) {
                this.busy = true; this.error = '';
                try {
                    const r = await dms.request('POST', '/documents/' + id + '/files/' + file.id + '/reindex');
                    if (r.ok) await this.load(); else this.error = r.status === 409 ? t.conflict : t.reindexFailed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async filesUploaded(locked) {
                try {
                    await this.load();
                    if (locked) {
                        const r = await dms.request('GET', '/documents/' + id + '/approval');
                        if (r.ok) this.approval = r.data.data;
                    }
                } catch (e) { this.error = t.network; }
                window.dispatchEvent(new CustomEvent('document-files-changed'));
            },
            async remove(file) {
                if (!(await dms.confirm(t.confirmRemove, 'danger'))) return;
                this.error = '';
                try {
                    const r = await dms.request('DELETE', '/documents/' + id + '/files/' + file.id);
                    if (r.ok) await this.load(); else this.error = r.status === 409 ? t.notDraft : (r.status === 404 ? t.notFound : t.saveFailed);
                } catch (e) { this.error = t.network; }
            },
        };
    }
</script>
<script nonce="{{ $cspNonce }}">
    function documentRelated(documentId, typeId) {
        const t = @js([
            'statuses' => __('dms.documents.statuses'), 'directions' => __('dms.related.directions'), 'states' => __('dms.related.states'),
            'originRule' => __('dms.related.origin_rule'), 'originModule' => __('dms.related.origin_module'), 'originManual' => __('dms.related.origin_manual'),
            'originManualNumber' => __('dms.related.origin_manual_number'), 'originManualHint' => __('dms.related.origin_manual_hint'), 'checksSides' => __('dms.related.checks_sides'),
            'sources' => __('dms.related.sources'), 'foundIn' => __('dms.related.found_in'),
            'emptyLinking' => __('dms.related.empty_linking'), 'emptyManual' => __('dms.related.empty_manual'),
            'confirmRemove' => __('dms.related.confirm_remove'), 'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'statesReadonly' => __('dms.related.states_readonly'),
            'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'), 'notFound' => __('dms.related.not_found'),
            'counterparty' => __('dms.related.counterparty'), 'counterpartyNone' => __('dms.related.counterparty_none'), 'identifierKinds' => __('dms.related.identifier_kinds'),
            'hints' => __('dms.related.hints'), 'rememberIntro' => __('dms.related.remember.intro'),
            'checksSidesChosen' => __('dms.related.checks_sides_chosen'), 'checksChosen' => __('dms.related.checks_chosen'), 'unnamed' => __('dms.counterparties.unnamed_title'),
        ]);
        const showTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        const typeTemplate = @js(route('document-types.edit', ['documentType' => '__ID__']));
        const searchUrl = @js(route('documents.index'));
        return {
            t, loaded: false, busy: false, error: '', links: [], references: [], hints: [], canLink: false, linkingEnabled: false, isAdmin: false, counterparty: null, ourCompanyMissing: false, chosen: [],
            remember: null, rememberName: '', rememberError: '', rememberDone: false,
            query: '', hits: [], searched: false, dialogError: '', lookupToken: 0,
            async init() {
                await this.load();
                try { const me = await dms.request('GET', '/me'); this.isAdmin = me.ok && !!me.data.data.is_admin; } catch (e) {}
            },
            async load() {
                try {
                    const r = await dms.request('GET', '/documents/' + documentId + '/related');
                    if (!r.ok) { this.error = t.loadFailed; return; }
                    this.apply(r.data.data);
                } catch (e) { this.error = t.network; } finally { this.loaded = true; }
            },
            apply(data) {
                this.links = data.links; this.references = data.references; this.hints = data.hints || []; this.canLink = data.can_link; this.linkingEnabled = data.linking_enabled;
                this.counterparty = data.counterparty; this.ourCompanyMissing = data.our_company_missing;
                this.remember = data.remember || null; this.rememberName = ''; this.rememberError = ''; this.rememberDone = false;
                window.dispatchEvent(new CustomEvent('document-related', {detail: {count: this.links.length}}));
            },
            shown() { return this.loaded && (this.error !== '' || this.links.length > 0 || this.references.length > 0 || this.hints.length > 0 || this.linkingEnabled || this.canLink || this.counterparty !== null || this.ourCompanyMissing); },
            counterpartyLine() {
                if (!this.counterparty) return '';
                if (this.counterparty.length === 0) return t.counterpartyNone;
                return t.counterparty.replace(':identifiers', this.identifiersText(this.counterparty));
            },
            identifiersText(identifiers) {
                const parts = [];
                for (const kind of ['company', 'vat']) {
                    const values = identifiers.filter(identifier => identifier.kind === kind).map(identifier => identifier.value);
                    if (values.length) parts.push(t.identifierKinds[kind] + ' ' + values.join(', '));
                }
                return parts.join(', ');
            },
            rememberIntro() {
                if (!this.remember) return '';
                const link = this.links.find(link => link.document.id === this.remember.document_id);
                return t.rememberIntro.replace(':document', () => link ? link.document.name : '').replace(':identifiers', () => this.identifiersText(this.remember.identifiers));
            },
            async proposeName() {
                if (!this.remember || this.rememberName.trim() === '') return;
                this.busy = true; this.rememberError = '';
                try {
                    const r = await dms.request('POST', '/documents/' + documentId + '/remembered-names', {document_id: this.remember.document_id, name: this.rememberName.trim()});
                    if (r.ok) { this.remember = null; this.rememberName = ''; this.rememberDone = true; return; }
                    this.rememberError = r.status === 403 ? t.forbidden : (r.status === 404 ? t.notFound : ((r.status === 422 && r.data.errors && Object.values(r.data.errors).flat()[0]) || t.saveFailed));
                } catch (e) { this.rememberError = t.network; } finally { this.busy = false; }
            },
            checkSides(checks) {
                if (!checks || !checks.identifiers) return '';
                return (checks.counterparty_source === 'manual' ? t.checksSidesChosen : t.checksSides).replace(':document', () => this.identifiersText(checks.identifiers.document)).replace(':other', () => this.identifiersText(checks.identifiers.other));
            },
            checkSource(checks) {
                if (!checks || checks.counterparty_source !== 'manual') return null;
                return t.checksChosen.replace(':names', () => this.chosen.map(party => this.partyLabel(party)).join(', ') || '…');
            },
            partyLabel(party) { return party.name !== null ? party.name : (party.identifiers.length > 0 ? this.identifiersText([party.identifiers[0]]) : t.unnamed); },
            choose(detail) { this.chosen = detail.state === 'manual' ? detail.counterparties : []; },
            groups() {
                const groups = [];
                for (const link of this.links) {
                    const type = link.document.document_type;
                    let group = groups.find(g => g.type.id === type.id);
                    if (!group) groups.push(group = {type, items: []});
                    group.items.push(link);
                }
                return groups;
            },
            showUrl(id) { return showTemplate.replace('__ID__', id); },
            typeSettingsUrl() { return typeTemplate.replace('__ID__', typeId) + '#type-linking'; },
            findUrl() { return searchUrl + '?related_to=' + encodeURIComponent(documentId); },
            date(value) { return value ? new Date(value).toLocaleDateString(document.documentElement.lang) : ''; },
            day(value) { const [y, m, d] = String(value).split('-').map(Number); return new Date(y, m - 1, d).toLocaleDateString(document.documentElement.lang); },
            where(source, label, number) {
                const template = t.sources[source] || t.sources.text;
                return template.replace(':number', number || '').replace(':label', label || '');
            },
            origin(link) {
                if (link.origin === 'manual') {
                    const template = link.basis ? (link.basis.kind === 'number' ? t.originManualNumber : t.originManualHint) : t.originManual;
                    const line = template.replace(':name', link.created_by ? link.created_by.name : '').replace(':date', this.date(link.created_at));
                    return link.basis ? line.replace(':number', () => link.basis.number || '').replace(':quote', () => link.basis.quote || '') : line;
                }
                const where = this.where(link.source, link.source_label, link.number);
                return link.origin === 'module' ? t.originModule.replace(':module', link.module || '').replace(':where', where) : t.originRule.replace(':where', where);
            },
            stateText(reference) { return (reference.candidates.some((candidate) => candidate.can_link) ? t.states : t.statesReadonly)[reference.state] || ''; },
            clearLookup() { this.query = ''; this.hits = []; },
            whereFound(reference) { return t.foundIn.replace(':where', this.where(reference.source, reference.source_label, reference.number)); },
            async change(method, path, body, base = '/related') {
                this.busy = true; this.error = '';
                try {
                    const r = await dms.request(method, '/documents/' + documentId + base + path, body);
                    if (r.ok) {
                        this.apply(r.data.data);
                        window.dispatchEvent(new CustomEvent('document-related-changed'));
                        this.$nextTick(() => { if (!this.$refs.addDialog.open) document.getElementById('related-panel').focus(); });
                        return true;
                    }
                    this.error = r.status === 403 ? t.forbidden : (r.status === 404 ? t.notFound : ((r.status === 422 && r.data.errors && Object.values(r.data.errors).flat()[0]) || t.saveFailed));
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
                return false;
            },
            async add(id, fromDialog = false, reference = null) {
                this.dialogError = '';
                const done = await this.change('POST', '', reference ? {document_id: id, reference} : {document_id: id});
                if (fromDialog) { if (done) { this.$refs.addDialog.close(); document.getElementById('related-panel').focus(); } else { this.dialogError = this.error; this.error = ''; } }
            },
            async remove(link) {
                if (await dms.confirm(t.confirmRemove.replace(':name', link.document.name), 'warning')) await this.change('DELETE', '/' + link.document.id);
            },
            async keep(link) { await this.change('POST', '/' + link.document.id + '/confirm'); },
            async keepCounterparty(link) { await this.change('POST', '/' + link.document.id + '/keep-counterparty'); },
            async linkHint(hint, candidate) { await this.change('POST', '/' + hint.id + '/link', {document_id: candidate.id}, '/hints'); },
            async rejectHint(hint, candidate) {
                if (await dms.confirm(t.hints.confirm_reject.replace(':name', () => candidate.name), 'warning')) await this.change('POST', '/' + hint.id + '/reject', {document_id: candidate.id}, '/hints');
            },
            openAdd() { this.searched = false; this.hits = []; this.query = ''; this.dialogError = ''; this.$refs.addDialog.showModal(); this.$nextTick(() => document.getElementById('related-add-query').focus()); },
            async lookup() {
                if (this.query.trim() === '') return;
                const token = ++this.lookupToken;
                this.busy = true; this.dialogError = ''; this.searched = false;
                try {
                    const r = await dms.request('GET', '/search?per_page=10&q=' + encodeURIComponent(this.query.trim()));
                    if (token !== this.lookupToken) return;
                    if (!r.ok) { this.hits = []; this.dialogError = (r.status === 422 && r.data && r.data.errors && Object.values(r.data.errors).flat()[0]) || t.loadFailed; return; }
                    const linked = this.links.map(link => link.document.id);
                    this.hits = r.data.data.filter(hit => hit.id !== documentId && !linked.includes(hit.id));
                    this.searched = true;
                } catch (e) { this.dialogError = t.network; } finally { if (token === this.lookupToken) this.busy = false; }
            },
        };
    }
</script>
<script nonce="{{ $cspNonce }}">
    function documentCounterparty(documentId) {
        const limits = @js($counterpartyLimits);
        const t = @js([
            'title' => __('dms.document_counterparty.title'), 'auto' => __('dms.document_counterparty.auto'), 'manual' => __('dms.document_counterparty.manual'),
            'search' => __('dms.document_counterparty.search'), 'max' => __('dms.document_counterparty.max', ['max' => $counterpartyLimits['max']]), 'remove' => __('dms.document_counterparty.remove'),
            'unnamed' => __('dms.counterparties.unnamed_title'), 'proposedHint' => __('dms.counterparties.proposed_hint'),
            'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'), 'notFound' => __('dms.documents.not_found'),
        ]);
        const kinds = @js(__('dms.related.identifier_kinds'));
        const partyTemplate = @js(route('counterparties.show', ['counterpartyId' => '__ID__']));
        return {
            t, loaded: false, busy: false, error: '', state: null, parties: [], setBy: null, setAt: null, canChange: false,
            editing: false, chosen: [], query: '', hits: [], open: false, cursor: -1, searched: false, editError: '', token: 0,
            async init() { await this.load(); },
            async load() {
                try {
                    const r = await dms.request('GET', '/documents/' + documentId + '/counterparty');
                    if (!r.ok) { this.error = r.status === 404 ? t.notFound : t.loadFailed; return; }
                    this.apply(r.data.data);
                } catch (e) { this.error = t.network; } finally { this.loaded = true; }
            },
            apply(data) {
                this.state = data.state; this.parties = data.counterparties; this.setBy = data.set_by; this.setAt = data.set_at; this.canChange = data.can_change;
                window.dispatchEvent(new CustomEvent('document-counterparty', {detail: {state: data.state, counterparties: data.counterparties}}));
            },
            active() { return this.state !== null && this.state !== 'off' && this.state !== 'our_company_missing'; },
            shown() { return this.loaded && (this.error !== '' || this.active()); },
            identifierLabel(identifier) { return (kinds[identifier.kind] || identifier.kind) + ' ' + identifier.value; },
            identifiersText(identifiers) { return identifiers.map(identifier => this.identifierLabel(identifier)).join(', '); },
            label(party) { return party.name !== null ? party.name : (party.identifiers.length > 0 ? this.identifierLabel(party.identifiers[0]) : t.unnamed); },
            partyUrl(id) { return partyTemplate.replace('__ID__', id); },
            sourceLine() {
                if (this.state === 'auto') return t.auto;
                if (this.state !== 'manual') return '';
                return t.manual.replace(':name', () => this.setBy ? this.setBy.name : '–').replace(':date', () => this.setAt ? new Date(this.setAt).toLocaleDateString(document.documentElement.lang) : '–');
            },
            full() { return this.chosen.length >= limits.max; },
            optionId(index) { return 'document-counterparty-option-' + index; },
            openEditor() {
                this.chosen = this.parties.filter(party => party.visible); this.query = ''; this.hits = []; this.open = false; this.cursor = -1; this.searched = false; this.editError = ''; this.error = '';
                this.editing = true;
                this.$nextTick(() => document.getElementById('document-counterparty-query').focus());
            },
            closeEditor() {
                this.editing = false; this.token++; this.hits = []; this.open = false; this.editError = '';
                this.$nextTick(() => document.getElementById('document-counterparty-change').focus());
            },
            async lookup() {
                const token = ++this.token;
                const q = this.query.trim();
                this.cursor = -1; this.searched = false;
                if (q.length < limits.min || this.full()) { this.hits = []; this.open = false; return; }
                try {
                    const r = await dms.request('GET', '/counterparties?per_page=10&q=' + encodeURIComponent(q));
                    if (token !== this.token) return;
                    if (r.status === 422 && r.data && r.data.error && r.data.error.code === 'query_too_short') { this.hits = []; this.open = false; return; }
                    if (!r.ok) { this.hits = []; this.open = false; this.editError = (r.data && r.data.error && r.data.error.message) || t.loadFailed; return; }
                    this.editError = '';
                    this.hits = r.data.data.filter(hit => !this.chosen.some(party => party.id === hit.id));
                    this.open = this.hits.length > 0; this.searched = true;
                } catch (e) { if (token === this.token) this.editError = t.network; }
            },
            move(step) {
                if (this.hits.length === 0) return;
                this.open = true;
                this.cursor = (this.cursor + step + this.hits.length + (this.cursor < 0 && step < 0 ? 1 : 0)) % this.hits.length;
            },
            pickCursor() { if (this.open && this.cursor >= 0 && this.hits[this.cursor]) this.pick(this.hits[this.cursor]); },
            pick(hit) {
                if (this.full() || this.chosen.some(party => party.id === hit.id)) return;
                this.chosen.push({id: hit.id, name: hit.name, name_proposed: hit.name_proposed, identifiers: hit.identifiers, visible: true});
                this.token++; this.query = ''; this.hits = []; this.open = false; this.cursor = -1; this.searched = false;
                document.getElementById('document-counterparty-query').focus();
            },
            unchoose(party) {
                this.chosen = this.chosen.filter(other => other.id !== party.id);
                this.$nextTick(() => document.getElementById('document-counterparty-query').focus());
            },
            escape() {
                if (this.open) { this.open = false; this.cursor = -1; return; }
                if (this.query !== '') { this.token++; this.query = ''; this.hits = []; this.searched = false; return; }
                this.closeEditor();
            },
            failure(r) {
                if (r.status === 422 && r.data && r.data.errors) return Object.values(r.data.errors).flat()[0];
                if (r.data && r.data.error && r.data.error.message) return r.data.error.message;
                return r.status === 403 ? t.forbidden : (r.status === 404 ? t.notFound : t.saveFailed);
            },
            save() { return this.send(this.chosen.map(party => party.id)); },
            restore() { return this.send([]); },
            async send(ids) {
                this.busy = true; this.error = ''; this.editError = '';
                try {
                    const r = await dms.request('PUT', '/documents/' + documentId + '/counterparty', {counterparty_ids: ids});
                    if (r.ok) {
                        this.apply(r.data.data); this.editing = false; this.hits = []; this.open = false;
                        window.dispatchEvent(new CustomEvent('document-counterparty-changed'));
                        this.$nextTick(() => document.getElementById('document-counterparty').focus());
                        return;
                    }
                    const message = this.failure(r);
                    if (r.status === 422 && this.editing) { this.editError = message; return; }
                    this.editing = false;
                    if (r.status === 403 || r.status === 409) await this.load();
                    this.error = message;
                } catch (e) { if (this.editing) this.editError = t.network; else this.error = t.network; } finally { this.busy = false; }
            },
        };
    }
</script>
<script nonce="{{ $cspNonce }}">
    function documentHistory(documentId) {
        return {
            rows: [], next: null, loaded: false, busy: false,
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            async init() { await this.load(); },
            async reload() { this.next = null; this.rows = []; this.loaded = false; await this.load(); },
            async load() {
                this.busy = true;
                try {
                    const r = await dms.request('GET', '/documents/' + documentId + '/history' + (this.next ? '?cursor=' + encodeURIComponent(this.next) : ''));
                    if (r.ok) { this.rows = this.rows.concat(r.data.data.filter(row => !this.rows.some(existing => existing.id === row.id))); this.next = r.data.next_cursor; }
                } catch (e) { this.next = null; } finally { this.loaded = true; this.busy = false; }
            },
        };
    }
</script>
<script nonce="{{ $cspNonce }}">
    function documentAudit(documentId) {
        const t = @js([
            'actions' => __('dms.audit.actions'), 'unrecorded' => __('dms.audit.unrecorded'),
            'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error'),
        ]);
        return {
            t, open: false, rows: [], next: null, loaded: false, busy: false, error: '',
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            async show() { this.open = true; this.rows = []; this.next = null; this.loaded = false; await this.load(); },
            async load() {
                this.busy = true; this.error = '';
                try {
                    const r = await dms.request('GET', '/documents/' + documentId + '/audit' + (this.next ? '?cursor=' + encodeURIComponent(this.next) : ''));
                    if (!r.ok) { this.error = t.loadFailed; return; }
                    this.rows = this.rows.concat(r.data.data.filter(row => !this.rows.some(existing => existing.id === row.id)));
                    this.next = r.data.next_cursor;
                } catch (e) { this.error = t.network; } finally { this.loaded = true; this.busy = false; }
            },
        };
    }

    function returnToList() {
        return {
            init() {
                const last = dmsNav.tabText(@js('contexico.documents.last-list.'.auth()->id()), '');
                if (typeof last === 'string' && last.startsWith('?') && last.length > 1) this.$el.href = @js(route('documents.index')) + last;
            },
        };
    }

    dms.register({documentDetail, documentRelated, documentCounterparty, documentHistory, documentAudit, returnToList});
</script>
@endpush
