@props([
    'title' => '',
    'kicker' => null,
    'subtitle' => null,
    'tag' => 'h2',
    'bordered' => false,
    'titleClass' => null,
])

@php
    $headingTag = in_array($tag, ['h1', 'h2', 'h3', 'h4'], true) ? $tag : 'h2';
    $defaultTitleClass = match ($headingTag) {
        'h1' => 'text-2xl font-bold text-slate-100 mt-0.5',
        'h3' => 'panel-heading',
        default => 'text-sm font-semibold text-slate-200',
    };
    $resolvedTitleClass = $titleClass ?? $defaultTitleClass;
    $wrapperClass = $bordered
        ? 'panel-header'
        : 'flex flex-wrap items-center justify-between gap-3';
@endphp

<div data-ui-component="section-header" {{ $attributes->merge(['class' => $wrapperClass]) }}>
    <div>
        @if($kicker)
            <p class="panel-title">{{ $kicker }}</p>
        @endif

        <{{ $headingTag }} class="{{ $resolvedTitleClass }} @isset($icon) flex items-center gap-1.5 @endisset">
            @isset($icon)
                {{ $icon }}
            @endisset
            <span>{{ $title }}</span>
        </{{ $headingTag }}>

        @if($subtitle)
            <p class="text-sm text-slate-400 mt-1">{{ $subtitle }}</p>
        @endif

        @isset($meta)
            {{ $meta }}
        @endisset
    </div>

    @isset($actions)
        <div class="flex flex-wrap items-center gap-2">
            {{ $actions }}
        </div>
    @endisset
</div>
