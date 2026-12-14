<x-app-layout>
<div class="space-y-6">

  {{-- ── HEADER ── --}}
  <x-ui.section-header
    kicker="Portfolio Tracker"
    title="Trade Journal"
    subtitle="Rekam jejak sinyal DSS vs hasil aktual pasar"
    tag="h1"
  >
    <x-slot:actions>
      <a href="{{ route('trades.radar') }}"
         class="inline-flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl border border-cyan-500/40
                bg-cyan-500/10 hover:bg-cyan-500/20 text-cyan-300 font-semibold text-sm transition shadow-sm"
         title="Buka Signal Radar Real-time">
        <x-heroicon-o-signal class="w-4 h-4 text-cyan-400" />
        Signal Radar
      </a>
      <a href="{{ route('trades.live') }}"
         class="inline-flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl border border-slate-700
                bg-slate-800 hover:bg-slate-700 text-slate-300 font-semibold text-sm transition"
         title="Live Trailing Stop Monitor">
        <x-heroicon-o-bolt class="w-4 h-4 text-amber-400" />
        Live Monitor
      </a>
      <button onclick="document.getElementById('addTradeModal').classList.remove('hidden')"
              class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl
                     bg-sky-500 hover:bg-sky-400 text-slate-900 font-semibold text-sm transition">
        <x-heroicon-o-plus class="w-4 h-4" />
        Catat Trade Baru
      </button>
    </x-slot:actions>
  </x-ui.section-header>

  @php
    $hasHonest = $honestCardSummary['has_honest'];
    $honestPnl = $honestCardSummary['total_pnl_net'] ?? null;
    $number = \App\Support\IndonesianNumber::class;
  @endphp
  <section class="space-y-2" aria-label="Ringkasan forward paper GABUNGAN">
    @if($hasHonest)
      <p class="text-xs text-slate-400 tabular-nums">
        forward paper, jujur, setelah biaya {{ $number::format($honestCardSummary['fee_pct'], 2, true) }}%,
        n = {{ $number::format($honestCardSummary['n_restated'], 0) }}
      </p>
    @endif
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
      <x-ui.stat label="Total PnL (GABUNGAN)" :tone="$number::direction($honestPnl, 0)" align="right">
        <x-slot:icon><x-heroicon-o-banknotes class="w-3 h-3" /></x-slot:icon>
        <x-slot:valueSlot>
          @if($hasHonest)
            {{ $number::signedChange($honestPnl, 0, prefix: 'Rp', suffix: '') }}
          @else
            <span class="text-sm whitespace-normal">belum ada hitungan jujur</span>
          @endif
        </x-slot:valueSlot>
        @if($hasHonest)
          <x-slot:footer>
            <span class="tabular-nums">hitungan lama (menggelembung): {{ $number::signedChange($honestCardSummary['old_total_pnl'], 0, prefix: 'Rp', suffix: '') }}</span>
          </x-slot:footer>
        @endif
      </x-ui.stat>

      <x-ui.stat label="Win Rate" align="right">
        <x-slot:icon><x-heroicon-o-check-badge class="w-3 h-3" /></x-slot:icon>
        <x-slot:valueSlot>
          @if($hasHonest)
            {{ $number::format($honestCardSummary['win_rate'], 1, true) }}%
          @else
            <span class="text-sm whitespace-normal">belum ada hitungan jujur</span>
          @endif
        </x-slot:valueSlot>
        @if($hasHonest)
          <x-slot:footer>
            <p class="tabular-nums">
              <span class="text-ui-up">{{ $number::format($honestCardSummary['win'], 0) }}W</span>
              <span class="text-slate-600">·</span>
              <span class="text-ui-down">{{ $number::format($honestCardSummary['loss'], 0) }}L</span>
            </p>
            <p class="tabular-nums">hitungan lama (menggelembung): {{ $number::format($honestCardSummary['old_win_rate'], 1, true) }}%</p>
          </x-slot:footer>
        @endif
      </x-ui.stat>

      <x-ui.stat label="Episode Independen" tone="info" align="right">
        <x-slot:icon><x-heroicon-o-chart-bar class="w-3 h-3" /></x-slot:icon>
        <x-slot:valueSlot>
          @if($hasHonest)
            {{ $number::format($honestCardSummary['episode_count'], 0) }}
          @else
            <span class="text-sm whitespace-normal">belum ada hitungan jujur</span>
          @endif
        </x-slot:valueSlot>
        @if($hasHonest)
          <x-slot:footer>
            <p class="tabular-nums">WR episode {{ $number::format($honestCardSummary['episode_win_rate'], 1, true) }}%</p>
            <p class="tabular-nums">hitungan lama (menggelembung): WR episode {{ $number::format($oldEpisodeWinRate, 1, true) }}%</p>
          </x-slot:footer>
        @endif
      </x-ui.stat>
    </div>
    <p class="text-xs text-slate-400 tabular-nums">
      SIMULASI backtest tidak dihitung: {{ $number::format($simulatedCount, 0) }} ·
      Forward paper belum punya hitungan jujur: {{ $number::format($unrestatedCount, 0) }}
    </p>
  </section>

  {{-- Fase DP: transaksi RIIL (is_real) dipisah dari angka paper/backtest di atas. --}}
  @php
    $realPnlClass = $realSummary['pnl'] > 0 ? 'text-ui-up' : ($realSummary['pnl'] < 0 ? 'text-ui-down' : 'text-ui-neutral');
  @endphp
  <x-ui.card tone="info" class="flex flex-wrap items-center justify-between gap-3">
    <div>
      <p class="text-[10px] text-ui-info/80 uppercase font-medium mb-1.5 flex items-center gap-1">
        <x-heroicon-o-shield-check class="w-3 h-3" /> Transaksi Riil (dieksekusi di broker)
      </p>
      <p class="text-xl sm:text-2xl font-bold font-mono tabular-nums whitespace-nowrap {{ $realPnlClass }}">
        {{ $realSummary['pnl'] >= 0 ? '+' : '' }}Rp{{ number_format($realSummary['pnl'], 0, ',', '.') }}
      </p>
    </div>
    <div class="text-[11px] text-slate-400 text-right tabular-nums">
      <p>{{ $realSummary['closed'] }} closed • {{ $realSummary['open'] }} open</p>
      <p>
        WR {{ $realSummary['win_rate'] }}% ·
        <span class="text-ui-up">{{ $realSummary['win'] }}W</span>
        <span class="text-ui-down">{{ $realSummary['loss'] }}L</span>
      </p>
      <p class="text-slate-500 mt-0.5">Angka di atas = paper/sinyal, bukan uang riil</p>
    </div>
  </x-ui.card>

  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
    <a href="{{ route('trades.radar') }}"
       class="flex items-center justify-center gap-2 py-3 rounded-xl border border-cyan-500/30
              bg-cyan-500/10 text-cyan-400 hover:bg-cyan-500/20 text-sm font-semibold transition">
      <x-heroicon-o-signal class="w-4 h-4" /> Buka Signal Radar (Live TINS & Sinyal) →
    </a>
    <a href="{{ route('trades.laporan') }}"
       class="flex items-center justify-center gap-1.5 py-3 rounded-xl border border-sky-500/30
              bg-sky-500/10 text-sky-400 hover:bg-sky-500/20 text-sm font-semibold transition">
      <x-heroicon-o-document-chart-bar class="w-4 h-4" /> Lihat Laporan Lengkap →
    </a>
  </div>

  {{-- ── POSITION SIZING (Fase DD) ── --}}
  {{-- Modal trading + risk% per trade, dipakai kalkulator "lot disarankan" di modal Catat Trade
       Baru. Disimpan di system_settings (global, app ini single-trader) -- diletakkan di halaman
       operasional (bukan Admin) supaya gampang diubah kapan saja modal berubah. --}}
  <x-ui.card x-data="{ editing: {{ $sizing['capital'] === null ? 'true' : 'false' }} }">
    <x-ui.section-header
      title="Position Sizing"
      tag="h2"
      titleClass="text-[10px] text-slate-500 uppercase font-medium"
      class="mb-2"
    >
      <x-slot:icon><x-heroicon-o-scale class="w-3 h-3" /></x-slot:icon>
      <x-slot:actions>
        <button type="button" @click="editing = !editing" class="text-[11px] text-sky-400 hover:text-sky-300" x-text="editing ? 'Batal' : 'Ubah'"></button>
      </x-slot:actions>
    </x-ui.section-header>

    <div x-show="!editing" x-cloak class="flex items-center gap-4 text-sm">
      @if($sizing['capital'] !== null)
        <span class="text-slate-300">Modal: <span class="font-mono tabular-nums font-semibold text-slate-100">Rp{{ number_format($sizing['capital'], 0, ',', '.') }}</span></span>
        <span class="text-slate-600">•</span>
        <span class="text-slate-300">Risk/trade: <span class="font-mono tabular-nums font-semibold text-slate-100">{{ $sizing['risk_pct'] }}%</span></span>
        <span class="text-slate-500 text-[11px] tabular-nums">(= Rp{{ number_format($sizing['capital'] * $sizing['risk_pct'] / 100, 0, ',', '.') }} maks rugi/trade)</span>
      @else
        <span class="text-amber-400 text-[13px]">Belum diatur -- kalkulator "lot disarankan" belum bisa dipakai. Klik "Ubah" utk isi modal Anda.</span>
      @endif
    </div>

    <form x-show="editing" x-cloak method="POST" action="{{ route('trades.position-sizing') }}" class="flex flex-wrap items-end gap-3 mt-1">
      @csrf
      <div>
        <label class="block text-[11px] text-slate-500 mb-1">Modal Trading (Rp)</label>
        <input type="number" name="capital" step="1" min="0" required
               value="{{ old('capital', $sizing['capital']) }}" placeholder="mis. 30000000"
               class="w-40 bg-slate-800 border border-slate-700 rounded-lg px-3 py-1.5 text-sm text-slate-200 font-mono focus:border-sky-500 focus:outline-none">
      </div>
      <div>
        <label class="block text-[11px] text-slate-500 mb-1">Risk per Trade (%)</label>
        <input type="number" name="risk_pct" step="0.1" min="0.1" max="100" required
               value="{{ old('risk_pct', $sizing['risk_pct']) }}"
               class="w-24 bg-slate-800 border border-slate-700 rounded-lg px-3 py-1.5 text-sm text-slate-200 font-mono focus:border-sky-500 focus:outline-none">
      </div>
      <p class="text-[10px] text-slate-500 mb-2">Standar risk management: 1-2% per trade.</p>
      <button type="submit" class="px-4 py-1.5 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-900 text-sm font-semibold transition">Simpan</button>
    </form>
  </x-ui.card>

  {{-- ── TOTAL EXPOSURE WARNING (Fase DE) ── --}}
  {{-- Deteksi konsentrasi modal di posisi terbuka -- total exposure vs capital, plus breakdown
       per-sektor & per-ticker. Validasi nyata yg memicu fitur ini: pernah ada 3 dari 4 posisi
       terbuka semuanya DSSA (sektor Energy) = 75% total exposure -- kalau sektor itu kena
       sentimen negatif, ketiganya nyungsep bareng tanpa user sadar konsentrasinya sebesar itu. --}}
  @if($open->count() > 0)
  @php
    $exposureCardTone = match ($exposure['total_status']) { 'danger' => 'down', 'warning' => 'warn', default => 'default' };
  @endphp
  <x-ui.card :tone="$exposureCardTone">
    <x-ui.section-header
      title="Total Exposure"
      tag="h2"
      titleClass="text-[10px] text-slate-500 uppercase font-medium"
      class="mb-2"
    >
      <x-slot:icon><x-heroicon-o-chart-pie class="w-3 h-3" /></x-slot:icon>
      <x-slot:actions>
        @if($exposure['total_status'] === 'danger')
          <x-ui.badge variant="turun">
            <x-heroicon-o-exclamation-triangle class="w-3 h-3" /> OVER-EXPOSED
          </x-ui.badge>
        @elseif($exposure['total_status'] === 'warning')
          <x-ui.badge variant="peringatan">
            <span class="w-1.5 h-1.5 rounded-full bg-ui-warn"></span> WASPADA
          </x-ui.badge>
        @endif
      </x-slot:actions>
    </x-ui.section-header>

    <div class="flex items-baseline gap-3 mb-3">
      <p class="text-xl font-bold font-mono tabular-nums
        {{ $exposure['total_status'] === 'danger' ? 'text-ui-down' : ($exposure['total_status'] === 'warning' ? 'text-ui-warn' : 'text-slate-100') }}">
        Rp{{ number_format($exposure['total_value'], 0, ',', '.') }}
      </p>
      @if($exposure['total_pct'] !== null)
        <p class="text-sm text-slate-500 tabular-nums">= {{ $exposure['total_pct'] }}% dari modal Rp{{ number_format($sizing['capital'], 0, ',', '.') }}</p>
      @else
        <p class="text-[11px] text-amber-400">(isi Modal Trading di atas utk lihat % dari capital)</p>
      @endif
    </div>

    @if(!empty($exposure['by_sector']))
    <div class="space-y-2">
      <p class="text-[10px] text-slate-500 uppercase font-medium">Porsi per Sektor (dari total posisi; warna menurut porsi dari modal)</p>
      @foreach($exposure['by_sector'] as $s)
        <div>
          <div class="flex justify-between text-[11px] mb-0.5">
            <span class="text-slate-300">{{ $s['label'] }} <span class="text-slate-500">({{ implode(', ', $s['tickers']) }})</span></span>
            <span class="font-mono tabular-nums {{ $s['status'] === 'danger' ? 'text-ui-down' : ($s['status'] === 'warning' ? 'text-ui-warn' : 'text-slate-400') }}">{{ $s['pct_of_exposure'] }}%</span>
          </div>
          <div class="h-1.5 rounded-full bg-slate-800 overflow-hidden">
            <div class="h-full rounded-full transition-all
              {{ $s['status'] === 'danger' ? 'bg-ui-down' : ($s['status'] === 'warning' ? 'bg-ui-warn' : 'bg-sky-500') }}"
              style="width: {{ min(100, $s['pct_of_exposure']) }}%"></div>
          </div>
        </div>
      @endforeach
    </div>
    @endif
  </x-ui.card>
  @endif

  {{-- ── UJI MAJU B-S8 (paper) ── --}}
  @include('trades.partials.forward-stop-test')

  {{-- ── OPEN POSITIONS ── --}}
  @if($open->count() > 0)
  <div>
    <x-ui.section-header
      :title="'Posisi Terbuka ('.$open->count().')'"
      tag="h2"
      titleClass="text-sm font-semibold text-slate-300 uppercase tracking-wider"
      class="mb-3"
    >
      <x-slot:icon><span class="w-2 h-2 rounded-full bg-ui-info"></span></x-slot:icon>
    </x-ui.section-header>
    <div class="space-y-3">
      @foreach($open as $trade)
      {{-- Bentuk blok, BUKAN shorthand @php(...) -- shorthand di sini akan tertelan oleh
           pre-pass storePhpBlocks() Blade yang mencari "@php(.*?)@endphp" di SELURUH file:
           tanpa @endphp sendiri, ia mencomot sampai ke @endphp blok $resultConfig di bawah
           dan meratakan semua @if/@else di antaranya jadi teks mentah (500 Undefined
           variable). Diverifikasi reproduksinya minimal sebelum diperbaiki -- lihat plan.md. --}}
      @php
        $lv = $live[$trade->id] ?? null;
        $strategyConfig = match($trade->strategy_label) {
          'gabungan'              => ['bg-sky-500/10 text-sky-400 border-sky-500/30', 'GABUNGAN'],
          'momentum'              => ['bg-amber-500/10 text-amber-400 border-amber-500/30', 'MOMENTUM'],
          'ai_tp30'               => ['bg-purple-500/10 text-purple-400 border-purple-500/30', 'AI TP30'],
          'legacy_stock_only'     => ['bg-slate-700/40 text-slate-400 border-slate-600/60', 'LAMA: STOCK-ONLY'],
          'legacy_ab_ac'          => ['bg-slate-700/40 text-slate-400 border-slate-600/60', 'LAMA: AB/AC'],
          'manual_discretionary'  => ['bg-slate-700/40 text-slate-300 border-slate-600/60', 'MANUAL'],
          'bottom_rebound'        => ['bg-emerald-500/10 text-emerald-400 border-emerald-500/30', 'BOTTOM-REBOUND'],
          'bottom_to_top'         => ['bg-indigo-500/10 text-indigo-400 border-indigo-500/30', 'BOTTOM-TO-TOP'],
          'bsjp'                  => ['bg-emerald-500/10 text-emerald-400 border-emerald-500/30', 'BSJP MOMENTUM'],
          'basket_r6'             => ['bg-teal-500/10 text-teal-300 border-teal-500/30', 'KERANJANG R6 (PAPER)'],
          'basket_r6a'            => ['bg-teal-500/10 text-teal-300 border-teal-500/30', 'KERANJANG R6+REM (PAPER)'],
          'pola_jenuh_jual'       => ['bg-violet-500/10 text-violet-300 border-violet-500/30', 'POLA JENUH JUAL (PAPER)'],
          'pola_hijau_kuat'       => ['bg-lime-500/10 text-lime-300 border-lime-500/30', 'POLA HIJAU KUAT (PAPER)'],
          'tanda_manual_maju'     => ['bg-fuchsia-500/10 text-fuchsia-300 border-fuchsia-500/30', 'TANDA MANUAL MAJU (PAPER)'],
          default                 => ['bg-slate-800 text-slate-500 border-slate-700', '—'],
        };
        $tradePositionData = sprintf(
          'tradePosition(%s, %d, %s, %s, %s)',
          (float) $trade->entry_price,
          (int) $trade->lot_size,
          $lv['last'] ?? 'null',
          ($lv['is_live'] ?? false) ? 'true' : 'false',
          ($lv['fetched_at'] ?? null) ? "'".$lv['fetched_at']."'" : 'null'
        );
        $tradePollInit = "startPolling('/api/stocks/{$trade->stock->code}/quote')";
      @endphp
      {{-- x-data di kartu ini bikin harga & P&L update sendiri (polling /api/stocks/{code}/quote,
           komponen tradePosition di resources/js/app.js) TANPA perlu refresh halaman -- nilai PHP
           di bawah cuma dipakai sebagai state AWAL sebelum polling pertama selesai. --}}
      <x-ui.card tone="info" x-data="{{ $tradePositionData }}" x-init="{{ $tradePollInit }}">
        <div class="flex items-start justify-between gap-4">

          {{-- Stock + Signal info --}}
          <div class="flex items-center gap-3">
            {{-- Fase CQ: logo asli emiten dari CDN publik TradingView (lihat
                 SyncStockLogosCommand) -- fallback ke inisial kode kalau logo_url kosong ATAU
                 gambarnya gagal dimuat (onerror), jangan sampai kartu kosong. --}}
            <div class="w-10 h-10 rounded-xl bg-sky-500/10 border border-sky-500/20
                        flex items-center justify-center font-bold text-sky-400 text-sm shrink-0 overflow-hidden">
              @if($trade->stock->logo_url)
                <img src="{{ $trade->stock->logo_url }}" alt="{{ $trade->stock->code }}"
                     class="w-full h-full object-contain p-1.5"
                     onerror="this.style.display='none'; this.nextElementSibling.classList.remove('hidden');">
                <span class="hidden">{{ $trade->stock->code }}</span>
              @else
                {{ $trade->stock->code }}
              @endif
            </div>
            <div>
              <div class="flex items-center gap-2">
                <a href="{{ route('trades.show', $trade) }}"
                   class="font-semibold text-slate-100 hover:text-sky-400 transition underline-offset-2 hover:underline"
                   title="Buka Interactive Strategy Chart {{ $trade->stock->code }}">
                  {{ $trade->stock->code }}
                </a>
                <span class="px-1.5 py-0.5 rounded text-[9px] font-medium border {{ $strategyConfig[0] }}">
                  {{ $strategyConfig[1] }}
                </span>
                @if($trade->is_real)
                  <x-ui.badge variant="info" :pill="false" class="px-1.5 py-0.5 text-[9px] font-bold">RIIL</x-ui.badge>
                @else
                  <x-ui.badge variant="paper" :pill="false" class="px-1.5 py-0.5 text-[9px] font-medium">PAPER</x-ui.badge>
                @endif
              </div>
              <p class="text-[11px] text-slate-400">
                {{-- Fase DM bug fix: dulu label ini pakai created_at (asumsi lama: SELALU sama
                     dengan tanggal+jam entry, karena job harian "pasti" jalan tepat 15:18 WIB
                     di entry_date yang sama -- asumsi ini TERBUKTI SALAH begitu job sempat
                     kelewat, mis. Mac tidur pas jam segitu). Sekarang pakai entry_date -- tanggal
                     TRADING sinyal ini berlaku, bukan kapan baris DB-nya dibuat. entry_date cuma
                     tanggal (selalu 00:00:00) jadi tidak ada jam palsu yang ditampilkan -- beda
                     dari jam "harga HH:MM WIB" di footer kartu, itu jam quote LIVE saat ini. --}}
                {{ $trade->stock->company_name }} • Masuk {{ $trade->entry_date->format('d M Y') }}
                @if($trade->created_at->timezone('Asia/Jakarta')->format('Y-m-d') !== $trade->entry_date->format('Y-m-d'))
                  {{-- Transparan kalau sinyal ini "telat" tersinkron (job harian sempat kelewat)
                       -- daripada diam-diam menyembunyikan gap-nya, dijelaskan eksplisit supaya
                       harga entry yang ditampilkan (closing entry_date, BUKAN harga hari ini)
                       tidak disalahartikan sebagai harga live saat baris ini muncul. --}}
                  <span class="text-slate-600" title="Job deteksi sinyal harian sempat tidak jalan tepat waktu -- sinyal ini baru tersinkron ke Trade Journal belakangan, harga entry di atas tetap harga closing {{ $trade->entry_date->format('d M Y') }}, bukan harga saat tersinkron.">
                    (tersinkron {{ $trade->created_at->timezone('Asia/Jakarta')->format('d M') }})
                  </span>
                @endif
              </p>
            </div>
          </div>

          {{-- P&L berjalan (reaktif) + badge kualitas sinyal --}}
          <div class="flex items-center gap-3">
            <div class="text-right" x-show="hasPrice">
              <p class="font-mono font-bold text-base leading-tight"
                 :class="pnl >= 0 ? 'text-green-400' : 'text-rose-400'">
                <span x-text="pnl >= 0 ? '+' : '−'"></span>Rp<span
                  x-text="Math.abs(pnl).toLocaleString('id-ID')"></span>
              </p>
              <p class="text-[11px] font-medium" :class="pnl >= 0 ? 'text-green-400/80' : 'text-rose-400/80'">
                <span x-text="pnl >= 0 ? '▲' : '▼'"></span>
                <span x-text="Math.abs(pnlPercent).toLocaleString('id-ID', {minimumFractionDigits:2, maximumFractionDigits:2})"></span>%
                <span class="text-slate-500">berjalan</span>
              </p>
            </div>
            <div class="text-right" x-show="!hasPrice" x-cloak>
              <p class="text-[11px] text-amber-400/90">Harga live tidak tersedia</p>
              <p class="text-[10px] text-slate-500">P&amp;L belum bisa dihitung</p>
            </div>
            @php
              $snap = is_array($trade->indicators_snapshot) ? $trade->indicators_snapshot : [];
            @endphp
            <div class="flex flex-col items-end gap-1">
              <x-ui.badge>GRADE {{ strtoupper($trade->signal_quality ?? 'N/A') }}</x-ui.badge>
              <span class="max-w-24 text-right text-[10px] text-slate-400">skor lama, bukan bukti untung</span>
              @if(!empty($snap['vol_ratio_ma20']) || !empty($snap['rsi_14']))
                <span class="text-[10px] text-slate-500 font-mono">
                  @if(!empty($snap['rsi_14'])) RSI: {{ round($snap['rsi_14']) }} @endif
                  @if(!empty($snap['vol_ratio_ma20'])) · Vol: {{ $snap['vol_ratio_ma20'] }}x @endif
                </span>
              @endif
            </div>
          </div>
        </div>

        {{-- Price levels --}}
        <div class="grid grid-cols-2 md:grid-cols-6 gap-3 mt-4">
          <div class="bg-slate-900/60 rounded-xl p-3">
            <p class="text-[10px] text-slate-500 mb-1">Entry</p>
            <p class="font-mono font-bold text-sky-400">
              {{ number_format($trade->entry_price, 0, ',', '.') }}
            </p>
          </div>
          <div class="rounded-xl p-3 border"
               :class="hasPrice ? (pnl >= 0 ? 'bg-green-500/5 border-green-500/20' : 'bg-rose-500/5 border-rose-500/20')
                                  : 'bg-slate-900/60 border-slate-700/40'">
            <p class="text-[10px] mb-1" :class="hasPrice ? (pnl >= 0 ? 'text-green-400' : 'text-rose-400') : 'text-slate-500'">
              Harga Kini
            </p>
            <p class="font-mono font-bold" :class="hasPrice ? (pnl >= 0 ? 'text-green-400' : 'text-rose-400') : 'text-slate-500'"
               x-text="hasPrice ? Math.round(last).toLocaleString('id-ID') : '—'"></p>
            <p class="text-[10px] text-slate-600" x-text="hasPrice ? (isLive ? 'live' : 'snapshot') : 'tidak tersedia'"></p>
          </div>
          @php $mark = $markLevels[$trade->id] ?? null; @endphp
          <div class="bg-rose-500/5 rounded-xl p-3 border border-rose-500/20">
            <p class="text-[10px] text-rose-400 mb-1">{{ $mark ? ($mark['exit'] ? 'Titik Jual Tercapai' : 'Level Jual') : 'Stop Loss' }}</p>
            <p class="font-mono font-bold text-rose-400">
              {{ number_format($mark ? ($mark['exit']['price'] ?? $mark['stop']) : $trade->stop_loss, 0, ',', '.') }}
            </p>
            @if($mark)
              <p class="text-[10px] text-slate-600">{{ $mark['exit'] ? substr($mark['exit']['time'], 0, 16) : 'puncak '.number_format($mark['peak'], 0, ',', '.').' · trailing '.str_replace('.', ',', (string) $mark['trail_pct']).'%' }}</p>
            @endif
          </div>
          <div class="bg-green-500/5 rounded-xl p-3 border border-green-500/20">
            <p class="text-[10px] text-green-400 mb-1">{{ $mark ? 'Target' : 'Target 1 (2R)' }}</p>
            <p class="font-mono font-bold text-green-400">
              {{ $mark ? '—' : number_format($trade->target_1, 0, ',', '.') }}
            </p>
            @if($mark)
              <p class="text-[10px] text-slate-600">tanpa target</p>
            @endif
          </div>
          @if($trade->target_2)
          <div class="bg-emerald-500/5 rounded-xl p-3 border border-emerald-500/20">
            <p class="text-[10px] text-emerald-400 mb-1">Target 2 (3R)</p>
            <p class="font-mono font-bold text-emerald-400">
              {{ number_format($trade->target_2, 0, ',', '.') }}
            </p>
          </div>
          @endif
          <div class="bg-slate-900/60 rounded-xl p-3">
            <p class="text-[10px] text-slate-500 mb-1">Lot</p>
            <p class="font-mono font-bold text-slate-200">
              {{ number_format($trade->lot_size / 100) }} Lot
            </p>
            <p class="text-[10px] text-slate-600">{{ number_format($trade->lot_size) }} lbr</p>
          </div>
        </div>

        {{-- DSS info + Actions --}}
        <div class="flex items-center justify-between mt-3 pt-3 border-t border-slate-800">
          <div class="flex items-center gap-3 text-[11px] text-slate-400">
            {{-- dss_score/rr_ratio null pada trade dari sinyal otomatis (Fase BM) -- dulu
                 tampil "DSS: /100" dan "R:R Plan: 1:" yang terbaca seperti UI rusak. --}}
            <span>DSS:
              <span class="text-slate-200 font-medium">
                {{ $trade->dss_score !== null ? $trade->dss_score.'/100' : '—' }}
              </span>
            </span>
            <span>Prediksi:
              <span class="{{ $trade->dss_prediction === 'up' ? 'text-green-400' : 'text-slate-400' }} font-medium">
                {{ $trade->dss_prediction === 'up' ? '▲ UP' : ($trade->dss_prediction === 'down' ? '▼ DOWN' : '→ FLAT') }}
              </span>
            </span>
            <span>R:R Plan: {{ $trade->rr_ratio !== null ? '1:'.$trade->rr_ratio : '—' }}</span>
            <span class="text-slate-600" x-show="fetchedAt" x-cloak>• harga <span x-text="formatTime(fetchedAt)"></span></span>
          </div>
          <div class="flex gap-2">
            <a href="{{ route('trades.show', $trade) }}"
               class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-sky-500/15 border border-sky-500/40
                      text-sky-300 text-xs hover:bg-sky-500/25 transition font-semibold">
              <x-heroicon-o-presentation-chart-line class="w-3.5 h-3.5" /> Lihat Chart
            </a>
            <button onclick="openCloseModal({{ $trade->id }}, '{{ $trade->stock->code }}', {{ $trade->entry_price }})"
                    class="px-3 py-1.5 rounded-lg bg-green-500/10 border border-green-500/30
                           text-green-400 text-xs hover:bg-green-500/20 transition font-medium">
              ✓ Tutup Trade
            </button>
            <form action="{{ route('trades.toggle-real', $trade) }}" method="POST">
              @csrf @method('PATCH')
              <button class="px-3 py-1.5 rounded-lg border text-xs transition
                             {{ $trade->is_real
                                ? 'bg-slate-800 border-slate-700 text-slate-400 hover:text-slate-200'
                                : 'bg-emerald-500/10 border-emerald-500/30 text-emerald-400 hover:bg-emerald-500/20' }}"
                      title="{{ $trade->is_real ? 'Batalkan tanda transaksi riil' : 'Tandai sudah dieksekusi di broker' }}">
                {{ $trade->is_real ? 'Jadikan Paper' : 'Tandai Riil' }}
              </button>
            </form>
            <form action="{{ route('trades.destroy', $trade) }}" method="POST"
                  onsubmit="return confirm('Hapus trade ini?')">
              @csrf @method('DELETE')
              <button class="px-3 py-1.5 rounded-lg bg-slate-800 border border-slate-700
                             text-slate-400 text-xs hover:bg-rose-500/10 hover:border-rose-500/30
                             hover:text-rose-400 transition">
                Hapus
              </button>
            </form>
          </div>
        </div>
      </x-ui.card>
      @endforeach
    </div>
  </div>
  @endif

  {{-- ── EMPTY STATE (no trades at all) ── --}}
  @if($trades->isEmpty())
  <x-ui.empty-state
    :card="true"
    title="Belum Ada Trade Tercatat"
    description="Mulai catat trade dari halaman Analytics saat sistem mendeteksi sinyal valid, atau klik tombol di bawah untuk input manual."
  >
    <x-slot:icon>
      <x-heroicon-o-chart-bar-square class="w-12 h-12 text-slate-700" />
    </x-slot:icon>
    <x-slot:action>
      <button onclick="document.getElementById('addTradeModal').classList.remove('hidden')"
              class="px-6 py-2.5 rounded-xl bg-sky-500 hover:bg-sky-400
                     text-slate-900 font-semibold text-sm transition">
        + Catat Trade Pertama
      </button>
    </x-slot:action>
  </x-ui.empty-state>
  @endif

