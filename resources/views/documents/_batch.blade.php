    <span class="visually-hidden" id="documents-batch-progress-status" role="status" x-text="batch.current && !batch.hidden ? batchPhase(batch.current) : ''"></span>
    <section class="batch-progress" id="documents-batch-progress" x-show="batch.current && !batch.hidden" x-cloak :data-status="batch.current ? batch.current.status : null" :data-batch="batch.current ? batch.current.id : null" aria-labelledby="documents-batch-progress-summary">
        <template x-if="batch.current">
            <div class="batch-progress-body">
                <span class="activity-icon" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(batchIcon(batch.current))"></use></svg></span>
                <div class="batch-progress-text">
                    <strong id="documents-batch-progress-summary" x-text="batch.current.summary"></strong>
                    <span class="batch-progress-state" id="documents-batch-progress-state" x-text="batchActive(batch.current) ? batchStateText(batch.current) : batchEndText(batch.current)"></span>
                    <progress id="documents-batch-progress-bar" x-show="batchActive(batch.current)" :max="batch.current.total || 1" :value="batch.current.processed" aria-label="{{ __('dms.document_batches.ui.progress_label') }}"></progress>
                    <span class="batch-warning" id="documents-batch-progress-worker" x-show="batchActive(batch.current) && batch.current.worker_ok === false"><x-icon name="warning" /><span>{{ __('dms.document_batches.ui.worker_down') }}</span></span>
                    <span class="field-error" role="alert" id="documents-batch-progress-error" x-show="batch.error" x-text="batch.error"></span>
                </div>
                <span class="batch-progress-actions">
                    <button type="button" class="small secondary" id="documents-batch-progress-stop" x-show="batchActive(batch.current) && batch.current.can_stop" :disabled="batch.busy" @click="batchStop(batch.current)"><x-icon name="block" />{{ __('dms.document_batches.ui.stop') }}</button>
                    <button type="button" class="small secondary" id="documents-batch-progress-details" aria-haspopup="dialog" @click="batchDetails(batch.current.id, $el)">{{ __('dms.document_batches.ui.details') }}</button>
                    <button type="button" class="icon-button" id="documents-batch-progress-close" x-show="!batchActive(batch.current)" aria-label="{{ __('dms.document_batches.ui.close') }}" title="{{ __('dms.document_batches.ui.close') }}" @click="batch.hidden = true"><x-icon name="close" /></button>
                </span>
            </div>
        </template>
    </section>

    <span class="visually-hidden" id="documents-batch-count-status" role="status" aria-atomic="true" x-text="batchLive()"></span>
    <section class="batch-bar" id="documents-batch-bar" x-show="batchCount() > 0 || batch.refused" x-cloak aria-labelledby="documents-batch-count">
        <span class="batch-bar-count" id="documents-batch-count" x-text="batchCountText()"></span>
        <button type="button" class="small secondary" id="documents-batch-clear" x-show="batchCount() > 0" @click="batchDrop()"><x-icon name="close" />{{ __('dms.document_batches.ui.clear') }}</button>
        <button type="button" class="small secondary" id="documents-batch-all" x-show="batchAllState() === 'ok'" @click="batchSelectAll()"><x-icon name="done_all" /><span x-text="batchAllText()"></span></button>
        <span class="batch-bar-actions" x-show="batchCount() > 0">
            <button type="button" class="small" id="documents-batch-department" aria-haspopup="dialog" :disabled="batchLocked()" @click="batchOpen('department', $el)"><x-icon name="business" />{{ __('dms.document_batches.ui.action_department') }}</button>
            <button type="button" class="small" id="documents-batch-field" aria-haspopup="dialog" :disabled="batchLocked() || !batchType()" :title="batchType() ? null : bt.ui.field_type_needed" :aria-describedby="batchType() ? null : 'documents-batch-field-hint'" @click="batchOpen('field', $el)"><x-icon name="edit" />{{ __('dms.document_batches.ui.action_field') }}</button>
            <button type="button" class="small" id="documents-batch-counterparty" aria-haspopup="dialog" x-show="counterpartiesAvailable" :disabled="batchLocked()" @click="batchOpen('counterparty', $el)"><x-icon name="corporate_fare" />{{ __('dms.document_batches.ui.action_counterparty') }}</button>
        </span>
        <p class="hint" id="documents-batch-field-hint" x-show="batchCount() > 0 && !batchType()">{{ __('dms.document_batches.ui.field_type_needed') }}</p>
        <p class="hint" id="documents-batch-busy" x-show="batchCount() > 0 && batchBusy()">{{ __('dms.document_batches.ui.busy') }}</p>
        <p class="hint batch-note" id="documents-batch-note" x-show="batchNote() !== ''" x-text="batchNote()"></p>
    </section>

    <dialog class="confirm-dialog related-dialog batch-dialog" id="batch-dialog" x-ref="batchDialog" aria-labelledby="batch-dialog-title" :data-step="bd.step" @close="batchClosed()">
        <form method="dialog" @submit.prevent="batchSubmit()">
            <h3 id="batch-dialog-title"><x-icon name="playlist_add_check" /><span x-text="batchTitle()"></span></h3>
            <p class="hint" id="batch-dialog-scope" x-show="(bd.step === 'value' || bd.step === 'preview') && !bd.undoOf" x-text="batchScopeText()"></p>
            <p class="hint" id="batch-dialog-summary" x-show="bd.detail && (bd.step === 'progress' || bd.step === 'result' || bd.step === 'skipped' || bd.undoOf)" x-text="bd.detail ? bd.detail.summary : ''"></p>

            <template x-if="bd.step === 'value' && bd.action === 'department'">
                <div class="batch-value">
                    <label for="batch-department">{{ __('dms.document_batches.ui.department') }}</label>
                    <select id="batch-department" x-model="bd.departmentId" :aria-invalid="batchError('value.department_id') ? 'true' : 'false'">
                        <option value="">{{ __('dms.documents.choose') }}</option>
                        <template x-for="department in batchDepartments()" :key="department.id"><option :value="department.id" x-text="department.name" :selected="$dms.same(department.id, bd.departmentId)"></option></template>
                    </select>
                    <div class="field-error" role="alert" x-show="batchError('value.department_id')" x-text="batchError('value.department_id')"></div>
                </div>
            </template>

            <template x-if="bd.step === 'value' && bd.action === 'field'">
                <div class="batch-value">
                    <p class="hint" id="batch-field-type" x-text="bd.type ? batchText(bt.ui.field_of_type, {type: bd.type.name}) : ''"></p>
                    <label for="batch-field">{{ __('dms.document_batches.ui.field') }}</label>
                    <select id="batch-field" x-model="bd.fieldKey" @change="batchFieldChanged()" :aria-invalid="batchError('value.key') ? 'true' : 'false'">
                        <option value="">{{ __('dms.documents.choose') }}</option>
                        <template x-for="field in bd.fields" :key="field.key"><option :value="field.key" x-text="field.name + (field.required ? ' *' : '')" :selected="field.key === bd.fieldKey"></option></template>
                    </select>
                    <div class="field-error" role="alert" x-show="batchError('value.key') || batchError('value.document_type_id')" x-text="batchError('value.key') || batchError('value.document_type_id')"></div>
                    <template x-if="batchField()">
                        <div class="batch-field-value" :data-type="batchField().data_type">
                            <label for="batch-value">{{ __('dms.document_batches.ui.value') }}</label>
                            <template x-if="batchField().data_type === 'text'">
                                <input type="text" id="batch-value" maxlength="1000" x-model="bd.text" :disabled="bd.clear">
                            </template>
                            <template x-if="batchField().data_type === 'number'">
                                <input type="text" id="batch-value" inputmode="decimal" autocomplete="off" placeholder="{{ __('dms.documents.number_placeholder') }}" x-model="bd.text" :disabled="bd.clear">
                            </template>
                            <template x-if="batchField().data_type === 'date'">
                                <input type="date" id="batch-value" x-model="bd.text" :disabled="bd.clear">
                            </template>
                            <template x-if="batchField().data_type === 'amount'">
                                <div class="amount">
                                    <input type="text" id="batch-value" inputmode="decimal" autocomplete="off" placeholder="{{ __('dms.documents.number_placeholder') }}" x-model="bd.amount.value" :disabled="bd.clear">
                                    <select id="batch-value-currency" aria-label="{{ __('dms.documents.filters.currency') }}" x-model="bd.amount.currency" :disabled="bd.clear">
                                        <template x-for="currency in currencies" :key="currency.code"><option :value="currency.code" x-text="currency.code + ' – ' + currency.name" :selected="currency.code === bd.amount.currency"></option></template>
                                    </select>
                                </div>
                            </template>
                            <template x-if="batchField().data_type === 'select'">
                                <select id="batch-value" x-model="bd.text" :disabled="bd.clear">
                                    <option value="">{{ __('dms.documents.choose') }}</option>
                                    <template x-for="option in (batchField().options || [])" :key="option"><option :value="option" x-text="option" :selected="option === bd.text"></option></template>
                                </select>
                            </template>
                            <template x-if="batchField().data_type === 'department_ref'">
                                <select id="batch-value" x-model="bd.text" :disabled="bd.clear">
                                    <option value="">{{ __('dms.documents.choose') }}</option>
                                    <template x-for="department in batchDepartments()" :key="department.id"><option :value="department.id" x-text="department.name" :selected="$dms.same(department.id, bd.text)"></option></template>
                                </select>
                            </template>
                            <template x-if="batchField().data_type === 'user_ref'">
                                <select id="batch-value" x-model="bd.text" :disabled="bd.clear">
                                    <option value="">{{ __('dms.documents.choose') }}</option>
                                    <template x-for="person in batchPeople()" :key="person.id"><option :value="person.id" x-text="person.name" :selected="$dms.same(person.id, bd.text)"></option></template>
                                </select>
                            </template>
                            <label class="check batch-clear" x-show="!batchField().required"><input type="checkbox" id="batch-clear" x-model="bd.clear"> {{ __('dms.document_batches.ui.clear_value') }}</label>
                            <div class="field-error" role="alert" x-show="batchError('value.value')" x-text="batchError('value.value')"></div>
                        </div>
                    </template>
                </div>
            </template>

            <template x-if="bd.step === 'value' && bd.action === 'counterparty'">
                <div class="batch-value batch-partner">
                    <fieldset class="batch-partner-mode">
                        <legend class="visually-hidden">{{ __('dms.document_batches.ui.action_counterparty') }}</legend>
                        <label class="check"><input type="radio" name="batch-partner-mode" id="batch-partner-set" value="set" x-model="bd.partnerMode" aria-describedby="batch-partner-set-hint"> {{ __('dms.document_batches.actions.counterparty_set') }}</label>
                        <p class="hint" id="batch-partner-set-hint">{{ __('dms.document_batches.ui.counterparty_set_hint') }}</p>
                        <label class="check"><input type="radio" name="batch-partner-mode" id="batch-partner-restore" value="restore" x-model="bd.partnerMode" aria-describedby="batch-partner-restore-hint"> {{ __('dms.document_batches.actions.counterparty_restore') }}</label>
                        <p class="hint" id="batch-partner-restore-hint">{{ __('dms.document_batches.ui.counterparty_restore_hint') }}</p>
                    </fieldset>
                    <div class="combobox filter-counterparty" x-show="bd.partnerMode === 'set'">
                        <p class="filter-counterparty-chosen" x-show="bd.partner">
                            <span class="chip related-chip" id="batch-counterparty-chosen"><x-icon name="corporate_fare" /><span x-text="bd.partner ? partyLabel(bd.partner) : ''"></span></span>
                            <button type="button" class="small secondary" id="batch-counterparty-clear" :aria-label="t.filters.counterparty_clear" :title="t.filters.counterparty_clear" @click="batchPartnerChoose(null)"><x-icon name="close" /></button>
                        </p>
                        <label for="batch-counterparty">{{ __('dms.documents.filters.counterparty_search') }}</label>
                        <input type="text" id="batch-counterparty" role="combobox" aria-autocomplete="list" aria-controls="batch-counterparty-options" :aria-expanded="bd.listOpen ? 'true' : 'false'" :aria-activedescendant="bd.listOpen && bd.cursor >= 0 ? 'batch-counterparty-option-' + bd.cursor : null" maxlength="100" autocomplete="off" spellcheck="false" x-model="bd.query"
                            @focus="bd.listOpen = true" @input.debounce.300ms="batchPartnerLookup()" @keydown.arrow-down.prevent="batchPartnerMove(1)" @keydown.arrow-up.prevent="batchPartnerMove(-1)" @keydown.enter.prevent="batchPartnerPick()" @keydown.escape="batchPartnerEscape($event)" @blur="bd.listOpen = false">
                        <ul class="combobox-options" id="batch-counterparty-options" role="listbox" :aria-label="t.filters.counterparty_search" x-show="bd.listOpen && bd.hits.length > 0">
                            <template x-for="(option, index) in bd.hits" :key="option.id">
                                <li role="option" :id="'batch-counterparty-option-' + index" :data-option="option.id" :aria-selected="index === bd.cursor ? 'true' : 'false'" :class="{active: index === bd.cursor}" @mousedown.prevent @mousemove="bd.cursor = index" @click="batchPartnerChoose(option)">
                                    <span class="related-name" x-text="partyLabel(option)"></span>
                                    <span class="hint" x-text="identifiersText(option)"></span>
                                </li>
                            </template>
                        </ul>
                        <p class="hint" id="batch-counterparty-none-found" aria-live="polite" x-show="bd.searched && bd.hits.length === 0">{{ __('dms.counterparties.none_found') }}</p>
                        <p class="hint" id="batch-counterparty-needed" x-show="!bd.partner">{{ __('dms.document_batches.ui.counterparty_needed') }}</p>
                        <div class="field-error" role="alert" x-show="batchError('value.counterparty_id')" x-text="batchError('value.counterparty_id')"></div>
                    </div>
                </div>
            </template>

            <template x-if="bd.step === 'preview' && bd.preview">
                <div class="batch-preview" id="batch-preview">
                    <p class="hint batch-notice" id="batch-dialog-notice" role="status" x-show="bd.notice" x-text="bd.notice"></p>
                    <ul class="batch-counts" id="batch-preview-counts">
                        <li data-count="change"><strong x-text="batchText(bd.undoOf ? bt.ui.will_undo : bt.ui.will_change, {count: bd.preview.change})"></strong></li>
                        <li data-count="unchanged" x-show="bd.preview.unchanged > 0" x-text="batchText(bd.undoOf ? bt.ui.unchanged_undo : bt.ui.unchanged, {count: bd.preview.unchanged})"></li>
                        <li data-count="skipped" x-text="batchText(bt.ui.will_skip, {count: batchSum(bd.preview.skipped)})"></li>
                        <li data-count="not_found" x-show="bd.preview.not_found > 0" x-text="batchText(bt.ui.not_found, {count: bd.preview.not_found})"></li>
                    </ul>
                    <ul class="batch-reasons" id="batch-preview-reasons" x-show="batchSum(bd.preview.skipped) > 0">
                        <template x-for="entry in batchReasons(bd.preview.skipped)" :key="entry.reason"><li :data-reason="entry.reason"><span x-text="batchReason(entry.reason, !!bd.undoOf)"></span>: <strong x-text="entry.count"></strong></li></template>
                    </ul>
                    <p class="hint" id="batch-preview-nothing" x-show="bd.preview.change === 0">{{ __('dms.document_batches.ui.nothing') }}</p>
                    <p class="hint" id="batch-preview-queue" x-show="batch.syncMax !== null && bd.preview.change > batch.syncMax" x-text="batchText(bt.ui.large, {count: batch.syncMax})"></p>
                    <template x-if="bd.preview.samples.change.length > 0">
                        <div>
                            <h4 x-text="bd.undoOf ? bt.ui.samples_undo : bt.ui.samples_change"></h4>
                            <ul class="related-list batch-samples" id="batch-preview-change">
                                <template x-for="doc in bd.preview.samples.change" :key="doc.id"><li class="related-item" :data-document="doc.id"><span class="related-name" x-text="doc.name"></span></li></template>
                            </ul>
                        </div>
                    </template>
                    <template x-if="bd.preview.samples.skipped.length > 0">
                        <div>
                            <h4>{{ __('dms.document_batches.ui.samples_skipped') }}</h4>
                            <ul class="related-list batch-samples" id="batch-preview-skipped">
                                <template x-for="doc in bd.preview.samples.skipped" :key="doc.id"><li class="related-item" :data-document="doc.id" :data-reason="doc.reason"><span class="related-body"><span class="related-name" x-text="doc.name"></span><span class="hint" x-text="batchReason(doc.reason, !!bd.undoOf)"></span></span></li></template>
                            </ul>
                        </div>
                    </template>
                    <p class="hint" x-show="bd.preview.samples.change.length + bd.preview.samples.skipped.length > 0" x-text="batchText(bt.ui.samples_note, {count: bt.samples})"></p>
                </div>
            </template>

            <span class="visually-hidden" id="batch-state-status" role="status" x-text="(bd.step === 'progress' || bd.step === 'result') && bd.detail ? batchPhase(bd.detail) : ''"></span>
            <template x-if="(bd.step === 'progress' || bd.step === 'result') && bd.detail">
                <div class="batch-state" id="batch-state" :data-status="bd.detail.status">
                    <p class="batch-state-title"><span class="activity-icon" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(batchIcon(bd.detail))"></use></svg></span><strong id="batch-state-text" x-text="batchStateText(bd.detail)"></strong></p>
                    <progress id="batch-state-bar" x-show="batchActive(bd.detail)" :max="bd.detail.total || 1" :value="bd.detail.processed" aria-label="{{ __('dms.document_batches.ui.progress_label') }}"></progress>
                    <p class="batch-warning" id="batch-state-worker" x-show="batchActive(bd.detail) && bd.detail.worker_ok === false"><x-icon name="warning" /><span>{{ __('dms.document_batches.ui.worker_down') }}</span></p>
                    <ul class="batch-counts" id="batch-result-counts" x-show="!batchActive(bd.detail)">
                        <template x-for="entry in batchCounts(bd.detail)" :key="entry.key"><li :data-count="entry.key" x-text="entry.text"></li></template>
                    </ul>
                    <ul class="batch-reasons" id="batch-result-reasons" x-show="!batchActive(bd.detail) && batchSum(bd.detail.counts.skipped) > 0">
                        <template x-for="entry in batchReasons(bd.detail.counts.skipped)" :key="entry.reason"><li :data-reason="entry.reason"><span x-text="batchReason(entry.reason, !!bd.detail.undo_of)"></span>: <strong x-text="entry.count"></strong></li></template>
                    </ul>
                    <template x-if="!batchActive(bd.detail) && (bd.detail.skipped_samples || []).length > 0">
                        <div>
                            <h4>{{ __('dms.document_batches.ui.samples_skipped') }}</h4>
                            <ul class="related-list batch-samples" id="batch-result-skipped">
                                <template x-for="doc in bd.detail.skipped_samples" :key="doc.id"><li class="related-item" :data-document="doc.id" :data-reason="doc.reason"><span class="related-body"><span class="related-name" x-text="doc.name"></span><span class="hint" x-text="batchReason(doc.reason, !!bd.detail.undo_of)"></span></span></li></template>
                            </ul>
                        </div>
                    </template>
                    <p class="hint" id="batch-result-undone" x-show="bd.detail.undone_by" x-text="bt.ui.undone"></p>
                </div>
            </template>

            <template x-if="bd.step === 'skipped'">
                <div class="batch-skipped" id="batch-skipped">
                    <ul class="related-list batch-samples" id="batch-skipped-list" x-show="bd.skipped && bd.skipped.data.length > 0">
                        <template x-for="doc in (bd.skipped ? bd.skipped.data : [])" :key="doc.id"><li class="related-item" :data-document="doc.id" :data-reason="doc.reason"><span class="related-body"><a class="related-name" :href="showUrl(doc.id)" x-text="doc.name"></a><span class="hint" x-text="batchReason(doc.reason, !!(bd.detail && bd.detail.undo_of))"></span></span></li></template>
                    </ul>
                    <p class="hint" id="batch-skipped-none" x-show="bd.skipped && bd.skipped.data.length === 0">{{ __('dms.document_batches.ui.skipped_none') }}</p>
                    <p class="hint" id="batch-skipped-not-found" x-show="bd.skipped && bd.skipped.meta.not_found > 0" x-text="bd.skipped ? batchText(bt.ui.not_found, {count: bd.skipped.meta.not_found}) : ''"></p>
                    <div class="batch-pager" id="batch-skipped-pager" x-show="bd.skipped && bd.skipped.meta.last_page > 1">
                        <button type="button" class="small secondary" id="batch-skipped-previous" :disabled="bd.busy || !bd.skipped || bd.skipped.page <= 1" @click="batchSkipped(bd.skipped.id, bd.skipped.page - 1)">{{ __('dms.documents.previous') }}</button>
                        <span x-text="bd.skipped ? batchText(bt.ui.skipped_page, {page: bd.skipped.page, last: bd.skipped.meta.last_page}) : ''"></span>
                        <button type="button" class="small secondary" id="batch-skipped-next" :disabled="bd.busy || !bd.skipped || bd.skipped.page >= bd.skipped.meta.last_page" @click="batchSkipped(bd.skipped.id, bd.skipped.page + 1)">{{ __('dms.documents.next') }}</button>
                    </div>
                </div>
            </template>

            <div class="field-error" role="alert" id="batch-dialog-error" x-show="bd.error" x-text="bd.error"></div>
            <div class="row-actions dialog-actions">
                <button type="submit" id="batch-dialog-dry-run" x-show="bd.step === 'value'" :disabled="bd.busy || !batchReady()"><x-icon name="playlist_add_check" />{{ __('dms.document_batches.ui.dry_run') }}</button>
                <button type="button" class="secondary" id="batch-dialog-back" x-show="(bd.step === 'preview' && !bd.undoOf) || (bd.step === 'skipped' && bd.detail)" :disabled="bd.busy" @click="batchBack()">{{ __('dms.document_batches.ui.back') }}</button>
                <button type="button" id="batch-dialog-confirm" x-show="bd.step === 'preview'" :disabled="bd.busy || !bd.preview || bd.preview.change === 0" @click="batchStart()"><x-icon name="check" />{{ __('dms.common.confirm') }}</button>
                <button type="button" class="secondary" id="batch-dialog-stop" x-show="(bd.step === 'progress' || bd.step === 'result') && batchActive(bd.detail) && bd.detail.can_stop" :disabled="batch.busy" @click="batchStop(bd.detail)"><x-icon name="block" />{{ __('dms.document_batches.ui.stop') }}</button>
                <button type="button" class="secondary" id="batch-dialog-skipped" x-show="bd.step === 'result' && bd.detail && !batchActive(bd.detail) && batchSum(bd.detail.counts.skipped) > 0" :disabled="bd.busy" @click="batchSkipped(bd.detail.id, 1)">{{ __('dms.document_batches.ui.show_skipped') }}</button>
                <button type="button" class="secondary" id="batch-dialog-undo" x-show="bd.step === 'result' && bd.detail && bd.detail.can_undo" :disabled="bd.busy" @click="batchUndo(bd.detail)"><x-icon name="history" />{{ __('dms.document_batches.ui.undo') }}</button>
                <button type="button" class="secondary" id="batch-dialog-close" @click="$refs.batchDialog.close()"><span x-show="bd.step === 'value' || bd.step === 'preview'">{{ __('dms.common.cancel') }}</span><span x-show="bd.step !== 'value' && bd.step !== 'preview'">{{ __('dms.document_batches.ui.close') }}</span></button>
            </div>
        </form>
    </dialog>

    <dialog class="confirm-dialog related-dialog batch-dialog" id="batches-dialog" x-ref="batchesDialog" aria-labelledby="batches-dialog-title" aria-describedby="batches-dialog-hint" @close="batchListClosed()">
        <form method="dialog">
            <h3 id="batches-dialog-title"><x-icon name="playlist_add_check" /><span>{{ __('dms.document_batches.ui.list_title') }}</span></h3>
            <p class="hint" id="batches-dialog-hint" x-text="user && user.is_admin ? bt.ui.list_hint_admin : bt.ui.list_hint"></p>
            <p class="hint" id="batches-dialog-active" x-show="bl.open && batch.active && !batchStoppable()" x-text="batch.active ? batchText(bt.running, {processed: batch.active.processed, total: batch.active.total}) : ''"></p>
            <template x-if="bl.open">
                <ul class="batch-changes" id="batches-list" x-show="batch.recent.length > 0">
                    <template x-for="row in batch.recent" :key="row.id">
                        <li class="batch-change" :data-batch="row.id" :data-status="row.status">
                            <span class="batch-change-body">
                                <span class="related-line"><strong class="related-name" x-text="row.summary"></strong> <span class="chip batch-status" :data-status="row.status" x-text="bt.ui.statuses[row.status] || row.status"></span><span class="chip batch-status" data-status="stopped" x-show="row.undone_by" x-text="bt.ui.undone"></span></span>
                                <span class="hint batch-change-meta"><time :datetime="row.created_at" x-text="batchTime(row.created_at)"></time><span x-show="user && user.is_admin" x-text="' · ' + batchText(bt.ui.author, {name: row.user.name})"></span></span>
                                <span class="hint batch-change-counts" x-text="batchActive(row) ? batchStateText(row) : batchCountsText(row)"></span>
                            </span>
                            <span class="batch-change-actions">
                                <button type="button" class="small secondary batch-change-details" @click="batchDetails(row.id, $dms.element('documents-batches'))">{{ __('dms.document_batches.ui.details') }}</button>
                                <button type="button" class="small secondary batch-change-stop" x-show="batchActive(row) && row.can_stop" :disabled="batch.busy" @click="batchStop(row)"><x-icon name="block" />{{ __('dms.document_batches.ui.stop') }}</button>
                                <button type="button" class="small secondary batch-change-skipped" x-show="!batchActive(row) && batchSum(row.counts.skipped) > 0" @click="batchSkipped(row.id, 1, $dms.element('documents-batches'))">{{ __('dms.document_batches.ui.show_skipped') }}</button>
                                <button type="button" class="small secondary batch-change-undo" x-show="row.can_undo" @click="batchUndo(row, $dms.element('documents-batches'))"><x-icon name="history" />{{ __('dms.document_batches.ui.undo') }}</button>
                            </span>
                        </li>
                    </template>
                </ul>
            </template>
            <p class="hint" id="batches-empty" x-show="bl.open && !bl.loading && !bl.error && batch.recent.length === 0">{{ __('dms.document_batches.ui.list_empty') }}</p>
            <div class="field-error" role="alert" id="batches-dialog-error" x-show="bl.error || batch.error" x-text="bl.error || batch.error"></div>
            <div class="row-actions dialog-actions">
                <button type="submit" class="secondary" id="batches-dialog-close">{{ __('dms.document_batches.ui.close') }}</button>
            </div>
        </form>
    </dialog>
