@props(['types' => [], 'date' => null])

@php
    $items = array_intersect_key(\App\Support\DataSource::TYPES, array_flip((array) $types));
@endphp

<div {{ $attributes->merge(['data-ui-component' => 'data-source', 'class' => 'flex flex-wrap items-center gap-1.5 text-[11px] text-slate-400']) }}>
    <span class="text-slate-500">Jenis data:</span>
    @foreach($items as $item)
        <span class="inline-flex items-center gap-1 rounded-md border border-ui-border px-1.5 py-0.5 cursor-help" title="{{ $item['note'] }}">
            <x-dynamic-component :component="'heroicon-o-'.$item['icon']" class="w-3.5 h-3.5" />
            {{ $item['label'] }}
        </span>
    @endforeach
    @if($date)
        <span class="text-slate-500">· per {{ $date }}</span>
    @endif
    <span class="text-slate-600">· tidak ada data real-time</span>
</div>
