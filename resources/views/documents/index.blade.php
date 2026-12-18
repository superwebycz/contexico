@extends('layouts.app')
@section('title', __('dms.documents.title'))
@section('active', 'documents')
@section('content')
<div x-data="documentsPage()" @dms-list-search.window="headerSearch($event)">
    <nav class="breadcrumb" aria-label="{{ __('dms.nav.breadcrumb') }}" x-show="group || saved" x-cloak>
        <a href="{{ route('documents.index') }}">{{ __('dms.nav.documents') }}</a><x-icon name="chevron_right" /><template x-if="group && saved"><span class="breadcrumb-step"><a id="documents-breadcrumb-group" :href="groupUrl()" x-text="group.name"></a><x-icon name="chevron_right" /></span></template><span aria-current="page" x-text="saved ? saved.name : (group && group.name)"></span>
    </nav>
    <div class="toolbar">
        <h2 id="documents-title" x-text="saved ? saved.name : (group ? group.name : t.title)" tabindex="-1">{{ __('dms.documents.title') }}</h2>
        <span class="toolbar-actions">
            <button type="button" class="secondary" id="documents-manage-filters" x-show="myFilters.length >= 2" x-cloak aria-haspopup="dialog" @click="openManage()"><x-icon name="filter_list" />{{ __('dms.document_filters.page.manage.button') }}</button>
            <button type="button" class="secondary" id="documents-batches" aria-haspopup="dialog" @click="batchList($el)"><x-icon name="playlist_add_check" />{{ __('dms.document_batches.ui.button') }}</button>
            <span class="view-toggle" role="group" aria-label="{{ __('dms.documents.view') }}">
                <button type="button" class="icon-button" id="documents-view-table" :aria-pressed="cards ? 'false' : 'true'" aria-label="{{ __('dms.documents.view_table') }}" title="{{ __('dms.documents.view_table') }}" @click="setView(false)"><x-icon name="view_list" /></button>
                <button type="button" class="icon-button" id="documents-view-cards" :aria-pressed="cards ? 'true' : 'false'" aria-label="{{ __('dms.documents.view_cards') }}" title="{{ __('dms.documents.view_cards') }}" @click="setView(true)"><x-icon name="view_module" /></button>
            </span>
            <a class="btn" id="documents-new" :href="createUrl()" x-show="!missing">{{ __('dms.documents.new') }}</a>
        </span>
    </div>
    <div class="list-search-options" id="documents-search-options" x-show="q && !missing" x-cloak>
        <label class="check search-literal"><input id="search-literal" type="checkbox" x-model="literal" @change="literalChanged()"> {{ __('dms.search.literal') }}</label>
    </div>
    <p class="hint" id="documents-q-hint" x-show="q" x-cloak>{{ __('dms.search.hint') }}</p>
    <div class="error" id="documents-error" x-show="error" x-text="error" x-cloak></div>
    <div class="error-note" id="documents-related-missing" role="status" x-show="relatedNote" x-text="relatedNote" x-cloak></div>
    <div class="error-note" id="saved-filter-note" role="status" x-show="filterNote" x-text="filterNote" x-cloak></div>
    <p class="visually-hidden" id="saved-filter-status" role="status" x-text="filterStatus"></p>
    <p class="related-filter-chip" id="related-to" x-show="anchorId" x-cloak>
        <span class="chip related-chip"><x-icon name="link" /><span x-text="t.relatedTo + ' ' + (anchor ? anchor.document_type.name + ' – ' + anchor.name : '…')" :title="anchor ? anchor.document_type.name + ' – ' + anchor.name : ''"></span></span>
        <button type="button" class="small secondary" id="related-to-clear" :aria-label="t.relatedToClear" :title="t.relatedToClear" @click="clearAnchor()"><x-icon name="close" /></button>
    </p>
    <p class="related-filter-chip" id="counterparty-filter" x-show="shown().counterpartyId" x-cloak>
        <span class="chip related-chip"><x-icon name="corporate_fare" /><span x-text="counterpartyChip()" :title="shown().counterparty ? partyLabel(shown().counterparty) : ''"></span></span>
        <span class="chip review-chip name-proposed" x-show="shown().counterparty && shown().counterparty.name_proposed" :title="t.proposedHint"><x-icon name="help" /><span>{{ __('dms.counterparties.proposed') }}</span></span>
        <button type="button" class="small secondary" id="counterparty-filter-clear" :aria-label="t.counterpartyClear" :title="t.counterpartyClear" @click="clearCounterparty()"><x-icon name="close" /></button>
        <span class="field-error" x-show="errorFor('counterparty_id')" x-text="errorFor('counterparty_id')" x-cloak></span>
    </p>
    <div class="active-filters" id="active-filters" x-show="chips().length > 0 || assistant.proposal" x-cloak>
        <span class="chip proposal-chip" id="assistant-proposal-label" x-show="assistant.proposal"><x-icon name="auto_awesome" /><span>{{ __('dms.documents.assistant.proposal') }}</span></span>
        <template x-for="chip in chips()" :key="chip.key">
            <span class="filter-chip-group" :data-filter="chip.key">
                <span class="chip related-chip filter-chip" :class="{invalid: chip.error}"><x-icon name="filter_list" /><span x-text="chip.label"></span></span>
                <button type="button" class="small secondary filter-chip-remove" :aria-label="$dms.fill(t.filters.remove, 'name', chip.label)" :title="$dms.fill(t.filters.remove, 'name', chip.label)" @click="removeChip(chip.key)"><x-icon name="close" /></button>
                <span class="field-error" role="alert" x-show="chip.error" x-text="chip.error"></span>
            </span>
        </template>
    </div>

    <div class="search-chips" x-show="q && (search.context || search.type_chips.length > 0)" x-cloak>
        <p class="related-filter-chip" id="search-context" x-show="search.context && !anchorId" x-cloak>
            <span class="chip related-chip"><x-icon name="link" /><span x-text="search.context ? t.search.context + ' ' + search.context.document_type.name + (search.context.own_number ? ' ' + search.context.own_number : '') + ' – ' + search.context.name : ''" :title="search.context ? search.context.name : ''"></span></span>
            <button type="button" class="small secondary" id="search-context-clear" :aria-label="t.search.contextClear" :title="t.search.contextClear" @click="clearContext()"><x-icon name="close" /></button>
        </p>
        <template x-for="(chip, index) in search.type_chips" :key="index">
            <p class="related-filter-chip search-type-chip" :data-types="$dms.ids(chip.document_types)">
                <span class="chip related-chip"><x-icon name="description" /><span x-text="$dms.fill(t.search.typeChip, 'types', $dms.names(chip.document_types))" :title="t.search.typeWords.replace(':words', chip.words.join(', '))"></span></span>
                <button type="button" class="small secondary search-type-clear" :aria-label="t.search.typeClear" :title="t.search.typeClear" @click="searchLiterally()"><x-icon name="close" /></button>
            </p>
        </template>
        <button type="button" class="small secondary" id="search-literal-now" x-show="search.type_chips.length > 0" x-cloak @click="searchLiterally()">{{ __('dms.search.literal') }}</button>
    </div>
    <p class="hint" id="search-type-offers" x-show="q && search.type_offers.length > 0" x-cloak>
        <template x-for="type in search.type_offers" :key="type.id"><a class="search-type-offer" href="#" @click.prevent="chooseType(type.id)" x-text="t.search.onlyType.replace(':type', type.name)"></a></template>
    </p>
    <p class="hint" id="search-context-needed" x-show="q && search.context_needed" x-cloak>{{ __('dms.search.context_needed') }}</p>
    <p class="hint" id="saved-filter-only-type" role="status" x-show="onlyTypeNote" x-text="onlyTypeNote" x-cloak></p>

    <section class="form-panel assistant-panel" id="documents-assistant-panel" x-show="assistant.open && filterAssistant && !missing" x-cloak aria-labelledby="assistant-title">
        <h3 class="section-title" id="assistant-title"><x-icon name="auto_awesome" />{{ __('dms.documents.assistant.button') }}</h3>
        <form class="assistant-form" @submit.prevent="suggest()">
            <label for="assistant-question">{{ __('dms.documents.assistant.question') }}</label>
            <div class="assistant-row">
                <input type="text" id="assistant-question" maxlength="300" autocomplete="off" spellcheck="false" x-model="assistant.question" aria-describedby="assistant-hint assistant-privacy">
                <button type="submit" id="assistant-suggest" :disabled="assistant.busy || assistant.question.trim() === ''"><x-icon name="auto_awesome" />{{ __('dms.documents.assistant.suggest') }}</button>
            </div>
            <p class="hint" id="assistant-hint">{{ __('dms.documents.assistant.question_hint') }}</p>
        </form>
        <p class="hint" id="assistant-privacy">{{ __('dms.documents.assistant.privacy') }}</p>
        <p class="hint" id="assistant-working" role="status" x-show="assistant.busy" x-cloak>{{ __('dms.documents.assistant.working') }}</p>
        <div class="field-error" role="alert" id="assistant-error" x-show="assistant.error" x-text="assistant.error" x-cloak></div>
        <p class="hint" id="assistant-empty" role="status" x-show="assistant.empty" x-cloak>{{ __('dms.documents.assistant.no_filters') }}</p>
        <p class="hint" id="assistant-note" role="status" x-show="assistant.note" x-text="assistant.note" x-cloak></p>
        <div class="assistant-proposal" id="assistant-proposal" x-show="assistant.proposal" x-cloak>
            <p class="hint" id="assistant-dropped" x-show="assistant.proposal && assistant.proposal.dropped > 0" x-text="assistant.proposal ? t.assistant.dropped.replace(':count', assistant.proposal.dropped) : ''"></p>
            <div class="row-actions">
                <button type="button" id="assistant-apply" :disabled="assistant.busy" @click="applyProposal()"><x-icon name="check" />{{ __('dms.documents.assistant.apply') }}</button>
                <button type="button" class="secondary" id="assistant-discard" :disabled="assistant.busy" @click="discardProposal()"><x-icon name="close" />{{ __('dms.documents.assistant.discard') }}</button>
            </div>
        </div>
    </section>

    <section class="struck-filters" id="saved-filter-problems" x-show="problems.length > 0" x-cloak aria-labelledby="saved-filter-problems-title">
        <h3 class="section-title" id="saved-filter-problems-title"><x-icon name="warning" />{{ __('dms.document_filters.page.problems_title') }}</h3>
        <p class="hint">{{ __('dms.document_filters.page.problems_hint') }}</p>
        <div class="active-filters">
            <template x-for="problem in problems" :key="problem.key">
                <span class="filter-chip-group" :data-problem="problem.key" :data-code="problem.code">
                    <span class="chip filter-chip struck-chip"><x-icon name="warning" /><s x-text="problem.label"></s></span>
                    <button type="button" class="small secondary filter-chip-remove" :aria-label="$dms.fill(t.saved.remove_problem, 'name', problem.label)" :title="$dms.fill(t.saved.remove_problem, 'name', problem.label)" @click="removeProblem(problem.key)"><x-icon name="close" /></button>
                    <span class="struck-note" role="alert" x-text="problem.message"></span>
                </span>
            </template>
        </div>
    </section>

    <form class="filters" @submit.prevent="apply()" x-show="!missing">
        <div class="saved-filter-bar" id="saved-filter-bar" role="group" :aria-label="t.saved.opened" x-show="saved" x-cloak>
            <span class="saved-filter-title"><x-icon name="filter_list" /><span id="saved-filter-name" x-text="saved ? saved.name : ''" tabindex="-1"></span></span>
            <span class="chip saved-filter-changed" id="saved-filter-changed" x-show="changed()" x-cloak><span>{{ __('dms.document_filters.page.unsaved') }}</span></span>
            <span class="saved-filter-actions">
                <button type="button" class="small" id="saved-filter-update" x-show="canSave() && changed()" x-cloak :disabled="filterBusy" @click="saveChanges()"><x-icon name="check" />{{ __('dms.document_filters.page.save_changes') }}</button>
                <button type="button" class="small secondary" id="saved-filter-save-as" x-show="canSave()" x-cloak :disabled="filterBusy" @click="openName('copy')"><x-icon name="bookmark_add" />{{ __('dms.document_filters.page.save_as_new') }}</button>
                <button type="button" class="small secondary" id="saved-filter-rename" :disabled="filterBusy" @click="openName('rename')"><x-icon name="edit" />{{ __('dms.document_filters.page.rename') }}</button>
                <button type="button" class="small secondary" id="saved-filter-delete" :disabled="filterBusy" @click="deleteSaved()"><x-icon name="delete" />{{ __('dms.document_filters.page.delete') }}</button>
            </span>
            <div class="field-error" role="alert" id="saved-filter-error" x-show="filterError" x-text="filterError" x-cloak></div>
        </div>
        <div x-show="!group || group.document_types.length > 1">
            <label for="filter-type">{{ __('dms.documents.type') }}</label>
            <select id="filter-type" x-model="filters.document_type_id" @change="typeChanged()">
                <option value="">{{ __('dms.documents.all') }}</option>
                <template x-for="type in types" :key="type.id"><option :value="type.id" x-text="type.name"></option></template>
            </select>
        </div>
        <div>
            <label for="filter-department">{{ __('dms.documents.department') }}</label>
            <select id="filter-department" x-model="filters.department_id">
                <option value="">{{ __('dms.documents.all') }}</option>
                <template x-for="department in departments" :key="department.id"><option :value="department.id" x-text="department.name"></option></template>
            </select>
        </div>
        <div>
            <label for="filter-status">{{ __('dms.documents.status') }}</label>
            <select id="filter-status" x-model="filters.status">
                <option value="">{{ __('dms.documents.all') }}</option>
                <template x-for="(label, value) in t.statuses" :key="value"><option :value="value" x-text="label"></option></template>
            </select>
        </div>
        <div>
            <label for="filter-linked">{{ __('dms.related.filter') }}</label>
            <select id="filter-linked" x-model="filters.linked">
                <option value="">{{ __('dms.documents.all') }}</option>
                <template x-for="(label, value) in t.linked" :key="value"><option :value="value" x-text="label"></option></template>
            </select>
        </div>
        <div x-show="user && user.is_admin" x-cloak>
            <label for="filter-author">{{ __('dms.documents.author') }}</label>
            <select id="filter-author" x-model="filters.created_by">
                <option value="">{{ __('dms.documents.all') }}</option>
                <template x-for="author in users" :key="author.id"><option :value="author.id" x-text="author.name"></option></template>
            </select>
        </div>
        <div class="filter-actions">
            <button type="button" class="secondary" id="documents-assistant" x-show="filterAssistant" x-cloak :aria-expanded="assistant.open ? 'true' : 'false'" aria-controls="documents-assistant-panel" @click="toggleAssistant()"><x-icon name="auto_awesome" />{{ __('dms.documents.assistant.button') }}</button>
            <button type="button" class="secondary" id="documents-more-filters" :aria-expanded="panelOpen ? 'true' : 'false'" aria-controls="documents-filters-panel" @click="togglePanel()"><x-icon name="filter_list" />{{ __('dms.documents.filters.more') }}<span class="count filters-count" x-show="panelCount() > 0" x-text="panelCount()" :aria-label="t.filters.active_count.replace(':count', panelCount())" x-cloak></span></button>
            <button type="submit">{{ __('dms.documents.filter') }}</button>
            <button type="button" class="secondary" @click="reset()">{{ __('dms.documents.reset_filters') }}</button>
            <button type="button" class="secondary" id="documents-save-filter" x-show="!saved && canSave()" x-cloak @click="openName('new')"><x-icon name="bookmark_add" />{{ __('dms.document_filters.page.save_this') }}</button>
        </div>

        <div class="form-panel filters-panel" id="documents-filters-panel" x-show="panelOpen" x-cloak>
            <section class="filters-section" aria-labelledby="filters-created-title">
                <h3 class="section-title" id="filters-created-title">{{ __('dms.documents.filters.created') }}</h3>
                <div class="filters-row">
                    <div>
                        <label class="visually-hidden" for="filter-created">{{ __('dms.documents.filters.created') }}</label>
                        <select id="filter-created" x-model="created.mode">
                            <option value="">{{ __('dms.documents.filters.any_time') }}</option>
                            <template x-for="(label, value) in t.filters.periods" :key="value"><option :value="value" x-text="label" :selected="created.mode === value"></option></template>
                            <option value="custom" :selected="created.mode === 'custom'">{{ __('dms.documents.filters.custom_range') }}</option>
                        </select>
                    </div>
                    <div x-show="created.mode === 'custom'">
                        <label for="filter-created-from">{{ __('dms.documents.filters.from') }}</label>
                        <input type="date" id="filter-created-from" x-model="created.from">
                    </div>
                    <div x-show="created.mode === 'custom'">
                        <label for="filter-created-to">{{ __('dms.documents.filters.to') }}</label>
                        <input type="date" id="filter-created-to" x-model="created.to">
                    </div>
                </div>
                <div class="field-error" role="alert" x-show="errorFor('created_') || errorFor('tz')" x-text="errorFor('created_') || errorFor('tz')" x-cloak></div>
            </section>

            <section class="filters-section" aria-labelledby="filters-counterparty-title" x-show="counterpartiesAvailable" x-cloak>
                <h3 class="section-title" id="filters-counterparty-title">{{ __('dms.documents.filters.counterparty') }}</h3>
                <p class="hint" id="filter-counterparty-untracked" x-show="untrackedType()" x-text="untrackedType() ? t.untracked.replace(':type', untrackedType().name) : ''"></p>
                <div class="combobox filter-counterparty" x-show="!untrackedType()">
                    <p class="filter-counterparty-chosen" x-show="counterpartyId">
                        <span class="chip related-chip" id="filter-counterparty-chosen"><x-icon name="corporate_fare" /><span x-text="counterpartyId === 'none' ? t.filters.no_counterparty : (counterparty ? partyLabel(counterparty) : '…')"></span></span>
                        <button type="button" class="small secondary" id="filter-counterparty-clear" :aria-label="t.filters.counterparty_clear" :title="t.filters.counterparty_clear" @click="chooseCounterparty(null)"><x-icon name="close" /></button>
                    </p>
                    <label for="filter-counterparty">{{ __('dms.documents.filters.counterparty_search') }}</label>
                    <input type="text" id="filter-counterparty" role="combobox" aria-autocomplete="list" aria-controls="filter-counterparty-options" :aria-expanded="partner.open ? 'true' : 'false'" :aria-activedescendant="partner.open && partner.cursor >= 0 ? 'filter-counterparty-option-' + partner.cursor : null" maxlength="100" autocomplete="off" spellcheck="false" x-model="partner.query"
                        @focus="partner.open = true" @input.debounce.300ms="lookupPartner()" @keydown.arrow-down.prevent="movePartner(1)" @keydown.arrow-up.prevent="movePartner(-1)" @keydown.enter.prevent="pickPartnerCursor()" @keydown.escape.prevent.stop="partner.open = false" @blur="partner.open = false">
                    <ul class="combobox-options" id="filter-counterparty-options" role="listbox" :aria-label="t.filters.counterparty_search" x-show="partner.open" x-cloak>
                        <template x-for="(option, index) in partnerOptions()" :key="option.id">
                            <li role="option" :id="'filter-counterparty-option-' + index" :data-option="option.id" :aria-selected="index === partner.cursor ? 'true' : 'false'" :class="{active: index === partner.cursor}" @mousedown.prevent @mousemove="partner.cursor = index" @click="chooseCounterparty(option)">
                                <span class="related-name" x-text="option.id === 'none' ? t.filters.no_counterparty : partyLabel(option)"></span>
                                <span class="hint" x-show="option.id !== 'none'" x-text="option.id === 'none' ? '' : identifiersText(option)"></span>
                            </li>
                        </template>
                    </ul>
                    <p class="hint" id="filter-counterparty-none-found" aria-live="polite" x-show="partner.searched && partner.hits.length === 0" x-cloak>{{ __('dms.counterparties.none_found') }}</p>
                </div>
            </section>

            <section class="filters-section" aria-labelledby="filters-fields-title">
                <h3 class="section-title" id="filters-fields-title" x-text="fieldType() ? t.filters.fields + ': ' + fieldType().name : t.filters.fields"></h3>
                <p class="hint" id="filters-fields-hint" x-show="!fieldType()">{{ __('dms.documents.filters.fields_hint') }}</p>
                <p class="hint" id="filters-text-hint" x-show="hasTextField()">{{ __('dms.documents.filters.text_hint') }}</p>
                <div class="field-error" role="alert" x-show="errorFor('fields') && !fieldDefs.length" x-text="errorFor('fields')" x-cloak></div>
                <div class="filters-fields">
                    <template x-for="field in fieldDefs" :key="field.key">
                        <div class="filter-field" :data-field="field.key" :data-type="field.data_type">
                            <span class="filter-field-name" :id="'filter-field-' + field.key + '-name'" x-text="field.name"></span>
                            <template x-if="field.data_type === 'date'">
                                <div class="filters-row">
                                    <select :id="'filter-field-' + field.key" :aria-labelledby="'filter-field-' + field.key + '-name'" x-model="fs(field.key).mode">
                                        <option value="">{{ __('dms.documents.filters.any_time') }}</option>
                                        <template x-for="(label, value) in t.filters.periods" :key="value"><option :value="value" x-text="label" :selected="fs(field.key).mode === value"></option></template>
                                        <option value="custom" :selected="fs(field.key).mode === 'custom'">{{ __('dms.documents.filters.custom_range') }}</option>
                                    </select>
                                    <input type="date" :id="'filter-field-' + field.key + '-from'" :aria-label="field.name + ' – ' + t.filters.from" x-show="fs(field.key).mode === 'custom'" x-model="fs(field.key).from">
                                    <input type="date" :id="'filter-field-' + field.key + '-to'" :aria-label="field.name + ' – ' + t.filters.to" x-show="fs(field.key).mode === 'custom'" x-model="fs(field.key).to">
                                </div>
                            </template>
                            <template x-if="field.data_type === 'number' || field.data_type === 'amount'">
                                <div class="filters-row">
                                    <select :id="'filter-field-' + field.key + '-currency'" :aria-label="field.name + ' – ' + t.filters.currency" x-show="field.data_type === 'amount'" x-model="fs(field.key).currency" @change="fs(field.key).explicit = fs(field.key).currency !== ''">
                                        <option value="">{{ __('dms.documents.filters.currency') }}</option>
                                        <template x-for="currency in currencies" :key="currency.code"><option :value="currency.code" x-text="currency.code" :selected="fs(field.key).currency === currency.code"></option></template>
                                    </select>
                                    <input type="text" inputmode="decimal" :id="'filter-field-' + field.key + '-min'" :aria-label="field.name + ' – ' + t.filters.from" :placeholder="t.filters.from" x-model="fs(field.key).min" @input="amountTouched(field)">
                                    <input type="text" inputmode="decimal" :id="'filter-field-' + field.key + '-max'" :aria-label="field.name + ' – ' + t.filters.to" :placeholder="t.filters.to" x-model="fs(field.key).max" @input="amountTouched(field)">
                                </div>
                            </template>
                            <template x-if="field.data_type === 'select'">
                                <select :id="'filter-field-' + field.key" :aria-labelledby="'filter-field-' + field.key + '-name'" x-model="fs(field.key).value">
                                    <option value="">{{ __('dms.documents.filters.any_choice') }}</option>
                                    <template x-for="option in (field.options || [])" :key="option"><option :value="option" x-text="option" :selected="fs(field.key).value === option"></option></template>
                                </select>
                            </template>
                            <template x-if="field.data_type === 'text'">
                                <div class="filters-row">
                                    <select :id="'filter-field-' + field.key + '-op'" :aria-label="field.name" x-model="fs(field.key).op">
                                        <option value="contains" :selected="fs(field.key).op === 'contains'">{{ __('dms.documents.filters.contains') }}</option>
                                        <option value="equals" :selected="fs(field.key).op === 'equals'">{{ __('dms.documents.filters.equals') }}</option>
                                    </select>
                                    <input type="text" :id="'filter-field-' + field.key" :aria-labelledby="'filter-field-' + field.key + '-name'" maxlength="1000" x-model="fs(field.key).value">
                                </div>
                            </template>
                            <div class="field-error" role="alert" x-show="errorFor('fields.' + field.key + '.') || errorFor('fields.' + field.key)" x-text="errorFor('fields.' + field.key + '.') || errorFor('fields.' + field.key)"></div>
                        </div>
                    </template>
                </div>
            </section>
        </div>
    </form>

    @include('documents._batch')
    <p x-show="loading">{{ __('dms.common.loading') }}</p>
    <div class="search-summary" id="documents-search-summary" x-show="q && !loading && !error && meta && (items.length > 0 || search.linked.length > 0)" x-cloak>
        <p class="search-total" id="documents-search-total" x-text="searchTotal()"></p>
        <span class="search-sort" x-show="items.length > 0">
            <label for="documents-sort">{{ __('dms.search.sort') }}</label>
            <select id="documents-sort" x-model="sort" @change="turnTo(1)">
                <option value="">{{ __('dms.search.sort_relevance') }}</option>
                <option value="-created_at">{{ __('dms.search.sort_newest') }}</option>
                <option value="created_at">{{ __('dms.search.sort_oldest') }}</option>
            </select>
        </span>
    </div>
    <div class="empty-state" id="documents-empty" x-show="!loading && items.length === 0 && !hasFilters() && !problems.length && !filterUnread()" x-cloak>
        <x-icon name="folder_open" class="empty-icon" />
        <p class="empty-title">{{ __('dms.documents.empty') }}</p>
        <p class="hint">{{ __('dms.documents.empty_hint') }}</p>
        <a class="btn" :href="createUrl()" x-show="!missing">{{ __('dms.documents.empty_action') }}</a>
    </div>
    <div class="empty-state search-empty" id="documents-empty-search" x-show="!loading && !error && q && items.length === 0 && search.linked.length === 0 && !problems.length && !filterUnread()" x-cloak>
        <x-icon name="search" class="empty-icon" />
        <template x-if="!typeOnly()"><p class="empty-title">{{ __('dms.search.list_empty') }}</p></template>
        <template x-if="!typeOnly()"><p class="hint">{{ __('dms.search.empty_hint') }}</p></template>
        <p class="empty-title" id="search-type-only" x-show="typeOnly()">{{ __('dms.search.type_only') }}</p>
        <p class="hint" x-show="typeOnly()">{{ __('dms.search.type_only_hint') }} <a id="search-all-of-type" x-show="allOfType()" :href="allOfType() ? allOfType().url : '#'" x-text="allOfType() ? t.search.allOfType.replace(':type', allOfType().name) : ''"></a></p>
        <button type="button" class="secondary" id="documents-empty-search-reset" @click="reset()">{{ __('dms.documents.filters.clear_all') }}</button>
    </div>
    <div class="empty-state" id="documents-empty-filtered" x-show="!loading && !error && items.length === 0 && hasFilters() && !q && !problems.length && !filterUnread()" x-cloak>
        <x-icon name="filter_list" class="empty-icon" />
        <p class="empty-title">{{ __('dms.documents.filters.empty') }}</p>
        <p class="hint">{{ __('dms.documents.filters.empty_hint') }}</p>
        <button type="button" class="secondary" id="documents-empty-reset" @click="reset()">{{ __('dms.documents.filters.clear_all') }}</button>
    </div>
    <table class="documents-table" x-show="items.length > 0 && !cards" x-cloak>
        <thead><tr><th class="batch-cell"><input type="checkbox" id="documents-select-page" aria-label="{{ __('dms.document_batches.ui.select_page') }}" :checked="batchPage() === 'all'" x-effect="batchMark($el)" :disabled="!!batch.all || loading || items.length === 0" @change="batchTogglePage($event.target)"></th><th>{{ __('dms.documents.name') }}</th><th>{{ __('dms.documents.type') }}</th><th>{{ __('dms.documents.counterparty') }}</th><th>{{ __('dms.documents.department') }}</th><th>{{ __('dms.documents.status') }}</th><th class="related-head">{{ __('dms.related.column') }}</th><th>{{ __('dms.documents.author') }}</th><th>{{ __('dms.documents.created_at') }}</th></tr></thead>
        <template x-for="item in items" :key="item.id">
            <tbody :class="{'doc-searched': !!item.matched_in, 'batch-picked': batchPicked(item)}">
                <tr :data-accent="item.document_type.color">
                    <td class="batch-cell"><input type="checkbox" class="batch-pick" :data-document="item.id" :aria-label="batchPickLabel(item)" :checked="batchPicked(item)" :disabled="!batchPickable(item)" @change="batchToggle(item, $event.target)"></td>
                    <td class="doc-name"><span class="type-avatar" :data-accent="item.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(item.document_type.icon || 'description')"></use></svg></span><a :href="showUrl(item.id)" x-text="item.name"></a></td>
                    <td><x-type-chip type="item.document_type" /></td>
                    <td class="counterparty-cell" :data-counterparty-count="(item.counterparties || []).length">
                        <template x-for="party in (item.counterparties || []).slice(0, 2)" :key="party.id">
                            <a class="chip related-chip counterparty-chip" :href="counterpartyUrl(party.id)" :title="partyTitle(party)" :aria-label="partyTitle(party)"><x-icon name="help" x-show="party.name_proposed" /><span x-text="partyLabel(party)"></span></a>
                        </template>
                        <template x-if="(item.counterparties || []).length > 2"><a class="chip related-more" :href="showUrl(item.id)" :aria-label="t.counterpartyMore.replace(':count', (item.counterparties || []).length - 2)" :title="t.counterpartyMore.replace(':count', (item.counterparties || []).length - 2)" x-text="t.more.replace(':count', (item.counterparties || []).length - 2)"></a></template>
                    </td>
                    <td><x-department-chip name="item.department.name" /></td>
                    <td><x-status-chip status="item.status" label="t.statuses[item.status] || item.status" /></td>
                    <td class="related-cell" :data-related-count="relatedTotal(item)">
                        <template x-for="group in (item.related || []).slice(0, 3)" :key="group.document_type.id">
                            <a class="chip related-chip related-count" :data-accent="group.document_type.color" :href="relatedUrl(item.id)" :title="group.document_type.name + ': ' + group.count" :aria-label="group.document_type.name + ': ' + group.count"><svg class="icon" focusable="false" aria-hidden="true"><use :href="$dms.icon(group.document_type.icon || 'description')"></use></svg><span x-text="group.count"></span></a>
                        </template>
                        <template x-if="(item.related || []).length > 3"><a class="chip related-more" :href="relatedUrl(item.id)" :aria-label="t.moreLabel.replace(':count', (item.related || []).length - 3)" x-text="t.more.replace(':count', (item.related || []).length - 3)"></a></template>
                    </td>
                    <td x-text="item.author.name"></td>
                    <td x-text="formatDate(item.created_at)"></td>
                </tr>
                <template x-if="item.matched_in">
                    <tr class="search-found-row" :data-accent="item.document_type.color"><td colspan="9">@include('documents._found')</td></tr>
                </template>
            </tbody>
        </template>
    </table>
    <template x-if="items.length > 0 && cards">
    <div class="doc-cards" id="documents-cards">
        <template x-for="item in items" :key="item.id">
            @include('documents._card', ['selectable' => true])
        </template>
    </div>
    </template>
    <div class="pager" x-show="meta && meta.last_page > 1" x-cloak>
        <button type="button" class="small secondary" :disabled="page <= 1" @click="turnTo(page - 1)">{{ __('dms.documents.previous') }}</button>
        <span x-text="meta && t.pageOf.replace(':page', meta.current_page).replace(':last', meta.last_page).replace(':total', meta.total)"></span>
        <button type="button" class="small secondary" :disabled="!meta || page >= meta.last_page" @click="turnTo(page + 1)">{{ __('dms.documents.next') }}</button>
    </div>

    <template x-for="block in (q ? search.linked : [])" :key="block.anchor.id">
        <section class="form-panel search-linked" :data-anchor="block.anchor.id">
            <h3 class="section-title"><x-icon name="link" /><span x-text="t.search.linkedTitle.replace(':name', block.anchor.document_type.name + ' ' + (block.anchor.own_number || '') + ' – ' + block.anchor.name)"></span></h3>
            <p class="hint" x-show="block.related.length === 0">{{ __('dms.search.linked_none') }}</p>
            <ul class="related-list">
                <template x-for="doc in block.related" :key="doc.id">
                    <li class="related-item" :data-related="doc.id">
                        <span class="type-avatar" :data-accent="doc.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(doc.document_type.icon || 'description')"></use></svg></span>
                        <span class="related-body">
                            <span class="related-line"><a class="related-name" :href="showUrl(doc.id)" x-text="doc.name"></a> <span class="related-number" x-show="doc.own_number" x-text="doc.own_number"></span> <x-status-chip status="doc.status" label="t.statuses[doc.status] || doc.status" /></span>
                            <span class="hint" x-text="doc.document_type.name + (doc.direction ? ' · ' + (t.search.directions[doc.direction] || '') : '')"></span>
                        </span>
                    </li>
                </template>
            </ul>
        </section>
    </template>

    <section class="form-panel search-linked" id="search-through" x-show="q && search.found_through.length > 0" x-cloak>
        <h3 class="section-title"><x-icon name="link" /><span>{{ __('dms.search.through_title') }}</span></h3>
        <p class="hint">{{ __('dms.search.through_hint') }}</p>
        <ul class="related-list">
            <template x-for="doc in search.found_through" :key="doc.id">
                <li class="related-item" :data-through="doc.id">
                    <span class="type-avatar" :data-accent="doc.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(doc.document_type.icon || 'description')"></use></svg></span>
                    <span class="related-body">
                        <span class="related-line"><a class="related-name" :href="showUrl(doc.id)" x-text="doc.name"></a> <span class="related-number" x-show="doc.own_number" x-text="doc.own_number"></span> <x-status-chip status="doc.status" label="t.statuses[doc.status] || doc.status" /></span>
                        <span class="hint"><span x-text="doc.document_type.name + ' · ' + t.search.through"></span> <template x-for="(via, i) in doc.through" :key="via.id"><span class="search-through-via"><a :href="showUrl(via.id)" :data-via="via.id" x-text="via.document_type.name + ' ' + (via.own_number || via.name)" :title="via.name"></a><span x-show="i < doc.through.length - 1">, </span></span></template></span>
                    </span>
                </li>
            </template>
        </ul>
    </section>

    <dialog class="confirm-dialog related-dialog" id="filter-name-dialog" x-ref="nameDialog" aria-labelledby="filter-name-title" @close="naming.mode = ''">
        <form method="dialog" @submit.prevent="submitName()">
            <h3 id="filter-name-title"><x-icon name="edit" x-show="naming.mode === 'rename'" /><x-icon name="bookmark_add" x-show="naming.mode !== 'rename'" /><span x-text="naming.mode === 'rename' ? t.saved.rename_title : (naming.mode === 'copy' ? t.saved.save_as_new : t.saved.save_this)"></span></h3>
            <label for="filter-name">{{ __('dms.document_filters.page.name') }}</label>
            <input type="text" id="filter-name" maxlength="60" autocomplete="off" spellcheck="false" x-model="naming.name" :aria-invalid="naming.error ? 'true' : 'false'" :aria-describedby="'filter-name-error filter-name-not-stored' + (naming.mode !== 'rename' && naming.pending ? ' filter-name-pending' : '')">
            <div class="field-error" role="alert" id="filter-name-error" x-show="naming.error" x-text="naming.error" x-cloak></div>
            <p class="hint" id="filter-name-not-stored" x-show="naming.mode !== 'rename' && naming.notStored !== ''" x-text="naming.notStored" x-cloak></p>
            <p class="hint" id="filter-name-pending" x-show="naming.mode !== 'rename' && naming.pending" x-cloak>{{ __('dms.document_filters.page.form_pending') }}</p>
            <div class="row-actions dialog-actions">
                <button type="submit" id="filter-name-save" :disabled="naming.busy">{{ __('dms.common.save') }}</button>
                <button type="button" class="secondary" id="filter-name-cancel" @click="$refs.nameDialog.close()">{{ __('dms.common.cancel') }}</button>
            </div>
        </form>
    </dialog>

    <dialog class="confirm-dialog related-dialog" id="filters-manage-dialog" x-ref="manageDialog" aria-labelledby="filters-manage-title" aria-describedby="filters-manage-hint" @close="focusOn('documents-title')">
        <form method="dialog" @submit.prevent="saveOrder()">
            <h3 id="filters-manage-title"><x-icon name="filter_list" /><span>{{ __('dms.document_filters.page.manage.title') }}</span></h3>
            <p class="hint" id="filters-manage-hint">{{ __('dms.document_filters.page.manage.hint') }}</p>
            <ol class="manage-filters" id="filters-manage-list" role="list" aria-label="{{ __('dms.document_filters.page.manage.list') }}" x-show="manage.items.length > 0">
                <template x-for="(filter, index) in manage.items" :key="filter.id">
                    <li class="manage-filter" role="listitem" :data-filter="filter.id">
                        <span class="manage-filter-position" aria-hidden="true" x-text="index + 1"></span>
                        <span class="manage-filter-name" x-text="filter.name"></span>
                        <span class="manage-filter-actions">
                            <button type="button" class="icon-button manage-up" :disabled="index === 0 || manage.busy || manage.loading" :aria-label="manageLabel('up', filter)" :title="manageLabel('up', filter)" @click="moveFilter(index, -1)"><x-icon name="arrow_upward" /></button>
                            <button type="button" class="icon-button manage-down" :disabled="index === manage.items.length - 1 || manage.busy || manage.loading" :aria-label="manageLabel('down', filter)" :title="manageLabel('down', filter)" @click="moveFilter(index, 1)"><x-icon name="arrow_downward" /></button>
                        </span>
                    </li>
                </template>
            </ol>
            <p class="visually-hidden" id="filters-manage-status" role="status" x-text="manage.status"></p>
            <div class="field-error" role="alert" id="filters-manage-error" x-show="manage.error" x-text="manage.error" x-cloak></div>
            <div class="row-actions dialog-actions">
                <button type="submit" id="filters-manage-save" :disabled="manage.busy || manage.loading || manage.items.length < 2"><x-icon name="check" />{{ __('dms.document_filters.page.manage.save') }}</button>
                <button type="button" class="secondary" id="filters-manage-cancel" @click="$refs.manageDialog.close()">{{ __('dms.common.cancel') }}</button>
            </div>
        </form>
    </dialog>
