<div class="form-panel" id="document-counterparty" x-data="documentCounterparty(doc.id)" x-show="shown()" x-cloak tabindex="-1">
    <h3 class="section-title"><x-icon name="corporate_fare" />{{ __('dms.document_counterparty.title') }}</h3>
    <div class="error" role="alert" x-show="error" x-text="error" x-cloak></div>
    <p class="counterparty-chips" id="document-counterparty-chips" x-show="active() && parties.length > 0">
        <template x-for="party in parties" :key="party.id">
            <span class="counterparty-party" :data-counterparty="party.id">
                <template x-if="party.visible"><a class="chip related-chip counterparty-chip" :href="partyUrl(party.id)" :title="label(party)"><x-icon name="corporate_fare" /><span x-text="label(party)"></span></a></template>
                <template x-if="!party.visible"><span class="chip counterparty-chip" :title="label(party)"><x-icon name="corporate_fare" /><span x-text="label(party)"></span></span></template>
                <span class="chip review-chip name-proposed" x-show="party.name_proposed" :title="t.proposedHint"><x-icon name="help" /><span>{{ __('dms.counterparties.proposed') }}</span></span>
            </span>
        </template>
    </p>
    <p class="hint" id="document-counterparty-source" x-show="state === 'auto' || state === 'manual'" x-text="sourceLine()"></p>
    <p class="hint" id="document-counterparty-none" x-show="state === 'none'">{{ __('dms.document_counterparty.none') }}</p>
    <p class="hint" id="document-counterparty-pending" x-show="state === 'pending'">{{ __('dms.document_counterparty.pending') }}</p>
    <div class="row-actions" x-show="canChange && active() && !editing">
        <button type="button" class="small secondary" id="document-counterparty-change" :disabled="busy" @click="openEditor()"><x-icon name="edit" />{{ __('dms.document_counterparty.change') }}</button>
        <button type="button" class="small secondary" id="document-counterparty-restore" x-show="state === 'manual'" :disabled="busy" @click="restore()"><x-icon name="refresh" />{{ __('dms.document_counterparty.restore') }}</button>
    </div>
    <form class="counterparty-editor" id="document-counterparty-editor" x-show="editing" x-cloak @submit.prevent="save()">
        <ul class="counterparty-chosen" id="document-counterparty-chosen" :aria-label="t.title" x-show="chosen.length > 0">
            <template x-for="party in chosen" :key="party.id">
                <li :data-chosen="party.id">
                    <span class="chip counterparty-chip" :title="label(party)"><x-icon name="corporate_fare" /><span x-text="label(party)"></span></span>
                    <button type="button" class="small secondary counterparty-unchoose" :disabled="busy" :aria-label="$dms.fill(t.remove, 'name', label(party))" :title="$dms.fill(t.remove, 'name', label(party))" @click="unchoose(party)"><x-icon name="close" /></button>
                </li>
            </template>
        </ul>
        <label for="document-counterparty-query">{{ __('dms.document_counterparty.search') }}</label>
        <input type="text" id="document-counterparty-query" role="combobox" aria-autocomplete="list" aria-controls="document-counterparty-options" :aria-expanded="open ? 'true' : 'false'" :aria-activedescendant="open && cursor >= 0 ? optionId(cursor) : null" aria-describedby="document-counterparty-max" maxlength="100" autocomplete="off" spellcheck="false" x-model="query"
            @input.debounce.300ms="lookup()" @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)" @keydown.enter.prevent="pickCursor()" @keydown.escape.prevent.stop="escape()" @blur="open = false">
        <ul class="combobox-options" id="document-counterparty-options" role="listbox" :aria-label="t.search" x-show="open" x-cloak>
            <template x-for="(hit, index) in hits" :key="hit.id">
                <li role="option" :id="optionId(index)" :data-hit="hit.id" :aria-selected="index === cursor ? 'true' : 'false'" :class="{active: index === cursor}" @mousedown.prevent @mousemove="cursor = index" @click="pick(hit)">
                    <span class="related-name" x-text="label(hit)"></span>
                    <span class="hint" x-text="identifiersText(hit.identifiers)"></span>
                </li>
            </template>
        </ul>
        <p class="hint" id="document-counterparty-max" aria-live="polite" :class="{warning: full()}" x-text="t.max"></p>
        <p class="hint" id="document-counterparty-none-found" aria-live="polite" x-show="searched && hits.length === 0" x-cloak>{{ __('dms.counterparties.none_found') }}</p>
        <div class="field-error" role="alert" id="document-counterparty-error" x-show="editError" x-text="editError" x-cloak></div>
        <div class="row-actions">
            <button type="submit" class="small" id="document-counterparty-save" :disabled="busy || chosen.length === 0"><x-icon name="check" />{{ __('dms.document_counterparty.save') }}</button>
            <button type="button" class="small secondary" id="document-counterparty-cancel" :disabled="busy" @click="closeEditor()"><x-icon name="close" />{{ __('dms.document_counterparty.cancel') }}</button>
        </div>
    </form>
</div>