</div>

{{-- ══════════════════════════════════════════
     ADD TRADE MODAL
══════════════════════════════════════════ --}}
<div id="addTradeModal"
     class="{{ request()->hasAny(['stock_id','entry_price']) ? '' : 'hidden' }}
            fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm">
  <div class="w-full max-w-2xl bg-slate-900 border border-slate-700 rounded-2xl shadow-2xl
              max-h-[90vh] overflow-y-auto">

    <div class="flex items-center justify-between px-6 py-4 border-b border-slate-800">
      <div>
        <h2 class="font-bold text-slate-100 flex items-center gap-1.5">
          <x-heroicon-o-pencil-square class="w-4 h-4" /> Catat Trade Baru
        </h2>
        <p class="text-xs text-slate-500 mt-0.5">{{ request('dari') === 'rencana' ? 'Diisi dari Rencana Trade. Cocokkan harga dan lot dengan yang benar-benar terbeli.' : 'Data pre-filled dari sinyal DSS' }}</p>
      </div>
      <button onclick="document.getElementById('addTradeModal').classList.add('hidden')"
              class="text-slate-500 hover:text-slate-300 transition text-xl leading-none">✕</button>
    </div>

    <form action="{{ route('trades.store') }}" method="POST" class="p-6 space-y-4">
      @csrf

      {{-- Saham + Tanggal --}}
      <div class="grid grid-cols-2 gap-4">
        <div>
          <label class="block text-xs text-slate-400 font-medium mb-1.5">Saham</label>
          <select name="stock_id" id="tradeStockSelect" required onchange="updateExposureWarning()"
                  class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                         text-sm text-slate-200 focus:border-sky-500 focus:outline-none">
            @foreach($stocks as $s)
              <option value="{{ $s->id }}" data-sector="{{ $s->sector ?? 'Lainnya' }}" data-code="{{ $s->code }}"
                {{ request('stock_id') == $s->id ? 'selected' : '' }}>
                {{ $s->code }} — {{ $s->company_name }}
              </option>
            @endforeach
          </select>
        </div>
        <div>
          <label class="block text-xs text-slate-400 font-medium mb-1.5">Entry Date</label>
          <input type="date" name="entry_date" required
                 value="{{ request('entry_date', now()->format('Y-m-d')) }}"
                 class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                        text-sm text-slate-200 focus:border-sky-500 focus:outline-none">
        </div>
      </div>

      {{-- Entry + Stop --}}
      <div class="grid grid-cols-2 gap-4">
        <div>
          <label class="block text-xs text-slate-400 font-medium mb-1.5">
            Entry Price
            @if(request('entry_zone_low'))
              <span class="text-sky-400 ml-1">(zone: {{ request('entry_zone_low') }}–{{ request('entry_zone_high') }})</span>
            @endif
          </label>
          <input type="number" name="entry_price" required step="1" id="tradeEntryPriceInput"
                 value="{{ request('entry_price') }}" oninput="updateSuggestedLot(); updateExposureWarning();"
                 class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                        text-sm text-slate-200 focus:border-sky-500 focus:outline-none font-mono">
        </div>
        <div>
          <label class="block text-xs text-rose-400 font-medium mb-1.5">Stop Loss</label>
          <input type="number" name="stop_loss" required step="1" id="tradeStopLossInput"
                 value="{{ request('stop_loss') }}" oninput="updateSuggestedLot()"
                 class="w-full bg-slate-800 border border-rose-500/30 rounded-xl px-3 py-2.5
                        text-sm text-rose-300 focus:border-rose-500 focus:outline-none font-mono">
        </div>
      </div>

      {{-- Fase DD: Lot Disarankan -- muncul begitu Entry+SL keisi, dihitung dari Modal Trading &
           Risk% yg diatur di kartu Position Sizing atas halaman. Cuma tampil kalau sizing sudah
           diatur (capital != null) -- tanpa itu tidak ada dasar hitung, jangan tampilkan angka
           yg salah asumsi. --}}
      @if($sizing['capital'] !== null)
      <div id="suggestedLotBox" class="hidden rounded-xl border border-sky-500/30 bg-sky-500/[0.06] px-4 py-3">
        <div class="flex items-center justify-between flex-wrap gap-2">
          <div>
            <p class="text-[11px] text-sky-400 font-medium flex items-center gap-1">
              <x-heroicon-o-light-bulb class="w-3 h-3" /> Lot Disarankan (risk {{ $sizing['risk_pct'] }}% dari Rp{{ number_format($sizing['capital'], 0, ',', '.') }})
            </p>
            <p class="text-sm font-mono text-slate-100 mt-0.5" id="suggestedLotText">—</p>
          </div>
          <button type="button" onclick="applySuggestedLot()"
                  class="px-3 py-1.5 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-900 text-xs font-semibold transition">
            Pakai Ini
          </button>
        </div>
      </div>
      @endif

      {{-- Fase DE: Warning hipotetis exposure -- "kalau posisi ini ditambahkan, exposure total/
           sektor jadi berapa%". Cuma soft-warning, TIDAK memblokir submit -- keputusan tetap di
           user, sistem cuma kasih tahu. --}}
      <div id="exposureWarningBox" class="hidden rounded-xl border px-4 py-3">
        <p class="text-[11px] font-medium" id="exposureWarningTitle"></p>
        <p class="text-sm font-mono mt-0.5" id="exposureWarningText"></p>
      </div>

      {{-- Target 1 + Target 2 --}}
      <div class="grid grid-cols-2 gap-4">
        <div>
          <label class="block text-xs text-green-400 font-medium mb-1.5">Target 1 (2R)</label>
          <input type="number" name="target_1" required step="1"
                 value="{{ request('target_1') }}"
                 class="w-full bg-slate-800 border border-green-500/30 rounded-xl px-3 py-2.5
                        text-sm text-green-300 focus:border-green-500 focus:outline-none font-mono">
        </div>
        <div>
          <label class="block text-xs text-emerald-400 font-medium mb-1.5">
            Target 2 (3R) <span class="text-slate-500">(opsional)</span>
          </label>
          <input type="number" name="target_2" step="1"
                 value="{{ request('target_2') }}"
                 class="w-full bg-slate-800 border border-emerald-500/30 rounded-xl px-3 py-2.5
                        text-sm text-emerald-300 focus:border-emerald-500 focus:outline-none font-mono">
        </div>
      </div>

      {{-- Lot + R:R --}}
      <div class="grid grid-cols-2 gap-4">
        <div>
          <label class="block text-xs text-slate-400 font-medium mb-1.5">Jumlah Lot</label>
          <input type="number" name="lot" required min="1" id="tradeLotInput"
                 value="{{ request('lot') }}" oninput="updateLotHelper(); updateExposureWarning();"
                 placeholder="mis. 500"
                 class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                        text-sm text-slate-200 focus:border-sky-500 focus:outline-none font-mono">
          <p class="text-[11px] text-slate-500 mt-1" id="tradeLotHelper">
            = {{ number_format((int) request('lot', 0) * 100) }} lembar
          </p>
        </div>
        <div>
          <label class="block text-xs text-slate-400 font-medium mb-1.5">R:R Ratio</label>
          <input type="number" name="rr_ratio" step="0.1"
                 value="{{ request('rr_ratio') }}"
                 class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                        text-sm text-slate-200 focus:border-sky-500 focus:outline-none font-mono">
        </div>
      </div>

      {{-- DSS Data (hidden, pre-filled) --}}
      <input type="hidden" name="signal_quality"  value="{{ request('signal_quality') }}">
      <input type="hidden" name="dss_score"       value="{{ request('dss_score') }}">
      <input type="hidden" name="dss_prediction"  value="{{ request('dss_prediction') }}">
      <input type="hidden" name="dss_confidence"  value="{{ request('dss_confidence') }}">
      <input type="hidden" name="entry_zone_low"  value="{{ request('entry_zone_low') }}">
      <input type="hidden" name="entry_zone_high" value="{{ request('entry_zone_high') }}">

      {{-- DSS Summary (read-only display) --}}
      @if(request('dss_score'))
      <div class="bg-slate-800/50 border border-slate-700 rounded-xl p-3">
        <p class="text-xs text-slate-500 uppercase font-medium mb-2">DSS Signal Context</p>
        <div class="flex gap-4 text-sm">
          <span class="text-slate-400">Score:
            <span class="font-bold text-slate-200">{{ request('dss_score') }}/100</span>
          </span>
          <span class="text-slate-400">Prediksi:
            <span class="font-bold text-green-400">▲ {{ strtoupper(request('dss_prediction')) }}</span>
          </span>
          <span class="text-slate-400">Confidence:
            <span class="font-bold text-sky-400">
              {{ round(request('dss_confidence') * 100) }}%
            </span>
          </span>
          <span class="text-slate-400">Kualitas:
            <span class="font-bold text-amber-400">
              {{ strtoupper(request('signal_quality')) }}
            </span>
          </span>
        </div>
      </div>
      @endif

      {{-- Notes --}}
      <div>
        <label class="block text-xs text-slate-400 font-medium mb-1.5">
          Catatan <span class="text-slate-600">(opsional)</span>
        </label>
        <textarea name="notes" rows="2" placeholder="Alasan entry, kondisi market, dll..."
                  class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                         text-sm text-slate-200 focus:border-sky-500 focus:outline-none
                         resize-none">{{ request('notes') }}</textarea>
      </div>

      {{-- Fase DP: pisahkan transaksi riil dari paper trading --}}
      <label class="flex items-start gap-2.5 p-3 rounded-xl border border-emerald-500/25 bg-emerald-500/5 cursor-pointer">
        <input type="checkbox" name="is_real" value="1" checked
               class="mt-0.5 rounded border-slate-600 bg-slate-800 text-emerald-500 focus:ring-emerald-500">
        <span class="text-xs text-slate-300">
          Transaksi riil (sudah dieksekusi di broker)
          <span class="block text-[11px] text-slate-500">Hapus centang kalau ini cuma paper trading / latihan.</span>
        </span>
      </label>

      {{-- Actions --}}
      <div class="flex gap-3 pt-2">
        <button type="submit"
                class="flex-1 py-2.5 rounded-xl bg-sky-500 hover:bg-sky-400
                       text-slate-900 font-bold text-sm transition flex items-center justify-center gap-1.5">
          <x-heroicon-o-check class="w-4 h-4" /> Simpan Trade
        </button>
        <button type="button"
                onclick="document.getElementById('addTradeModal').classList.add('hidden')"
                class="px-6 py-2.5 rounded-xl border border-slate-700 bg-slate-800
                       text-slate-400 hover:bg-slate-700 text-sm transition">
          Batal
        </button>
      </div>
    </form>
  </div>
