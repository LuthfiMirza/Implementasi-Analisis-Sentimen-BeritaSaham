@props([
    'title' => '',
    'description' => null,
    'compact' => false,
    'card' => false,
])

@php
    $paddingClass = $compact ? 'py-6 px-3 text-center' : 'p-12 text-center';
@endphp

@if($card)
    <x-ui.card :padding="$paddingClass" data-ui-component="empty-state" {{ $attributes }}>
        @isset($icon)
            <div class="flex justify-center mb-4 text-ui-neutral">
                {{ $icon }}
            </div>
        @endisset

        @if($title !== '')
            <h3 class="{{ $compact ? 'text-sm' : 'text-lg' }} font-semibold text-slate-200 {{ $description || isset($action) ? 'mb-2' : '' }}">
                {{ $title }}
            </h3>
        @endif

        @if($description)
            <p class="text-slate-400 {{ $compact ? 'text-xs' : 'text-sm max-w-md mx-auto' }} {{ isset($action) ? 'mb-6' : '' }}">
                {{ $description }}
            </p>
        @endif

        @if(trim((string) $slot) !== '')
            <div class="text-slate-400 text-xs">{{ $slot }}</div>
        @endif

        @isset($action)
            <div class="{{ $description || $title ? 'mt-4' : '' }}">
                {{ $action }}
            </div>
        @endisset
    </x-ui.card>
@else
    <div data-ui-component="empty-state" {{ $attributes->merge(['class' => $paddingClass]) }}>
        @isset($icon)
            <div class="flex justify-center mb-3 text-ui-neutral">
                {{ $icon }}
            </div>
        @endisset

        @if($title !== '')
            <p class="{{ $compact ? 'text-xs text-slate-400' : 'text-base font-semibold text-slate-200' }}">{{ $title }}</p>
        @endif

        @if($description)
            <p class="text-slate-400 text-xs mt-1">{{ $description }}</p>
        @endif

        @if(trim((string) $slot) !== '')
            <div class="text-slate-400 text-xs">{{ $slot }}</div>
        @endif

        @isset($action)
            <div class="mt-3">
                {{ $action }}
            </div>
        @endisset
    </div>
@endif