</div>
@endsection
@push('scripts')
@include('documents._number-script')
@include('documents._batch-script')
<script nonce="{{ $cspNonce }}">
    function documentsPage() {
        const t = @js(['title' => __('dms.documents.title'), 'statuses' => __('dms.documents.statuses'), 'pageOf' => __('dms.documents.page_of'), 'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error'), 'groupMissing' => __('dms.document_groups.missing'),
            'linked' => __('dms.related.filters'), 'relatedTo' => __('dms.related.related_to'), 'relatedToClear' => __('dms.related.related_to_clear'), 'anchorMissing' => __('dms.related.anchor_missing'), 'more' => __('dms.related.more'), 'moreLabel' => __('dms.related.more_label'), 'related' => __('dms.related.title'),
            'counterpartyFilter' => __('dms.documents.counterparty_filter'), 'counterpartyClear' => __('dms.documents.counterparty_clear'), 'counterpartyMissing' => __('dms.documents.counterparty_missing'), 'counterpartyMore' => __('dms.documents.counterparty_more'),
            'unnamed' => __('dms.counterparties.unnamed_title'), 'proposed' => __('dms.counterparties.proposed'), 'proposedHint' => __('dms.counterparties.proposed_hint'),
            'filters' => __('dms.documents.filters'), 'assistant' => __('dms.documents.assistant'), 'untracked' => __('dms.documents.filters.errors.counterparty_untracked'), 'numberExample' => __('dms.documents.number_placeholder'),
            'saved' => __('dms.document_filters.page'), 'saveFailed' => __('dms.common.save_failed'),
            'search' => ['results' => __('dms.search.results'), 'inName' => __('dms.search.in_name'), 'inMetadata' => __('dms.search.in_metadata'), 'inSummary' => __('dms.search.in_summary'), 'inFile' => __('dms.search.in_file'), 'inLink' => __('dms.search.in_link'),
                'context' => __('dms.search.context'), 'contextClear' => __('dms.search.context_clear'), 'linkedTitle' => __('dms.search.linked_title'), 'relatedMissing' => __('dms.search.related_missing'), 'directions' => __('dms.related.directions'),
                'typeChip' => __('dms.search.type_chip'), 'typeWords' => __('dms.search.type_chip_words'), 'typeClear' => __('dms.search.type_clear'), 'onlyType' => __('dms.search.only_type'), 'allOfType' => __('dms.search.all_of_type'), 'through' => __('dms.search.through'),
                'tooMany' => __('dms.auth.too_many_attempts'), 'linkedCount' => [trans_choice('dms.search.linked_count', 1), trans_choice('dms.search.linked_count', 2, ['count' => ':count']), trans_choice('dms.search.linked_count', 5, ['count' => ':count'])]]]);
        const kinds = @js(__('dms.related.identifier_kinds'));
        const createUrlBase = @js(route('documents.create'));
        const listUrl = @js(route('documents.index'));
        const showTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        const partnerMin = @js($counterpartyMin);
        const lastListKey = @js('contexico.documents.last-list.'.auth()->id());
        const zone = (() => { try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { return ''; } })();
        const PERIODS = Object.keys(t.filters.periods);
        const SCALARS = ['document_type_id', 'group', 'department_id', 'status', 'created_by', 'linked', 'related_to', 'counterparty_id', 'created_after', 'created_period', 'created_from', 'created_to', 'q', 'literal', 'only_type', 'context_document', 'sort'];
        const SORTS = ['-created_at', 'created_at'];
        const NOT_STORED = ['related_to', 'context_document', 'created_after'];
        const CONDITIONS = ['document_type_id', 'group', 'department_id', 'status', 'created_by', 'linked', 'counterparty_id', 'created_period', 'created_from', 'created_to', 'q'];
        const IDS = ['document_type_id', 'group_id', 'department_id', 'created_by', 'only_type'];
        const CREATED = ['created_period', 'created_from', 'created_to'];
        const STRUCK = {document_type_id: 'type', only_type: 'only_type', group_id: 'group', counterparty_id: 'counterparty', created_by: 'author', status: 'status', department_id: 'department', linked: 'linked', q: 'text', literal: 'literal', fields: 'fields'};
        const noSearch = () => ({linked: [], context: null, context_needed: false, searched_text: true, type_chips: [], type_offers: [], found_through: []});
        const OPERATORS = ['period', 'from', 'to', 'currency', 'min', 'max', 'value', 'contains', 'equals'];
        const FORM = ['document_type_id', 'department_id', 'status', 'linked', 'created_by'];
        const fieldKey = /^fields\[([^\]]*)\]\[([^\]]*)\]$/;
        const digits = (value) => String(value || '').replace(/\D/g, '');
        const filterOf = (values) => values.length === 1 ? digits(values[0]).replace(/^0+/, '') : '';
        const plainNumber = (value) => {
            const parts = String(value).match(/^(-?)0*(\d+?)(?:\.(\d*?)0*)?$/);
            if (!parts) return String(value);
            const number = parts[2] + (parts[3] ? '.' + parts[3] : '');
            return number === '0' ? number : parts[1] + number;
        };
        const encodeKey = (key) => encodeURIComponent(key).replace(/%5B/g, '[').replace(/%5D/g, ']');
        const fill = (text, values) => text.replace(/:([a-z_]+)/g, (match, key) => Object.prototype.hasOwnProperty.call(values, key) ? String(values[key]) : match);
        const empty = () => ({document_type_id: '', department_id: '', status: '', linked: '', created_by: ''});
        const freshField = (field) => ({mode: '', from: '', to: '', min: '', max: '', currency: '', explicit: false, value: '', op: 'contains', type: field.data_type});

        const readAddress = (search) => {
            const params = {}, fields = {}, unknown = [], filter = [];
            let page = 1;
            new URLSearchParams(search).forEach((value, key) => {
                const field = key.match(fieldKey);
                if (field) { if (value !== '') (fields[field[1]] = fields[field[1]] || {})[field[2]] = value; }
                else if (SCALARS.includes(key)) { if (value !== '') params[key] = value; }
                else if (key === 'page') page = Math.max(1, parseInt(value, 10) || 1);
                else if (key === 'filter') filter.push(value);
                else unknown.push([key, value]);
            });
            return {params, fields, page, unknown, filter};
        };
        const storedOf = (list) => {
            const criteria = {};
            let sort = null;
            list.forEach(([key, value]) => {
                const field = key.match(fieldKey);
                if (NOT_STORED.includes(key)) return;
                if (key === 'sort') sort = value;
                else if (field) ((criteria.fields = criteria.fields || {})[field[1]] = criteria.fields[field[1]] || {})[field[2]] = value;
                else criteria[key] = value;
            });
            return {criteria, sort: criteria.q !== undefined ? sort : null};
        };
        const pairsOf = (criteria, sort) => [
            ...Object.keys(criteria || {}).filter(key => key !== 'fields' && criteria[key] !== null && criteria[key] !== undefined).map(key => [key, String(criteria[key])]),
            ...Object.entries((criteria || {}).fields || {}).flatMap(([key, ops]) => Object.entries(ops || {}).map(([op, value]) => ['fields[' + key + '][' + op + ']', String(value)])),
            ...(sort ? [['sort', String(sort)]] : []),
        ];
        const pairs = (params, fields) => [
            ...SCALARS.filter(key => params[key] !== undefined && params[key] !== '').map(key => [key, String(params[key])]),
            ...Object.keys(fields).flatMap(key => OPERATORS.filter(op => fields[key][op] !== undefined && fields[key][op] !== '').map(op => ['fields[' + key + '][' + op + ']', String(fields[key][op])])),
        ];
        const shape = (list) => JSON.stringify([...list].sort((a, b) => a[0] < b[0] ? -1 : (a[0] > b[0] ? 1 : 0)));
        const query = (list) => list.map(([key, value]) => encodeKey(key) + '=' + encodeURIComponent(value)).join('&');
        const address = readAddress(window.location.search);
        const conditions = CONDITIONS.some(key => address.params[key] !== undefined) || Object.keys(address.fields).length > 0;

        return {
            ...documentBatches({fill, zone, partnerMin}),
            t, items: [], meta: null, page: address.page, loading: true, error: '', errors: {}, types: [], departments: [], users: [], currencies: [], group: null, missing: false,
            filterId: filterOf(address.filter), saved: null, problems: [], lastLoaded: null, lastState: null, filterNote: '', onlyTypeNote: '', allTypes: [], filterBusy: false, filterError: '', filterStatus: '',
            naming: {mode: '', name: '', error: '', busy: false, pending: false, notStored: ''},
            manage: {items: [], original: '', loading: false, busy: false, error: '', status: ''},
            filters: {...empty(), ...Object.fromEntries(FORM.map(key => [key, key === 'status' || key === 'linked' ? (address.params[key] || '') : digits(address.params[key])]))},
            anchorId: digits(address.params.related_to), anchor: null,
            counterpartyId: address.params.counterparty_id === 'none' ? 'none' : digits(address.params.counterparty_id), counterparty: null,
            createdAfter: address.params.created_after || '',
            q: (address.params.q || '').trim(), literal: address.params.literal === '1', onlyType: digits(address.params.only_type), contextDocument: digits(address.params.context_document),
            sort: SORTS.includes(address.params.sort) ? address.params.sort : '', search: noSearch(), anchorDropped: false, relatedNote: '',
            created: address.params.created_period ? {mode: address.params.created_period, from: '', to: ''} : (address.params.created_from || address.params.created_to ? {mode: 'custom', from: address.params.created_from || '', to: address.params.created_to || ''} : {mode: '', from: '', to: ''}),
            fieldDefs: [], fieldState: {}, extraFields: {}, pendingFields: address.fields,
            panelOpen: !!(address.params.created_period || address.params.created_from || address.params.created_to || address.params.counterparty_id || Object.keys(address.fields).length),
            partner: {query: '', hits: [], open: false, cursor: -1, searched: false, token: 0},
            assistant: {open: false, question: '', busy: false, error: '', proposal: null, note: '', empty: false, before: null},
            requested: {counterpartyId: '', counterparty: null, created: {mode: '', from: '', to: ''}, fields: {}, defs: []},
            cards: dmsNav.read('contexico.documents.cards', false), failed: {}, loadToken: 0,
            setView(cards) { this.cards = cards; dmsNav.write('contexico.documents.cards', cards); },
            hasThumbnail(item) { return !!(item.first_file && item.first_file.has_thumbnail) && !this.failed[item.id]; },
            async downloadFirst(item) {
                this.error = await dms.downloadFirstFile(item);
                if (this.error) dms.reveal('documents-error');
            },
            createUrl() { return createUrlBase + (this.group ? '?group=' + encodeURIComponent(this.group.id) : ''); },
            groupUrl() { return listUrl + (this.group ? '?group=' + encodeURIComponent(this.group.id) : ''); },
            showUrl(id) { return showTemplate.replace('__ID__', id) + (this.group ? '?group=' + encodeURIComponent(this.group.id) : ''); },
            formatDate(value) { return new Date(value).toLocaleDateString(document.documentElement.lang); },
            relatedUrl(id) { return listUrl + '?related_to=' + encodeURIComponent(id); },
            relatedTotal(item) { return (item.related || []).reduce((sum, group) => sum + group.count, 0); },
            counterpartyUrl(id) { return listUrl + '?counterparty_id=' + encodeURIComponent(id); },
            identifierLabel(identifier) { return (kinds[identifier.kind] || identifier.kind) + ' ' + identifier.value; },
            identifiersText(party) { return (party.identifiers || (party.identifier ? [party.identifier] : [])).map(identifier => this.identifierLabel(identifier)).join(', '); },
            partyLabel(party) { const identifier = party.identifier || (party.identifiers || [])[0]; return party.name !== null && party.name !== undefined ? party.name : (identifier ? this.identifierLabel(identifier) : t.unnamed); },
            partyTitle(party) { return this.partyLabel(party) + (party.name_proposed ? ' · ' + t.proposed : ''); },

            fieldType() {
                if (this.filters.document_type_id) return this.types.find(type => String(type.id) === String(this.filters.document_type_id)) || null;
                return this.group && this.group.document_types.length === 1 ? this.group.document_types[0] : null;
            },
            fs(key) { return this.fieldState[key] || freshField({data_type: 'text'}); },
            untrackedType() { const type = this.fieldType(); return type && type.counterparties === false ? type : null; },
            togglePanel() {
                this.panelOpen = !this.panelOpen;
                if (this.panelOpen) this.$nextTick(() => document.getElementById('filter-created').focus());
            },
            async typeChanged() {
                this.fieldDefs = []; this.fieldState = {}; this.extraFields = {}; this.pendingFields = {}; this.errors = {};
                await this.loadFieldDefs();
            },
            async loadFieldDefs() {
                const type = this.fieldType();
                this.fieldDefs = [];
                if (!type) return;
                try {
                    const r = await dms.request('GET', '/document-types/' + type.id);
                    if (!r.ok || !this.fieldType() || this.fieldType().id !== type.id) return;
                    const defs = (r.data.data.fields || []).filter(field => ['date', 'number', 'amount', 'select', 'text'].includes(field.data_type));
                    const state = {};
                    defs.forEach(field => {
                        const given = this.pendingFields[field.key] || {};
                        const s = freshField(field);
                        if (field.data_type === 'date') {
                            if (given.period) s.mode = given.period; else if (given.from || given.to) { s.mode = 'custom'; s.from = given.from || ''; s.to = given.to || ''; }
                        } else if (field.data_type === 'number' || field.data_type === 'amount') {
                            s.min = given.min !== undefined ? dmsNumber.plain(given.min) : ''; s.max = given.max !== undefined ? dmsNumber.plain(given.max) : '';
                            s.currency = given.currency || ''; s.explicit = !!given.currency;
                        } else if (field.data_type === 'select') {
                            s.value = given.value || '';
                        } else if (given.equals !== undefined) { s.op = 'equals'; s.value = given.equals; } else if (given.contains !== undefined) { s.value = given.contains; }
                        state[field.key] = s;
                    });
                    this.extraFields = Object.fromEntries(Object.entries(this.pendingFields).filter(([key]) => !defs.some(field => field.key === key)));
                    this.pendingFields = {};
                    this.fieldState = state;
                    this.fieldDefs = defs;
                } catch (e) { this.error = t.network; }
            },

            amountTouched(field) {
                if (field.data_type !== 'amount') return;
                const s = this.fieldState[field.key];
                if (!s) return;
                const filled = String(s.min).trim() !== '' || String(s.max).trim() !== '';
                if (filled && s.currency === '') {
                    const last = dmsNav.text('contexico.documents.currency', '');
                    s.currency = this.currencies.some(currency => currency.code === last) ? last : (this.currencies[0] ? this.currencies[0].code : '');
                    s.explicit = false;
                }
                if (!filled && !s.explicit) s.currency = '';
            },

            builtFields() {
                const fields = {}, errors = {};
                const number = (key, op, raw) => {
                    if (String(raw).trim() === '') return undefined;
                    const value = dmsNumber.number(raw);
                    if (typeof value !== 'number') { errors['fields.' + key + '.' + op] = t.filters.number_invalid.replace(':example', t.numberExample); return undefined; }
                    return String(value);
                };
                this.fieldDefs.forEach(field => {
                    const s = this.fieldState[field.key];
                    if (!s) return;
                    const out = {};
                    if (field.data_type === 'date') {
                        if (PERIODS.includes(s.mode)) out.period = s.mode;
                        else if (s.mode === 'custom') { if (s.from) out.from = s.from; if (s.to) out.to = s.to; }
                    } else if (field.data_type === 'number' || field.data_type === 'amount') {
                        const min = number(field.key, 'min', s.min), max = number(field.key, 'max', s.max);
                        if (field.data_type === 'amount' && s.currency && (s.explicit || min !== undefined || max !== undefined)) out.currency = s.currency;
                        if (min !== undefined) out.min = min;
                        if (max !== undefined) out.max = max;
                    } else if (field.data_type === 'select') {
                        if (String(s.value).trim() !== '') out.value = String(s.value).trim();
                    } else if (String(s.value).trim() !== '') {
                        out[s.op === 'equals' ? 'equals' : 'contains'] = String(s.value).trim();
                    }
                    if (Object.keys(out).length) fields[field.key] = out;
                });
                Object.entries(this.extraFields).forEach(([key, ops]) => { fields[key] = ops; });
                return {fields, errors};
            },
            createdParams(created) {
                if (PERIODS.includes(created.mode)) return {created_period: created.mode};
                if (created.mode === 'custom') return {...(created.from ? {created_from: created.from} : {}), ...(created.to ? {created_to: created.to} : {})};
                return {};
            },
            state(fields) {
                const params = {};
                if (this.group) params.group = String(this.group.id);
                FORM.forEach(key => { if (this.filters[key] !== '' && this.filters[key] !== null && this.filters[key] !== undefined) params[key] = String(this.filters[key]); });
                if (this.anchorId) params.related_to = String(this.anchorId);
                if (this.counterpartyId) params.counterparty_id = String(this.counterpartyId);
                if (this.createdAfter) params.created_after = this.createdAfter;
                if (this.q) {
                    params.q = this.q;
                    if (this.literal) params.literal = '1';
                    if (this.onlyType) params.only_type = String(this.onlyType);
                    if (this.contextDocument) params.context_document = String(this.contextDocument);
                    if (this.sort) params.sort = this.sort;
                }
                return {params: {...params, ...this.createdParams(this.created)}, fields};
            },
            hasFilters() { return this.chips().length > 0 || !!this.requested.counterpartyId || FORM.some(key => this.filters[key] !== '') || !!this.anchorId || !!this.createdAfter || !!this.q; },
            matched(item) {
                return (item.matched_in || []).map(m => m.source === 'link' ? t.search.inLink : (m.source === 'name' ? t.search.inName : (m.source === 'metadata' ? t.search.inMetadata : (m.source === 'summary' ? t.search.inSummary : t.search.inFile.replace(':name', m.name))))).join(', ');
            },
            searchTotal() {
                if (this.items.length === 0 && this.search.linked.length > 0 && !this.search.searched_text) {
                    const n = this.search.linked.reduce((sum, block) => sum + block.related.length, 0);
                    return (n === 1 ? t.search.linkedCount[0] : (n > 1 && n < 5 ? t.search.linkedCount[1] : t.search.linkedCount[2])).replace(':count', n);
                }
                return this.meta ? t.search.results.replace(':total', this.meta.total) : '';
            },
            typeOnly() { return this.search.type_chips.length > 0 && !this.search.searched_text; },
            allOfType() {
                const types = this.search.type_chips.length === 1 ? this.search.type_chips[0].document_types : [];
                return types.length === 1 ? {name: types[0].name, url: listUrl + '?document_type_id=' + encodeURIComponent(types[0].id)} : null;
            },
            searchText(text) { const q = String(text || '').trim(); if (q === '') { this.clearText(); return; } this.q = q; this.onlyType = ''; this.page = 1; this.showText(); this.load(); },
            clearText() { this.q = ''; this.literal = false; this.onlyType = ''; this.contextDocument = ''; this.sort = ''; this.page = 1; this.showText(); this.load(); },
            headerSearch(event) { if (this.missing || this.problems.length) return; event.preventDefault(); this.searchText(event.detail.q); },
            showText() { window.dispatchEvent(new CustomEvent('dms-list-q', {detail: {q: this.q}})); },
            searchLiterally() { this.literal = true; this.onlyType = ''; this.page = 1; this.load(); },
            chooseType(id) { this.onlyType = String(id); this.page = 1; this.load(); },
            clearContext() { this.contextDocument = ''; this.page = 1; this.load(); },
            panelCount() { return this.chips().length + (this.requested.counterpartyId ? 1 : 0); },
            errorFor(prefix) { const key = Object.keys(this.errors).find(name => name === prefix || name.startsWith(prefix)); return key ? this.errors[key] : ''; },

            chips() {
                const chips = [];
                const lang = document.documentElement.lang;
                const day = (value) => { const date = new Date(value + 'T00:00:00'); return isNaN(date) ? value : date.toLocaleDateString(lang); };
                const range = (from, to, show) => from && to ? show(from) + ' – ' + show(to) : (from ? fill(t.filters.from_only, {value: show(from)}) : fill(t.filters.to_only, {value: show(to)}));
                const r = this.shown();
                if (r.created.mode) {
                    const value = PERIODS.includes(r.created.mode) ? t.filters.periods[r.created.mode] : range(r.created.from, r.created.to, day);
                    if (PERIODS.includes(r.created.mode) || r.created.from || r.created.to) chips.push({key: 'created', label: fill(t.filters.chip_created, {value}), error: this.errorFor('created_')});
                }
                Object.entries(r.fields).forEach(([key, ops]) => {
                    const field = r.defs.find(def => def.key === key);
                    chips.push({key: 'field:' + key, label: this.fieldLabel(field ? field.name : key, ops), error: this.errorFor('fields.' + key + '.') || this.errorFor('fields.' + key)});
                });
                return chips;
            },
            fieldLabel(name, ops) {
                const lang = document.documentElement.lang;
                const day = (value) => { const date = new Date(value + 'T00:00:00'); return isNaN(date) ? value : date.toLocaleDateString(lang); };
                const range = (from, to, show) => from && to ? show(from) + ' – ' + show(to) : (from ? fill(t.filters.from_only, {value: show(from)}) : fill(t.filters.to_only, {value: show(to)}));
                if (ops.contains !== undefined) return fill(t.filters.chip_contains, {field: name, value: ops.contains});
                if (ops.equals !== undefined) return fill(t.filters.chip_equals, {field: name, value: ops.equals});
                let value;
                if (ops.period) value = t.filters.periods[ops.period] || ops.period;
                else if (ops.from || ops.to) value = range(ops.from, ops.to, day);
                else if (ops.min !== undefined || ops.max !== undefined) {
                    const show = (number) => { const n = Number(number); return Number.isFinite(n) ? n.toLocaleString(lang, {maximumFractionDigits: 4}) : number; };
                    let symbol = ops.currency || '';
                    try { if (ops.currency) symbol = (new Intl.NumberFormat(lang, {style: 'currency', currency: ops.currency}).formatToParts(0).find(part => part.type === 'currency') || {value: ops.currency}).value; } catch (e) { symbol = ops.currency; }
                    value = range(ops.min, ops.max, show) + (symbol ? ' ' + symbol : '');
                } else if (ops.currency) value = fill(t.filters.in_currency, {currency: ops.currency});
                else value = Object.values(ops).join(' ');
                return fill(t.filters.chip_field, {field: name, value});
            },
            shown() {
                if (!this.assistant.proposal) return this.requested;
                return {counterpartyId: this.counterpartyId, counterparty: this.counterparty, created: this.created, fields: this.builtFields().fields, defs: this.fieldDefs};
            },
            toggleAssistant() {
                this.assistant.open = !this.assistant.open;
                if (this.assistant.open) this.$nextTick(() => document.getElementById('assistant-question').focus());
            },
            snapshot() {
                return JSON.parse(JSON.stringify({filters: this.filters, created: this.created, counterpartyId: this.counterpartyId, counterparty: this.counterparty, fieldState: this.fieldState, extraFields: this.extraFields, fieldDefs: this.fieldDefs, panelOpen: this.panelOpen}));
            },
            async suggest() {
                const question = this.assistant.question.trim();
                if (question === '' || this.assistant.busy) return;
                this.assistant.busy = true; this.assistant.error = ''; this.assistant.empty = false; this.assistant.note = '';
                const body = {question};
                if (this.group) body.group_id = this.group.id;
                if (this.filters.document_type_id) body.document_type_id = Number(this.filters.document_type_id);
                if (zone) body.tz = zone;
                try {
                    const r = await dms.request('POST', '/documents/filter-assistant', body);
                    if (r.ok && r.data && r.data.data) await this.propose(r.data.data);
                    else if (r.status === 429) this.assistant.error = t.assistant.too_many;
                    else if (r.status === 422 && r.data && r.data.errors) this.assistant.error = Object.values(r.data.errors).flat()[0];
                    else this.assistant.error = (r.data && r.data.error && r.data.error.message) || t.loadFailed;
                } catch (e) { this.assistant.error = t.network; } finally { this.assistant.busy = false; }
            },
            async propose(data) {
                const params = data.params || {};
                const partner = data.partner || null;
                const several = !!(partner && partner.state === 'several' && (partner.candidates || []).length);
                const missing = partner && partner.state === 'none' ? t.assistant.partner_none.replace(':name', partner.query || '') : '';
                if (Object.keys(params).length === 0 && !several) { this.assistant.empty = !missing; this.assistant.note = missing; return; }
                if (!this.assistant.proposal) this.assistant.before = this.snapshot();
                this.assistant.proposal = {dropped: data.dropped || 0};
                this.assistant.note = missing || (several && partner.more ? t.assistant.partner_more : '');
                if (params.document_type_id !== undefined) this.filters.document_type_id = String(params.document_type_id);
                this.filters.department_id = params.department_id !== undefined ? String(params.department_id) : '';
                this.filters.status = params.status !== undefined ? String(params.status) : '';
                this.created = params.created_period ? {mode: params.created_period, from: '', to: ''} : (params.created_from || params.created_to ? {mode: 'custom', from: params.created_from || '', to: params.created_to || ''} : {mode: '', from: '', to: ''});
                this.counterpartyId = ''; this.counterparty = null;
                if (params.counterparty_id === 'none') this.counterpartyId = 'none';
                else if (params.counterparty_id !== undefined) {
                    this.counterpartyId = String(params.counterparty_id);
                    this.counterparty = (partner && (partner.candidates || []).find(candidate => String(candidate.id) === String(params.counterparty_id))) || null;
                } else if (several) {
                    this.partner.hits = partner.candidates; this.partner.query = partner.query || ''; this.partner.searched = true; this.partner.cursor = -1;
                    this.$nextTick(() => { this.partner.open = true; });
                }
                this.fieldDefs = []; this.extraFields = {}; this.pendingFields = params.fields || {}; this.fieldState = {};
                await this.loadFieldDefs();
                if (!this.fieldDefs.length && Object.keys(this.pendingFields).length) { this.extraFields = this.pendingFields; this.pendingFields = {}; }
                this.panelOpen = true;
                this.$nextTick(() => { this.filters = {...this.filters}; });
            },
            applyProposal() {
                if (this.assistant.busy) return;
                this.assistant.proposal = null; this.assistant.before = null; this.assistant.note = '';
                this.apply();
            },
            discardProposal() {
                if (this.assistant.busy) return;
                const before = this.assistant.before;
                this.assistant.proposal = null; this.assistant.before = null; this.assistant.note = '';
                if (before) { const {fieldDefs, ...rest} = before; this.fieldDefs = []; Object.assign(this, rest); this.fieldDefs = fieldDefs; }
                this.partner.hits = []; this.partner.open = false;
            },
            removeChip(key) {
                if (key === 'created') this.created = {mode: '', from: '', to: ''};
                else if (key.startsWith('field:')) {
                    const name = key.slice(6);
                    if (this.fieldState[name]) this.fieldState[name] = freshField(this.fieldDefs.find(field => field.key === name) || {data_type: this.fieldState[name].type});
                    delete this.extraFields[name];
                }
                this.page = 1;
                this.load();
            },

            partnerOptions() { return [{id: 'none'}, ...this.partner.hits]; },
            async lookupPartner() {
                const token = ++this.partner.token;
                const q = this.partner.query.trim();
                this.partner.cursor = -1; this.partner.searched = false;
                if (q.length < partnerMin) { this.partner.hits = []; return; }
                try {
                    const r = await dms.request('GET', '/counterparties?per_page=10&q=' + encodeURIComponent(q));
                    if (token !== this.partner.token) return;
                    if (!r.ok) { this.partner.hits = []; return; }
                    this.partner.hits = r.data.data; this.partner.open = true; this.partner.searched = true;
                } catch (e) { if (token === this.partner.token) this.partner.hits = []; }
            },
            movePartner(step) {
                const count = this.partnerOptions().length;
                this.partner.open = true;
                this.partner.cursor = (this.partner.cursor + step + count + (this.partner.cursor < 0 && step < 0 ? 1 : 0)) % count;
            },
            pickPartnerCursor() { const option = this.partnerOptions()[this.partner.cursor]; if (this.partner.open && option) this.chooseCounterparty(option); },
            chooseCounterparty(option) {
                this.counterpartyId = option ? String(option.id) : '';
                this.counterparty = option && option.id !== 'none' ? option : null;
                this.partner.token++; this.partner.query = ''; this.partner.hits = []; this.partner.open = false; this.partner.cursor = -1; this.partner.searched = false;
            },
            clearCounterparty() {
                this.counterpartyId = ''; this.counterparty = null; this.page = 1; this.missing = false; this.error = '';
                this.load();
            },
            clearAnchor() {
                this.anchorId = ''; this.anchor = null; this.page = 1; this.missing = false; this.error = '';
                this.load();
            },
            async loadLookups() {
                try {
                    const [types, departments, users, currencies] = await Promise.all([dms.request('GET', '/document-types'), dms.request('GET', '/departments'), dms.request('GET', '/users'), dms.request('GET', '/currencies')]);
                    if (types.ok) { this.allTypes = types.data.data; this.types = this.group ? this.group.document_types : types.data.data; }
                    if (departments.ok) this.departments = departments.data.data;
                    if (users.ok) this.users = users.data.data;
                    if (currencies.ok) this.currencies = currencies.data.data;
                } catch (e) { this.error = t.network; }
            },
            async init() {
                this.batchInit();
                this.showText();
                let groupId = address.params.group || '', typeId = '';
                if (this.filterId) {
                    const found = await this.fetchSaved();
                    if (!conditions && found === 'failed') { this.loading = false; await this.loadLookups(); this.showFilter(); return; }
                    if (!conditions && found === 'ok') ({group: groupId, type: typeId} = this.takeSaved());
                }
                if (groupId) {
                    const g = await dms.request('GET', '/document-groups/' + digits(groupId));
                    if (!g.ok) { this.missing = true; this.loading = false; this.error = g.status === 404 ? t.groupMissing : t.loadFailed; this.showFilter(); return; }
                    this.group = g.data.data;
                }
                if (typeId && !(this.group && this.group.document_types.length === 1 && String(this.group.document_types[0].id) === typeId)) this.filters.document_type_id = typeId;
                if (this.anchorId) {
                    const a = await dms.request('GET', '/documents/' + this.anchorId);
                    if (a.ok) this.anchor = a.data.data;
                    else if (a.status === 404 && this.q) { this.anchorId = ''; this.anchorDropped = true; }
                    else { this.missing = true; this.loading = false; this.error = a.status === 404 ? t.anchorMissing : t.loadFailed; await this.loadLookups(); this.showFilter(); return; }
                }
                if (this.counterpartyId && this.counterpartyId !== 'none') {
                    const c = await dms.request('GET', '/counterparties/' + this.counterpartyId);
                    if (c.ok && c.data && c.data.data) this.counterparty = c.data.data; else { this.missing = true; this.loading = false; this.error = c.status === 404 ? t.counterpartyMissing : t.loadFailed; await this.loadLookups(); this.showFilter(); return; }
                }
                await this.loadLookups();
                this.$nextTick(() => { this.filters = {...this.filters}; });
                await this.loadFieldDefs();
                if (!this.fieldDefs.length && Object.keys(this.pendingFields).length) { this.extraFields = this.pendingFields; this.pendingFields = {}; }
                this.showFilter();
                await this.load();
            },
            apply() { if (!Object.keys(this.builtFields().errors).length) this.batchClear(); this.page = 1; this.load(); },
            reset() {
                this.closeFilter(); this.filterNote = '';
                this.filters = empty(); this.created = {mode: '', from: '', to: ''}; this.createdAfter = ''; this.counterpartyId = ''; this.counterparty = null;
                this.q = ''; this.literal = false; this.onlyType = ''; this.contextDocument = ''; this.sort = ''; this.showText();
                this.extraFields = {}; this.errors = {};
                Object.keys(this.fieldState).forEach(key => { this.fieldState[key] = freshField(this.fieldDefs.find(field => field.key === key) || {data_type: this.fieldState[key].type}); });
                if (!this.group || this.group.document_types.length !== 1) this.fieldDefs = [];
                this.page = 1; this.load();
            },
            apiPairs(state) {
                const api = [...pairs(Object.fromEntries(Object.entries(state.params).filter(([key]) => key !== 'group')), state.fields)];
                if (this.group) api.push(['group_id', String(this.group.id)]);
                const single = this.fieldType();
                if (Object.keys(state.fields).length && !state.params.document_type_id && single) api.push(['document_type_id', String(single.id)]);
                return api;
            },
            async load(again) {
                if (this.problems.length) { this.loading = false; return; }
                let state, criteria;
                if (again === true && this.lastLoaded && this.lastState) { state = this.lastState; criteria = this.lastLoaded; } else {
                    const built = this.builtFields();
                    if (Object.keys(built.errors).length) { this.errors = built.errors; this.panelOpen = true; return; }
                    state = this.state(built.fields);
                    this.requested = {counterpartyId: this.counterpartyId, counterparty: this.counterparty, created: {...this.created}, fields: built.fields, defs: this.fieldDefs};
                    criteria = this.apiPairs(state);
                }
                this.batchCriteria(criteria);
                const api = [...criteria];
                api.push(['page', String(this.page)], ['with', 'related,counterparty']);
                if (zone) api.push(['tz', zone]);
                this.loading = true; this.error = ''; this.errors = {}; this.relatedNote = '';
                const token = ++this.loadToken;
                try {
                    const r = await dms.request('GET', '/documents?' + query(api));
                    if (token !== this.loadToken) return;
                    if (r.ok) {
                        this.items = r.data.data; this.meta = r.data.meta;
                        this.search = state.params.q ? {...noSearch(), ...Object.fromEntries(Object.keys(noSearch()).filter(key => r.data[key] !== undefined).map(key => [key, r.data[key]]))} : noSearch();
                        if (this.anchorDropped) { this.anchorDropped = false; this.relatedNote = t.search.relatedMissing; }
                        this.lastLoaded = criteria;
                        if (this.filterId && !Object.keys(storedOf(criteria).criteria).length) this.closeFilter();
                        this.onlyTypeNote = this.saved ? this.onlyTypeMissed(criteria) : '';
                        this.writeAddress(state);
                        Object.values(state.fields).forEach(ops => { if (ops.currency && (ops.min !== undefined || ops.max !== undefined)) dmsNav.keep('contexico.documents.currency', ops.currency); });
                    } else if (r.status === 404 && this.anchorId && this.q) {
                        this.anchorId = ''; this.anchor = null; this.anchorDropped = true; this.loading = false;
                        await this.load();
                        return;
                    } else {
                        if (this.anchorDropped) { this.anchorDropped = false; this.relatedNote = t.search.relatedMissing; }
                        this.items = []; this.meta = null; this.search = noSearch(); this.onlyTypeNote = '';
                        if (r.status === 422 && r.data && r.data.errors) {
                            this.errors = Object.fromEntries(Object.entries(r.data.errors).map(([key, messages]) => [key, messages[0]]));
                            if (Object.keys(this.errors).some(key => key.startsWith('fields') || key.startsWith('created_') || key === 'tz')) this.panelOpen = true;
                            this.error = Object.values(this.errors)[0];
                        } else if (r.data && r.data.error && r.data.error.message) this.error = r.data.error.message;
                        else this.error = r.status === 429 ? (state.params.q ? t.search.tooMany : t.filters.too_many) : t.loadFailed;
                    }
                } catch (e) { if (token === this.loadToken) { this.error = t.network; this.onlyTypeNote = ''; } } finally { if (token === this.loadToken) this.loading = false; }
            },
            writeAddress(state) {
                this.lastState = state;
                const current = readAddress(window.location.search);
                const wanted = pairs(state.params, state.fields);
                const filter = this.filterId ? [this.filterId] : [];
                if (shape(wanted) !== shape(pairs(current.params, current.fields)) || current.page !== this.page || JSON.stringify(current.filter) !== JSON.stringify(filter)) {
                    const list = [...wanted, ...(this.page > 1 ? [['page', String(this.page)]] : []), ...filter.map(id => ['filter', id]), ...current.unknown];
                    window.history.replaceState(null, '', listUrl + (list.length ? '?' + query(list) : ''));
                }
                dmsNav.tabKeep(lastListKey, window.location.search);
            },
            syncFilterAddress() {
                const current = readAddress(window.location.search);
                const filter = this.filterId ? [this.filterId] : [];
                if (JSON.stringify(current.filter) === JSON.stringify(filter)) return;
                const list = [...pairs(current.params, current.fields), ...(current.page > 1 ? [['page', String(current.page)]] : []), ...filter.map(id => ['filter', id]), ...current.unknown];
                window.history.replaceState(null, '', listUrl + (list.length ? '?' + query(list) : ''));
                if (this.lastState) dmsNav.tabKeep(lastListKey, window.location.search);
            },

            async fetchSaved() {
                try {
                    const r = await dms.request('GET', '/document-filters/' + this.filterId);
                    if (r.ok && r.data && r.data.data) { this.saved = r.data.data; return 'ok'; }
                    if (r.status === 404) { this.filterId = ''; this.filterNote = t.saved.missing; return 'missing'; }
                    this.filterNote = r.status === 429 ? t.search.tooMany : t.saved.load_failed;
                } catch (e) { this.filterNote = t.network; }
                return 'failed';
            },
            takeSaved() {
                const c = this.saved.criteria || {};
                const problems = this.saved.problems || [];
                const held = new Set();
                problems.forEach(problem => {
                    const key = String(problem.key);
                    if (key === 'document_type_id') held.add(key).add('fields');
                    else if (CREATED.includes(key)) CREATED.forEach(name => held.add(name));
                    else if (key === 'q') ['q', 'literal', 'only_type'].forEach(name => held.add(name));
                    else held.add(key);
                });
                const take = (key) => !held.has(key) && c[key] !== undefined && c[key] !== null && String(c[key]) !== '';
                this.filters = empty();
                ['department_id', 'status', 'linked', 'created_by'].forEach(key => { if (take(key)) this.filters[key] = key === 'status' || key === 'linked' ? String(c[key]) : digits(c[key]); });
                this.anchorId = ''; this.anchor = null; this.createdAfter = ''; this.contextDocument = '';
                this.counterpartyId = take('counterparty_id') ? (String(c.counterparty_id) === 'none' ? 'none' : digits(c.counterparty_id)) : ''; this.counterparty = null;
                this.created = take('created_period') ? {mode: String(c.created_period), from: '', to: ''}
                    : (take('created_from') || take('created_to') ? {mode: 'custom', from: take('created_from') ? String(c.created_from) : '', to: take('created_to') ? String(c.created_to) : ''} : {mode: '', from: '', to: ''});
                this.q = take('q') ? String(c.q).trim() : '';
                this.literal = this.q !== '' && take('literal') && String(c.literal) === '1';
                this.onlyType = this.q !== '' && take('only_type') ? digits(c.only_type) : '';
                this.sort = this.q !== '' && SORTS.includes(this.saved.sort) ? this.saved.sort : '';
                const fields = held.has('fields') || !c.fields || typeof c.fields !== 'object' ? {} : c.fields;
                this.pendingFields = Object.fromEntries(Object.entries(fields).filter(([key, ops]) => !held.has('fields.' + key) && ops && typeof ops === 'object').map(([key, ops]) => [key, {...ops}]));
                this.extraFields = {}; this.fieldState = {}; this.fieldDefs = [];
                this.panelOpen = !!(this.created.mode || this.counterpartyId || Object.keys(this.pendingFields).length);
                this.problems = problems.map(problem => ({key: String(problem.key), code: String(problem.code), message: String(problem.message), label: this.problemLabel(String(problem.key), c)}));
                this.showText();
                return {group: take('group_id') ? digits(c.group_id) : '', type: take('document_type_id') ? digits(c.document_type_id) : ''};
            },
            problemLabel(key, criteria) {
                const struck = t.saved.struck;
                if (key.startsWith('fields.')) { const name = key.slice(7); const ops = (criteria.fields || {})[name]; return ops && typeof ops === 'object' ? this.fieldLabel(name, ops) : name; }
                if (key === 'document_type_id') return Object.keys(criteria.fields || {}).length ? struck.type_fields : struck.type;
                if (key === 'counterparty_id' && String(criteria.counterparty_id) === 'none') return t.filters.no_counterparty;
                if (CREATED.includes(key)) return struck.created;
                return struck[STRUCK[key]] || struck.other;
            },
            removeProblem(key) {
                const index = this.problems.findIndex(problem => problem.key === key);
                this.problems = this.problems.filter(problem => problem.key !== key);
                if (!this.problems.length) { this.page = 1; this.load(); }
                const next = Math.min(Math.max(index, 0), this.problems.length - 1);
                this.moveFocus(() => next >= 0 ? document.querySelectorAll('#saved-filter-problems .filter-chip-remove')[next] : document.getElementById('saved-filter-name'));
            },
            canonical(list) {
                const map = {};
                list.forEach(([key, raw]) => {
                    if (NOT_STORED.includes(key) || ['page', 'per_page', 'with', 'tz'].includes(key)) return;
                    const field = key.match(fieldKey);
                    let value = String(raw).trim();
                    if (field) { if (field[2] === 'min' || field[2] === 'max') value = plainNumber(value); }
                    else if (IDS.includes(key)) value = digits(value).replace(/^0+(?=\d)/, '');
                    if (value !== '') map[key] = value;
                });
                if (map.q === undefined) ['literal', 'only_type', 'sort'].forEach(key => { delete map[key]; });
                if (map.literal !== undefined && map.literal !== '1') delete map.literal;
                const single = this.group && map.group_id === String(this.group.id) && this.group.document_types.length === 1 ? String(this.group.document_types[0].id) : '';
                if (single && map.document_type_id === single) delete map.document_type_id;
                return JSON.stringify(Object.keys(map).sort().map(key => [key, map[key]]));
            },
            canSave() {
                return !!this.lastLoaded && !this.loading && !this.error && !this.missing && !this.assistant.proposal && !this.problems.length && Object.keys(storedOf(this.lastLoaded).criteria).length > 0;
            },
            filterUnread() { return this.filterNote !== '' && !this.lastLoaded; },
            literalChanged() { this.onlyType = ''; this.turnTo(1); },
            turnTo(page) { this.page = page; this.load(); },
            counterpartyChip() {
                const list = this.shown();
                return list.counterpartyId === 'none' ? t.filters.no_counterparty : t.counterpartyFilter.replace(':name', () => list.counterparty ? this.partyLabel(list.counterparty) : '…');
            },
            hasTextField() { return this.fieldDefs.some((field) => field.data_type === 'text'); },
            focusOn(id) { this.moveFocus(() => document.getElementById(id)); },
            moveFocus(find) {
                this.$nextTick(() => (document.visibilityState === 'visible' ? requestAnimationFrame : setTimeout)(() => {
                    const active = document.activeElement;
                    const lost = !active || active === document.body || active.disabled === true || active.getClientRects().length === 0;
                    const target = find();
                    if (lost && target) target.focus();
                }));
            },
            changed() { return !!this.saved && !!this.lastLoaded && this.canonical(this.lastLoaded) !== this.canonical(pairsOf(this.saved.criteria, this.saved.sort)); },
            formPending() {
                const built = this.builtFields();
                if (Object.keys(built.errors).length) return true;
                return this.canonical(this.apiPairs(this.state(built.fields))) !== this.canonical(this.lastLoaded || []);
            },
            notStoredNote() {
                const keys = NOT_STORED.filter(key => (this.lastLoaded || []).some(([name]) => name === key));
                if (!keys.length) return '';
                const anchor = this.anchor ? this.anchor.document_type.name + ' – ' + this.anchor.name : '…';
                return t.saved.not_stored.replace(':conditions', () => keys.map(key => key === 'related_to' ? t.saved.not_stored_keys.related_to.replace(':name', () => anchor) : t.saved.not_stored_keys[key]).join(', '));
            },
            onlyTypeMissed(list) {
                const params = Object.fromEntries(list);
                const id = params.only_type;
                if (!params.q || !id || params.literal || params.document_type_id || params.related_to || params.q.includes('"')) return '';
                if (this.search.type_chips.some(chip => (chip.document_types || []).some(type => String(type.id) === String(id)))) return '';
                const type = this.allTypes.find(item => String(item.id) === String(id));
                return type ? t.saved.only_type_missed.replace(':type', () => type.name) : '';
            },
            showFilter() { window.dispatchEvent(new CustomEvent('dms-list-filter', {detail: {filter: this.saved ? this.saved.id : null, group: this.group ? this.group.id : null}})); },
            announce(action, filter) { window.dispatchEvent(new CustomEvent('dms-document-filters', {detail: {action, filter: {id: filter.id, name: filter.name}}})); },
            openSaved(filter) {
                this.saved = filter; this.filterId = String(filter.id); this.problems = []; this.filterNote = ''; this.filterError = '';
                this.onlyTypeNote = this.lastLoaded ? this.onlyTypeMissed(this.lastLoaded) : '';
                this.syncFilterAddress();
                this.showFilter();
            },
            closeFilter() {
                if (!this.saved && !this.filterId && !this.problems.length) return;
                this.saved = null; this.filterId = ''; this.problems = []; this.onlyTypeNote = ''; this.filterError = '';
                this.showFilter();
            },
            openName(mode) {
                if (mode === 'rename' ? !this.saved : !this.canSave()) return;
                this.naming = {mode, name: mode === 'rename' ? this.saved.name : '', error: '', busy: false, pending: mode !== 'rename' && this.formPending(), notStored: mode !== 'rename' ? this.notStoredNote() : ''};
                this.$refs.nameDialog.showModal();
                this.$nextTick(() => { const input = document.getElementById('filter-name'); input.focus(); input.select(); });
            },
            async submitName() {
                const mode = this.naming.mode, saved = this.saved;
                if (!mode || this.naming.busy || (mode === 'rename' && !saved)) return;
                this.naming.busy = true; this.naming.error = ''; this.filterStatus = '';
                try {
                    const r = mode === 'rename'
                        ? await dms.request('PUT', '/document-filters/' + saved.id, {name: this.naming.name})
                        : await dms.request('POST', '/document-filters', {name: this.naming.name, ...storedOf(this.lastLoaded || [])});
                    if (r.ok && r.data && r.data.data) {
                        this.$refs.nameDialog.close();
                        if (mode === 'rename') { if (this.saved && this.saved.id === r.data.data.id) this.saved = {...this.saved, name: r.data.data.name}; }
                        else { this.openSaved(r.data.data); this.moveFocus(() => document.getElementById('saved-filter-name')); }
                        this.filterStatus = (mode === 'rename' ? t.saved.status_renamed : t.saved.status_saved).replace(':name', () => r.data.data.name);
                        this.announce(mode === 'rename' ? 'renamed' : 'created', r.data.data);
                    } else if (r.status === 404 && mode === 'rename') this.naming.error = t.saved.gone;
                    else if (r.status === 422 && r.data && r.data.errors) this.naming.error = (r.data.errors.name || Object.values(r.data.errors)[0] || [t.saveFailed])[0];
                    else this.naming.error = r.status === 429 ? t.search.tooMany : t.saveFailed;
                } catch (e) { this.naming.error = t.network; } finally { this.naming.busy = false; }
            },
            async saveChanges() {
                const saved = this.saved;
                if (!saved || !this.canSave() || this.filterBusy) return;
                this.filterBusy = true; this.filterError = ''; this.filterStatus = '';
                try {
                    const r = await dms.request('PUT', '/document-filters/' + saved.id, storedOf(this.lastLoaded));
                    if (r.ok && r.data && r.data.data) {
                        if (this.saved && this.saved.id === saved.id) this.saved = r.data.data;
                        this.filterStatus = t.saved.status_saved.replace(':name', () => r.data.data.name);
                        this.moveFocus(() => document.getElementById('saved-filter-name'));
                        this.announce('updated', r.data.data);
                    }
                    else if (r.status === 404) this.filterError = t.saved.gone_save_new;
                    else if (r.status === 422 && r.data && r.data.errors) this.filterError = Object.values(r.data.errors).flat()[0];
                    else this.filterError = r.status === 429 ? t.search.tooMany : t.saveFailed;
                } catch (e) { this.filterError = t.network; } finally { this.filterBusy = false; }
            },
            async deleteSaved() {
                const saved = this.saved;
                if (!saved || this.filterBusy) return;
                if (!(await dms.confirm(t.saved.confirm_delete.replace(':name', () => saved.name), 'danger'))) return;
                this.filterBusy = true; this.filterError = ''; this.filterStatus = '';
                try {
                    const r = await dms.request('DELETE', '/document-filters/' + saved.id);
                    if (r.ok || r.status === 404) {
                        const blocked = this.problems.length > 0;
                        this.closeFilter();
                        this.filterStatus = t.saved.status_deleted.replace(':name', () => saved.name);
                        this.moveFocus(() => document.getElementById('documents-title'));
                        this.announce('deleted', saved);
                        if (blocked) { this.page = 1; this.load(); } else this.syncFilterAddress();
                    } else this.filterError = r.status === 429 ? t.search.tooMany : t.loadFailed;
                } catch (e) { this.filterError = t.network; } finally { this.filterBusy = false; }
            },
            manageLabel(key, filter) { return fill(t.saved.manage[key], {name: filter.name}); },
            async readOrder() {
                this.manage.loading = true;
                try {
                    const r = await dms.request('GET', '/document-filters');
                    if (r.ok && r.data && Array.isArray(r.data.data)) {
                        this.manage.items = r.data.data.map(filter => ({id: filter.id, name: filter.name}));
                        this.manage.original = JSON.stringify(this.manage.items.map(filter => filter.id));
                        this.announceOrder('listed', this.manage.items);
                        return true;
                    }
                    this.manage.error = r.status === 429 ? t.search.tooMany : t.loadFailed;
                } catch (e) { this.manage.error = t.network; } finally { this.manage.loading = false; }
                return false;
            },
            async openManage() {
                if (this.manage.loading || this.$refs.manageDialog.open) return;
                this.manage = {items: [], original: '', loading: false, busy: false, error: '', status: ''};
                if (await this.readOrder() && this.manage.items.length < 2) this.manage.error = t.saved.manage.too_few;
                this.$nextTick(() => this.$refs.manageDialog.showModal());
            },
            moveFilter(index, step) {
                const target = index + step;
                if (this.manage.busy || this.manage.loading || target < 0 || target >= this.manage.items.length) return;
                const items = [...this.manage.items];
                const [moved] = items.splice(index, 1);
                items.splice(target, 0, moved);
                this.manage.items = items;
                this.manage.error = '';
                this.manage.status = fill(t.saved.manage.moved, {name: moved.name, position: target + 1, count: items.length});
                queueMicrotask(() => {
                    const row = document.querySelector('#filters-manage-list [data-filter="' + moved.id + '"]');
                    if (!row) return;
                    const same = row.querySelector(step < 0 ? '.manage-up' : '.manage-down');
                    (same && !same.disabled ? same : row.querySelector(step < 0 ? '.manage-down' : '.manage-up')).focus();
                });
            },
            async saveOrder() {
                if (this.manage.loading || this.manage.busy || this.manage.items.length < 2) return;
                const ids = this.manage.items.map(filter => filter.id);
                if (JSON.stringify(ids) === this.manage.original) { this.$refs.manageDialog.close(); return; }
                this.manage.busy = true; this.manage.error = ''; this.manage.status = ''; this.filterStatus = '';
                try {
                    const r = await dms.request('POST', '/document-filters/reorder', {ids});
                    if (r.ok && r.data && Array.isArray(r.data.data)) {
                        this.$refs.manageDialog.close();
                        this.filterStatus = t.saved.manage.saved;
                        this.announceOrder('reordered', r.data.data);
                    } else if (r.status === 422) {
                        this.manage.busy = false;
                        if (await this.readOrder()) this.manage.error = this.manage.items.length < 2 ? t.saved.manage.too_few : t.saved.manage.changed;
                    } else this.manage.error = r.status === 429 ? t.search.tooMany : t.saveFailed;
                } catch (e) { this.manage.error = t.network; } finally { this.manage.busy = false; }
                if (this.$refs.manageDialog.open) this.moveFocus(() => document.getElementById(this.manage.items.length < 2 ? 'filters-manage-cancel' : 'filters-manage-save'));
            },
            announceOrder(action, filters) { window.dispatchEvent(new CustomEvent('dms-document-filters', {detail: {action, filter: null, filters: filters.map(filter => ({id: filter.id, name: filter.name}))}})); },
        };
    }

    dms.register({documentsPage});
</script>
@endpush