</div>

{{-- ══════════════════════════════════════════
     CLOSE TRADE MODAL
══════════════════════════════════════════ --}}
<div id="closeTradeModal"
     class="hidden fixed inset-0 z-50 flex items-center justify-center p-4
            bg-slate-950/80 backdrop-blur-sm">
  <div class="w-full max-w-md bg-slate-900 border border-slate-700 rounded-2xl shadow-2xl">

    <div class="flex items-center justify-between px-6 py-4 border-b border-slate-800">
      <div>
        <h2 class="font-bold text-slate-100">Tutup Trade</h2>
        <p class="text-xs text-slate-500 mt-0.5" id="closeTradeSubtitle">—</p>
      </div>
      <button onclick="document.getElementById('closeTradeModal').classList.add('hidden')"
              class="text-slate-500 hover:text-slate-300 transition text-xl">✕</button>
    </div>

    <form id="closeTradeForm" method="POST" class="p-6 space-y-4">
      @csrf

      <div>
        <label class="block text-xs text-slate-400 font-medium mb-1.5">Exit Price</label>
        <input type="number" name="exit_price" required step="1" id="closeExitPrice"
               class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                      text-sm text-slate-200 focus:border-sky-500 focus:outline-none font-mono"
               placeholder="Harga keluar aktual">
      </div>

      {{-- Fase DO: dulu tanggal/jam tutup SELALU "sekarang" (waktu submit form) -- tidak ada
           cara mencatat retroaktif kalau posisi sebenarnya sudah keluar beberapa hari lalu
           (mis. lewat trailing stop yang baru ketahuan belakangan). Default tetap "sekarang"
           (paling umum: nutup saat itu juga), tapi sekarang bisa diubah. --}}
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs text-slate-400 font-medium mb-1.5">Tanggal Keluar</label>
          <input type="date" name="exit_date" required id="closeExitDate"
                 class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                        text-sm text-slate-200 focus:border-sky-500 focus:outline-none">
        </div>
        <div>
          <label class="block text-xs text-slate-400 font-medium mb-1.5">Jam Keluar</label>
          <input type="time" name="exit_time" required id="closeExitTime"
                 class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                        text-sm text-slate-200 focus:border-sky-500 focus:outline-none font-mono">
        </div>
      </div>

      <div>
        <label class="block text-xs text-slate-400 font-medium mb-1.5">Hasil Trade</label>
        <select name="result" required
                class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                       text-sm text-slate-200 focus:border-sky-500 focus:outline-none">
          {{-- <option> tidak bisa memuat ikon SVG (element HTML lain di dalamnya diabaikan
               browser) -- teks polos saja, konsisten dgn elemen native form lain. --}}
          <option value="hit_target_1">Hit Target 1 (2R)</option>
          <option value="hit_target_2">Hit Target 2 (3R)</option>
          <option value="stop_loss">Stop Loss Triggered</option>
          <option value="trailing_stop_1pct">Trailing Stop (1% dari puncak)</option>
          <option value="trailing_stop_1_5pct">Trailing Stop (1.5% dari puncak)</option>
          <option value="trailing_stop">Trailing Stop (2% dari puncak)</option>
          <option value="time_target">Target Waktu (10 hari bursa)</option>
          <option value="manual_close">Manual Close (diskresi)</option>
        </select>
      </div>

      <div>
        <label class="block text-xs text-slate-400 font-medium mb-1.5">
          Catatan <span class="text-slate-600">(opsional)</span>
        </label>
        <textarea name="notes" rows="2"
                  placeholder="Kenapa close di harga ini?"
                  class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2.5
                         text-sm text-slate-200 focus:border-sky-500 focus:outline-none resize-none">
        </textarea>
      </div>

      <div class="flex gap-3 pt-1">
        <button type="submit"
                class="flex-1 py-2.5 rounded-xl bg-green-500 hover:bg-green-400
                       text-slate-900 font-bold text-sm transition">
          ✓ Tutup & Hitung PnL
        </button>
        <button type="button"
                onclick="document.getElementById('closeTradeModal').classList.add('hidden')"
                class="px-6 py-2.5 rounded-xl border border-slate-700 text-slate-400
                       hover:bg-slate-800 text-sm transition">
          Batal
        </button>
      </div>
    </form>
  </div>
