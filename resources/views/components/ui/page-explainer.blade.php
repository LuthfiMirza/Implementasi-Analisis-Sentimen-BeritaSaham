@props(['sources' => [], 'date' => null])

<x-ui.card tone="info" padding="p-4" data-ui-component="page-explainer">
    <div class="flex items-start gap-2.5 text-xs text-slate-300 leading-relaxed">
        <x-heroicon-o-information-circle class="w-5 h-5 text-sky-400 shrink-0 mt-0.5" />
        <div class="space-y-1 min-w-0">
            <p class="font-semibold text-slate-100">Apa artinya halaman ini?</p>
            {{ $slot }}
            @if($sources)
                <x-ui.data-source :types="$sources" :date="$date" class="pt-1" />
            @endif
        </div>
    </div>
</x-ui.card>
