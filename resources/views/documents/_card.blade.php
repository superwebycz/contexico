<article class="doc-card" :data-accent="item.document_type.color" :data-document="item.id"@if ($selectable ?? false) :class="{selected: batchPicked(item)}"@endif>
@if ($selectable ?? false)
    <label class="doc-card-select"><input type="checkbox" class="batch-pick" :data-document="item.id" :aria-label="batchPickLabel(item)" :checked="batchPicked(item)" :disabled="!batchPickable(item)" @change="batchToggle(item, $event.target)"></label>
@endif
    <a class="doc-thumb" :href="showUrl(item.id)" tabindex="-1" aria-hidden="true">
        <template x-if="hasThumbnail(item)"><img :src="$dms.thumbnailUrl(item.id, item.first_file.id)" alt="" loading="lazy" width="240" height="340" x-on:error="failed[item.id] = true"></template>
        <template x-if="!hasThumbnail(item)"><svg class="icon file-icon" focusable="false"><use :href="$dms.icon($dms.fileIcon(item.first_file ? item.first_file.mime_type : null))"></use></svg></template>
    </a>
    <div class="doc-card-body">
        <a class="doc-card-title" :href="showUrl(item.id)" x-text="item.name"></a>
        <div class="doc-card-chips"><x-type-chip type="item.document_type" /> <x-status-chip status="item.status" label="t.statuses[item.status] || item.status" /></div>
        @include('documents._found')
        <div class="doc-card-meta"><x-department-chip name="item.department.name" /> <span x-text="formatDate(item.created_at)"></span>
            <a class="doc-card-related" x-show="item.related && item.related.length > 0" :href="item.related ? relatedUrl(item.id) : null" :title="t.related" :aria-label="item.related ? t.related + ': ' + $dms.total(item.related) : null"><x-icon name="link" /><span x-text="item.related ? $dms.total(item.related) : ''"></span></a></div>
    </div>
    <div class="doc-card-actions">
        <a class="icon-button" :href="showUrl(item.id)" aria-label="{{ __('dms.documents.open') }}" title="{{ __('dms.documents.open') }}"><x-icon name="open_in_new" /></a>
        <a class="icon-button" x-show="item.first_file" :href="item.first_file ? $dms.api + '/documents/' + item.id + '/files/' + item.first_file.id : null" :download="item.first_file ? item.first_file.name : null" @click.prevent="downloadFirst(item)" aria-label="{{ __('dms.files.download') }}" title="{{ __('dms.files.download') }}"><x-icon name="file_download" /></a>
    </div>
</article>