</div>

@push('scripts')
<script>
function updateLotHelper() {
    const input = document.getElementById('tradeLotInput');
    const helper = document.getElementById('tradeLotHelper');
    const lot = parseInt(input.value, 10) || 0;
    helper.textContent = `= ${(lot * 100).toLocaleString('id-ID')} lembar`;
}

// Fase DD: Position Sizing Calculator. POSITION_SIZING diisi server-side (null kalau belum
// diatur -- box "Lot Disarankan" tidak dirender sama sekali di kasus itu, lihat kondisi Blade
// di atas, jadi function ini aman dipanggil kapan saja tanpa null-check berulang di tiap caller).
//
// Rumus SAMA dengan Rencana Trade (PlanSizingService::size) -- kalau diubah, ubah keduanya.
// risiko/lembar = (entry - stop) + biaya 0,8% x entry; stop dibulatkan ke bawah ke fraksi harga IDX.
// lot = minimum dari (batas rugi) dan (batas modal), selalu dibulatkan ke bawah.
const POSITION_SIZING = @json($sizing['capital'] !== null ? $sizing : null);
const SIZING_FEE = {{ \App\Services\RencanaTrade\PlanSizingService::FEE }};

function idxTick(price) {
    return price < 200 ? 1 : price < 500 ? 2 : price < 2000 ? 5 : price < 5000 ? 10 : 25;
}

