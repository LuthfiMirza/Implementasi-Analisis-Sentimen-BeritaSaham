<x-app-layout>
@php
    $code = $stock->code;
    $num = fn ($v, $d = 0) => $v === null ? '—' : number_format((float) $v, $d, ',', '.');
    $money = function ($v) use ($num) {
        if ($v === null) {
            return '—';
        }
        $abs = abs((float) $v);
        [$div, $unit] = $abs >= 1e12 ? [1e12, ' T'] : ($abs >= 1e9 ? [1e9, ' M'] : [1e6, ' jt']);

        return ($v < 0 ? '−' : '').'Rp'.$num($abs / $div, 1).$unit;
    };
    $quote = [
        'stock_code' => $code,
        'last' => $summary['close'] ?? null,
        'open' => $summary['open'] ?? null,
        'high' => $summary['high'] ?? null,
        'low' => $summary['low'] ?? null,
        'volume' => $summary['volume'] ?? null,
        'change_percent' => $summary['change_pct'] ?? null,
        'is_live' => false,
    ];
    $volatile = in_array($code, ['BUMI', 'DEWA'], true);
@endphp

<div class="space-y-4">
  <div class="flex flex-wrap items-center justify-between gap-3">
    <div class="flex items-center gap-3">
      <div>
        <h1 class="text-2xl font-bold text-slate-100">{{ $code }}</h1>
        <p class="text-xs text-slate-400">{{ $stock->company_name }}@if($stock->sector) · {{ $stock->sector }}@endif</p>
      </div>
      <form method="POST" action="{{ $inWatchlist ? route('watchlist.destroy', $stock) : route('watchlist.store') }}">
        @csrf
        @if($inWatchlist)
          @method('DELETE')
        @else
          <input type="hidden" name="stock_id" value="{{ $stock->id }}">
        @endif
        <button type="submit" class="inline-flex items-center gap-1 rounded-lg border border-slate-700 px-2.5 py-1.5 text-xs text-slate-300 hover:bg-slate-800">
          @if($inWatchlist)
            <x-heroicon-s-star class="h-4 w-4 text-amber-400" /> Hapus dari watchlist
          @else
            <x-heroicon-o-star class="h-4 w-4" /> Tambah ke watchlist
          @endif
        </button>
      </form>
    </div>
    <a href="{{ route('rencana-trade.index', array_filter(['ticker' => $code, 'entry' => $summary['close'] ?? null])) }}"
       class="inline-flex items-center gap-2 rounded-xl bg-sky-500 px-4 py-2.5 text-sm font-semibold text-slate-900 hover:bg-sky-400">
      <x-heroicon-o-clipboard-document-list class="h-4 w-4" /> Buat Rencana Trade
    </a>
  </div>

  <div class="grid grid-cols-1 gap-4 xl:grid-cols-[170px_minmax(0,1fr)_250px]">
    {{-- Info kunci: paling atas di HP, kolom kanan di desktop --}}
    <aside class="space-y-3 xl:order-3" data-region="info">
      <x-ui.card padding="p-4">
        <div x-data="priceQuote(@js($quote), @js($summary['change_pct'] ?? null))" x-init="startPolling('/api/stocks/{{ $code }}/quote')">
          <p class="text-2xl font-bold font-mono tabular-nums text-slate-100" x-text="formatNumber(quote.last)">{{ $num($summary['close'] ?? null, 2) }}</p>
          <p class="text-sm font-mono tabular-nums" :class="changePercent() >= 0 ? 'text-green-400' : 'text-rose-400'" x-text="formatPercent(changePercent())"></p>
        </div>
        <p class="mt-1 text-[11px] text-slate-500">Harga di atas tertunda. Angka di bawah dari data harian{{ $summary ? ' '.$summary['date']->format('d/m/Y') : '' }}@if($summary && $summary['date']->isToday() && now('Asia/Jakarta')->format('Hi') < '1615') (hari ini, belum final)@endif.</p>
        @if($summary)
          <dl class="mt-3 space-y-1.5 text-xs">
            <div class="flex justify-between gap-2"><dt class="text-slate-500">Harga harian</dt><dd class="font-mono tabular-nums">{{ $num($summary['close']) }} (<x-ui.price-change :value="$summary['change_pct']" />)</dd></div>
            <div class="flex justify-between gap-2"><dt class="text-slate-500">Buka</dt><dd class="font-mono tabular-nums">{{ $num($summary['open']) }}</dd></div>
            <div class="flex justify-between gap-2"><dt class="text-slate-500">Rentang hari</dt><dd class="font-mono tabular-nums">{{ $num($summary['low']) }} – {{ $num($summary['high']) }}</dd></div>
            <div class="flex justify-between gap-2"><dt class="text-slate-500">Volume</dt><dd class="font-mono tabular-nums">{{ $num($summary['volume']) }}</dd></div>
            <div class="flex justify-between gap-2"><dt class="text-slate-500">Nilai transaksi</dt><dd class="font-mono tabular-nums" title="Perkiraan: harga tutup x volume">{{ $money($summary['value']) }}</dd></div>
            @if($foreign && $foreign->foreign_net_value !== null)
              <div class="flex justify-between gap-2">
                <dt class="text-slate-500">Asing bersih {{ \Illuminate\Support\Carbon::parse($foreign->trade_date)->format('d/m') }}</dt>
                <dd class="font-mono tabular-nums {{ $foreign->foreign_net_value >= 0 ? 'text-green-400' : 'text-rose-400' }}">{{ $money($foreign->foreign_net_value) }}</dd>
              </div>
            @endif
          </dl>
        @else
          <p class="mt-3 text-xs text-slate-400">Belum ada data harga harian.</p>
        @endif
      </x-ui.card>

      <x-ui.card padding="p-4" tone="warn">
        <p class="text-[11px] uppercase tracking-wider text-slate-500">Prediksi model (riset)</p>
        @if($volatile)
          <p class="mt-1 text-sm font-semibold text-amber-300">Jangan dipakai untuk {{ $code }}</p>
          <p class="mt-1 text-[11px] text-slate-400">Model khusus saham ini tidak lolos evaluasi ulang.</p>
        @elseif($prediction)
          <p class="mt-1 text-sm font-semibold text-slate-100">{{ $prediction['label'] }}</p>
          <p class="mt-1 text-[11px] text-slate-400">Data s/d {{ $prediction['date'] }}. Hanya sedikit lebih baik dari tebakan acak, bukan saran beli.</p>
        @else
          <p class="mt-1 text-sm text-slate-400">Model: tanpa data</p>
        @endif
      </x-ui.card>
    </aside>

    {{-- Chart dan tab --}}
    <div class="min-w-0 space-y-4 xl:order-2" data-region="chart">
      <div class="space-y-4"
           x-data="tradeDetailChart({
             ticker: '{{ $code }}',
             isOpen: false,
             stockMode: true,
             chartDataUrl: '{{ route('pola.chart-data', $code) }}',
             quoteUrl: '{{ url('/api/stocks/'.$code.'/quote') }}',
             annotationsUrl: '{{ route('chart-annotations.index') }}',
             trailingUrl: '{{ route('chart-annotations.trailing') }}',
             positionsUrl: '{{ route('chart-annotations.positions') }}',
             csrf: '{{ csrf_token() }}',
             lockedRule: @js(\App\Services\Trading\ChartTrailingStopService::LOCKED_RULE + ['lock_date' => \App\Services\Trading\ChartTrailingStopService::LOCK_DATE]),
             initialPayload: @js($initialChart)
           })">
        @include('charts.partials.chart-workspace', ['ticker' => $code])
      </div>

      <x-ui.card padding="p-4">
        <div x-data="{ tab: 'berita' }">
          <div class="flex flex-wrap gap-1 border-b border-slate-800 pb-2 text-xs" role="tablist">
            @foreach(['berita' => 'Berita & sentimen', 'teknikal' => 'Ringkasan teknikal', 'riwayat' => 'Riwayat trade saya'] as $key => $label)
              <button type="button" role="tab" @click="tab = '{{ $key }}'" :aria-selected="tab === '{{ $key }}'"
                      class="rounded-lg px-3 py-1.5" :class="tab === '{{ $key }}' ? 'bg-sky-500/20 text-sky-300' : 'text-slate-400 hover:text-slate-200'">{{ $label }}</button>
            @endforeach
          </div>

          <div x-show="tab === 'berita'" class="divide-y divide-slate-800">
            @forelse($news as $article)
              @php
                  [$variant, $tone] = match ($article->sentiment_label) {
                      'positive' => ['naik', 'positif'],
                      'negative' => ['turun', 'negatif'],
                      default => ['netral', 'netral'],
                  };
                  $url = (string) ($article->url ?? '');
              @endphp
              <div class="flex items-start justify-between gap-3 py-2">
                <div class="min-w-0">
                  @if(str_starts_with($url, 'http'))
                    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="text-sm text-slate-200 hover:text-sky-300">{{ $article->title }}</a>
                  @else
                    <p class="text-sm text-slate-200">{{ $article->title }}</p>
                  @endif
                  <p class="text-[11px] text-slate-500">{{ $article->published_at?->format('d/m/Y H:i') }}</p>
                </div>
                <x-ui.badge :variant="$variant">{{ $tone }}</x-ui.badge>
              </div>
            @empty
              <x-ui.empty-state compact title="Belum ada berita untuk saham ini." />
            @endforelse
          </div>

          <div x-show="tab === 'teknikal'" x-cloak class="grid grid-cols-2 gap-3 pt-3 text-xs md:grid-cols-5">
            @foreach([
                'RSI 14' => $num($technical['rsi14'], 1),
                'Rata-rata 20 hari' => $num($technical['ma20']),
                'Rata-rata 50 hari' => $num($technical['ma50']),
                'Volume relatif' => $technical['volume_ratio'] === null ? '—' : $num($technical['volume_ratio'], 2).'×',
                'Nilai transaksi 20 hari' => $money($technical['liquidity20']),
            ] as $label => $value)
              <div class="rounded-xl border border-slate-800 p-3">
                <p class="text-slate-500">{{ $label }}</p>
                <p class="mt-1 text-sm font-mono tabular-nums text-slate-100">{{ $value }}</p>
              </div>
            @endforeach
            <p class="col-span-full text-[11px] text-slate-500">Keterangan kondisi saja. Indikator ini belum terbukti memberi untung setelah biaya.</p>
          </div>

          <div x-show="tab === 'riwayat'" x-cloak class="pt-3">
            @if($trades->isEmpty())
              <x-ui.empty-state compact title="Belum ada trade kamu di saham ini." />
            @else
              <x-ui.table dense>
                <x-slot:head>
                  <tr><th class="text-left">Masuk</th><th class="text-left">Jenis</th><th data-numeric>Harga masuk</th><th class="text-left">Status</th><th data-numeric>Hasil</th></tr>
                </x-slot:head>
                @foreach($trades as $trade)
                  <tr>
                    <td><a href="{{ route('trades.show', $trade) }}" class="hover:text-sky-300">{{ $trade->entry_date?->format('d/m/Y') ?? '—' }}</a></td>
                    <td>{{ $trade->is_real ? 'Riil' : 'Paper' }}</td>
                    <td data-numeric>{{ $num($trade->entry_price) }}</td>
                    <td>{{ $trade->status === 'open' ? 'Terbuka' : 'Selesai' }}</td>
                    <td data-numeric><x-ui.price-change :value="$trade->status === 'open' ? null : $trade->pnl_percent" /></td>
                  </tr>
                @endforeach
              </x-ui.table>
              <p class="mt-2 text-[11px] text-slate-500">Hasil trade paper lama bisa menggelembung (bug cara keluar). Lihat laporan untuk angka jujur.</p>
            @endif
          </div>
        </div>
      </x-ui.card>
    </div>

    {{-- Watchlist: kolom kiri di desktop, di bawah pada HP --}}
    <aside class="xl:order-1" data-region="watchlist">
      <x-ui.card padding="p-3">
        <p class="px-1 pb-2 text-[11px] uppercase tracking-wider text-slate-500">Watchlist</p>
        @forelse($watchlist as $row)
          <a href="{{ route('stocks.show', $row['code']) }}"
             class="flex items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-xs hover:bg-slate-800 {{ $row['code'] === $code ? 'bg-slate-800' : '' }}"
             @if($row['code'] === $code) aria-current="page" @endif>
            <span class="font-semibold text-slate-200">{{ $row['code'] }}</span>
            <span class="text-right">
              <span class="block font-mono tabular-nums text-slate-300">{{ $num($row['close']) }}</span>
              <x-ui.price-change :value="$row['change_pct']" />
            </span>
          </a>
        @empty
          <p class="px-1 text-xs text-slate-400">Belum ada saham. Tambahkan lewat tombol bintang.</p>
        @endforelse
      </x-ui.card>
    </aside>
  </div>
</div>

@include('charts.partials.chart-script')
</x-app-layout>
