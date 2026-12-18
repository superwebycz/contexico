@php
    $uploadForm = ($wrapper ?? 'form') === 'form';
    $uploadInput = $uploadForm ? 'upload-files' : 'document-files';
    $uploadAccept = implode(',', array_map(static fn (string $extension): string => '.'.$extension, $uploadLimits['extensions']));
@endphp
@if ($uploadForm)
<form class="upload" x-show="upEditable()" x-cloak @submit.prevent="upStart()">
@else
<div class="upload" x-show="upEditable() || up.items.length > 0" x-cloak>
@endif
    <div class="upload-box" id="upload-box" x-ref="upBox" x-show="upEditable()" :data-drag="upDrag()" @click="upBrowse()" @dragstart.document="upDragStart($event)" @dragend.document="upDragEnd()" @dragenter.window="upDragEnter($event)" @dragover.window="upDragOver($event)" @dragleave.window="upDragLeave()" @drop.window="upDrop($event)" @paste.document="upPaste($event)" @beforeunload.window="upLeave($event)">
        <x-icon name="file_upload" />
        <span class="upload-box-text">{{ __('dms.files.drop_here') }}</span>
        <button type="button" class="secondary" id="upload-choose">{{ __('dms.files.choose') }}</button>
    </div>
    <input id="{{ $uploadInput }}" type="file" multiple accept="{{ $uploadAccept }}" class="visually-hidden" tabindex="-1" aria-hidden="true" x-ref="upInput" @change="upPick($event)">
    <p class="hint" x-show="upEditable()">{{ __('dms.files.limits', $limits) }}</p>
    <p class="upload-notice" id="upload-notice" aria-live="polite" x-text="up.notice"></p>
    <ul class="upload-list" id="upload-list" aria-label="{{ __('dms.files.queue') }}" x-show="up.items.length > 0" x-cloak>
        <template x-for="item in up.items" :key="item.key">
            <li class="upload-item" :data-state="item.state">
                <svg class="icon upload-item-icon" aria-hidden="true" focusable="false"><use :href="$dms.icon(upIcon(item))"></use></svg>
                <span class="upload-item-text">
                    <span class="upload-item-name" :id="'upload-item-' + item.key" x-text="item.name"></span>
                    <span class="upload-item-meta"><span x-text="upSize(item.size)"></span> · <span class="upload-item-state" x-text="upState(item)"></span></span>
                </span>
                <span class="upload-item-actions">
                    <button type="button" class="small secondary upload-retry" x-show="item.state === 'error'" :aria-describedby="'upload-item-' + item.key" @click="upRetry(item)"><x-icon name="refresh" />{{ __('dms.files.retry') }}</button>
                    <button type="button" class="icon-button upload-remove" x-show="upRemovable(item)" aria-label="{{ __('dms.files.remove_from_list') }}" title="{{ __('dms.files.remove_from_list') }}" :aria-describedby="'upload-item-' + item.key" @click="upRemove(item)"><x-icon name="close" /></button>
                </span>
                <progress x-show="item.state === 'uploading'" max="100" value="0" :value="item.percent" aria-label="{{ __('dms.files.progress') }}"></progress>
                <template x-if="(item.state === 'error' || item.state === 'rejected') && upInline()"><div class="field-error" x-text="upFailure(item)"></div></template>
            </li>
        </template>
    </ul>
    <span class="visually-hidden" id="upload-live" aria-live="polite" x-text="up.announce"></span>
@if ($uploadForm)
    <button type="submit" :disabled="up.busy" x-text="up.busy ? ut.uploading : ut.upload"></button>
</form>
@else
</div>
@endif
