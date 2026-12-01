<x-app-layout>
@php
  $ticker = $stock->code;
@endphp

<div class="space-y-5"
     x-data="tradeDetailChart({
       ticker: '{{ $ticker }}',
       isOpen: false,
       stockMode: true,
       chartDataUrl: '{{ route('pola.chart-data', $ticker) }}',
       quoteUrl: '{{ url('/api/stocks/' . $ticker . '/quote') }}',
       annotationsUrl: '{{ route('chart-annotations.index') }}',
       trailingUrl: '{{ route('chart-annotations.trailing') }}',
       positionsUrl: '{{ route('chart-annotations.positions') }}',
       csrf: '{{ csrf_token() }}',
       lockedRule: @js(\App\Services\Trading\ChartTrailingStopService::LOCKED_RULE + ['lock_date' => \App\Services\Trading\ChartTrailingStopService::LOCK_DATE]),
       initialPayload: @js($initialChart)
     })">

  {{-- ── HEADER: saham, pindah saham, ringkasan saringan ── --}}
  <div class="flex flex-wrap items-center justify-between gap-3">
    <div class="flex flex-wrap items-center gap-3">
      <a href="{{ route('pola.index') }}" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-slate-700 text-slate-300 hover:bg-slate-800 text-xs">
        <x-heroicon-o-arrow-left class="w-3.5 h-3.5" /> Lab Pola
      </a>
      <div>
        <h1 class="text-xl font-bold text-slate-100">{{ $ticker }}</h1>
        <p class="text-xs text-slate-400">{{ $stock->company_name }}</p>
      </div>
    </div>
    <div class="flex flex-wrap items-center gap-2 text-xs">
      @if($prev)
        <a href="{{ route('pola.show', $prev) }}" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-700 text-slate-300 hover:bg-slate-800">
          <x-heroicon-o-chevron-left class="w-3.5 h-3.5" /> {{ $prev }}
        </a>
      @endif
      @if($next)
        <a href="{{ route('pola.show', $next) }}" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-700 text-slate-300 hover:bg-slate-800">
          {{ $next }} <x-heroicon-o-chevron-right class="w-3.5 h-3.5" />
        </a>
      @endif
      <form method="GET" onsubmit="event.preventDefault(); const v=this.code.value.trim().toUpperCase(); if(v) location.href='{{ url('/pola') }}/'+encodeURIComponent(v);">
        <input name="code" list="polaStocks" placeholder="buka saham lain…" autocomplete="off"
               class="rounded-lg border border-slate-700 px-2.5 py-1.5 text-xs" style="width:160px;background:#0b1120;color:#e2e8f0">
      </form>
      <datalist id="polaStocks">
        @foreach($stocks as $s)<option value="{{ $s->code }}">{{ $s->company_name }}</option>@endforeach
      </datalist>
    </div>
  </div>

  @if($screen)
    <div class="flex flex-wrap gap-2 text-[11px]">
      @php
        $chips = [
          ['Nilai transaksi', 'Rp'.number_format($screen['nilai_m'], 0, ',', '.').' M/hari'],
          ['Naik-turun harian', number_format($screen['range_harian'], 1, ',', '.').'%'],
          ['Ayunan ≥8% (60 hari)', $screen['ayunan'].'×'],
          ['Koreksi → memantul ≥8%', $screen['pantul'].' dari '.$screen['dip']],
          ['60 hari', ($screen['chg60'] >= 0 ? '+' : '').number_format($screen['chg60'], 1, ',', '.').'%'],
          ['Posisi di rentang 60 hari', $screen['posisi'].'%'],
          ['Data 5 menit', $screen['data5m'] ? 'ada' : 'tidak ada'],
        ];
      @endphp
      @foreach($chips as [$k, $v])
        <span class="px-2 py-1 rounded-lg border border-slate-800 bg-slate-900/60"><span class="text-slate-500">{{ $k }}</span> <span class="text-slate-200 font-mono">{{ $v }}</span></span>
      @endforeach
      @unless($screen['lolos'])
        <span class="px-2 py-1 rounded-lg border border-amber-500/40 text-amber-300">tidak lolos syarat daftar utama</span>
      @endunless
    </div>
  @endif

  @include('charts.partials.chart-workspace')
</div>

@include('charts.partials.chart-script')
</x-app-layout>