function updateSuggestedLot() {
    if (!POSITION_SIZING) return;
    const box = document.getElementById('suggestedLotBox');
    const text = document.getElementById('suggestedLotText');
    if (!box || !text) return;

    const entry = parseFloat(document.getElementById('tradeEntryPriceInput').value) || 0;
    const rawStop = parseFloat(document.getElementById('tradeStopLossInput').value) || 0;
    const stop = Math.floor(rawStop / idxTick(rawStop) + 1e-9) * idxTick(rawStop);

    if (entry <= 0 || stop <= 0 || entry - stop <= 0) {
        box.classList.add('hidden');
        return;
    }

    const riskAmount = POSITION_SIZING.capital * POSITION_SIZING.risk_pct / 100;
    const riskPerShare = (entry - stop) + SIZING_FEE * entry;
    const lotsByRisk = Math.floor(riskAmount / (riskPerShare * 100));
    const lotsByCash = Math.floor(POSITION_SIZING.capital / (entry * 100 * (1 + SIZING_FEE / 2)));
    const lot = Math.max(0, Math.min(lotsByRisk, lotsByCash));
    const shares = lot * 100;
    const rp = (v) => 'Rp' + Math.round(v).toLocaleString('id-ID');

    box.classList.remove('hidden');
    if (lot < 1) {
        text.textContent = `Terlalu kecil -- batas rugi ${rp(riskAmount)} atau modal tidak cukup untuk 1 lot (100 lembar).`;
        box.dataset.lot = '';
    } else {
        const tickNote = stop !== rawStop ? ` (stop dibulatkan ke fraksi IDX: ${stop.toLocaleString('id-ID')})` : '';
        text.textContent = `${lot.toLocaleString('id-ID')} lot (${shares.toLocaleString('id-ID')} lembar) ≈ ${rp(shares * entry)} -- rugi kalau kena stop, termasuk biaya: ${rp(shares * riskPerShare)}${tickNote}`;
        box.dataset.lot = lot;
    }
}

