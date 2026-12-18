@props(['name'])
<span {{ $attributes->merge(['class' => 'chip department-chip']) }}><x-icon name="business" /><span x-text="{{ $name }}" :title="{{ $name }}"></span></span>