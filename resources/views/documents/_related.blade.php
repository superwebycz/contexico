<div class="form-panel" id="related-panel" x-data="documentRelated(doc.id, doc.document_type.id)" x-show="shown()" x-cloak tabindex="-1" @document-counterparty.window="choose($event.detail)" @document-counterparty-changed.window="load()">
    <h3 class="section-title"><x-icon name="link" />{{ __('dms.related.title') }}</h3>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="empty-state compact" id="related-empty" x-show="loaded && error === '' && linkingEnabled && links.length === 0 && references.length === 0 && hints.length === 0" x-cloak>
        <p class="hint" x-text="t.emptyLinking"></p>
        <a class="small" x-show="isAdmin" :href="typeSettingsUrl()">{{ __('dms.related.settings') }}</a>
    </div>
    <template x-for="group in groups()" :key="group.type.id">
        <div class="related-group" :data-related-type="group.type.id">
            <h4 class="related-group-title"><x-type-chip type="group.type" /> <span class="count" x-text="group.items.length"></span></h4>
            <ul class="related-list">
                <template x-for="link in group.items" :key="link.document.id">
                    <li class="related-item" :data-related="link.document.id" :class="{review: link.needs_review || link.counterparty_review}">
                        <span class="type-avatar" :data-accent="link.document.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(link.document.document_type.icon || 'description')"></use></svg></span>
                        <span class="related-body">
                            <span class="related-line">
                                <a class="related-name" :href="showUrl(link.document.id)" x-text="link.document.name"></a>
                                <span class="related-number" x-show="link.document.own_number" x-text="link.document.own_number"></span>
                                <x-status-chip status="link.document.status" label="t.statuses[link.document.status] || link.document.status" />
                                <span class="chip review-chip" x-show="link.needs_review"><x-icon name="warning" /><span>{{ __('dms.related.needs_review') }}</span></span>
                                <span class="chip review-chip counterparty-review" x-show="link.counterparty_review"><x-icon name="warning" /><span>{{ __('dms.related.counterparty_review') }}</span></span>
                                <span class="chip check-chip" data-check="same" x-show="link.checks.counterparty === 'same'" :title="checkSource(link.checks)"><x-icon name="check" /><span>{{ __('dms.related.checks.same') }}</span></span>
                                <span class="chip check-chip" data-check="different" x-show="link.checks.counterparty === 'different'" :title="checkSides(link.checks)"><x-icon name="warning" /><span>{{ __('dms.related.checks.different') }}</span></span>
                                <span class="chip check-chip" data-check="currency" x-show="link.checks.currency === 'different'"><x-icon name="info" /><span>{{ __('dms.related.checks.currency') }}</span></span>
                            </span>
                            <span class="related-direction hint" x-show="link.direction" x-text="t.directions[link.direction] || ''"></span>
                            <span class="related-origin hint" x-text="origin(link)"></span>
                        </span>
                        <span class="row-actions related-actions">
                            <button type="button" class="small secondary" x-show="link.needs_review && link.can_unlink" :disabled="busy" @click="keep(link)"><x-icon name="check" />{{ __('dms.related.keep') }}</button>
                            <button type="button" class="small secondary keep-counterparty" x-show="link.counterparty_review && link.can_unlink" :disabled="busy" @click="keepCounterparty(link)"><x-icon name="check" />{{ __('dms.related.keep_counterparty') }}</button>
                            <button type="button" class="small secondary" x-show="link.can_unlink" :disabled="busy" @click="remove(link)"><x-icon name="link_off" />{{ __('dms.related.remove') }}</button>
                        </span>
                    </li>
                </template>
            </ul>
        </div>
    </template>
    <div class="related-references" id="related-references" x-show="references.length > 0" x-cloak>
        <h4>{{ __('dms.related.references_title') }}</h4>
        <ul class="related-list">
            <template x-for="reference in references" :key="reference.document_type.id + '|' + reference.number">
                <li class="related-item reference" :data-reference="reference.number" :data-state="reference.state">
                    <span class="type-avatar" :data-accent="reference.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(reference.document_type.icon || 'description')"></use></svg></span>
                    <span class="related-body">
                        <span class="related-line"><strong x-text="reference.document_type.name + ' ' + reference.number"></strong></span>
                        <span class="hint" x-text="stateText(reference)"></span>
                        <span class="hint related-origin" x-text="whereFound(reference)"></span>
                        <template x-for="candidate in reference.candidates" :key="candidate.id">
                            <span class="related-candidate" :data-candidate="candidate.id">
                                <a :href="showUrl(candidate.id)" x-text="candidate.name"></a>
                                <x-status-chip status="candidate.status" label="t.statuses[candidate.status] || candidate.status" />
                                <button type="button" class="small" x-show="candidate.can_link" :disabled="busy" @click="add(candidate.id, false, reference.number)"><x-icon name="link" />{{ __('dms.related.link_this') }}</button>
                            </span>
                        </template>
                    </span>
                </li>
            </template>
        </ul>
    </div>
    <div class="related-hints" id="related-hints" x-show="hints.length > 0" x-cloak>
        <template x-for="hint in hints" :key="hint.id">
            <div class="related-hint" :data-hint="hint.id" :data-state="hint.state">
                <h4><x-icon name="help" />{{ __('dms.related.hints.title') }} <span class="chip hint-chip">{{ __('dms.related.hints.label') }}</span></h4>
                <p class="related-hint-quote" x-text="$dms.fill(t.hints.quote, 'quote', hint.quote)"></p>
                <p class="hint" x-show="hint.state === 'not_found'">{{ __('dms.related.hints.not_found') }}</p>
                <p class="hint related-hint-unknown" x-show="hint.state === 'candidates' && hint.counterparty_unknown"><x-icon name="info" /> {{ __('dms.related.hints.counterparty_unknown') }}</p>
                <ul class="related-list">
                    <template x-for="candidate in hint.candidates" :key="candidate.id">
                        <li class="related-item" :data-hint-candidate="candidate.id">
                            <span class="type-avatar" :data-accent="candidate.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(candidate.document_type.icon || 'description')"></use></svg></span>
                            <span class="related-body">
                                <span class="related-line">
                                    <a class="related-name" :href="showUrl(candidate.id)" x-text="candidate.name"></a>
                                    <span class="related-number" x-show="candidate.own_number" x-text="candidate.own_number"></span>
                                    <x-status-chip status="candidate.status" label="t.statuses[candidate.status] || candidate.status" />
                                </span>
                                <span class="hint" x-text="candidate.document_type.name + (candidate.date ? ' · ' + t.hints.date.replace(':date', day(candidate.date)) : '')"></span>
                            </span>
                            <span class="row-actions related-actions">
                                <button type="button" class="small" x-show="candidate.can_link" :disabled="busy" @click="linkHint(hint, candidate)"><x-icon name="link" />{{ __('dms.related.link_this') }}</button>
                                <button type="button" class="small secondary" x-show="candidate.can_link" :disabled="busy" @click="rejectHint(hint, candidate)"><x-icon name="close" />{{ __('dms.related.hints.reject') }}</button>
                            </span>
                        </li>
                    </template>
                </ul>
                <p class="hint" x-show="hint.more">{{ __('dms.related.hints.more') }}</p>
                <p class="hint" x-text="$dms.fill(t.hints.module, 'module', hint.module || '')"></p>
            </div>
        </template>
    </div>
    <form class="related-remember" id="related-remember" x-show="remember" x-cloak @submit.prevent="proposeName()">
        <h4><x-icon name="business" />{{ __('dms.related.remember.title') }}</h4>
        <p class="hint" x-text="rememberIntro()"></p>
        <label for="related-remember-name">{{ __('dms.related.remember.name') }}</label>
        <input type="text" id="related-remember-name" x-model="rememberName" maxlength="150" autocomplete="off" spellcheck="false">
        <div class="field-error" role="alert" x-show="rememberError" x-text="rememberError" x-cloak></div>
        <div class="row-actions">
            <button type="submit" class="small" :disabled="busy || rememberName.trim() === ''"><x-icon name="send" />{{ __('dms.related.remember.propose') }}</button>
            <button type="button" class="small secondary" :disabled="busy" @click="remember = null"><x-icon name="close" />{{ __('dms.related.remember.dismiss') }}</button>
        </div>
    </form>
    <p class="success" id="related-remember-done" x-show="rememberDone" x-cloak>{{ __('dms.related.remember.proposed') }}</p>
    <p class="hint related-counterparty" id="related-counterparty" x-show="counterparty !== null" x-text="counterpartyLine()" x-cloak></p>
    <p class="hint related-counterparty" id="related-our-company" x-show="ourCompanyMissing" x-cloak><a href="{{ route('settings.index') }}#setting-our-company">{{ __('dms.related.our_company_missing') }}</a></p>
    <div class="row-actions related-tools">
        <button type="button" class="secondary" id="related-add-open" x-show="canLink" @click="openAdd()"><x-icon name="add" />{{ __('dms.related.add') }}</button>
        <a class="btn secondary" id="related-find" :href="findUrl()"><x-icon name="search" />{{ __('dms.related.find') }}</a>
    </div>
    <dialog class="confirm-dialog related-dialog" id="related-add" x-ref="addDialog" @close="clearLookup()" aria-labelledby="related-add-title">
        <form method="dialog" @submit.prevent="lookup()">
            <h3 id="related-add-title"><x-icon name="link" />{{ __('dms.related.add_title') }}</h3>
            <label for="related-add-query">{{ __('dms.related.add_query') }}</label>
            <input type="search" id="related-add-query" x-model="query" maxlength="200" autocomplete="off">
            <div class="error" role="alert" x-show="dialogError" x-text="dialogError" x-cloak></div>
            <p class="hint" aria-live="polite" x-show="searched && hits.length === 0">{{ __('dms.related.add_none') }}</p>
            <ul class="related-list" id="related-add-hits">
                <template x-for="hit in hits" :key="hit.id">
                    <li class="related-item" :data-hit="hit.id">
                        <span class="type-avatar" :data-accent="hit.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(hit.document_type.icon || 'description')"></use></svg></span>
                        <span class="related-body"><span class="related-line"><span x-text="hit.name"></span> <x-type-chip type="hit.document_type" /></span></span>
                        <button type="button" class="small" :disabled="busy" @click="add(hit.id, true)"><x-icon name="link" />{{ __('dms.related.link_this') }}</button>
                    </li>
                </template>
            </ul>
            <div class="row-actions dialog-actions">
                <button type="submit" class="secondary" :disabled="busy"><x-icon name="search" />{{ __('dms.related.add_search') }}</button>
                <button type="button" class="secondary" @click="$refs.addDialog.close()">{{ __('dms.related.close') }}</button>
            </div>
        </form>
    </dialog>
</div>