function applySuggestedLot() {
    const box = document.getElementById('suggestedLotBox');
    if (!box || !box.dataset.lot) return;
    document.getElementById('tradeLotInput').value = box.dataset.lot;
    updateLotHelper();
}

// Fase DE: Total Exposure Warning -- kalkulator HIPOTETIS "kalau trade ini jadi ditambahkan,
// exposure total & sektor jadi berapa%". Ambang SAMA PERSIS dgn PHP (TradeController::
// EXPOSURE_WARNING_PCT dst) -- kalau salah satu diubah, ubah juga yg satu lagi.
//
// PENTING (pelajaran dari bug nyata): directive json-encode Blade SALAH HITUNG kurung kalau
// argumennya array literal nested (closure yg return array di dalam array literal lain). Aman
// cuma dipakai dgn ekspresi sederhana (variabel tunggal) -- bangun array PHP biasa dulu di
// blok terpisah, baru encode variabelnya. (Catatan meta: bahkan kata kunci Blade yg ditulis
// literal di KOMENTAR ini pun bisa ke-compile jadi directive asli -- itulah kenapa kalimat di
// atas sengaja tidak menyebut nama directive-nya secara harfiah.)
@php
    $exposureStateForJs = [
        'capital' => $sizing['capital'],
        'totalValue' => $exposure['total_value'] ?? 0,
        'bySector' => collect($exposure['by_sector'] ?? [])->mapWithKeys(fn ($s) => [$s['label'] => $s['value']]),
    ];
