@props([
    'variant' => 'netral',
    'size' => 'xs',
    'pill' => true,
])

@php
    $normalized = match (strtolower((string) $variant)) {
        'naik', 'up' => 'naik',
        'turun', 'down' => 'turun',
        'peringatan', 'warn', 'warning' => 'peringatan',
        'paper' => 'paper',
        'info' => 'info',
        default => 'netral',
    };

    $variantClass = match ($normalized) {
        'naik' => 'bg-ui-up/15 text-ui-up border-ui-up/35',
        'turun' => 'bg-ui-down/15 text-ui-down border-ui-down/35',
        'peringatan' => 'bg-ui-warn/15 text-ui-warn border-ui-warn/35',
        'paper' => 'bg-ui-paper/10 text-ui-paper border-ui-paper/30',
        'info' => 'bg-ui-info/15 text-ui-info border-ui-info/35',
        default => 'bg-ui-hover/70 text-ui-neutral border-ui-border',
    };

    $sizeClass = match ($size) {
        'sm' => 'px-2.5 py-0.5 text-[11px]',
        default => 'px-2 py-0.5 text-[10px]',
    };

    $radiusClass = $pill ? 'rounded-full' : 'rounded-md';
@endphp

<span
    data-ui-component="badge"
    data-ui-variant="{{ $normalized }}"
    {{ $attributes->merge([
        'class' => "inline-flex items-center gap-1 font-semibold border {$radiusClass} {$sizeClass} {$variantClass}",
    ]) }}
>{{ $slot }}</span>
