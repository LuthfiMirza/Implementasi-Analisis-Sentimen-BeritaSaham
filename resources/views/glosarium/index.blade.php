<x-app-layout>
    <div class="space-y-5 max-w-4xl mx-auto">
        <x-ui.section-header kicker="Bantuan" title="Glosarium" tag="h1"
            subtitle="Arti istilah yang dipakai di aplikasi ini, dalam bahasa sehari-hari.">
            <x-slot:icon>
                <x-heroicon-o-academic-cap class="w-6 h-6 text-sky-400 shrink-0" />
            </x-slot:icon>
        </x-ui.section-header>

        <x-ui.card padding="p-4">
            <h2 class="text-sm font-semibold text-slate-100 mb-1">Jenis data</h2>
            <p class="text-xs text-slate-500 mb-3">Setiap halaman menyebut jenis data yang dipakainya. Tidak ada yang real-time.</p>
            <dl class="space-y-2.5 text-xs">
                @foreach($sources as $s)
                    <div class="flex items-start gap-2">
                        <x-dynamic-component :component="'heroicon-o-'.$s['icon']" class="w-4 h-4 text-slate-400 shrink-0 mt-0.5" />
                        <div><dt class="font-semibold text-slate-200">{{ $s['label'] }}</dt><dd class="text-slate-400">{{ $s['note'] }}</dd></div>
                    </div>
                @endforeach
            </dl>
        </x-ui.card>

        <x-ui.card padding="p-4">
            <h2 class="text-sm font-semibold text-slate-100 mb-3">Istilah</h2>
            <dl class="divide-y divide-ui-border/60 text-xs">
                @foreach($terms as $key => $t)
                    <div id="{{ $key }}" class="py-2.5 scroll-mt-20">
                        <dt class="font-semibold text-slate-200">{{ $t['term'] }}</dt>
                        <dd class="text-slate-400 mt-0.5">{{ $t['text'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-ui.card>
    </div>
</x-app-layout>
