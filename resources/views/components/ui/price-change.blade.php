@props([
    'value' => null,
    'decimals' => 2,
    'trimZeros' => false,
    'prefix' => '',
    'suffix' => '%',
    'signed' => true,
    'placeholder' => '—',
])

@php
    $numericValue = is_numeric($value) ? (float) $value : null;
    $direction = \App\Support\IndonesianNumber::direction($numericValue, (int) $decimals);
    $colorClass = match ($direction) {
        'up' => 'text-ui-up',
        'down' => 'text-ui-down',
        default => 'text-ui-neutral',
    };

    if ($numericValue === null) {
        $formatted = $placeholder;
    } elseif ($signed) {
        $formatted = \App\Support\IndonesianNumber::signedChange(
            $numericValue,
            (int) $decimals,
            (bool) $trimZeros,
            (string) $prefix,
            (string) $suffix,
            (string) $placeholder
        );
    } else {
        $formatted = $prefix.\App\Support\IndonesianNumber::format(
            $numericValue,
            (int) $decimals,
            (bool) $trimZeros,
            (string) $placeholder
        ).$suffix;
    }
@endphp

<span
    data-ui-component="price-change"
    data-direction="{{ $direction }}"
    {{ $attributes->merge([
        'class' => "inline-block font-mono tabular-nums text-right {$colorClass}",
    ]) }}
>{{ $formatted }}</span>