@endphp
const EXPOSURE_STATE = @json($exposureStateForJs);
const EXPOSURE_WARNING_PCT = 70.0;
const EXPOSURE_DANGER_PCT = 100.0;
const CONCENTRATION_WARNING_PCT = 40.0;
const CONCENTRATION_DANGER_PCT = 60.0;

function updateExposureWarning() {
    const box = document.getElementById('exposureWarningBox');
    if (!box) return;
    const titleEl = document.getElementById('exposureWarningTitle');
    const textEl = document.getElementById('exposureWarningText');

    const select = document.getElementById('tradeStockSelect');
    const opt = select?.options[select.selectedIndex];
    const sector = opt?.dataset.sector || 'Lainnya';
    const entry = parseFloat(document.getElementById('tradeEntryPriceInput')?.value) || 0;
    const lot = parseInt(document.getElementById('tradeLotInput')?.value, 10) || 0;
    const newValue = entry * lot * 100;

    if (newValue <= 0) {
        box.classList.add('hidden');
        return;
    }

    const newTotal = EXPOSURE_STATE.totalValue + newValue;
    const newSectorValue = (EXPOSURE_STATE.bySector[sector] || 0) + newValue;
    // Terhadap modal, bukan total posisi: dengan satu posisi porsi dari total selalu 100%.
    const sectorPct = EXPOSURE_STATE.capital ? (newSectorValue / EXPOSURE_STATE.capital * 100) : null;
    const totalPct = EXPOSURE_STATE.capital ? (newTotal / EXPOSURE_STATE.capital * 100) : null;

    const totalStatus = totalPct === null ? 'unknown'
        : totalPct >= EXPOSURE_DANGER_PCT ? 'danger'
        : totalPct >= EXPOSURE_WARNING_PCT ? 'warning' : 'safe';
    const sectorStatus = sectorPct === null ? 'unknown'
        : sectorPct >= CONCENTRATION_DANGER_PCT ? 'danger'
        : sectorPct >= CONCENTRATION_WARNING_PCT ? 'warning' : 'safe';

    // Level tertinggi dari kedua status yg dipakai buat warna box (danger > warning > safe).
    const worst = [totalStatus, sectorStatus].includes('danger') ? 'danger'
        : [totalStatus, sectorStatus].includes('warning') ? 'warning' : 'safe';

    if (worst === 'safe') {
        box.classList.add('hidden');
        return;
    }

    box.classList.remove('hidden');
    // Emoji sengaja tidak dipakai di sini (title cuma di-set via textContent, bukan HTML) --
    // warna border/text sudah membawa sinyal urgensi, teksnya sendiri eksplisit ("PERINGATAN"/
    // "Waspada") jadi tidak butuh dekorasi tambahan.
    const styles = {
        danger: { border: 'border-rose-500/40 bg-rose-500/[0.06]', text: 'text-rose-400', title: 'PERINGATAN: Exposure Tinggi' },
        warning: { border: 'border-amber-500/30 bg-amber-500/[0.05]', text: 'text-amber-400', title: 'Waspada: Konsentrasi Naik' },
    };
    const s = styles[worst];
    box.className = `rounded-xl border px-4 py-3 ${s.border}`;
    titleEl.className = `text-[11px] font-medium ${s.text}`;
    titleEl.textContent = s.title;

    const lines = [];
    if (totalPct !== null) {
        lines.push(`Total exposure jadi Rp${Math.round(newTotal).toLocaleString('id-ID')} (${totalPct.toFixed(1)}% dari modal)`);
    }
    if (sectorPct !== null) {
        lines.push(`${sector}: ${sectorPct.toFixed(1)}% dari modal kalau posisi ini ditambahkan`);
    }
    textEl.className = `text-sm font-mono mt-0.5 ${s.text}`;
    textEl.textContent = lines.join(' • ');
}

