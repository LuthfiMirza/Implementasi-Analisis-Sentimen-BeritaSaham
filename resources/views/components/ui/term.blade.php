@props(['k'])

@php
    $entry = \App\Support\Glossary::TERMS[$k] ?? null;
@endphp

@if($entry)
    <span x-data="{ open: false }" class="relative inline" @mouseenter="open = true" @mouseleave="open = false">
        <button type="button" @click="open = !open" @keydown.escape="open = false" title="{{ $entry['text'] }}"
            class="underline decoration-dotted decoration-slate-500 underline-offset-2 cursor-help">{{ $slot->isEmpty() ? $entry['term'] : $slot }}</button>
        <span x-show="open" x-cloak role="tooltip"
            class="absolute z-30 left-0 top-full mt-1 w-64 rounded-lg border border-ui-border bg-slate-900 p-2.5 text-[11px] font-normal normal-case leading-relaxed text-slate-300 shadow-xl">
            <strong class="block text-slate-100">{{ $entry['term'] }}</strong>{{ $entry['text'] }}
        </span>
    </span>
@else
    {{ $slot }}
@endif
