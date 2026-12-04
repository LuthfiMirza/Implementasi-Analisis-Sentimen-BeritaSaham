@props([
    'label' => '',
    'value' => null,
    'hint' => null,
    'tone' => 'default',
    'valueClass' => '',
    'align' => 'left',
])

@php
    $resolvedValueColor = match ($tone) {
        'up', 'naik' => 'text-ui-up',
        'down', 'turun' => 'text-ui-down',
        'warn', 'peringatan' => 'text-ui-warn',
        'info' => 'text-ui-info',
        'neutral', 'netral' => 'text-ui-neutral',
        default => 'text-slate-100',
    };
    $alignClass = $align === 'right' ? 'text-right' : 'text-left';
@endphp

<x-ui.card :tone="$tone" data-ui-component="stat" {{ $attributes }}>
    <p class="text-[10px] text-ui-neutral uppercase font-medium tracking-wider mb-1.5 flex items-center gap-1 {{ $align === 'right' ? 'justify-end' : '' }}">
        @isset($icon)
            {{ $icon }}
        @endisset
        <span>{{ $label }}</span>
    </p>

    <div class="flex items-baseline gap-2 {{ $align === 'right' ? 'justify-end' : 'justify-between' }}">
        <p class="text-xl sm:text-2xl font-bold font-mono tabular-nums whitespace-nowrap {{ $alignClass }} {{ $valueClass ?: $resolvedValueColor }}">
            @isset($valueSlot)
                {{ $valueSlot }}
            @else
                {{ $value }}
            @endisset
        </p>

        @isset($badge)
            {{ $badge }}
        @endisset
    </div>

    @if(isset($footer))
        <div class="text-[11px] text-slate-400 mt-1 {{ $alignClass }}">
            {{ $footer }}
        </div>
    @elseif($hint !== null && $hint !== '')
        <p class="text-[11px] text-slate-400 mt-1 {{ $alignClass }}">{{ $hint }}</p>
    @endif
</x-ui.card>