function openCloseModal(tradeId, stockCode, entryPrice) {
    const modal = document.getElementById('closeTradeModal');
    const form  = document.getElementById('closeTradeForm');
    const subtitle = document.getElementById('closeTradeSubtitle');

    form.action = `/trades/${tradeId}/close`;
    subtitle.textContent = `${stockCode} • Entry: ${entryPrice.toLocaleString('id-ID')}`;
    document.getElementById('closeExitPrice').value = '';

    // Fase DO: default tanggal/jam = SEKARANG (kasus paling umum -- nutup saat itu juga),
    // tapi field-nya tetap bisa diubah manual kalau nutupnya retroaktif (mis. trailing stop
    // yang kejadiannya beberapa hari lalu, baru dicatat sekarang).
    const now = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    document.getElementById('closeExitDate').value =
        `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
    document.getElementById('closeExitTime').value = `${pad(now.getHours())}:${pad(now.getMinutes())}`;

    modal.classList.remove('hidden');
}

// Fase DE: kalau modal Catat Trade Baru dibuka pre-filled (dari link sinyal DSS dgn query params
// stock_id/entry_price), langsung hitung warning-nya juga -- bukan nunggu user ngetik dulu.
if (!document.getElementById('addTradeModal').classList.contains('hidden')) {
    updateSuggestedLot();
    updateExposureWarning();
}
</script>
@endpush
</x-app-layout>
