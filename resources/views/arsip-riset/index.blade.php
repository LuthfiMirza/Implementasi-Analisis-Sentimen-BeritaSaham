<x-app-layout>
@php
    $verdicts = [
        'gagal' => ['Gagal', 'turun'],
        'terbatas' => ['Ada keunggulan, belum layak', 'peringatan'],
        'uji_maju' => ['Uji maju berjalan', 'info'],
        'temuan' => ['Temuan', 'netral'],
    ];
    $index = collect($findings)->map(fn ($f) => [
        'verdict' => $f['verdict'],
        'hay' => mb_strtolower($f['title'].' '.$f['tested'].' '.$f['numbers'].' '.$f['lesson'].' '.implode(' ', $f['tags'])),
    ])->values();
@endphp

<div class="space-y-5" x-data="{
    q: '', v: 'all', items: @js($index),
    visible(i) { const it = this.items[i]; return (this.v === 'all' || it.verdict === this.v) && (this.q === '' || it.hay.includes(this.q.toLowerCase().trim())); },
    get shown() { return this.items.filter((_, i) => this.visible(i)).length; },
}">
  <x-ui.section-header kicker="Riset" title="Arsip Temuan Riset" tag="h1"
      subtitle="Ide yang sudah diuji beserta hasilnya, supaya tidak diulang dan tidak ditebak ulang." />

  <x-ui.page-explainer :sources="['research']">
    <p>Setiap entri dicatat tangan dari laporan riset proyek. Vonis "gagal" berarti aturan sudah dikunci lebih dulu, diuji, dan tidak lolos setelah biaya.</p>
    <p>Mengulang ide yang sama di data yang sama hanya mengulang data-mining. Ini bukan saran beli.</p>
  </x-ui.page-explainer>

  <div class="flex flex-wrap items-center gap-2">
    <input type="search" x-model="q" placeholder="Cari ide, angka, atau kata kunci…" aria-label="Cari temuan"
           class="w-full max-w-sm rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-sm md:w-80">
    <button type="button" @click="v = 'all'" class="rounded-lg px-3 py-1.5 text-xs" :class="v === 'all' ? 'bg-sky-500/20 text-sky-300' : 'text-slate-400 hover:text-slate-200'">Semua</button>
    @foreach($verdicts as $key => [$label])
      <button type="button" @click="v = '{{ $key }}'" class="rounded-lg px-3 py-1.5 text-xs" :class="v === '{{ $key }}' ? 'bg-sky-500/20 text-sky-300' : 'text-slate-400 hover:text-slate-200'">{{ $label }}</button>
    @endforeach
    <span class="ml-auto text-xs text-slate-500"><span x-text="shown"></span> dari {{ count($findings) }} temuan</span>
  </div>

  <div class="space-y-3">
    @foreach($findings as $i => $f)
      <x-ui.card padding="p-4" x-show="visible({{ $i }})" data-finding="{{ $f['id'] }}">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <h2 class="text-sm font-semibold text-slate-100">{{ $f['title'] }}</h2>
          <div class="flex items-center gap-2">
            <span class="text-[11px] text-slate-500">{{ \Illuminate\Support\Carbon::parse($f['date'])->format('d/m/Y') }}</span>
            <x-ui.badge :variant="$verdicts[$f['verdict']][1]">{{ $verdicts[$f['verdict']][0] }}</x-ui.badge>
          </div>
        </div>
        <dl class="mt-2 space-y-1.5 text-xs">
          <div><dt class="inline text-slate-500">Diuji: </dt><dd class="inline text-slate-300">{{ $f['tested'] }}</dd></div>
          <div><dt class="inline text-slate-500">Angka kunci: </dt><dd class="inline text-slate-200">{{ $f['numbers'] }}</dd></div>
          <div><dt class="inline text-slate-500">Pelajaran: </dt><dd class="inline text-slate-300">{{ $f['lesson'] }}</dd></div>
        </dl>
        <p class="mt-2 text-[11px] text-slate-500">
          Sumber: @foreach($f['sources'] as $source)<span class="font-mono">{{ $source }}</span>@if(! $loop->last), @endif @endforeach
        </p>
      </x-ui.card>
    @endforeach
    <p x-show="shown === 0" x-cloak class="text-sm text-slate-400">Tidak ada temuan yang cocok.</p>
  </div>
</div>
</x-app-layout>
