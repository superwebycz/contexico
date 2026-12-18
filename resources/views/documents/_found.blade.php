<template x-if="item.matched_in">
    <div class="search-found" :data-found="item.id">
        <span class="hint">{{ __('dms.search.matched_in') }}: <span x-text="matched(item)"></span></span>
        <p class="snippet" x-show="item.snippet && item.snippet.length > 0"><template x-for="(fragment, index) in (item.snippet || [])" :key="index"><span><mark x-show="fragment.match" x-text="fragment.text"></mark><span x-show="!fragment.match" x-text="fragment.text"></span></span></template></p>
    </div>
</template>
