@props([
    'padding' => 'p-4',
    'tone' => 'default',
])

@php
    $toneClass = match ($tone) {
        'up', 'naik' => 'border-ui-up/25 bg-ui-up/[0.03]',
        'down', 'turun' => 'border-ui-down/25 bg-ui-down/[0.03]',
        'warn', 'peringatan' => 'border-ui-warn/30 bg-ui-warn/[0.03]',
        'paper' => 'border-ui-paper/30 bg-ui-paper/[0.04]',
        'info' => 'border-ui-info/30 bg-ui-info/[0.04]',
        default => 'border-ui-border',
    };
@endphp

<div {{ $attributes->merge([
    'data-ui-component' => 'card',
    'class' => "glass-card rounded-2xl border {$toneClass} {$padding}",
]) }}>
    {{ $slot }}
</div>
