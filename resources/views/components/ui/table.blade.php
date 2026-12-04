@props([
    'sticky' => true,
    'maxHeight' => null,
    'dense' => false,
])

@php
    $headRowClass = $sticky
        ? 'sticky top-0 z-10 bg-ui-card'
        : 'bg-ui-card';
    $cellPadClass = $dense ? '[&_td]:py-1.5 [&_th]:py-2' : '[&_td]:py-2.5 [&_th]:py-2.5';
@endphp

<div
    data-ui-component="table"
    {{ $attributes->merge([
        'class' => 'overflow-x-auto slim-scrollbar rounded-xl border border-ui-border bg-ui-base/40'.($maxHeight ? ' '.$maxHeight.' overflow-y-auto' : ''),
    ]) }}
>
    <table class="w-full text-xs whitespace-nowrap border-collapse {{ $cellPadClass }} [&_th]:px-3 [&_td]:px-3">
        @isset($head)
            <thead class="{{ $headRowClass }} text-[11px] uppercase tracking-wider text-ui-neutral border-b border-ui-border [&_th]:font-semibold [&_[data-numeric]]:text-right">
                {{ $head }}
            </thead>
        @endisset

        <tbody class="divide-y divide-ui-border/70 text-slate-200 [&_[data-numeric]]:text-right [&_[data-numeric]]:font-mono [&_[data-numeric]]:tabular-nums">
            {{ $slot }}
        </tbody>

        @isset($foot)
            <tfoot class="border-t border-ui-border bg-ui-card/70 text-slate-300 [&_[data-numeric]]:text-right [&_[data-numeric]]:font-mono [&_[data-numeric]]:tabular-nums">
                {{ $foot }}
            </tfoot>
        @endisset
    </table>
</div>
