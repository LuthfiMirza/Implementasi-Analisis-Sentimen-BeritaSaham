<x-app-layout>
@php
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
    default                 => ['bg-slate-800 text-slate-400 border-slate-700', strtoupper((string) ($trade->strategy_label ?? 'TRADE'))],
  };

  $gradeBadge = match(strtoupper(trim((string) $trade->signal_quality))) {
    'A+' => 'bg-emerald-500/20 text-emerald-300 border-emerald-500/40',
    'A'  => 'bg-sky-500/20 text-sky-300 border-sky-500/40',
    'B'  => 'bg-amber-500/20 text-amber-300 border-amber-500/40',
    'C'  => 'bg-rose-500/20 text-rose-300 border-rose-500/40',
    default => 'bg-slate-800 text-slate-400 border-slate-700',
  };

  $snapshot = is_array($trade->indicators_snapshot) ? $trade->indicators_snapshot : [];
  $ticker = strtoupper((string) ($trade->stock?->code ?? $trade->ticker));
  $isOpen = $trade->status === 'open';
@endphp

<div class="space-y-5"
     x-data="tradeDetailChart({
       tradeId: {{ $trade->id }},
       ticker: '{{ $ticker }}',
       isOpen: {{ $isOpen ? 'true' : 'false' }},
       chartDataUrl: '{{ route('trades.chart-data', $trade) }}',
       quoteUrl: '{{ url('/api/stocks/' . $ticker . '/quote') }}',
       annotationsUrl: '{{ route('chart-annotations.index') }}',
      trailingUrl: '{{ route('chart-annotations.trailing') }}',
      positionsUrl: '{{ route('chart-annotations.positions') }}',
       csrf: '{{ csrf_token() }}',
       initialPayload: @js($initialChart)
     })"
     >

  {{-- ── TOP NAVIGATION & HEADER ── --}}
  <div class="flex flex-wrap items-center justify-between gap-4">
    <div class="flex items-center gap-3">
      <a href="{{ route('trades.index') }}"
         class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-slate-700 bg-slate-800/80 hover:bg-slate-700 text-slate-300 text-xs font-semibold transition">
        ← Kembali ke Jurnal
      </a>

      <div class="flex items-center gap-3">
        @if($trade->stock?->logo_url)
          <img src="{{ $trade->stock->logo_url }}" alt="{{ $ticker }}"
               class="w-10 h-10 rounded-xl bg-slate-900 border border-slate-700 object-contain p-1"
               onerror="this.style.display='none'">
        @endif
        <div>
          <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-xl font-bold text-slate-100 tracking-tight">{{ $ticker }}</h1>
            <span class="px-2 py-0.5 text-[11px] font-semibold rounded-md border {{ $strategyConfig[0] }}">
              {{ $strategyConfig[1] }}
            </span>
            @if($trade->signal_quality)
              <span class="px-2 py-0.5 text-[11px] font-bold rounded-md border {{ $gradeBadge }}">
                GRADE {{ strtoupper((string) $trade->signal_quality) }}
              </span>
            @endif
            @if($isOpen)
              <span class="inline-flex items-center gap-1.5 px-2 py-0.5 text-[11px] font-semibold rounded-md bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>
                OPEN • <span x-text="liveStatusText"></span>
              </span>
            @else
              <span class="px-2 py-0.5 text-[11px] font-semibold rounded-md bg-slate-800 text-slate-300 border border-slate-700">
                CLOSED ({{ strtoupper(str_replace('_', ' ', (string) $trade->result)) }})
              </span>
            @endif
          </div>
          <p class="text-xs text-slate-400 mt-0.5">
            {{ $trade->stock?->company_name ?? $ticker }} • Trade #{{ $trade->id }} • Entry {{ $trade->entry_date?->timezone('Asia/Jakarta')->format('d M Y') }}
          </p>
        </div>
      </div>
    </div>

    <div class="flex items-center gap-2">
      @if($isOpen)
        <button type="button"
                @click="showCloseModal = true"
                class="px-3.5 py-2 rounded-xl bg-rose-500/15 hover:bg-rose-500/25 border border-rose-500/40 text-rose-300 text-xs font-semibold transition">
          Tutup Posisi
        </button>
      @endif
    </div>
  </div>

  {{-- Fallback notice if intraday missing --}}
  <template x-if="fallbackNotice">
    <div class="rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 py-2.5 text-xs text-amber-200">
      Data intraday tidak tersedia untuk rentang tanggal trade ini, otomatis menampilkan chart <strong>1D Harian</strong>.
    </div>
  </template>

  {{-- ── 5 METRIC SUMMARY CARDS ── --}}
  <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
    {{-- 1. Harga Live / Exit & PnL --}}
    <div class="glass-card rounded-2xl p-3.5 border border-slate-800">
      <p class="text-[11px] text-slate-400 uppercase tracking-wider font-medium">
        {{ $isOpen ? 'Harga Live' : 'Harga Exit' }}
      </p>
      <p class="text-xl font-bold text-slate-100 mt-1" x-text="'Rp ' + formatNum(displayPrice)"></p>
      <p class="text-xs font-semibold mt-0.5"
         :class="displayPnlPct >= 0 ? 'text-emerald-400' : 'text-rose-400'">
        <span x-text="(displayPnlPct >= 0 ? '+' : '') + displayPnlPct.toFixed(2) + '%'"></span>
        <span class="text-slate-400 font-normal" x-text="' (' + (displayPnlRp >= 0 ? '+' : '-') + 'Rp ' + formatNum(Math.abs(displayPnlRp)) + ')'"></span>
      </p>
    </div>

    {{-- 2. Entry & Ukuran Posisi --}}
    <div class="glass-card rounded-2xl p-3.5 border border-sky-500/20">
      <p class="text-[11px] text-sky-400 uppercase tracking-wider font-medium">Entry & Posisi</p>
      <p class="text-xl font-bold text-slate-100 mt-1">Rp {{ number_format((float) $trade->entry_price, 0, ',', '.') }}</p>
      <p class="text-xs text-slate-400 mt-0.5">
        {{ number_format((int) $trade->lot_size / 100) }} Lot • Rp {{ number_format((float) $trade->position_value, 0, ',', '.') }}
      </p>
    </div>

    {{-- 3. Hard Stop Loss --}}
    <div class="glass-card rounded-2xl p-3.5 border border-rose-500/20">
      <p class="text-[11px] text-rose-400 uppercase tracking-wider font-medium">Hard Stop Loss</p>
      <p class="text-xl font-bold text-rose-300 mt-1" x-text="'Rp ' + formatNum(levels.stop_loss)"></p>
      <p class="text-xs text-slate-400 mt-0.5">
        <span x-text="levels.sl_pct.toFixed(2) + '% dari entry'"></span>
        <span x-show="distanceToSlPct !== null" class="text-slate-300" x-text="' • Jarak ' + distanceToSlPct.toFixed(2) + '%'"></span>
      </p>
    </div>

    {{-- 4. Peak (MFE) & Dynamic Trailing Stop --}}
    <div class="glass-card rounded-2xl p-3.5 border border-amber-500/20">
      <p class="text-[11px] text-amber-400 uppercase tracking-wider font-medium">Peak & Trailing Stop</p>
      <p class="text-xl font-bold text-amber-300 mt-1"
         x-text="levels.trailing_active ? ('Rp ' + formatNum(levels.trailing_stop)) : 'Belum Aktif'"></p>
      <p class="text-xs text-slate-400 mt-0.5">
        Peak: <span class="text-slate-200 font-medium" x-text="'Rp ' + formatNum(levels.peak_price)"></span>
        <span class="text-emerald-400" x-text="' (+' + levels.mfe_pct.toFixed(2) + '%)'"></span>
      </p>
    </div>

    {{-- 5. Target Profit --}}
    <div class="glass-card rounded-2xl p-3.5 border border-emerald-500/20">
      <p class="text-[11px] text-emerald-400 uppercase tracking-wider font-medium">Target Profit</p>
      <p class="text-xl font-bold text-emerald-300 mt-1" x-text="'Rp ' + formatNum(levels.target_1)"></p>
      <p class="text-xs text-slate-400 mt-0.5">
        <span x-text="'TP1 +' + levels.tp1_pct.toFixed(1) + '%'"></span>
        <template x-if="levels.target_2">
          <span x-text="' • TP2 Rp ' + formatNum(levels.target_2)"></span>
        </template>
      </p>
    </div>
  </div>

  {{-- ── INTERACTIVE STRATEGY CHART (timeframe, rentang, indikator, panel sinkron) ── --}}
  <div x-ref="chartCard" class="glass-card rounded-2xl border border-slate-800 overflow-hidden bg-[#0b1120]"
       :class="fullscreen ? 'rounded-none' : ''"
       :style="fullscreen && !nativeFullscreen ? 'position:fixed;inset:0;z-index:60;overflow-y:auto;background:#0b1120' : (fullscreen ? 'background:#0b1120;overflow-y:auto' : '')">

    {{-- Toolbar --}}
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 px-3 sm:px-4 py-2.5 bg-slate-900/70 border-b border-slate-800 text-xs">
      {{-- Timeframe --}}
      <div class="inline-flex rounded-lg bg-slate-950/70 border border-slate-700/70 p-0.5" role="group" aria-label="Timeframe">
        <template x-for="tf in timeframeOptions" :key="tf.key">
          <button type="button"
                  @click="switchTimeframe(tf.key)"
                  :disabled="loading || !isAvailable(tf.key)"
                  :title="isAvailable(tf.key) ? tf.title : 'Data ' + tf.label + ' belum tersedia untuk tanggal trade ini'"
                  :class="timeframe === tf.key
                    ? 'bg-sky-500/20 text-sky-200 border-sky-500/40'
                    : (isAvailable(tf.key) ? 'text-slate-400 hover:text-slate-100 border-transparent' : 'text-slate-600 cursor-not-allowed border-transparent')"
                  class="px-2.5 py-1 rounded-md border font-semibold tabular-nums transition"
                  x-text="tf.label"></button>
        </template>
      </div>

      {{-- Rentang --}}
      <div class="inline-flex rounded-lg bg-slate-950/70 border border-slate-700/70 p-0.5" role="group" aria-label="Rentang">
        <template x-for="r in rangeOptions" :key="r.key">
          <button type="button"
                  @click="applyRange(r.key)"
                  :class="activeRange === r.key ? 'bg-slate-700/70 text-slate-100 border-slate-600' : 'text-slate-400 hover:text-slate-100 border-transparent'"
                  class="px-2 py-1 rounded-md border font-medium transition"
                  x-text="r.label"></button>
        </template>
        <button type="button" @click="applyRange('trade')"
                :class="activeRange === 'trade' ? 'bg-sky-500/20 text-sky-200 border-sky-500/40' : 'text-sky-300/80 hover:text-sky-200 border-transparent'"
                class="px-2 py-1 rounded-md border font-medium transition">Fokus trade</button>
      </div>

      {{-- Indikator --}}
      <div class="flex flex-wrap items-center gap-1" role="group" aria-label="Indikator">
        <template x-for="ind in indicatorOptions" :key="ind.key">
          <button type="button"
                  @click="toggleIndicator(ind.key)"
                  :aria-pressed="indicators[ind.key] ? 'true' : 'false'"
                  :class="indicators[ind.key] ? 'border-slate-500 bg-slate-800 text-slate-100' : 'border-slate-800 text-slate-500 hover:text-slate-300'"
                  class="inline-flex items-center gap-1.5 px-2 py-1 rounded-md border transition">
            <span class="w-2.5 h-0.5 rounded-full" :style="'background:' + ind.color"></span>
            <span x-text="ind.label"></span>
          </button>
        </template>
      </div>

      {{-- Tandai manual (beli/jual/catatan) --}}
      <div class="flex flex-wrap items-center gap-1" role="group" aria-label="Tandai di chart">
        <span class="text-slate-500 mr-0.5">Tandai:</span>
        <button type="button" @click="setAnnotateMode('buy')"
                :class="annotateMode === 'buy' ? 'bg-cyan-500/25 border-cyan-400 text-cyan-100' : 'border-slate-700 text-cyan-300 hover:bg-cyan-500/10'"
                class="px-2 py-1 rounded-md border font-semibold transition">Beli</button>
        <button type="button" @click="setAnnotateMode('sell')"
                :class="annotateMode === 'sell' ? 'bg-pink-500/25 border-pink-400 text-pink-100' : 'border-slate-700 text-pink-300 hover:bg-pink-500/10'"
                class="px-2 py-1 rounded-md border font-semibold transition">Jual</button>
        <button type="button" @click="setAnnotateMode('note')"
                :class="annotateMode === 'note' ? 'bg-amber-500/25 border-amber-400 text-amber-100' : 'border-slate-700 text-amber-300 hover:bg-amber-500/10'"
                class="px-2 py-1 rounded-md border font-semibold transition">Catatan</button>
        <input x-show="annotateMode === 'note'" x-model="noteDraft" type="text" maxlength="255" placeholder="tulis catatan, lalu klik candle"
               class="px-2 py-1 rounded-md bg-slate-900 border border-amber-500/40 text-amber-100 text-xs" style="width:220px">
        <button type="button" @click="setAnnotateMode('position')"
                :class="annotateMode === 'position' ? 'bg-emerald-500/25 border-emerald-400 text-emerald-100' : 'border-slate-700 text-emerald-300 hover:bg-emerald-500/10'"
                class="inline-flex items-center gap-1 px-2 py-1 rounded-md border font-semibold transition" title="Posisi Pembelian: entry, target, stop, trailing">
          <x-heroicon-o-arrows-up-down class="w-3.5 h-3.5" /> Posisi
        </button>
      </div>

      {{-- Alat ukur: magnet, penggaris, jual otomatis trailing --}}
      <div class="flex flex-wrap items-center gap-1" role="group" aria-label="Alat ukur">
        <button type="button" @click="toggleTool('magnet')"
                :class="magnet ? 'bg-violet-500/25 border-violet-400 text-violet-100' : 'border-slate-700 text-slate-400 hover:bg-slate-800'"
                class="inline-flex items-center gap-1 px-2 py-1 rounded-md border font-semibold transition"
                title="Magnet: klik menempel ke Open/High/Low/Close candle terdekat">
          <x-heroicon-o-cursor-arrow-ripple class="w-3.5 h-3.5" /> Magnet
        </button>
        <button type="button" @click="toggleTool('ruler')"
                :class="ruler ? 'bg-violet-500/25 border-violet-400 text-violet-100' : 'border-slate-700 text-slate-400 hover:bg-slate-800'"
                class="inline-flex items-center gap-1 px-2 py-1 rounded-md border font-semibold transition"
                title="Penggaris: tampilkan % dari harga beli dan dari puncak saat kursor bergerak">
          <x-heroicon-o-calculator class="w-3.5 h-3.5" /> Penggaris
        </button>
        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md border border-orange-500/40 text-orange-200" title="Jual otomatis: jual saat harga turun X% dari puncak sejak tanda Beli (data 5 menit)">
          Jual otomatis: trailing
          <input type="number" min="0.5" max="50" step="0.5" x-model.number="trailPct" @change="setTrail()"
                 class="bg-slate-900 border border-slate-700 rounded px-1 py-0 text-xs text-orange-100" style="width:52px">%
          <select x-model="trailTrigger" @change="setTrail()" class="bg-slate-900 border border-slate-700 rounded px-1 py-0 text-xs text-orange-100">
            <option value="low">sentuh (low)</option>
            <option value="close">close bar</option>
          </select>
          <label class="inline-flex items-center gap-1 ml-1 cursor-pointer" title="Trailing bertingkat: longgar di awal, dirapatkan setelah untung besar">
            <input type="checkbox" x-model="trailTiered" @change="setTrail()" class="rounded border-slate-600 bg-slate-900 text-orange-500"> bertingkat
          </label>
          <label class="inline-flex items-center gap-1 ml-1 cursor-pointer" title="Trailing baru dipasang setelah untung X%; sebelum itu hanya stop awal tetap">
            <input type="checkbox" x-model="trailActivate" @change="setTrail()" class="rounded border-slate-600 bg-slate-900 text-orange-500"> aktif setelah untung
          </label>
          <span x-show="trailActivate" class="inline-flex items-center gap-1">
            <input type="number" min="0.1" max="500" step="0.5" x-model.number="activateAt" @change="setTrail()"
                   class="bg-slate-900 border border-slate-700 rounded px-1 py-0 text-xs text-orange-100" style="width:52px">% • stop awal
            <input type="number" min="0" max="50" step="0.5" x-model="preSl" @change="setTrail()" placeholder="-"
                   class="bg-slate-900 border border-slate-700 rounded px-1 py-0 text-xs text-orange-100" style="width:52px">%
            <label class="inline-flex items-center gap-1 cursor-pointer" title="Begitu trailing aktif, stop tidak boleh di bawah harga beli">
              <input type="checkbox" x-model="breakeven" @change="setTrail()" class="rounded border-slate-600 bg-slate-900 text-orange-500"> stop minimal impas
            </label>
          </span>
          <span x-show="trailTiered" class="inline-flex items-center gap-1">
            → rapat
            <input type="number" min="0.5" max="50" step="0.5" x-model.number="tightPct" @change="setTrail()"
                   class="bg-slate-900 border border-slate-700 rounded px-1 py-0 text-xs text-orange-100" style="width:52px">%
            setelah untung
            <input type="number" min="0.5" max="500" step="1" x-model.number="tightAfter" @change="setTrail()"
                   class="bg-slate-900 border border-slate-700 rounded px-1 py-0 text-xs text-orange-100" style="width:52px">%
          </span>
        </span>
        <span x-show="isLockedSettings" class="inline-flex items-center gap-1 px-2 py-1 rounded-md border border-emerald-500/50 text-emerald-200 bg-emerald-500/10" title="Pengaturan sama dengan aturan yang dikunci 1 Des 2026">
          <x-heroicon-o-lock-closed class="w-3.5 h-3.5" /> aturan terkunci
        </span>
        <button type="button" x-show="lockedRule && !isLockedSettings" @click="useLockedRule()"
                class="inline-flex items-center gap-1 px-2 py-1 rounded-md border border-slate-700 text-emerald-300 hover:bg-emerald-500/10">
          <x-heroicon-o-lock-closed class="w-3.5 h-3.5" /> Pakai aturan terkunci
        </button>
      </div>

      <button type="button" @click="toggleFullscreen()"
              class="ml-auto inline-flex items-center gap-1 px-2 py-1 rounded-md border border-slate-700 text-slate-300 hover:text-slate-100 hover:bg-slate-800 transition"
              :title="fullscreen ? 'Keluar layar penuh (Esc)' : 'Layar penuh'">
        <template x-if="!fullscreen"><x-heroicon-o-arrows-pointing-out class="w-3.5 h-3.5" /></template>
        <template x-if="fullscreen"><x-heroicon-o-arrows-pointing-in class="w-3.5 h-3.5" /></template>
        <span class="hidden sm:inline" x-text="fullscreen ? 'Keluar' : 'Layar penuh'"></span>
      </button>
    </div>

    <div x-show="annotateMode" x-cloak class="px-3 sm:px-4 py-1.5 border-b border-slate-800 text-[11px] bg-slate-900/60 text-slate-300 flex flex-wrap items-center gap-2">
      <span x-text="({buy:'Mode BELI aktif', sell:'Mode JUAL aktif', note:'Mode CATATAN aktif', position:'Mode POSISI PEMBELIAN aktif'})[annotateMode]" class="font-semibold"></span>
      <span x-show="annotateMode === 'position'" class="text-emerald-300">Klik candle untuk titik entry. Kotak target (+5%) & stop (-3,5%) dibuat otomatis.</span>
      <span class="text-slate-400" x-text="magnet ? 'Klik candle: harga menempel ke Open/High/Low/Close terdekat (Magnet aktif). Untuk presisi jam, pakai timeframe 5m/15m.' : 'Klik candle: harga = titik yang diklik (dibatasi rentang candle, dibulatkan ke fraksi harga). Penggaris menampilkan angkanya sebelum klik.'"></span>
      <span x-show="annotationError" class="text-rose-300" x-text="annotationError"></span>
    </div>

    {{-- Legenda + info hover (OHLC, perubahan, volume, indikator, berita) --}}
    <div class="px-3 sm:px-4 py-2 border-b border-slate-800/80 text-[11px] min-h-[44px]">
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <span class="font-bold text-slate-200">{{ $ticker }}</span>
        <span class="text-slate-400" x-text="timeframeLabel"></span>
        <template x-if="hover">
          <span class="flex flex-wrap items-center gap-x-3 gap-y-1 font-mono tabular-nums text-slate-300">
            <span class="text-slate-400" x-text="hover.time"></span>
            <span>O <span class="text-slate-100" x-text="formatNum(hover.open)"></span></span>
            <span>H <span class="text-slate-100" x-text="formatNum(hover.high)"></span></span>
            <span>L <span class="text-slate-100" x-text="formatNum(hover.low)"></span></span>
            <span>C <span class="text-slate-100" x-text="formatNum(hover.close)"></span></span>
            <span :class="hover.change >= 0 ? 'text-emerald-400' : 'text-rose-400'"
                  x-text="hover.change === null ? '' : (hover.change >= 0 ? '+' : '') + hover.change.toFixed(2) + '%'"></span>
            <span x-show="hover.volume !== null">Vol <span class="text-slate-100" x-text="formatVolume(hover.volume)"></span></span>
            <span x-show="indicators.rsi && hover.rsi !== null" class="text-violet-300" x-text="'RSI ' + (hover.rsi ?? 0).toFixed(1)"></span>
            <span x-show="indicators.macd && hover.macd !== null" class="text-sky-300" x-text="'MACD ' + (hover.macd ?? 0).toFixed(2)"></span>
          </span>
        </template>
      </div>
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-1 text-slate-500">
        <span class="inline-flex items-center gap-1"><span class="w-3 h-0.5 bg-sky-400 inline-block"></span>Entry</span>
        <span class="inline-flex items-center gap-1"><span class="w-3 h-0.5 bg-rose-400 inline-block"></span>Stop loss</span>
        <span class="inline-flex items-center gap-1"><span class="w-3 h-0.5 bg-emerald-400 inline-block"></span>Target</span>
        <span class="inline-flex items-center gap-1"><span class="w-3 h-0.5 bg-orange-400 inline-block"></span>Trailing stop</span>
        <span class="inline-flex items-center gap-1"><span class="w-2 h-2 rounded-full bg-emerald-500/80 inline-block"></span><span class="w-2 h-2 rounded-full bg-rose-500/80 inline-block"></span>Berita (arahkan kursor)</span>
        <span x-show="indicators.volume" class="inline-flex items-center gap-1"><span class="w-2 h-2 rounded-sm bg-amber-400/80 inline-block"></span>Volume ≥1,5× rata-rata</span>
        <template x-if="hover && hover.news">
          <span class="text-slate-200" :class="hover.news.tag === 'CATALYST' ? 'text-emerald-300' : 'text-rose-300'"
                x-text="(hover.news.tag === 'CATALYST' ? 'Berita positif: ' : 'Berita risiko: ') + hover.news.title"></span>
        </template>
      </div>
    </div>

    {{-- Editor & ukuran Posisi Pembelian terpilih --}}
    <template x-if="selectedPosition">
      <div class="px-3 sm:px-4 py-3 border-b border-slate-800 bg-slate-950/40 text-[11px]">
        <div class="flex flex-wrap items-end gap-3">
          <div class="self-center">
            <div class="font-semibold text-emerald-300">Posisi Pembelian</div>
            <div class="text-slate-500" style="max-width:220px">Tarik badan kotak = geser. Tarik kotak kecil putih = ubah target/entry/stop, tepi kanan = durasi. Tombol × atau Delete = hapus.</div>
          </div>
          <label class="flex flex-col gap-0.5"><span class="text-slate-500">Entry (Rp)</span>
            <input type="number" step="any" class="w-24 bg-slate-900 border border-slate-700 rounded px-2 py-1 text-slate-100"
                   :value="selectedPosition.price" @change="updatePosition('price', $event.target.value)"></label>
          <label class="flex flex-col gap-0.5"><span class="text-emerald-400">Target (Rp)</span>
            <input type="number" step="any" class="w-24 bg-slate-900 border border-emerald-700/60 rounded px-2 py-1 text-slate-100"
                   :value="selectedPosition.meta.tp" @change="updatePosition('tp', $event.target.value)"></label>
          <label class="flex flex-col gap-0.5"><span class="text-rose-400">Stop (Rp)</span>
            <input type="number" step="any" class="w-24 bg-slate-900 border border-rose-700/60 rounded px-2 py-1 text-slate-100"
                   :value="selectedPosition.meta.sl" @change="updatePosition('sl', $event.target.value)"></label>
          <label class="flex flex-col gap-0.5"><span class="text-orange-300">Trailing (%)</span>
            <input type="number" step="0.5" min="0" class="w-20 bg-slate-900 border border-orange-700/60 rounded px-2 py-1 text-slate-100"
                   :value="selectedPosition.meta.trail_pct" @change="updatePosition('trail_pct', $event.target.value)"></label>
          <label class="flex flex-col gap-0.5"><span class="text-slate-500">Lama (bar)</span>
            <input type="number" step="1" min="1" class="w-16 bg-slate-900 border border-slate-700 rounded px-2 py-1 text-slate-100"
                   :value="positionStats?.bars ?? ''" @change="updatePosition('bars', $event.target.value)"></label>
          <button type="button" @click="deleteAnnotation(selectedPosition)" class="px-2 py-1 rounded border"
                  :class="pendingDeleteId === selectedPosition.id ? 'border-rose-500 bg-rose-600 text-white' : 'border-slate-700 text-slate-400 hover:text-rose-300'"
                  x-text="pendingDeleteId === selectedPosition.id ? 'Yakin? Klik lagi' : 'Hapus'"></button>
          <button type="button" @click="selectedPositionId = null; drawPositions()" class="px-2 py-1 rounded border border-slate-700 text-slate-400 hover:text-slate-200">Tutup</button>
        </div>
        <template x-if="positionStats">
          <div class="mt-2 grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-x-4 gap-y-1 font-mono tabular-nums">
            <div><span class="text-slate-500">Target</span> <span class="text-emerald-300" x-text="'+' + positionStats.tpPct.toFixed(2) + '%'"></span></div>
            <div><span class="text-slate-500">Stop</span> <span class="text-rose-300" x-text="positionStats.slPct.toFixed(2) + '%'"></span></div>
            <div><span class="text-slate-500">R:R</span> <span class="text-slate-100" x-text="positionStats.rr === null ? '-' : positionStats.rr.toFixed(2)"></span></div>
            <div><span class="text-slate-500">Puncak kotak</span> <span class="text-amber-300" x-text="formatNum(positionStats.peak) + ' (' + (positionStats.mfe >= 0 ? '+' : '') + positionStats.mfe.toFixed(2) + '%)'"></span></div>
            <div><span class="text-slate-500">Terendah</span> <span class="text-rose-300" x-text="formatNum(positionStats.low) + ' (' + positionStats.mae.toFixed(2) + '%)'"></span></div>
            <div><span class="text-slate-500">TS dari puncak kotak</span> <span class="text-orange-300" x-text="formatNum(positionStats.trailLevel) + ' (' + (positionStats.trailLevelPct >= 0 ? '+' : '') + positionStats.trailLevelPct.toFixed(2) + '%)'"></span></div>
            <div><span class="text-slate-500">Terakhir</span> <span :class="positionStats.lastPct >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="formatNum(positionStats.last) + ' (' + (positionStats.lastPct >= 0 ? '+' : '') + positionStats.lastPct.toFixed(2) + '%)'"></span></div>
            <div><span class="text-slate-500">Dari puncak</span> <span class="text-slate-200" x-text="positionStats.fromPeakPct.toFixed(2) + '%'"></span></div>
          </div>
        </template>
        <template x-if="positionResults[selectedPosition.id]">
          <p class="mt-1.5 text-slate-300">
            <span class="text-slate-500">Hasil (data <span x-text="positionResults[selectedPosition.id].source"></span>, sentuh harga):</span>
            <span class="font-semibold" :class="positionResultPct(selectedPosition) >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="positionResultText(selectedPosition)"></span>
            <span class="text-slate-500" x-text="' • puncak ' + formatNum(positionResults[selectedPosition.id].peak.price) + ' (+' + positionResults[selectedPosition.id].peak.pct.toFixed(2) + '%, ' + positionResults[selectedPosition.id].peak.time.slice(5, 16) + ')'"></span>
            <span class="text-slate-500" x-show="!(selectedPosition.meta.trail_pct > 0)"> • trailing mati (isi 0 = tanpa trailing)</span>
          </p>
        </template>
        <template x-if="!positionResults[selectedPosition.id] && positionStats">
          <p class="mt-1.5 text-slate-300"><span class="text-slate-500">Hasil (perkiraan dari candle di layar):</span> <span x-text="positionStats.outcomeText"></span></p>
        </template>
      </div>
    </template>

    {{-- Panel harga --}}
    <div class="relative">
      <div x-show="loading" class="absolute inset-0 z-10 flex items-center justify-center bg-slate-950/60 text-xs text-slate-300">
        Memuat data chart...
      </div>
      <div x-show="chartError" x-cloak class="absolute inset-0 z-10 flex items-center justify-center p-4 text-xs text-rose-300 bg-slate-950/80" x-text="chartError"></div>
      <div id="tradeMainChart" :style="'width:100%;height:' + mainHeight + 'px'"></div>
      <svg x-ref="posOverlay" class="absolute left-0 top-0 pointer-events-none" style="overflow:hidden;z-index:5" width="0" height="0"></svg>
      <div x-show="rulerTip" x-cloak class="absolute pointer-events-none rounded-md border border-violet-500/50 bg-slate-950/95 px-2 py-1 text-[11px] font-mono leading-tight shadow-lg"
           :style="rulerTip ? `left:${rulerTip.x}px;top:${rulerTip.y}px;z-index:6` : ''">
        <template x-for="(ln, i) in (rulerTip ? rulerTip.lines : [])" :key="i">
          <div :class="ln.cls" x-text="ln.t"></div>
        </template>
      </div>
    </div>

    {{-- Panel RSI --}}
    <div x-show="indicators.rsi" class="border-t border-slate-800/90">
      <div class="flex items-center justify-between px-4 py-1 bg-slate-900/40 text-[11px]">
        <span class="font-semibold text-violet-300">RSI (14)</span>
        <span class="text-slate-500">30 jenuh jual • 60 momentum</span>
      </div>
      <div id="tradeRsiChart" style="width:100%;height:120px"></div>
    </div>

    {{-- Panel MACD --}}
    <div x-show="indicators.macd" class="border-t border-slate-800/90">
      <div class="flex items-center justify-between px-4 py-1 bg-slate-900/40 text-[11px]">
        <span class="font-semibold text-sky-300">MACD (12, 26, 9)</span>
        <span class="text-slate-500"><span class="text-sky-400">MACD</span> • <span class="text-orange-400">Signal</span> • Histogram</span>
      </div>
      <div id="tradeMacdChart" style="width:100%;height:120px"></div>
    </div>
  </div>

  {{-- ── TANDA SAYA (posisi dari tanda beli → jual) ── --}}
  <div class="glass-card rounded-2xl p-4 border border-slate-800">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <h2 class="text-sm font-bold text-slate-200 flex items-center gap-2">
        <x-heroicon-o-pencil-square class="w-4 h-4 text-cyan-300" /> Tanda saya di {{ $ticker }}
      </h2>
      <p class="text-[11px] text-slate-400" x-show="positions.length">
        <span x-text="positions.length"></span> posisi •
        rata-rata <span :class="avgPositionPct >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="(avgPositionPct >= 0 ? '+' : '') + avgPositionPct.toFixed(2) + '%'"></span>
        • untung <span x-text="positionsWinRate"></span>%
        <template x-if="trailSummary && !isLockedSettings">
          <span class="text-orange-200" x-text="' • coba ' + trailLabel + ': rata-rata ' + (trailSummary.avg >= 0 ? '+' : '') + trailSummary.avg.toFixed(2) + '%, untung ' + trailSummary.win + '%'"></span>
        </template>
      </p>
    </div>
    <div x-show="lockedRule && annotations.some((a) => a.kind === 'buy')" x-cloak
         class="mb-3 rounded-xl border border-emerald-500/30 bg-emerald-500/5 px-3 py-2 text-[11px] text-slate-300 flex flex-wrap items-center gap-x-4 gap-y-1">
      <span class="inline-flex items-center gap-1 font-semibold text-emerald-300"><x-heroicon-o-lock-closed class="w-3.5 h-3.5" /> Aturan terkunci <span x-text="lockedLabel"></span></span>
      <span>Uji maju: <b class="text-slate-100" x-text="lockedForward.n"></b> dari target 20–30 tanda
        <template x-if="lockedForward.n">
          <span x-text="' • rata-rata ' + (lockedForward.avg >= 0 ? '+' : '') + lockedForward.avg.toFixed(2) + '% • untung ' + lockedForward.win + '%'"></span>
        </template>
      </span>
      <span class="text-slate-500">Yang dihitung: tanda Beli mulai 2 Des 2026 yang dipasang paling lambat 3 hari setelah candle-nya. Tanda lama hanya untuk belajar pola.</span>
    </div>
    <template x-if="annotations.length === 0">
      <p class="text-xs text-slate-500">Belum ada tanda. Pilih <span class="text-cyan-300">Beli</span>, <span class="text-pink-300">Jual</span>, atau <span class="text-amber-300">Catatan</span> di toolbar chart, lalu klik candle.</p>
    </template>
    <p class="text-[11px] text-slate-500 mb-2" x-show="annotations.some((a) => a.kind === 'buy')">
      Jual otomatis: dari tiap tanda Beli, puncak tertinggi dilacak di data 5 menit (kalau tidak ada: 15 menit, lalu harian).
      Jual saat harga <span x-text="trailTrigger === 'low' ? 'menyentuh' : 'close di bawah'"></span> puncak − <span x-text="trailPct"></span>%
      (dibulatkan ke fraksi harga BEI; buka gap di bawah stop = jual di harga buka). Belum termasuk biaya.
      <span x-show="trailTiered" x-text="'Bertingkat: setelah puncak mencapai +' + tightAfter + '% dari harga beli, jaraknya dirapatkan jadi ' + tightPct + '% (stop tidak pernah turun).'"></span> Garis oranye bertangga di chart = level stop.
    </p>
    <div class="overflow-x-auto" x-show="annotations.length">
      <table class="w-full text-xs">
        <thead>
          <tr class="text-slate-500 border-b border-slate-800">
            <th class="text-left py-1.5 pr-3 font-medium">Tanggal</th>
            <th class="text-left py-1.5 pr-3 font-medium">Jenis</th>
            <th class="text-right py-1.5 pr-3 font-medium">Harga</th>
            <th class="text-left py-1.5 pr-3 font-medium">Posisi (beli → jual berikutnya / harga terakhir)</th>
            <th class="text-left py-1.5 pr-3 font-medium text-emerald-300" x-text="'Aturan terkunci ' + lockedLabel"></th>
            <th x-show="!isLockedSettings" class="text-left py-1.5 pr-3 font-medium text-orange-300" x-text="'Coba: ' + trailLabel"></th>
            <th class="text-left py-1.5 pr-3 font-medium">Pola / catatan</th>
            <th class="py-1.5"></th>
          </tr>
        </thead>
        <tbody>
          <template x-for="a in annotations.filter((x) => x.kind !== 'position')" :key="a.id">
            <tr class="border-b border-slate-800/60" :class="focusBuyId === a.id ? 'bg-cyan-500/10' : ''">
              <td class="py-1.5 pr-3 font-mono text-slate-300 whitespace-nowrap">
                <span x-text="a.bar_time ? a.bar_time.slice(0,16) : a.bar_date"></span>
                <span x-show="isForwardMark(a)" class="ml-1 px-1 rounded border border-emerald-500/40 text-emerald-300 text-[10px]" title="Dihitung di uji maju aturan terkunci">uji maju</span>
              </td>
              <td class="py-1.5 pr-3">
                <span class="px-1.5 py-0.5 rounded border text-[10px] font-semibold"
                      :class="a.kind === 'buy' ? 'border-cyan-500/40 text-cyan-300 bg-cyan-500/10' : (a.kind === 'sell' ? 'border-pink-500/40 text-pink-300 bg-pink-500/10' : 'border-amber-500/40 text-amber-300 bg-amber-500/10')"
                      x-text="a.kind === 'buy' ? 'BELI' : (a.kind === 'sell' ? 'JUAL' : 'CATATAN')"></span>
                <span class="text-slate-500 ml-1" x-text="a.timeframe"></span>
              </td>
              <td class="py-1.5 pr-3 text-right font-mono text-slate-200" x-text="formatNum(a.price)"></td>
              <td class="py-1.5 pr-3 font-mono">
                <template x-if="a.kind === 'buy' && positionFor(a)">
                  <span>
                    <span :class="positionFor(a).pct >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="(positionFor(a).pct >= 0 ? '+' : '') + positionFor(a).pct.toFixed(2) + '%'"></span>
                    <span class="text-slate-500" x-text="positionFor(a).open ? ' (berjalan, harga terakhir ' + formatNum(positionFor(a).exit) + ')' : ' (jual ' + formatNum(positionFor(a).exit) + ' • ' + positionFor(a).exitLabel + ')'"></span>
                  </span>
                </template>
              </td>
              <td class="py-1.5 pr-3 font-mono">
                <template x-if="a.kind === 'buy' && lockedResults[a.id]">
                  <span>
                    <template x-if="lockedResults[a.id].exit">
                      <span>
                        <span :class="lockedResults[a.id].exit.pct >= 0 ? 'text-emerald-300' : 'text-rose-300'"
                              x-text="'jual ' + formatNum(lockedResults[a.id].exit.price) + ' (' + (lockedResults[a.id].exit.pct >= 0 ? '+' : '') + lockedResults[a.id].exit.pct.toFixed(2) + '%)'"></span>
                        <span class="text-slate-500" x-text="' ' + lockedResults[a.id].exit.time.slice(5, 16) + (lockedResults[a.id].exit.gap ? ' (gap)' : '')"></span>
                      </span>
                    </template>
                    <template x-if="!lockedResults[a.id].exit">
                      <span class="text-sky-300" x-text="'masih jalan • stop ' + formatNum(lockedResults[a.id].stop_now) + ' (' + (lockedResults[a.id].last.pct >= 0 ? '+' : '') + lockedResults[a.id].last.pct.toFixed(2) + '% skrg)'"></span>
                    </template>
                    <span class="text-slate-500" x-text="' • puncak +' + lockedResults[a.id].peak.pct.toFixed(1) + '%' + (lockedResults[a.id].tiered?.since ? ' • rapat ' + lockedResults[a.id].tiered.since.slice(5, 16) : '')"></span>
                  </span>
                </template>
              </td>
              <td x-show="!isLockedSettings" class="py-1.5 pr-3 font-mono">
                <template x-if="a.kind === 'buy' && trailing[a.id]">
                  <span>
                    <template x-if="trailing[a.id].exit">
                      <span>
                        <span :class="trailing[a.id].exit.pct >= 0 ? 'text-emerald-300' : 'text-rose-300'"
                              x-text="'jual ' + formatNum(trailing[a.id].exit.price) + ' (' + (trailing[a.id].exit.pct >= 0 ? '+' : '') + trailing[a.id].exit.pct.toFixed(2) + '%)'"></span>
                        <span class="text-slate-500" x-text="' ' + trailing[a.id].exit.time.slice(5, 16) + (trailing[a.id].exit.gap ? ' (gap)' : '')"></span>
                      </span>
                    </template>
                    <template x-if="!trailing[a.id].exit">
                      <span class="text-sky-300" x-text="'masih jalan • ' + (trailing[a.id].stop_now ? 'stop sekarang ' + formatNum(trailing[a.id].stop_now) : 'belum ada stop') + ' (' + (trailing[a.id].last.pct >= 0 ? '+' : '') + trailing[a.id].last.pct.toFixed(2) + '% skrg)'"></span>
                    </template>
                    <span x-show="trailing[a.id].activation" class="text-orange-300"
                          x-text="trailing[a.id].activation?.since ? ' • aktif ' + trailing[a.id].activation.since.slice(5, 16) : ' • trailing tidak pernah aktif'"></span>
                    <span x-show="trailing[a.id].tiered && trailing[a.id].tiered.since" class="text-orange-300" x-text="' • rapat sejak ' + (trailing[a.id].tiered?.since || '').slice(5, 16)"></span>
                    <span class="text-slate-500" x-text="' • puncak ' + formatNum(trailing[a.id].peak.price) + ' (+' + trailing[a.id].peak.pct.toFixed(1) + '%) • data ' + trailing[a.id].source"></span>
                  </span>
                </template>
              </td>
              <td class="py-1.5 pr-3">
                <input type="text" maxlength="255" list="patternOptions" :value="a.note || ''" @change="saveNote(a, $event.target.value)"
                       :placeholder="a.kind === 'buy' ? 'pola, mis. jenuh jual' : 'catatan'"
                       class="w-full border border-slate-700 hover:border-slate-500 focus:border-cyan-500 rounded px-1.5 py-0.5 text-xs"
                       style="min-width:170px;background:#0b1120;color:#e2e8f0">
              </td>
              <td class="py-1.5 text-right whitespace-nowrap">
                <button type="button" x-show="a.kind === 'buy'" @click="toggleFocus(a)" class="mr-2"
                        :class="focusBuyId === a.id ? 'text-cyan-300' : 'text-slate-500 hover:text-cyan-300'"
                        :title="focusBuyId === a.id ? 'Tampilkan semua tanda' : 'Fokus: tampilkan garis & TS tanda ini saja di chart'">
                  <x-heroicon-o-eye class="w-3.5 h-3.5" />
                </button>
                <button type="button" @click="deleteAnnotation(a)" class="hover:text-rose-300 inline-flex items-center gap-1"
                        :class="pendingDeleteId === a.id ? 'text-rose-400' : 'text-slate-500'" title="Hapus tanda (klik 2x)">
                  <span x-show="pendingDeleteId === a.id" class="text-[11px]">klik lagi</span>
                  <x-heroicon-o-trash class="w-3.5 h-3.5" />
                </button>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
      <datalist id="patternOptions">
        <template x-for="o in patternOptions" :key="o"><option :value="o"></option></template>
      </datalist>
      <p class="text-[11px] text-slate-500 mt-2">Hasil posisi belum dipotong biaya. Tanda disimpan per saham dan muncul di semua trade {{ $ticker }}.
        Klik ikon mata untuk melihat garis & TS satu tanda saja di chart.</p>

      <template x-if="positionJournal.length">
        <div class="mt-4">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
            <h3 class="text-xs font-semibold text-slate-300">Jurnal kotak Posisi (masuk → keluar)</h3>
            <p class="text-[11px] text-slate-400" x-show="positionJournalSummary">
              <span x-text="positionJournalSummary?.n"></span> posisi • rata-rata
              <span :class="(positionJournalSummary?.avg ?? 0) >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="((positionJournalSummary?.avg ?? 0) >= 0 ? '+' : '') + (positionJournalSummary?.avg ?? 0).toFixed(2) + '%'"></span>
              • untung <span x-text="positionJournalSummary?.win"></span>%
            </p>
          </div>
          <table class="w-full text-xs">
            <thead>
              <tr class="text-slate-500 border-b border-slate-800">
                <th class="text-left py-1 pr-3 font-medium">Masuk</th>
                <th class="text-left py-1 pr-3 font-medium">Rencana</th>
                <th class="text-left py-1 pr-3 font-medium">Keluar</th>
                <th class="text-right py-1 pr-3 font-medium">Hasil</th>
                <th class="text-left py-1 pr-3 font-medium">Pola / catatan</th>
                <th class="py-1"></th>
              </tr>
            </thead>
            <tbody>
              <template x-for="p in positionJournal" :key="p.id">
                <tr class="border-b border-slate-800/60" :class="selectedPositionId === p.id ? 'bg-emerald-500/10' : ''">
                  <td class="py-1.5 pr-3 font-mono whitespace-nowrap">
                    <span class="text-slate-300" x-text="(p.bar_time ? p.bar_time.slice(0, 16) : p.bar_date)"></span>
                    <span class="text-slate-100" x-text="' @' + formatNum(p.price)"></span>
                  </td>
                  <td class="py-1.5 pr-3 font-mono text-slate-400 whitespace-nowrap"
                      x-text="'T ' + formatNum(p.meta.tp) + ' (+' + ((p.meta.tp / p.price - 1) * 100).toFixed(1) + '%) • S ' + formatNum(p.meta.sl) + ' (' + ((p.meta.sl / p.price - 1) * 100).toFixed(1) + '%)' + (p.meta.trail_pct > 0 ? ' • TS ' + p.meta.trail_pct + '%' : '')"></td>
                  <td class="py-1.5 pr-3 font-mono">
                    <template x-if="positionResults[p.id]?.exit">
                      <span>
                        <span class="text-slate-300" x-text="positionResults[p.id].exit.time.slice(0, 16) + ' @' + formatNum(positionResults[p.id].exit.price)"></span>
                        <span class="text-slate-500" x-text="' • ' + positionReasonLabel(p)"></span>
                      </span>
                    </template>
                    <template x-if="positionResults[p.id] && !positionResults[p.id].exit">
                      <span class="text-sky-300" x-text="'masih jalan' + (positionResults[p.id].stop_now ? ' • stop ' + formatNum(positionResults[p.id].stop_now) : '')"></span>
                    </template>
                  </td>
                  <td class="py-1.5 pr-3 text-right font-mono" :class="(positionResultPct(p) ?? 0) >= 0 ? 'text-emerald-300' : 'text-rose-300'"
                      x-text="positionResultPct(p) === null ? '-' : ((positionResultPct(p) >= 0 ? '+' : '') + positionResultPct(p).toFixed(2) + '%')"></td>
                  <td class="py-1.5 pr-3">
                    <input type="text" maxlength="255" list="patternOptions" :value="p.note || ''" @change="saveNote(p, $event.target.value)" placeholder="pola, mis. jenuh jual"
                           class="w-full border border-slate-700 hover:border-slate-500 focus:border-cyan-500 rounded px-1.5 py-0.5 text-xs"
                           style="min-width:170px;background:#0b1120;color:#e2e8f0">
                  </td>
                  <td class="py-1.5 text-right whitespace-nowrap">
                    <button type="button" @click="focusPosition(p)" class="mr-2 text-slate-500 hover:text-emerald-300" title="Tampilkan & pilih kotak ini di chart">
                      <x-heroicon-o-eye class="w-3.5 h-3.5" />
                    </button>
                    <button type="button" @click="deleteAnnotation(p)" class="hover:text-rose-300 inline-flex items-center gap-1"
                            :class="pendingDeleteId === p.id ? 'text-rose-400' : 'text-slate-500'" title="Hapus kotak (klik 2x)">
                      <span x-show="pendingDeleteId === p.id" class="text-[11px]">klik lagi</span>
                      <x-heroicon-o-trash class="w-3.5 h-3.5" />
                    </button>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
          <p class="text-[11px] text-slate-500 mt-1">Keluar dihitung dari data 5 menit: stop/trailing dicek dulu, baru target (kalau kena di bar yang sama, dianggap stop duluan). Trailing diukur dari harga tertinggi sejak masuk. Belum termasuk biaya.</p>
        </div>
      </template>

      <template x-if="patternSummary.length">
        <div class="mt-4">
          <h3 class="text-xs font-semibold text-slate-300 mb-1.5">Ringkasan per pola (aturan terkunci)</h3>
          <table class="w-full text-xs">
            <thead>
              <tr class="text-slate-500 border-b border-slate-800">
                <th class="text-left py-1 pr-3 font-medium">Pola</th>
                <th class="text-right py-1 pr-3 font-medium">Tanda</th>
                <th class="text-right py-1 pr-3 font-medium">Uji maju</th>
                <th class="text-right py-1 pr-3 font-medium">Rata-rata</th>
                <th class="text-right py-1 pr-3 font-medium">Untung</th>
                <th class="text-left py-1 font-medium">Kapan saja</th>
              </tr>
            </thead>
            <tbody>
              <template x-for="g in patternSummary" :key="g.pola">
                <tr class="border-b border-slate-800/60">
                  <td class="py-1 pr-3 text-slate-200" x-text="g.pola"></td>
                  <td class="py-1 pr-3 text-right font-mono" x-text="g.n"></td>
                  <td class="py-1 pr-3 text-right font-mono text-emerald-300" x-text="g.fwd"></td>
                  <td class="py-1 pr-3 text-right font-mono" :class="g.avg >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="(g.avg >= 0 ? '+' : '') + g.avg.toFixed(2) + '%'"></td>
                  <td class="py-1 pr-3 text-right font-mono" x-text="g.winPct + '%'"></td>
                  <td class="py-1 font-mono text-slate-400" x-text="g.dates.join(', ')"></td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </template>
    </div>
  </div>

  {{-- ── STRATEGY AUDIT & NOTES CARD ── --}}
  <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
    <div class="glass-card rounded-2xl p-4 border border-slate-800 space-y-3">
      <h2 class="text-sm font-bold text-slate-200 flex items-center gap-2">
        🛡️ Protokol Strategi & Audit Sinyal
      </h2>
      <div class="grid grid-cols-2 gap-2.5 text-xs">
        <div class="rounded-xl bg-slate-900/70 border border-slate-800 p-2.5">
          <p class="text-slate-500 text-[11px]">Aturan Trailing Stop</p>
          <p class="text-slate-200 font-semibold mt-0.5"
             x-text="'Pullback ' + levels.trailing_pullback_pct + '% (aktif saat profit ≥ +' + levels.trailing_activation_pct + '%)'"></p>
        </div>
        <div class="rounded-xl bg-slate-900/70 border border-slate-800 p-2.5">
          <p class="text-slate-500 text-[11px]">Grade & Skor DSS</p>
          <p class="text-slate-200 font-semibold mt-0.5">
            {{ strtoupper((string) ($trade->signal_quality ?? '—')) }}
            @if($trade->dss_score)
              (Skor {{ number_format((float) $trade->dss_score, 0) }})
            @endif
          </p>
        </div>
        <div class="rounded-xl bg-slate-900/70 border border-slate-800 p-2.5">
          <p class="text-slate-500 text-[11px]">Vol Ratio / Lower Wick</p>
          <p class="text-slate-200 font-semibold mt-0.5">
            {{ isset($snapshot['vol_ratio_ma20']) ? number_format((float) $snapshot['vol_ratio_ma20'], 2) . 'x' : (isset($snapshot['vol_ratio']) ? number_format((float) $snapshot['vol_ratio'], 2) . 'x' : '—') }}
            /
            {{ isset($snapshot['lower_wick_pct']) ? number_format((float) $snapshot['lower_wick_pct'], 2) . '%' : '—' }}
          </p>
        </div>
        <div class="rounded-xl bg-slate-900/70 border border-slate-800 p-2.5">
          <p class="text-slate-500 text-[11px]">Holding Days / Exit</p>
          <p class="text-slate-200 font-semibold mt-0.5">
            {{ $trade->holding_days !== null ? $trade->holding_days . ' hari' : 'Berjalan' }}
            @if($trade->closed_at)
              • {{ $trade->closed_at->timezone('Asia/Jakarta')->format('d M Y H:i') }} WIB
            @endif
          </p>
        </div>
        @if($trade->honest_method)
        <div class="col-span-2 rounded-xl bg-amber-500/10 border border-amber-500/30 p-3 space-y-1.5">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-[11px] font-semibold text-amber-200 uppercase tracking-wider">
              Audit P&amp;L Jujur (15m Kronologis)
            </p>
            <span class="text-[10px] font-mono text-amber-300/80">{{ $trade->honest_method }}</span>
          </div>
          @if($trade->honest_pnl_percent_net !== null)
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-1 text-[11px]">
              <div>
                <p class="text-slate-400">Exit Jujur</p>
                <p class="font-mono font-semibold text-slate-100">Rp {{ number_format((float) $trade->honest_exit_price, 0, ',', '.') }}</p>
              </div>
              <div>
                <p class="text-slate-400">Waktu / Hasil</p>
                <p class="font-mono text-slate-200">
                  {{ $trade->honest_exit_at?->format('d M y H:i') }} · {{ $trade->honest_result }}
                </p>
              </div>
              <div>
                <p class="text-slate-400">Jujur Kotor</p>
                <p class="font-mono font-semibold {{ (float) $trade->honest_pnl_percent >= 0 ? 'text-emerald-400' : 'text-rose-400' }}">
                  {{ (float) $trade->honest_pnl_percent >= 0 ? '+' : '' }}{{ number_format((float) $trade->honest_pnl_percent, 2) }}%
                </p>
              </div>
              <div>
                <p class="text-slate-400">Jujur Net (-{{ number_format((float) ($trade->honest_fee_pct ?? 0.8), 1) }}%)</p>
                <p class="font-mono font-bold {{ (float) $trade->honest_pnl_percent_net >= 0 ? 'text-emerald-400' : 'text-rose-400' }}">
                  {{ (float) $trade->honest_pnl_percent_net >= 0 ? '+' : '' }}{{ number_format((float) $trade->honest_pnl_percent_net, 2) }}%
                </p>
              </div>
            </div>
          @endif
          @if($trade->honest_note)
            <p class="text-[11px] text-amber-200/90 pt-1 border-t border-amber-500/20">
              Catatan audit: {{ $trade->honest_note }}
            </p>
          @endif
        </div>
        @endif
        <template x-if="payload.foreign_flow">
          <div class="col-span-2 rounded-xl bg-slate-900/70 border border-slate-800 p-2.5 flex flex-wrap items-center justify-between gap-2">
            <div>
              <p class="text-slate-500 text-[11px]">Arus Dana Asing Resmi BEI (5 Hari)</p>
              <p class="text-slate-200 font-mono font-semibold mt-0.5" x-text="payload.foreign_flow.summary_text"></p>
            </div>
            <span class="px-2 py-0.5 rounded-md border text-[11px]"
                  :class="payload.foreign_flow.badge_class"
                  x-text="payload.foreign_flow.label"></span>
          </div>
        </template>
      </div>
    </div>

    <div class="glass-card rounded-2xl p-4 border border-slate-800 space-y-2.5">
      <h2 class="text-sm font-bold text-slate-200">📝 Catatan Eksekusi Trade</h2>
      <p class="text-xs text-slate-300 leading-relaxed whitespace-pre-line">
        {{ $trade->notes ?: 'Belum ada catatan khusus untuk trade ini.' }}
      </p>
      @if(!empty($snapshot))
        <div class="pt-2 border-t border-slate-800 flex flex-wrap gap-1.5">
          @foreach($snapshot as $k => $v)
            @if(is_scalar($v))
              <span class="px-2 py-0.5 rounded-md bg-slate-900 border border-slate-800 text-[10px] text-slate-400 font-mono">
                {{ $k }}: <strong class="text-slate-200">{{ $v }}</strong>
              </span>
            @endif
          @endforeach
        </div>
      @endif
    </div>
  </div>

  {{-- ── KATALIS & RISIKO BERITA TERFILTER (Pilar 1+2+3) ── --}}
  <div class="glass-card rounded-2xl p-4 border border-slate-800 space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="text-sm font-bold text-slate-200 flex items-center gap-2">
        📰 Katalis & Risiko Berita Terkait {{ $ticker }}
        <template x-if="payload.news_summary && payload.news_summary.badge !== 'NONE'">
          <span class="px-2 py-0.5 rounded-md border text-[11px]"
                :class="payload.news_summary.badge_class"
                x-text="payload.news_summary.label"></span>
        </template>
      </h2>
      <span class="text-[11px] text-slate-500"
            x-text="payload.news_summary ? (payload.news_summary.counts.total_relevant + ' berita relevan • ' + payload.news_summary.counts.filtered_noise + ' noise dibuang') : ''"></span>
    </div>

    <template x-if="!payload.news_summary || !payload.news_summary.events || payload.news_summary.events.length === 0">
      <p class="text-xs text-slate-500">Tidak ada katalis atau risiko berita signifikan dalam 30 hari sekitar trade ini.</p>
    </template>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-2.5" x-show="payload.news_summary && payload.news_summary.events && payload.news_summary.events.length > 0">
      <template x-for="ev in (payload.news_summary?.events || [])" :key="ev.id">
        <div class="rounded-xl bg-slate-900/70 border border-slate-800 p-3 flex flex-col justify-between gap-1.5">
          <div class="flex items-center justify-between gap-2">
            <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold border"
                  :class="ev.tag === 'SUSPENSION_ALERT' ? 'bg-rose-600/25 text-rose-200 border-rose-500/60'
                    : (ev.tag === 'HARD_RISK' ? 'bg-rose-500/15 text-rose-300 border-rose-500/40'
                    : (ev.tag === 'CATALYST' ? 'bg-emerald-500/15 text-emerald-300 border-emerald-500/40'
                    : 'bg-amber-500/15 text-amber-300 border-amber-500/40'))"
                  x-text="ev.label"></span>
            <span class="text-[10px] text-slate-500 font-mono" x-text="ev.published_at || ev.date"></span>
          </div>
          <p class="text-xs text-slate-200 leading-snug" x-text="ev.title"></p>
        </div>
      </template>
    </div>
  </div>

  {{-- ── QUICK CLOSE MODAL (ONLY IF OPEN) ── --}}
  @if($isOpen)
    <div x-show="showCloseModal" x-cloak
         class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 backdrop-blur-xs p-4">
      <div @click.away="showCloseModal = false"
           class="w-full max-w-md rounded-2xl bg-slate-900 border border-slate-700 p-5 space-y-4 shadow-2xl">
        <div class="flex items-center justify-between">
          <h3 class="text-base font-bold text-slate-100">Tutup Posisi {{ $ticker }}</h3>
          <button type="button" @click="showCloseModal = false" class="text-slate-400 hover:text-slate-200">✕</button>
        </div>
        <form method="POST" action="{{ route('trades.close', $trade) }}" class="space-y-3">
          @csrf
          <div>
            <label class="block text-xs text-slate-400 mb-1">Harga Exit (Rp)</label>
            <input type="number" step="0.01" name="exit_price" required
                   :value="displayPrice"
                   class="w-full rounded-xl bg-slate-950 border border-slate-700 px-3 py-2 text-sm text-slate-100">
          </div>
          <div>
            <label class="block text-xs text-slate-400 mb-1">Alasan Exit</label>
            <select name="result" required
                    class="w-full rounded-xl bg-slate-950 border border-slate-700 px-3 py-2 text-sm text-slate-100">
              <option value="trailing_stop">Trailing Stop</option>
              <option value="hit_target_1">Hit Target 1 (TP1)</option>
              <option value="hit_target_2">Hit Target 2 (TP2)</option>
              <option value="stop_loss">Stop Loss (SL)</option>
              <option value="time_target">Target Waktu (10 Hari)</option>
              <option value="manual_close">Manual Close</option>
            </select>
          </div>
          <div>
            <label class="block text-xs text-slate-400 mb-1">Catatan (Opsional)</label>
            <input type="text" name="notes" placeholder="Catatan penutupan..."
                   class="w-full rounded-xl bg-slate-950 border border-slate-700 px-3 py-2 text-sm text-slate-100">
          </div>
          <div class="flex justify-end gap-2 pt-2">
            <button type="button" @click="showCloseModal = false"
                    class="px-4 py-2 rounded-xl bg-slate-800 text-slate-300 text-xs font-semibold">Batal</button>
            <button type="submit"
                    class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-500 text-white text-xs font-semibold">Simpan & Tutup</button>
          </div>
        </form>
      </div>
    </div>
  @endif
</div>

<script src="{{ asset('vendor/lightweight-charts.standalone.production.js') }}"></script>
<script>
function tradeDetailChart(cfg) {
  const INDICATOR_STORE = 'tradeChart.indicators.v1';
  const DEFAULT_INDICATORS = { ma20: true, ma50: false, ma200: false, bb: false, volume: true, rsi: true, macd: true };
  const loadIndicators = () => {
    try {
      const saved = JSON.parse(localStorage.getItem(INDICATOR_STORE) || 'null');
      return saved && typeof saved === 'object' ? { ...DEFAULT_INDICATORS, ...saved } : { ...DEFAULT_INDICATORS };
    } catch (e) {
      return { ...DEFAULT_INDICATORS };
    }
  };

  return {
    tradeId: cfg.tradeId,
    ticker: cfg.ticker,
    isOpen: cfg.isOpen,
    chartDataUrl: cfg.chartDataUrl,
    quoteUrl: cfg.quoteUrl,
    payload: cfg.initialPayload,
    timeframe: cfg.initialPayload.timeframe || '1d',
    hasIntraday: !!cfg.initialPayload.has_intraday,
    available: cfg.initialPayload.available_timeframes || { '1d': true, '15m': !!cfg.initialPayload.has_intraday },
    fallbackNotice: !!cfg.initialPayload.fallback_to_daily,
    levels: cfg.initialPayload.levels,
    loading: false,
    chartError: null,
    showCloseModal: false,
    hover: null,
    activeRange: 'trade',
    indicators: loadIndicators(),
    fullscreen: false,
    nativeFullscreen: false,
    annotationsUrl: cfg.annotationsUrl,
    trailingUrl: cfg.trailingUrl,
    positionsUrl: cfg.positionsUrl,
    positionResults: {},
    magnet: (() => { try { return localStorage.getItem('chart.magnet') !== '0'; } catch (e) { return true; } })(),
    ruler: (() => { try { return localStorage.getItem('chart.ruler') !== '0'; } catch (e) { return true; } })(),
    trailPct: (() => { try { return Number(localStorage.getItem('chart.trailPct')) || 5; } catch (e) { return 5; } })(),
    trailTrigger: (() => { try { return localStorage.getItem('chart.trailTrigger') || 'low'; } catch (e) { return 'low'; } })(),
    trailTiered: (() => { try { return localStorage.getItem('chart.trailTiered') !== '0'; } catch (e) { return true; } })(),
    tightAfter: (() => { try { return Number(localStorage.getItem('chart.tightAfter')) || 10; } catch (e) { return 10; } })(),
    tightPct: (() => { try { return Number(localStorage.getItem('chart.tightPct')) || 2.5; } catch (e) { return 2.5; } })(),
    trailActivate: (() => { try { return localStorage.getItem('chart.trailActivate') === '1'; } catch (e) { return false; } })(),
    activateAt: (() => { try { return Number(localStorage.getItem('chart.activateAt')) || 1; } catch (e) { return 1; } })(),
    preSl: (() => { try { const v = localStorage.getItem('chart.preSl'); return v === null ? 2 : (v === '' ? '' : Number(v)); } catch (e) { return 2; } })(),
    breakeven: (() => { try { return localStorage.getItem('chart.breakeven') === '1'; } catch (e) { return false; } })(),
    trailing: {},
    lockedResults: {},
    lockedRule: null,
    focusBuyId: null,
    trailSeries: [],
    rulerTip: null,
    csrf: cfg.csrf,
    annotateMode: null,
    annotations: [],
    lastClose: null,
    annotationError: '',
    baseMarkers: [],
    selectedPositionId: null,
    pendingDeleteId: null,
    noteDraft: '',
    posDrag: null,
    _posRaf: null,
    liveStatusText: 'Menunggu quote...',
    livePrice: null,
    pollTimer: null,
    resizeHandler: null,
    keyHandler: null,

    timeframeOptions: [
      { key: '5m', label: '5m', title: '5 menit' },
      { key: '15m', label: '15m', title: '15 menit' },
      { key: '1h', label: '1H', title: '1 jam (gabungan bar 15 menit)' },
      { key: '1d', label: '1D', title: 'Harian' },
      { key: '1w', label: '1W', title: 'Mingguan (gabungan harian)' },
    ],
    indicatorOptions: [
      { key: 'ma20', label: 'MA20', color: '#f59e0b' },
      { key: 'ma50', label: 'MA50', color: '#a3e635' },
      { key: 'ma200', label: 'MA200', color: '#e879f9' },
      { key: 'bb', label: 'Bollinger', color: 'rgba(56,189,248,0.8)' },
      { key: 'volume', label: 'Volume', color: 'rgba(148,163,184,0.8)' },
      { key: 'rsi', label: 'RSI', color: '#a78bfa' },
      { key: 'macd', label: 'MACD', color: '#38bdf8' },
    ],

    // Chart instances
    mainChart: null,
    rsiChart: null,
    macdChart: null,
    candleSeries: null,
    rsiSeries: null,
    macdLineSeries: null,
    trailingLineRef: null,
    candleIndex: null,
    newsByTime: null,

    get isIntraday() {
      return ['5m', '15m', '1h'].includes(this.timeframe);
    },

    get timeframeLabel() {
      return ({ '5m': '5 menit (WIB)', '15m': '15 menit (WIB)', '1h': '1 jam (WIB)', '1d': 'Harian', '1w': 'Mingguan' })[this.timeframe] || this.timeframe;
    },

    get rangeOptions() {
      return this.isIntraday
        ? [{ key: '1D', label: '1 hari' }, { key: '5D', label: '5 hari' }, { key: 'all', label: 'Semua' }]
        : [{ key: '1M', label: '1B' }, { key: '3M', label: '3B' }, { key: '6M', label: '6B' }, { key: '1Y', label: '1T' }, { key: 'all', label: 'Semua' }];
    },

    get mainHeight() {
      if (!this.fullscreen) return 420;
      const panes = (this.indicators.rsi ? 145 : 0) + (this.indicators.macd ? 145 : 0);
      return Math.max(320, window.innerHeight - 140 - panes);
    },

    get displayPrice() {
      if (this.isOpen) {
        if (this.livePrice && this.livePrice > 0) return this.livePrice;
        return this.payload.last_bar ? this.payload.last_bar.close : this.payload.trade.entry_price;
      }
      return this.payload.trade.exit_price || this.payload.trade.entry_price;
    },

    get displayPnlPct() {
      if (!this.isOpen && this.payload.trade.pnl_percent !== null) {
        return Number(this.payload.trade.pnl_percent);
      }
      const entry = Number(this.payload.trade.entry_price || 0);
      if (entry <= 0) return 0;
      return ((this.displayPrice - entry) / entry) * 100;
    },

    get displayPnlRp() {
      if (!this.isOpen && this.payload.trade.pnl_total !== null) {
        return Number(this.payload.trade.pnl_total);
      }
      const entry = Number(this.payload.trade.entry_price || 0);
      const shares = Number(this.payload.trade.lot_size || 0);
      return (this.displayPrice - entry) * shares;
    },

    get distanceToSlPct() {
      const p = Number(this.displayPrice || 0);
      const sl = Number(this.levels?.stop_loss || 0);
      if (p <= 0 || sl <= 0) return null;
      return ((sl - p) / p) * 100;
    },

    formatNum(v) {
      if (v === null || v === undefined || isNaN(v)) return '0';
      return Math.round(Number(v)).toLocaleString('id-ID');
    },

    formatVolume(v) {
      const n = Number(v || 0);
      if (n >= 1e9) return (n / 1e9).toFixed(2) + ' M';
      if (n >= 1e6) return (n / 1e6).toFixed(1) + ' jt';
      if (n >= 1e3) return (n / 1e3).toFixed(0) + ' rb';
      return String(Math.round(n));
    },

    formatTime(t) {
      if (typeof t === 'number') {
        // Waktu intraday disimpan sebagai jam dinding WIB yang diperlakukan sebagai UTC
        const d = new Date(t * 1000);
        const pad = (x) => String(x).padStart(2, '0');
        return `${pad(d.getUTCDate())}/${pad(d.getUTCMonth() + 1)} ${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}`;
      }
      if (typeof t === 'string') {
        const [y, m, d] = t.split('-');
        return this.timeframe === '1w' ? `Minggu ${d}/${m}/${y}` : `${d}/${m}/${y}`;
      }
      if (t && typeof t === 'object' && 'year' in t) {
        return `${String(t.day).padStart(2, '0')}/${String(t.month).padStart(2, '0')}/${t.year}`;
      }
      return '';
    },

    isAvailable(tf) {
      return !!(this.available && this.available[tf]);
    },

    init() {
      // Alpine memanggil init() otomatis; dulu x-init="init()" ikut memanggilnya lagi sehingga
      // chart digambar dua kali dan menumpuk (sumbu harga 'aneh' di panel RSI/MACD).
      if (this._initialized) return;
      this._initialized = true;
      this.keyHandler = (e) => { if (e.key === 'Escape' && this.fullscreen && !document.fullscreenElement) this.toggleFullscreen(); };
      window.addEventListener('keydown', this.keyHandler);
      document.addEventListener('fullscreenchange', () => {
        this.nativeFullscreen = document.fullscreenElement === this.$refs.chartCard;
        this.fullscreen = this.nativeFullscreen;
        this.rerender();
      });
      this.loadAnnotations();
      this.$nextTick(() => {
        this.renderCharts();
        if (this.isOpen) {
          this.fetchLiveQuote();
          this.pollTimer = setInterval(() => this.fetchLiveQuote(), 15000);
        }
      });
    },

    async switchTimeframe(tf) {
      if (this.loading || !this.isAvailable(tf) || tf === this.timeframe) return;
      this.loading = true;
      try {
        const res = await fetch(`${this.chartDataUrl}?tf=${tf}`, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        const data = await res.json();
        this.payload = data;
        this.timeframe = data.timeframe;
        this.levels = data.levels;
        this.available = data.available_timeframes || this.available;
        this.fallbackNotice = !!data.fallback_to_daily;
        this.activeRange = 'trade';
        this.rerender(false);
      } catch (e) {
        console.error('Failed to switch timeframe:', e);
      } finally {
        this.loading = false;
      }
    },

    toggleIndicator(key) {
      this.indicators[key] = !this.indicators[key];
      try { localStorage.setItem(INDICATOR_STORE, JSON.stringify(this.indicators)); } catch (e) { /* opsional */ }
      this.rerender();
    },

    // Layar penuh memakai Fullscreen API browser (lapisan paling atas, tidak tertutup sidebar/topbar).
    // Fallback ke mode CSS kalau API tidak tersedia.
    toggleFullscreen() {
      const card = this.$refs.chartCard;
      const cssFallback = () => {
        this.nativeFullscreen = false;
        this.fullscreen = !this.fullscreen;
        document.body.style.overflow = this.fullscreen ? 'hidden' : '';
        this.rerender();
      };
      if (document.fullscreenElement) { document.exitFullscreen(); return; }
      if (!this.fullscreen && card && card.requestFullscreen && document.fullscreenEnabled) {
        // state & render diurus listener 'fullscreenchange'; kalau browser menolak, pakai mode CSS
        let settled = false;
        const req = card.requestFullscreen();
        if (req && req.then) req.then(() => { settled = true; }).catch(() => { settled = true; cssFallback(); });
        // Beberapa browser tertanam tidak pernah menjawab permintaan ini: pakai mode CSS setelah 0,5 detik
        setTimeout(() => { if (!settled && !document.fullscreenElement && !this.fullscreen) cssFallback(); }, 500);
        return;
      }
      cssFallback();
    },

    // keepView=true: pertahankan zoom/geser yang sedang dilihat (ganti indikator / layar penuh).
    rerender(keepView = true) {
      const keepRange = keepView && this.mainChart ? this.mainChart.timeScale().getVisibleLogicalRange() : null;
      this.destroyCharts();
      this.$nextTick(() => {
        this.renderCharts();
        if (keepRange && this.mainChart) {
          this.mainChart.timeScale().setVisibleLogicalRange(keepRange);
        }
      });
    },

    applyRange(key) {
      this.activeRange = key;
      const ts = this.mainChart?.timeScale();
      const candles = this.payload.candles || [];
      if (!ts || candles.length === 0) return;
      const last = candles.length - 1;

      if (key === 'all') {
        ts.fitContent();
        return;
      }

      if (key === 'trade') {
        const entryDate = this.payload.trade.entry_date;
        const exitDate = this.payload.trade.exit_date || null;
        const idxOf = (dateStr, fallback) => {
          if (!dateStr) return fallback;
          const i = candles.findIndex((c) => this.dateOf(c.time) >= dateStr);
          return i < 0 ? fallback : i;
        };
        const from = idxOf(entryDate, last);
        const to = exitDate ? idxOf(exitDate, last) : last;
        const pad = this.isIntraday ? 40 : (this.timeframe === '1w' ? 12 : 45);
        ts.setVisibleLogicalRange({ from: Math.max(0, from - pad), to: Math.min(last + 3, to + Math.ceil(pad / 2)) });
        return;
      }

      const lastDate = this.dateOf(candles[last].time);
      const d = new Date(lastDate + 'T00:00:00Z');
      const days = { '1D': 1, '5D': 7, '1M': 31, '3M': 92, '6M': 183, '1Y': 366 }[key] || 92;
      d.setUTCDate(d.getUTCDate() - days);
      const startStr = d.toISOString().slice(0, 10);
      let from = candles.findIndex((c) => this.dateOf(c.time) > startStr);
      if (key === '1D') {
        from = candles.findIndex((c) => this.dateOf(c.time) === lastDate);
      }
      ts.setVisibleLogicalRange({ from: Math.max(0, from), to: last + 2 });
    },

    dateOf(t) {
      if (typeof t === 'number') return new Date(t * 1000).toISOString().slice(0, 10);
      return String(t);
    },

    destroyCharts() {
      if (this.resizeHandler) {
        window.removeEventListener('resize', this.resizeHandler);
        this.resizeHandler = null;
      }
      if (this.mainChart) { this.mainChart.remove(); this.mainChart = null; }
      if (this.rsiChart) { this.rsiChart.remove(); this.rsiChart = null; }
      if (this.macdChart) { this.macdChart.remove(); this.macdChart = null; }
      this.candleSeries = null;
      this.rsiSeries = null;
      this.macdLineSeries = null;
      this.trailingLineRef = null;
    },

    // Isi series indikator dengan titik kosong (whitespace) untuk setiap waktu candle, supaya indeks
    // logis semua panel sama persis -> zoom/geser/kursor sejajar walau RSI/MACD mulai lebih lambat.
    padToCandles(points) {
      const map = new Map((points || []).map((p) => [String(p.time), p]));
      return (this.payload.candles || []).map((c) => map.get(String(c.time)) || { time: c.time });
    },

    renderCharts(attempt = 0) {
      if (typeof LightweightCharts === 'undefined') {
        if (attempt < 20) {
          setTimeout(() => this.renderCharts(attempt + 1), 150);
        } else {
          this.chartError = 'Library chart gagal dimuat. Coba refresh halaman (Cmd+Shift+R).';
        }
        return;
      }

      const mainEl = document.getElementById('tradeMainChart');
      const rsiEl = document.getElementById('tradeRsiChart');
      const macdEl = document.getElementById('tradeMacdChart');
      if (!mainEl) return;

      this.chartError = null;
      const width = mainEl.clientWidth || mainEl.parentElement?.clientWidth || 900;
      const LC = LightweightCharts;

      try {
        const baseOptions = {
          layout: { background: { type: 'solid', color: '#0b1120' }, textColor: '#94a3b8', fontSize: 11 },
          grid: { vertLines: { color: 'rgba(51, 65, 85, 0.22)' }, horzLines: { color: 'rgba(51, 65, 85, 0.22)' } },
          crosshair: {
            mode: LC.CrosshairMode.Normal,
            vertLine: { color: 'rgba(148, 163, 184, 0.45)', style: LC.LineStyle.Dashed, labelBackgroundColor: '#1e293b' },
            horzLine: { color: 'rgba(148, 163, 184, 0.45)', style: LC.LineStyle.Dashed, labelBackgroundColor: '#1e293b' },
          },
          rightPriceScale: { borderColor: 'rgba(51, 65, 85, 0.6)', minimumWidth: 72 },
          timeScale: { borderColor: 'rgba(51, 65, 85, 0.6)', timeVisible: this.isIntraday, secondsVisible: false, rightOffset: 4 },
          localization: { priceFormatter: (p) => Number(p).toLocaleString('id-ID', { maximumFractionDigits: p < 100 ? 2 : 0 }) },
        };
        const candles = this.payload.candles || [];
        this.candleIndex = new Map(candles.map((c, i) => [String(c.time), i]));

        // 1. Panel harga
        this.mainChart = LC.createChart(mainEl, { ...baseOptions, width, height: this.mainHeight });
        this.candleSeries = this.mainChart.addCandlestickSeries({
          upColor: '#10b981', downColor: '#f43f5e', borderVisible: false,
          wickUpColor: '#10b981', wickDownColor: '#f43f5e',
          priceLineVisible: false,
        });
        this.candleSeries.priceScale().applyOptions({
          scaleMargins: { top: 0.06, bottom: this.indicators.volume ? 0.24 : 0.06 },
        });
        this.candleSeries.setData(candles);

        // Penanda: buang field tambahan (news) sebelum diberikan ke library
        this.newsByTime = new Map();
        const markers = (this.payload.markers || []).map((m) => {
          if (m.news) this.newsByTime.set(String(m.time), m.news);
          const { news, ...rest } = m;
          return rest;
        });
        this.baseMarkers = markers;
        this.applyMarkers();

        // Mode tandai: klik candle -> simpan tanda beli/jual/catatan
        this.mainChart.subscribeClick((param) => {
          if (!this.annotateMode || !param || param.time === undefined) return;
          if (this.annotateMode === 'position') { this.addPositionAt(param); return; }
          this.addAnnotationAt(param);
        });
        // Gambar ulang kotak posisi saat chart digeser/di-zoom
        this.mainChart.timeScale().subscribeVisibleLogicalRangeChange(() => this.drawPositions());

        if (this.indicators.volume) {
          const volSeries = this.mainChart.addHistogramSeries({ priceFormat: { type: 'volume' }, priceScaleId: 'vol', lastValueVisible: false, priceLineVisible: false });
          volSeries.priceScale().applyOptions({ scaleMargins: { top: 0.80, bottom: 0 }, visible: false });
          volSeries.setData(this.payload.volume || []);
        }

        const addLine = (data, opts) => {
          if (!Array.isArray(data) || data.length === 0) return null;
          const s = this.mainChart.addLineSeries({ priceLineVisible: false, lastValueVisible: false, crosshairMarkerVisible: false, ...opts });
          s.setData(data);
          return s;
        };
        if (this.indicators.ma20) addLine(this.payload.ma20, { color: '#f59e0b', lineWidth: 1.5 });
        if (this.indicators.ma50) addLine(this.payload.ma50, { color: '#a3e635', lineWidth: 1.5 });
        if (this.indicators.ma200) addLine(this.payload.ma200, { color: '#e879f9', lineWidth: 1.5 });
        if (this.indicators.bb) {
          addLine(this.payload.bb_upper, { color: 'rgba(56, 189, 248, 0.55)', lineWidth: 1, lineStyle: LC.LineStyle.Dotted });
          addLine(this.payload.bb_lower, { color: 'rgba(56, 189, 248, 0.55)', lineWidth: 1, lineStyle: LC.LineStyle.Dotted });
        }

        this.drawStrategyPriceLines();
        const charts = [this.mainChart];

        // 2. Panel RSI (skala dikunci 0-100)
        if (this.indicators.rsi && rsiEl) {
          this.rsiChart = LC.createChart(rsiEl, { ...baseOptions, width, height: 120 });
          this.rsiSeries = this.rsiChart.addLineSeries({
            color: '#a78bfa', lineWidth: 2, priceLineVisible: false, lastValueVisible: true,
            autoscaleInfoProvider: () => ({ priceRange: { minValue: 0, maxValue: 100 } }),
          });
          this.rsiSeries.priceScale().applyOptions({ scaleMargins: { top: 0.08, bottom: 0.08 } });
          this.rsiSeries.setData(this.padToCandles(this.payload.rsi14));
          this.rsiSeries.createPriceLine({ price: 60, color: 'rgba(16, 185, 129, 0.5)', lineWidth: 1, lineStyle: LC.LineStyle.Dashed, axisLabelVisible: true, title: '' });
          this.rsiSeries.createPriceLine({ price: 30, color: 'rgba(244, 63, 94, 0.55)', lineWidth: 1, lineStyle: LC.LineStyle.Dashed, axisLabelVisible: true, title: '' });
          charts.push(this.rsiChart);
        }

        // 3. Panel MACD
        if (this.indicators.macd && macdEl) {
          this.macdChart = LC.createChart(macdEl, { ...baseOptions, width, height: 120 });
          const hist = this.macdChart.addHistogramSeries({ priceLineVisible: false, lastValueVisible: false });
          hist.setData(this.padToCandles(this.payload.macd?.histogram));
          this.macdLineSeries = this.macdChart.addLineSeries({ color: '#38bdf8', lineWidth: 1.5, priceLineVisible: false, lastValueVisible: false });
          this.macdLineSeries.setData(this.padToCandles(this.payload.macd?.macd));
          const sig = this.macdChart.addLineSeries({ color: '#fb923c', lineWidth: 1.5, priceLineVisible: false, lastValueVisible: false });
          sig.setData(this.padToCandles(this.payload.macd?.signal));
          charts.push(this.macdChart);
        }

        // Hanya panel paling bawah yang menampilkan sumbu waktu
        charts.forEach((c, i) => c.timeScale().applyOptions({ visible: i === charts.length - 1 }));

        // Sinkron zoom/geser antar panel (indeks logis sama karena padding whitespace)
        let syncing = false;
        charts.forEach((src) => {
          src.timeScale().subscribeVisibleLogicalRangeChange((range) => {
            if (syncing || !range) return;
            syncing = true;
            charts.forEach((dst) => { if (dst !== src) dst.timeScale().setVisibleLogicalRange(range); });
            syncing = false;
          });
        });

        // Sinkron kursor + info hover
        const seriesOf = new Map([[this.mainChart, this.candleSeries], [this.rsiChart, this.rsiSeries], [this.macdChart, this.macdLineSeries]]);
        charts.forEach((src) => {
          src.subscribeCrosshairMove((param) => {
            if (syncing) return;
            if (Alpine.raw(src) === Alpine.raw(this.mainChart)) this.updateRuler(param);
            if (!param || param.time === undefined) {
              this.hover = null;
              charts.forEach((dst) => { if (dst !== src && dst.clearCrosshairPosition) dst.clearCrosshairPosition(); });
              return;
            }
            this.updateHover(param.time);
            syncing = true;
            charts.forEach((dst) => {
              const s = seriesOf.get(dst);
              if (dst !== src && s && dst.setCrosshairPosition) {
                const v = this.valueAt(s, param.time);
                if (v !== null) dst.setCrosshairPosition(v, param.time, s); else dst.clearCrosshairPosition();
              }
            });
            syncing = false;
          });
        });

        this.applyRange(this.activeRange || 'trade');

        this.resizeHandler = () => {
          const w = mainEl.clientWidth || 800;
          charts.forEach((c) => c.applyOptions({ width: w }));
          this.drawPositions();
          if (this.fullscreen && this.mainChart) this.mainChart.applyOptions({ height: this.mainHeight });
        };
        window.addEventListener('resize', this.resizeHandler);
        // Lebar kontainer bisa berubah setelah render (mis. masuk/keluar layar penuh): sesuaikan sekali lagi
        setTimeout(() => { this.resizeHandler && this.resizeHandler(); this.drawPositions(); }, 60);
      } catch (err) {
        console.error('Chart render error:', err);
        this.chartError = 'Gagal merender chart: ' + (err?.message || err);
      }
    },

    // ── Tanda manual (beli/jual/catatan) ──────────────────────────────────────
    async loadAnnotations() {
      try {
        const res = await fetch(`${this.annotationsUrl}?code=${encodeURIComponent(this.ticker)}`, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        const data = await res.json();
        this.annotations = data.annotations || [];
        this.lastClose = data.last_close;
        this.applyMarkers();
        this.loadTrailing();
        this.loadPositionResults();
      } catch (e) { /* tidak fatal */ }
    },

    setAnnotateMode(kind) {
      this.annotateMode = this.annotateMode === kind ? null : kind;
      this.annotationError = '';
    },

    async addAnnotationAt(param) {
      const key = String(param.time);
      const i = this.candleIndex?.get(key);
      if (i === undefined) return;
      const c = this.payload.candles[i];
      const price = this.snapPrice(c, param.point ? this.candleSeries.coordinateToPrice(param.point.y) : null);
      let note = null;
      if (this.annotateMode === 'note') {
        note = (this.noteDraft || '').trim();
        if (!note) { this.annotationError = 'Tulis catatannya dulu di kotak sebelah tombol Catatan, baru klik candle.'; return; }
      }
      const isIntra = typeof c.time === 'number';
      const d = isIntra ? new Date(c.time * 1000) : null;
      const pad = (x) => String(x).padStart(2, '0');
      const barDate = isIntra ? `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}` : String(c.time);
      const barTime = isIntra ? `${barDate} ${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}:00` : null;
      try {
        const res = await fetch(this.annotationsUrl, {
          method: 'POST',
          headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf },
          body: JSON.stringify({ stock_code: this.ticker, kind: this.annotateMode, timeframe: this.timeframe, bar_date: barDate, bar_time: barTime, price, note }),
        });
        if (!res.ok) { this.annotationError = 'Gagal menyimpan tanda (' + res.status + ').'; return; }
        this.annotations.push(await res.json());
        this.annotations.sort((a, b) => (this.annoKey(a) < this.annoKey(b) ? -1 : 1));
        this.annotationError = '';
        if (this.annotateMode === 'note') this.noteDraft = '';
        this.applyMarkers();
        if (this.annotateMode === 'buy') this.loadTrailing();
      } catch (e) {
        this.annotationError = 'Gagal menyimpan tanda.';
      }
    },

    // Hapus 2 langkah (klik sekali = minta konfirmasi, klik lagi = hapus). confirm() tidak jalan di semua browser.
    async deleteAnnotation(a, now = false) {
      if (!now && this.pendingDeleteId !== a.id) {
        this.pendingDeleteId = a.id;
        clearTimeout(this._delTimer);
        this._delTimer = setTimeout(() => { this.pendingDeleteId = null; this.drawPositions(); }, 4000);
        this.drawPositions();
        return;
      }
      this.pendingDeleteId = null;
      const res = await fetch(`${this.annotationsUrl}/${a.id}`, { method: 'DELETE', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': this.csrf } });
      if (!res.ok && res.status !== 404) { this.annotationError = 'Gagal menghapus (' + res.status + ').'; return; }
      {
        this.annotations = this.annotations.filter((x) => x.id !== a.id);
        if (this.selectedPositionId === a.id) this.selectedPositionId = null;
        if (a.kind === 'buy') delete this.trailing[a.id];
        if (a.kind === 'position') delete this.positionResults[a.id];
        this.applyMarkers();
      }
    },

    annoKey(a) { return (a.bar_time || (a.bar_date + ' 99:99:99')) + '#' + String(a.id).padStart(9, '0'); },

    // Cari candle di timeframe saat ini untuk sebuah tanda
    annotationCandleTime(a) {
      const candles = this.payload.candles || [];
      if (!candles.length) return null;
      if (typeof candles[0].time === 'number') {
        const target = a.bar_time
          ? Date.UTC(+a.bar_time.slice(0, 4), +a.bar_time.slice(5, 7) - 1, +a.bar_time.slice(8, 10), +a.bar_time.slice(11, 13), +a.bar_time.slice(14, 16)) / 1000
          : Date.UTC(+a.bar_date.slice(0, 4), +a.bar_date.slice(5, 7) - 1, +a.bar_date.slice(8, 10), 23, 59) / 1000;
        let best = null;
        for (const c of candles) { if (c.time <= target && this.dateOf(c.time) === a.bar_date) best = c.time; }
        if (best === null) { const f = candles.find((c) => this.dateOf(c.time) === a.bar_date); best = f ? f.time : null; }
        return best;
      }
      let best = null;
      for (const c of candles) { if (String(c.time) <= a.bar_date) best = c.time; }
      return best;
    },

    applyMarkers() {
      if (!this.candleSeries) return;
      const mine = [];
      for (const a of this.annotations) {
        const t = this.annotationCandleTime(a);
        if (t === null) continue;
        if (a.kind === 'position') continue;
        if (a.kind === 'buy') mine.push({ time: t, position: 'belowBar', color: this.focusBuyId && this.focusBuyId !== a.id ? '#155e75' : '#22d3ee', shape: 'arrowUp', text: (this.focusBuyId && this.focusBuyId !== a.id) ? '' : 'B ' + this.formatNum(a.price) });
        else if (a.kind === 'sell') mine.push({ time: t, position: 'aboveBar', color: '#f472b6', shape: 'arrowDown', text: 'S ' + this.formatNum(a.price) });
        else mine.push({ time: t, position: 'aboveBar', color: '#fbbf24', shape: 'square', text: (a.note || 'catatan').slice(0, 18) });
      }
      // Jual otomatis (TS): beberapa tanda yang keluar di candle & harga yang sama digabung jadi satu penanda
      const ts = new Map();
      for (const a of this.annotations) {
        if (a.kind !== 'buy' || (this.focusBuyId && this.focusBuyId !== a.id)) continue;
        const r = this.trailing[a.id];
        if (!r || !r.exit) continue;
        const et = this.annotationCandleTime({ bar_date: r.exit.time.slice(0, 10), bar_time: r.exit.time.length > 10 ? r.exit.time : null });
        if (et === null) continue;
        const key = String(et) + '|' + r.exit.price;
        const cur = ts.get(key) || { time: et, price: r.exit.price, n: 0, pct: r.exit.pct };
        cur.n++; ts.set(key, cur);
      }
      for (const x of ts.values()) {
        mine.push({ time: x.time, position: 'aboveBar', color: '#fb923c', shape: 'arrowDown',
          text: 'TS ' + this.formatNum(x.price) + (x.n > 1 ? ' ×' + x.n : (this.focusBuyId ? ' (' + (x.pct >= 0 ? '+' : '') + x.pct.toFixed(1) + '%)' : '')) });
      }
      const all = [...(this.baseMarkers || []), ...mine].sort((x, y) => (x.time < y.time ? -1 : x.time > y.time ? 1 : 0));
      this.candleSeries.setMarkers(all);
      this.drawTrailLines();
      this.drawPositions();
    },

    // Posisi: tanda beli -> tanda jual berikutnya (atau harga terakhir bila belum ada)
    positionFor(a) {
      if (a.kind !== 'buy') return null;
      const k = this.annoKey(a);
      const sell = this.annotations.find((x) => x.kind === 'sell' && this.annoKey(x) > k);
      const exit = sell ? sell.price : (this.lastClose ?? null);
      if (!exit || !a.price) return null;
      return { exit, open: !sell, pct: (exit / a.price - 1) * 100, exitLabel: sell ? (sell.bar_time ? sell.bar_time.slice(0, 16) : sell.bar_date) : '' };
    },

    get positions() {
      return this.annotations.filter((a) => a.kind === 'buy').map((a) => this.positionFor(a)).filter(Boolean);
    },

    get avgPositionPct() {
      const p = this.positions;
      return p.length ? p.reduce((s, x) => s + x.pct, 0) / p.length : 0;
    },

    get positionsWinRate() {
      const p = this.positions;
      return p.length ? Math.round((100 * p.filter((x) => x.pct > 0).length) / p.length) : 0;
    },

    // ── Alat Posisi Pembelian ──────────────────────────────────────────────────
    get positionsTool() { return this.annotations.filter((a) => a.kind === 'position'); },
    get selectedPosition() { return this.positionsTool.find((p) => p.id === this.selectedPositionId) || null; },

    // Fraksi harga BEI
    tickSize(p) { return p < 200 ? 1 : p < 500 ? 2 : p < 2000 ? 5 : p < 5000 ? 10 : 25; },
    roundPrice(p) { const t = this.tickSize(p); return Math.round(p / t) * t; },
    tickFloor(p) { const t = this.tickSize(p); return Math.floor(p / t + 1e-9) * t; },

    // Harga dari titik klik: magnet = OHLC terdekat; tanpa magnet = dibatasi rentang candle + fraksi harga
    snapPrice(c, raw) {
      const r = Number(raw);
      if (raw === null || raw === undefined || isNaN(r)) return c.close;
      if (this.magnet) {
        return [c.open, c.high, c.low, c.close].reduce((best, v) => (Math.abs(v - r) < Math.abs(best - r) ? v : best), c.close);
      }
      return this.roundPrice(Math.min(c.high, Math.max(c.low, r)));
    },

    toggleTool(name) {
      this[name] = !this[name];
      try { localStorage.setItem('chart.' + name, this[name] ? '1' : '0'); } catch (e) {}
      if (name === 'ruler' && !this.ruler) this.rulerTip = null;
    },

    setTrail() {
      const v = Number(this.trailPct);
      if (!isFinite(v) || v < 0.5 || v > 50) return;
      if (this.trailTiered && (!(this.tightPct >= 0.5 && this.tightPct <= 50) || !(this.tightAfter >= 0.5 && this.tightAfter <= 500))) return;
      try {
        localStorage.setItem('chart.trailPct', String(v)); localStorage.setItem('chart.trailTrigger', this.trailTrigger);
        localStorage.setItem('chart.trailTiered', this.trailTiered ? '1' : '0');
        localStorage.setItem('chart.tightAfter', String(this.tightAfter)); localStorage.setItem('chart.tightPct', String(this.tightPct));
        localStorage.setItem('chart.trailActivate', this.trailActivate ? '1' : '0');
        localStorage.setItem('chart.breakeven', this.breakeven ? '1' : '0');
        localStorage.setItem('chart.activateAt', String(this.activateAt)); localStorage.setItem('chart.preSl', String(this.preSl ?? ''));
      } catch (e) {}
      this.loadTrailing();
    },

    async loadTrailing() {
      if (!this.annotations.some((a) => a.kind === 'buy')) { this.trailing = {}; this.applyMarkers(); return; }
      try {
        let q = `code=${encodeURIComponent(this.ticker)}&pct=${encodeURIComponent(this.trailPct)}&trigger=${this.trailTrigger}`;
        if (this.trailTiered) q += `&tight_after=${encodeURIComponent(this.tightAfter)}&tight_pct=${encodeURIComponent(this.tightPct)}`;
        if (this.trailActivate) {
          q += `&activate_at=${encodeURIComponent(this.activateAt)}`;
          if (Number(this.preSl) > 0) q += `&pre_sl=${encodeURIComponent(this.preSl)}`;
          if (this.breakeven) q += '&breakeven=1';
        }
        const res = await fetch(`${this.trailingUrl}?${q}`, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        const data = await res.json();
        this.trailing = data.results || {};
        this.lockedResults = data.locked || {};
        this.lockedRule = data.locked_rule || null;
        this.applyMarkers();
      } catch (e) { /* tidak fatal */ }
    },

    get isLockedSettings() {
      const L = this.lockedRule;
      return !!L && !this.trailActivate && Number(this.trailPct) === L.pct && this.trailTrigger === L.trigger && this.trailTiered
        && Number(this.tightAfter) === L.tight_after && Number(this.tightPct) === L.tight_pct;
    },

    useLockedRule() {
      const L = this.lockedRule;
      if (!L) return;
      this.trailPct = L.pct; this.trailTrigger = L.trigger; this.trailTiered = true; this.trailActivate = false;
      this.tightAfter = L.tight_after; this.tightPct = L.tight_pct;
      this.setTrail();
    },

    get lockedLabel() {
      const L = this.lockedRule;
      return L ? `${L.pct}% → ${L.tight_pct}% setelah +${L.tight_after}%` : '';
    },

    // hasil aturan terkunci untuk 1 tanda: % keluar, atau % sekarang kalau masih jalan
    lockedPct(a) {
      const r = this.lockedResults[a.id];
      return r ? (r.exit ? r.exit.pct : r.last.pct) : null;
    },

    // uji maju: tanda Beli tanggal >= hari setelah kunci dan dipasang maks 3 hari setelah candle-nya
    isForwardMark(a) {
      const L = this.lockedRule;
      if (!L || a.kind !== 'buy' || !a.created_at) return false;
      if (a.bar_date <= L.lock_date) return false;
      const lim = new Date(a.bar_date + 'T00:00:00Z'); lim.setUTCDate(lim.getUTCDate() + 4);
      return a.created_at.slice(0, 10) < lim.toISOString().slice(0, 10);
    },

    get lockedForward() {
      const xs = this.annotations.filter((a) => this.isForwardMark(a)).map((a) => this.lockedPct(a)).filter((x) => x !== null);
      return { n: xs.length, avg: xs.length ? xs.reduce((x, y) => x + y, 0) / xs.length : 0, win: xs.length ? Math.round(100 * xs.filter((x) => x > 0).length / xs.length) : 0 };
    },

    // ringkasan per pola (isi kolom catatan tanda Beli), memakai aturan terkunci
    get patternSummary() {
      const g = {};
      for (const a of this.annotations) {
        if (a.kind !== 'buy') continue;
        const k = (a.note || '').trim().toLowerCase() || '(belum diberi pola)';
        const v = this.lockedPct(a);
        (g[k] ??= { pola: k, n: 0, sum: 0, win: 0, fwd: 0, dates: [] });
        g[k].n++; g[k].dates.push((a.bar_time || a.bar_date).slice(5, 16));
        if (this.isForwardMark(a)) g[k].fwd++;
        if (v !== null) { g[k].sum += v; if (v > 0) g[k].win++; }
      }
      return Object.values(g).map((x) => ({ ...x, avg: x.n ? x.sum / x.n : 0, winPct: x.n ? Math.round(100 * x.win / x.n) : 0 }))
        .sort((x, y) => y.n - x.n);
    },

    get patternOptions() {
      const base = ['jenuh jual', 'hijau kuat', 'pantul MA20', 'tembus resistance', 'volume besar', 'gap up'];
      const used = this.annotations.map((a) => (a.note || '').trim()).filter(Boolean);
      return [...new Set([...used, ...base])];
    },

    async saveNote(a, value) {
      const note = (value || '').trim() || null;
      if (note === (a.note || null)) return;
      const res = await fetch(`${this.annotationsUrl}/${a.id}`, {
        method: 'PATCH', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf },
        body: JSON.stringify({ note }),
      });
      if (res.ok) { a.note = note; if (a.kind === 'note') this.applyMarkers(); }
      else this.annotationError = 'Gagal menyimpan catatan (' + res.status + ').';
    },

    toggleFocus(a) {
      this.focusBuyId = this.focusBuyId === a.id ? null : a.id;
      this.applyMarkers();
    },

    get trailLabel() {
      const act = this.trailActivate ? `aktif setelah +${this.activateAt}% (stop awal ${Number(this.preSl) > 0 ? this.preSl + '%' : 'tidak ada'}${this.breakeven ? ', lalu minimal impas' : ''}), ` : '';
      return act + 'trailing ' + this.trailPct + '%' + (this.trailTiered ? ` → ${this.tightPct}% setelah +${this.tightAfter}%` : '');
    },

    // Jarak trailing yang berlaku untuk puncak tertentu (bertingkat bila aktif)
    trailDistFor(entry, peak) {
      return (this.trailTiered && peak >= entry * (1 + this.tightAfter / 100) ? this.tightPct : this.trailPct) / 100;
    },

    get trailSummary() {
      const rs = this.annotations.filter((a) => a.kind === 'buy' && this.trailing[a.id])
        .map((a) => { const r = this.trailing[a.id]; return r.exit ? r.exit.pct : r.last.pct; });
      if (!rs.length) return null;
      return { avg: rs.reduce((x, y) => x + y, 0) / rs.length, win: Math.round((100 * rs.filter((x) => x > 0).length) / rs.length) };
    },

    candleKey(c) { const i = this.candleBarInfo(c); return i.time || i.date; },

    // Garis stop trailing bertangga untuk tiap tanda Beli
    drawTrailLines() {
      const chart = this.mainChart ? Alpine.raw(this.mainChart) : null;
      if (this._trailChart && this._trailChart === chart) {
        for (const sr of this.trailSeries) { try { chart.removeSeries(sr); } catch (e) {} }
      }
      this.trailSeries = [];
      this._trailChart = chart;
      if (!chart || !this.payload?.candles?.length) return;
      const candles = this.payload.candles;
      for (const a of this.annotations) {
        if (this.focusBuyId && this.focusBuyId !== a.id) continue;
        const r = a.kind === 'buy' ? this.trailing[a.id] : null;
        if (!r || !r.path?.length) continue;
        const st = this.annotationCandleTime(a);
        const si = st === null ? undefined : this.candleIndex.get(String(st));
        if (si === undefined) continue;
        let ei = candles.length - 1;
        if (r.exit) {
          const et = this.annotationCandleTime({ bar_date: r.exit.time.slice(0, 10), bar_time: r.exit.time.length > 10 ? r.exit.time : null });
          const k = et === null ? undefined : this.candleIndex.get(String(et));
          if (k !== undefined) ei = Math.max(si, k);
        }
        const data = [];
        let pi = -1;
        for (let k = si; k <= ei; k++) {
          const nextKey = k + 1 < candles.length ? this.candleKey(candles[k + 1]) : '9999';
          while (pi + 1 < r.path.length && r.path[pi + 1].t < nextKey) pi++;
          if (pi >= 0) data.push({ time: candles[k].time, value: r.path[pi].stop });
        }
        if (!data.length) continue;
        const sr = chart.addLineSeries({ color: '#fb923c', lineWidth: 1, lineStyle: 2, lineType: 1,
          priceLineVisible: false, lastValueVisible: false, crosshairMarkerVisible: false });
        sr.setData(data);
        this.trailSeries.push(sr);
      }
    },

    // Penggaris: harga di kursor, % dari beli, % dari puncak sejak beli, level trailing
    updateRuler(param) {
      if (!this.ruler || !param || !param.point || param.time === undefined || !this.candleSeries) { this.rulerTip = null; return; }
      const candles = this.payload.candles || [];
      const idx = this.candleIndex?.get(String(param.time));
      if (idx === undefined) { this.rulerTip = null; return; }
      const raw = Alpine.raw(this.candleSeries).coordinateToPrice(param.point.y);
      if (raw === null) { this.rulerTip = null; return; }
      const price = this.annotateMode ? this.snapPrice(candles[idx], raw) : this.roundPrice(raw);
      const sign = (x) => (x >= 0 ? '+' : '') + x.toFixed(2) + '%';
      const lines = [{ t: 'Rp ' + this.formatNum(price) + (this.annotateMode && this.magnet ? '  (magnet)' : ''), cls: 'text-slate-100' }];
      // acuan: posisi terpilih, atau tanda Beli terakhir sebelum/di candle ini
      let ref = null;
      const sp = this.selectedPosition;
      if (sp) { const pi = this.positionIndexes(sp); if (pi && pi.start <= idx) ref = { price: sp.price, idx: pi.start, label: 'entry' }; }
      if (!ref) {
        for (const a of this.annotations) {
          if (a.kind !== 'buy') continue;
          const t = this.annotationCandleTime(a);
          const k = t === null ? undefined : this.candleIndex.get(String(t));
          if (k !== undefined && k <= idx && (!ref || k >= ref.idx)) ref = { price: a.price, idx: k, label: 'beli' };
        }
      }
      if (ref) {
        lines.push({ t: sign((price / ref.price - 1) * 100) + ' dari ' + ref.label + ' ' + this.formatNum(ref.price), cls: price >= ref.price ? 'text-emerald-300' : 'text-rose-300' });
        if (idx > ref.idx) {
          let peak = ref.price;
          for (let k = ref.idx + 1; k <= idx; k++) peak = Math.max(peak, candles[k].high);
          lines.push({ t: sign((price / peak - 1) * 100) + ' dari puncak ' + this.formatNum(peak), cls: 'text-amber-300' });
          if (this.trailActivate && peak < ref.price * (1 + this.activateAt / 100)) {
            const sl = Number(this.preSl) > 0 ? 'stop awal ' + this.formatNum(this.tickFloor(ref.price * (1 - this.preSl / 100))) : 'tanpa stop awal';
            lines.push({ t: 'trailing belum aktif (perlu puncak ≥ ' + this.formatNum(ref.price * (1 + this.activateAt / 100)) + ') • ' + sl, cls: 'text-orange-300' });
            const el0 = document.getElementById('tradeMainChart');
            const w0 = el0 ? el0.clientWidth : 800;
            this.rulerTip = { x: Math.max(0, param.point.x + 16 + 260 > w0 ? param.point.x - 16 - 260 : param.point.x + 16), y: Math.max(0, param.point.y - 10), lines };
            return;
          }
          const dist = this.trailDistFor(ref.price, peak);
          let lvl = this.tickFloor(peak * (1 - dist));
          const be = this.trailActivate && this.breakeven && lvl < ref.price;
          if (be) lvl = ref.price;
          lines.push({ t: 'stop trailing ' + +(dist * 100).toFixed(2) + '%: ' + this.formatNum(lvl) + (be ? ' (impas)' : ''), cls: 'text-orange-300' });
        }
      }
      const el = document.getElementById('tradeMainChart');
      const w = el ? el.clientWidth : 800;
      const x = param.point.x + 16 + 210 > w ? param.point.x - 16 - 210 : param.point.x + 16;
      const y = Math.max(0, param.point.y - 10 - (param.point.y > 300 ? 60 : 0));
      this.rulerTip = { x: Math.max(0, x), y, lines };
    },

    candleBarInfo(c) {
      const isIntra = typeof c.time === 'number';
      const d = isIntra ? new Date(c.time * 1000) : null;
      const pad = (x) => String(x).padStart(2, '0');
      const date = isIntra ? `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}` : String(c.time);
      return { date, time: isIntra ? `${date} ${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}:00` : null };
    },

    // Tanggal akhir = bar ke-n setelah entry (di timeframe saat ini); kalau melewati data, perkirakan hari bursa ke depan
    endFor(startIdx, nBars) {
      const candles = this.payload.candles;
      const j = startIdx + nBars;
      if (j < candles.length) return this.candleBarInfo(candles[j]);
      const last = this.candleBarInfo(candles[candles.length - 1]);
      const extra = j - (candles.length - 1);
      const perDay = this.isIntraday ? Math.max(1, Math.round(candles.length / Math.max(1, new Set(candles.map((c) => this.dateOf(c.time))).size))) : 1;
      let days = this.timeframe === '1w' ? extra * 5 : Math.ceil(extra / perDay);
      const d = new Date(last.date + 'T00:00:00Z');
      while (days > 0) { d.setUTCDate(d.getUTCDate() + 1); if (d.getUTCDay() !== 0 && d.getUTCDay() !== 6) days--; }
      return { date: d.toISOString().slice(0, 10), time: null };
    },

    async addPositionAt(param) {
      const i = this.candleIndex?.get(String(param.time));
      if (i === undefined) return;
      const c = this.payload.candles[i];
      const price = this.snapPrice(c, param.point ? this.candleSeries.coordinateToPrice(param.point.y) : null);
      const start = this.candleBarInfo(c);
      const end = this.endFor(i, 20);
      const body = {
        stock_code: this.ticker, kind: 'position', timeframe: this.timeframe, bar_date: start.date, bar_time: start.time, price,
        meta: { tp: this.roundPrice(price * 1.05), sl: this.roundPrice(price * 0.965), end_date: end.date, end_time: end.time, trail_pct: 5 },
      };
      const res = await fetch(this.annotationsUrl, {
        method: 'POST', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf }, body: JSON.stringify(body),
      });
      if (!res.ok) { this.annotationError = 'Gagal menyimpan posisi (' + res.status + ').'; return; }
      const saved = await res.json();
      setTimeout(() => this.loadPositionResults(), 0);
      this.annotations.push(saved);
      this.selectedPositionId = saved.id;
      this.annotateMode = null;
      this.drawPositions();
    },

    async savePosition(p) {
      const res = await fetch(`${this.annotationsUrl}/${p.id}`, {
        method: 'PATCH', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf },
        body: JSON.stringify({ price: p.price, bar_date: p.bar_date, bar_time: p.bar_time, meta: p.meta }),
      });
      if (res.status === 404) {
        // posisi sudah terhapus di server (mis. dari tab lain): buang juga dari layar
        this.annotations = this.annotations.filter((x) => x.id !== p.id);
        if (this.selectedPositionId === p.id) this.selectedPositionId = null;
        this.annotationError = 'Posisi ini sudah terhapus (mungkin dari tab lain). Muat ulang halaman bila perlu.';
        this.drawPositions();
      } else if (!res.ok) {
        this.annotationError = 'Gagal menyimpan posisi (' + res.status + ').';
      } else {
        this.loadPositionResults();
      }
    },

    updatePosition(field, value) {
      const p = this.selectedPosition;
      if (!p) return;
      const v = Number(value);
      if (!isFinite(v) || v <= 0) return;
      if (field === 'price') p.price = v;
      else if (field === 'bars') {
        const s = this.positionIndexes(p);
        if (s) { const e = this.endFor(s.start, Math.round(v)); p.meta.end_date = e.date; p.meta.end_time = e.time; }
      } else p.meta[field] = v;
      this.drawPositions();
      this.savePosition(p);
    },

    // Indeks logis awal & akhir posisi pada timeframe yang sedang tampil
    positionIndexes(p) {
      const candles = this.payload.candles || [];
      if (!candles.length) return null;
      const st = this.annotationCandleTime(p);
      if (st === null || st === undefined) return null;
      const start = this.candleIndex.get(String(st));
      let end = null;
      const endKey = p.meta?.end_time || p.meta?.end_date;
      if (endKey) {
        for (let k = start; k < candles.length; k++) {
          const info = this.candleBarInfo(candles[k]);
          const key = p.meta.end_time && info.time ? info.time : info.date;
          if (key <= endKey) end = k; else break;
        }
        const lastInfo = this.candleBarInfo(candles[candles.length - 1]);
        if (end === candles.length - 1 && p.meta.end_date > lastInfo.date) {
          let days = 0; const d = new Date(lastInfo.date + 'T00:00:00Z'); const target = p.meta.end_date;
          while (d.toISOString().slice(0, 10) < target && days < 400) { d.setUTCDate(d.getUTCDate() + 1); if (d.getUTCDay() !== 0 && d.getUTCDay() !== 6) days++; }
          const perDay = this.isIntraday ? Math.max(1, Math.round(candles.length / Math.max(1, new Set(candles.map((c) => this.dateOf(c.time))).size))) : 1;
          end = candles.length - 1 + (this.timeframe === '1w' ? Math.ceil(days / 5) : days * perDay);
        }
      }
      if (end === null || end <= start) end = start + 1;
      return { start, end };
    },

    // Ukuran posisi dari candle setelah entry sampai batas waktu
    statsFor(p) {
      const idx = this.positionIndexes(p);
      if (!idx) return null;
      const candles = this.payload.candles;
      const e = Number(p.price), tp = Number(p.meta.tp), sl = Number(p.meta.sl), trail = Number(p.meta.trail_pct || 0) / 100;
      const lastK = Math.min(idx.end, candles.length - 1);
      let peak = e, peakT = null, low = e, outcome = null, trailExit = null, runPeak = e;
      for (let k = idx.start + 1; k <= lastK; k++) {
        const c = candles[k];
        if (!outcome) {
          if (c.low <= sl) outcome = { kind: 'SL', price: Math.min(sl, c.open), when: this.formatTime(c.time) };
          else if (c.high >= tp) outcome = { kind: 'TP', price: Math.max(tp, c.open), when: this.formatTime(c.time) };
        }
        if (c.high > peak) { peak = c.high; peakT = c.time; }
        low = Math.min(low, c.low);
        runPeak = Math.max(runPeak, c.close);
        if (!trailExit && trail > 0 && runPeak > e && c.close <= runPeak * (1 - trail)) trailExit = { price: c.close, when: this.formatTime(c.time) };
      }
      const last = lastK > idx.start ? candles[lastK].close : e;
      const pct = (x) => (x / e - 1) * 100;
      const trailLevel = peak * (1 - trail);
      const reached = lastK > idx.start;
      return {
        bars: idx.end - idx.start,
        tpPct: pct(tp), slPct: pct(sl), rr: e - sl > 0 ? (tp - e) / (e - sl) : null,
        peak, peakT, mfe: pct(peak), low, mae: pct(low), last, lastPct: pct(last),
        fromPeakPct: (last / peak - 1) * 100, trailLevel, trailLevelPct: pct(trailLevel),
        outcomeText: !reached ? 'belum ada candle setelah entry'
          : outcome ? `${outcome.kind === 'TP' ? 'Target kena' : 'Stop kena'} duluan di ${this.formatNum(outcome.price)} (${outcome.when}, ${(pct(outcome.price) >= 0 ? '+' : '') + pct(outcome.price).toFixed(2)}%)`
            : (idx.end > candles.length - 1 ? 'masih berjalan, target & stop belum kena' : `tidak kena target/stop sampai batas waktu, tutup ${this.formatNum(last)} (${(pct(last) >= 0 ? '+' : '') + pct(last).toFixed(2)}%)`),
        trailText: trailExit ? `keluar ${this.formatNum(trailExit.price)} (${trailExit.when}, ${(pct(trailExit.price) >= 0 ? '+' : '') + pct(trailExit.price).toFixed(2)}%)` : 'belum kena',
      };
    },

    async loadPositionResults() {
      if (!this.positionsTool.length) { this.positionResults = {}; return; }
      try {
        const res = await fetch(`${this.positionsUrl}?code=${encodeURIComponent(this.ticker)}`, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        this.positionResults = (await res.json()).results || {};
        this.drawPositions();
      } catch (e) { /* tidak fatal */ }
    },

    positionResultPct(p) {
      const r = this.positionResults[p.id];
      return r ? (r.exit ? r.exit.pct : r.last.pct) : null;
    },

    positionReasonLabel(p) {
      const r = this.positionResults[p.id];
      if (!r || !r.exit) return '';
      return ({ tp: 'kena target', sl: 'kena stop', trail: 'kena trailing ' + (p.meta.trail_pct || 0) + '% dari puncak', end: 'batas waktu kotak (tutup)' })[r.exit.reason] + (r.exit.gap ? ', buka gap' : '');
    },

    positionResultText(p) {
      const r = this.positionResults[p.id];
      if (!r) return '';
      const sg = (x) => (x >= 0 ? '+' : '') + x.toFixed(2) + '%';
      if (r.exit) return `keluar ${this.formatNum(r.exit.price)} (${sg(r.exit.pct)}) ${r.exit.time.slice(5, 16)}, ${this.positionReasonLabel(p)}`;
      return `masih jalan • ${r.stop_now ? 'stop sekarang ' + this.formatNum(r.stop_now) : 'tanpa stop'} • terakhir ${this.formatNum(r.last.price)} (${sg(r.last.pct)})`;
    },

    get positionJournal() {
      return this.positionsTool.slice().sort((x, y) => (this.annoKey(x) < this.annoKey(y) ? -1 : 1));
    },

    get positionJournalSummary() {
      const xs = this.positionsTool.map((p) => this.positionResultPct(p)).filter((x) => x !== null);
      return xs.length ? { n: xs.length, avg: xs.reduce((a, b) => a + b, 0) / xs.length, win: Math.round(100 * xs.filter((x) => x > 0).length / xs.length) } : null;
    },

    focusPosition(p) {
      this.selectedPositionId = p.id;
      const idx = this.positionIndexes(p);
      if (idx && this.mainChart) {
        const span = Math.max(10, idx.end - idx.start);
        Alpine.raw(this.mainChart).timeScale().setVisibleLogicalRange({ from: idx.start - span, to: idx.end + Math.ceil(span / 2) });
      }
      document.getElementById('tradeMainChart')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      this.drawPositions();
    },

    get positionStats() { return this.selectedPosition ? this.statsFor(this.selectedPosition) : null; },

    drawPositions() {
      if (this._posRaf) cancelAnimationFrame(this._posRaf);
      this._posRaf = requestAnimationFrame(() => this._drawPositions());
    },

    _drawPositions() {
      const svg = this.$refs.posOverlay;
      const el = document.getElementById('tradeMainChart');
      if (!svg || !el) return;
      svg.setAttribute('width', el.clientWidth);
      svg.setAttribute('height', el.clientHeight);
      if (!this.mainChart || !this.candleSeries) { svg.innerHTML = ''; return; }
      const ts = Alpine.raw(this.mainChart).timeScale();
      const ser = Alpine.raw(this.candleSeries);
      let psW = 0; try { psW = Alpine.raw(this.mainChart).priceScale('right').width() || 0; } catch (e) {}
      const plotW = Math.max(ts.width() || 0, el.clientWidth - psW);
      const out = [];
      for (const p of this.positionsTool) {
        const idx = this.positionIndexes(p);
        if (!idx) continue;
        let x1 = ts.logicalToCoordinate(idx.start), x2 = ts.logicalToCoordinate(idx.end);
        if (x1 === null || x2 === null) continue;
        if (x2 < 0 || x1 > plotW) continue;
        x1 = Math.max(0, x1); x2 = Math.min(plotW, x2);
        const yE = ser.priceToCoordinate(p.price), yT = ser.priceToCoordinate(p.meta.tp), yS = ser.priceToCoordinate(p.meta.sl);
        if (yE === null || yT === null || yS === null) continue;
        const st = this.statsFor(p);
        const sel = p.id === this.selectedPositionId;
        const w = Math.max(2, x2 - x1);
        const pctT = (p.meta.tp / p.price - 1) * 100, pctS = (p.meta.sl / p.price - 1) * 100;
        out.push(`<g data-pos="${p.id}">`);
        out.push(`<rect x="${x1}" y="${Math.min(yE, yT)}" width="${w}" height="${Math.abs(yT - yE)}" fill="rgba(16,185,129,${sel ? 0.22 : 0.14})" stroke="rgba(16,185,129,0.6)" stroke-width="${sel ? 1.5 : 0.5}" style="pointer-events:auto;cursor:pointer" data-part="body"/>`);
        out.push(`<rect x="${x1}" y="${Math.min(yE, yS)}" width="${w}" height="${Math.abs(yS - yE)}" fill="rgba(244,63,94,${sel ? 0.22 : 0.14})" stroke="rgba(244,63,94,0.6)" stroke-width="${sel ? 1.5 : 0.5}" style="pointer-events:auto;cursor:pointer" data-part="body"/>`);
        out.push(`<line x1="${x1}" x2="${x1 + w}" y1="${yE}" y2="${yE}" stroke="#e2e8f0" stroke-width="1.5"/>`);
        const pr = this.positionResults[p.id];
        if (pr) {
          // garis stop (trailing) bertangga dari mesin 5 menit + titik keluar
          const xOf = (t) => {
            const ct = this.annotationCandleTime({ bar_date: t.slice(0, 10), bar_time: t.length > 10 ? t : null });
            const k = ct === null ? undefined : this.candleIndex.get(String(ct));
            return k === undefined ? null : ts.logicalToCoordinate(k);
          };
          const xEnd = pr.exit ? xOf(pr.exit.time) : x1 + w;
          for (let i = 0; i < (pr.path || []).length; i++) {
            const xa = xOf(pr.path[i].t), xb = i + 1 < pr.path.length ? xOf(pr.path[i + 1].t) : xEnd;
            const yy = ser.priceToCoordinate(pr.path[i].stop);
            if (xa === null || xb === null || yy === null) continue;
            out.push(`<line x1="${xa}" x2="${Math.max(xa, xb)}" y1="${yy}" y2="${yy}" stroke="#fb923c" stroke-width="1.3" stroke-dasharray="4 2"/>`);
            if (i + 1 < pr.path.length) {
              const yn = ser.priceToCoordinate(pr.path[i + 1].stop);
              if (yn !== null && xb !== null) out.push(`<line x1="${xb}" x2="${xb}" y1="${yy}" y2="${yn}" stroke="#fb923c" stroke-width="1.3" stroke-dasharray="4 2"/>`);
            }
          }
          if (pr.exit && xEnd !== null) {
            const ye = ser.priceToCoordinate(pr.exit.price);
            if (ye !== null) {
              const col = pr.exit.pct >= 0 ? '#34d399' : '#fb7185';
              out.push(`<circle cx="${xEnd}" cy="${ye}" r="5" fill="${col}" stroke="#0b1120" stroke-width="2"/>`);
              out.push(`<text x="${xEnd + 8}" y="${ye + 4}" fill="${col}" font-size="10.5" font-family="ui-monospace,monospace" style="paint-order:stroke;stroke:#0b1120;stroke-width:3px;pointer-events:none">keluar ${this.formatNum(pr.exit.price)} (${pr.exit.pct >= 0 ? '+' : ''}${pr.exit.pct.toFixed(1)}%)</text>`);
            }
          }
        }
        if (!pr && st && st.trailLevel && st.peak > p.price) {
          const yTr = ser.priceToCoordinate(st.trailLevel), yPk = ser.priceToCoordinate(st.peak);
          if (yTr !== null) out.push(`<line x1="${x1}" x2="${x1 + w}" y1="${yTr}" y2="${yTr}" stroke="#fb923c" stroke-width="1.2" stroke-dasharray="5 3"/>`);
          if (yPk !== null) out.push(`<line x1="${x1}" x2="${x1 + w}" y1="${yPk}" y2="${yPk}" stroke="#fbbf24" stroke-width="0.8" stroke-dasharray="2 3"/>`);
        }
        const txt = (x, y, t, color, anchor = 'start', size = 10.5) => `<text x="${x}" y="${y}" text-anchor="${anchor}" fill="${color}" font-size="${size}" font-family="ui-monospace,monospace" style="paint-order:stroke;stroke:#0b1120;stroke-width:3px;pointer-events:none">${t}</text>`;
        out.push(txt(x1 + 4, Math.min(yE, yT) - 5, `Target ${this.formatNum(p.meta.tp)} (+${pctT.toFixed(2)}%)`, '#6ee7b7'));
        out.push(txt(x1 + 4, Math.max(yE, yS) + 13, `Stop ${this.formatNum(p.meta.sl)} (${pctS.toFixed(2)}%)`, '#fda4af'));
        if (st) {
          const info = `${this.formatNum(p.price)} • R:R ${st.rr === null ? '-' : st.rr.toFixed(2)}${st.peak > p.price ? ' • puncak +' + st.mfe.toFixed(1) + '%' : ''}`;
          const room = plotW - (x1 + w) > info.length * 6.4 + 10;
          out.push(room ? txt(x1 + w + 6, yE + 4, info, '#e2e8f0') : txt(x1 + 4, yE + 13 > Math.max(yE, yS) ? yE - 3 : yE + 13, info, '#e2e8f0'));
        }
        if (sel) {
          const cx = x1 + w / 2;
          // garis bantu tarik (tebal 14px, tidak terlihat) + kotak pegangan kecil yang terlihat
          const grip = (y, part, cursor) => `<rect x="${x1}" y="${y - 7}" width="${w}" height="14" fill="transparent" style="pointer-events:auto;cursor:${cursor}" data-part="${part}"/>`
            + `<rect x="${cx - 5}" y="${y - 5}" width="10" height="10" rx="2" fill="#0b1120" stroke="#e2e8f0" stroke-width="1.5" style="pointer-events:auto;cursor:${cursor}" data-part="${part}"/>`;
          out.push(grip(yT, 'tp', 'ns-resize'));
          out.push(grip(yS, 'sl', 'ns-resize'));
          out.push(grip(yE, 'entry', 'ns-resize'));
          const yTop = Math.min(yT, yS), yBot = Math.max(yT, yS);
          out.push(`<rect x="${x1 + w - 7}" y="${yTop}" width="14" height="${yBot - yTop}" fill="transparent" style="pointer-events:auto;cursor:ew-resize" data-part="end"/>`);
          out.push(`<rect x="${x1 + w - 5}" y="${yE - 5}" width="10" height="10" rx="2" fill="#0b1120" stroke="#94a3b8" stroke-width="1.5" style="pointer-events:auto;cursor:ew-resize" data-part="end"/>`);
          // tombol hapus di pojok kanan atas kotak
          const asking = this.pendingDeleteId === p.id;
          const bx = x1 + w - 9, by = yTop + 9;
          out.push(`<g style="pointer-events:auto;cursor:pointer" data-part="delete"><circle cx="${bx}" cy="${by}" r="8" fill="${asking ? '#e11d48' : '#0b1120'}" stroke="#fda4af" stroke-width="1.2" data-part="delete"/>`
            + `<path d="M${bx - 3} ${by - 3} L${bx + 3} ${by + 3} M${bx + 3} ${by - 3} L${bx - 3} ${by + 3}" stroke="#fff" stroke-width="1.6" data-part="delete"/></g>`);
          if (asking) out.push(txt(bx - 12, by + 4, 'klik lagi untuk hapus', '#fda4af', 'end'));
        }
        out.push('</g>');
      }
      svg.innerHTML = out.join('');
      if (!svg._bound) {
        svg._bound = true;
        svg.addEventListener('mousedown', (ev) => this.onPositionMouseDown(ev));
        window.addEventListener('keydown', (ev) => this.onPositionKey(ev));
      }
    },

    onPositionMouseDown(ev) {
      const t = ev.target;
      const part = t?.getAttribute?.('data-part') || t?.closest?.('[data-part]')?.getAttribute('data-part');
      const g = t?.closest?.('[data-pos]');
      if (!part || !g || ev.button !== 0) return;
      ev.preventDefault(); ev.stopPropagation();
      const id = Number(g.getAttribute('data-pos'));
      const wasSelected = this.selectedPositionId === id;
      this.selectedPositionId = id;
      const p = this.selectedPosition;
      if (!p) return;
      if (part === 'delete') { this.deleteAnnotation(p, true); return; }
      const chart = Alpine.raw(this.mainChart), ser = Alpine.raw(this.candleSeries);
      const el = document.getElementById('tradeMainChart');
      chart.applyOptions({ handleScroll: false, handleScale: false });
      const r0 = el.getBoundingClientRect();
      const s0 = this.positionIndexes(p);
      const orig = { price: p.price, tp: p.meta.tp, sl: p.meta.sl, bars: s0 ? s0.end - s0.start : 20, start: s0 ? s0.start : 0,
        lg: chart.timeScale().coordinateToLogical(ev.clientX - r0.left), pr: ser.coordinateToPrice(ev.clientY - r0.top) };
      let moved = false;
      const move = (e) => {
        if (!moved && Math.abs(e.clientX - ev.clientX) + Math.abs(e.clientY - ev.clientY) < 3) return;
        moved = true;
        const r = el.getBoundingClientRect();
        if (part === 'end') {
          const lg = chart.timeScale().coordinateToLogical(e.clientX - r.left);
          const s = this.positionIndexes(p);
          if (lg !== null && s) { const end = this.endFor(s.start, Math.max(1, Math.round(lg) - s.start)); p.meta.end_date = end.date; p.meta.end_time = end.time; }
        } else if (part === 'body') {
          // geser seluruh kotak: waktu entry + semua harga ikut bergeser
          const lg = chart.timeScale().coordinateToLogical(e.clientX - r.left);
          const pr = ser.coordinateToPrice(e.clientY - r.top);
          const candles = this.payload.candles;
          if (lg !== null && orig.lg !== null) {
            const k = Math.min(candles.length - 1, Math.max(0, orig.start + Math.round(lg - orig.lg)));
            const info = this.candleBarInfo(candles[k]);
            p.bar_date = info.date; p.bar_time = info.time;
            const end = this.endFor(k, orig.bars); p.meta.end_date = end.date; p.meta.end_time = end.time;
          }
          if (pr !== null && orig.pr !== null) {
            const d = pr - orig.pr;
            if (orig.sl + d > 0) { p.price = this.roundPrice(orig.price + d); p.meta.tp = this.roundPrice(orig.tp + d); p.meta.sl = this.roundPrice(orig.sl + d); }
          }
        } else {
          const price = ser.coordinateToPrice(e.clientY - r.top);
          if (price !== null && price > 0) {
            const v = this.roundPrice(price);
            if (part === 'tp' && v > p.price) p.meta.tp = v;
            if (part === 'sl' && v < p.price && v > 0) p.meta.sl = v;
            if (part === 'entry' && v < p.meta.tp && v > p.meta.sl) p.price = v;
          }
        }
        this.drawPositions();
      };
      const up = () => {
        window.removeEventListener('mousemove', move); window.removeEventListener('mouseup', up);
        chart.applyOptions({ handleScroll: true, handleScale: true });
        if (moved) this.savePosition(p);
        else if (part === 'body' && wasSelected) { /* klik biasa: tetap terpilih */ }
        this.drawPositions();
      };
      window.addEventListener('mousemove', move); window.addEventListener('mouseup', up);
      this.drawPositions();
    },

    onPositionKey(e) {
      if (!this.selectedPosition) return;
      const tag = (e.target?.tagName || '').toLowerCase();
      if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
      if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); this.deleteAnnotation(this.selectedPosition, true); }
      if (e.key === 'Escape') { this.selectedPositionId = null; this.drawPositions(); }
    },

    valueAt(series, time) {
      const pts = series === this.candleSeries ? this.payload.candles
        : series === this.rsiSeries ? this.payload.rsi14
          : this.payload.macd?.macd;
      const p = (pts || []).find((x) => String(x.time) === String(time));
      if (!p) return null;
      return p.close !== undefined ? p.close : p.value;
    },

    updateHover(time) {
      const key = String(time);
      const i = this.candleIndex?.get(key);
      if (i === undefined) { this.hover = null; return; }
      const c = this.payload.candles[i];
      const prev = i > 0 ? this.payload.candles[i - 1] : null;
      const find = (arr) => { const p = (arr || []).find((x) => String(x.time) === key); return p ? Number(p.value) : null; };
      this.hover = {
        time: this.formatTime(c.time),
        open: c.open, high: c.high, low: c.low, close: c.close,
        change: prev && prev.close ? ((c.close - prev.close) / prev.close) * 100 : null,
        volume: find(this.payload.volume),
        rsi: find(this.payload.rsi14),
        macd: find(this.payload.macd?.macd),
        news: this.newsByTime?.get(key) || null,
      };
    },

    drawStrategyPriceLines() {
      if (!this.candleSeries || !this.levels) return;
      const lv = this.levels;

      if (lv.entry > 0) {
        this.candleSeries.createPriceLine({
          price: Number(lv.entry),
          color: '#38bdf8',
          lineWidth: 2,
          lineStyle: LightweightCharts.LineStyle.Solid,
          axisLabelVisible: true,
          title: 'ENTRY',
        });
      }
      if (lv.stop_loss > 0) {
        this.candleSeries.createPriceLine({
          price: Number(lv.stop_loss),
          color: '#f43f5e',
          lineWidth: 2,
          lineStyle: LightweightCharts.LineStyle.Dashed,
          axisLabelVisible: true,
          title: `SL ${lv.sl_pct}%`,
        });
      }
      if (lv.target_1 > 0) {
        this.candleSeries.createPriceLine({
          price: Number(lv.target_1),
          color: '#10b981',
          lineWidth: 1.5,
          lineStyle: LightweightCharts.LineStyle.Dashed,
          axisLabelVisible: true,
          title: `TP1 (+${lv.tp1_pct}%)`,
        });
      }
      if (lv.target_2 && lv.target_2 > 0) {
        this.candleSeries.createPriceLine({
          price: Number(lv.target_2),
          color: '#34d399',
          lineWidth: 1,
          lineStyle: LightweightCharts.LineStyle.Dotted,
          axisLabelVisible: true,
          title: `TP2 (+${lv.tp2_pct}%)`,
        });
      }
      if (lv.trailing_active && lv.trailing_stop > 0) {
        this.trailingLineRef = this.candleSeries.createPriceLine({
          price: Number(lv.trailing_stop),
          color: '#fb923c',
          lineWidth: 2,
          lineStyle: LightweightCharts.LineStyle.LargeDashed,
          axisLabelVisible: true,
          title: `TRAIL ${lv.trailing_pullback_pct}%`,
        });
      }
    },

    async fetchLiveQuote() {
      try {
        const res = await fetch(this.quoteUrl, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) return;
        const q = await res.json();
        const last = Number(q.last ?? q.price ?? 0);
        if (last <= 0) return;

        this.livePrice = last;
        this.liveStatusText = q.is_live ? 'LIVE 15s' : 'SNAPSHOT';

        // Update latest candle live
        if (this.candleSeries && this.payload.candles && this.payload.candles.length > 0) {
          const lastCandle = { ...this.payload.candles[this.payload.candles.length - 1] };
          lastCandle.close = last;
          if (last > lastCandle.high) lastCandle.high = last;
          if (last < lastCandle.low) lastCandle.low = last;
          this.candleSeries.update(lastCandle);
        }

        // Dynamic Peak & Trailing Stop update when live price breaks new high
        if (last > Number(this.levels.peak_price || 0)) {
          this.levels.peak_price = last;
          const entry = Number(this.levels.entry || 0);
          const mfe = entry > 0 ? ((last - entry) / entry) * 100 : 0;
          this.levels.mfe_pct = Number(mfe.toFixed(2));
          if (last > entry && mfe >= Number(this.levels.trailing_activation_pct || 0)) {
            const newTs = Number((last * (1 - Number(this.levels.trailing_pullback_pct) / 100)).toFixed(2));
            this.levels.trailing_active = true;
            this.levels.trailing_stop = newTs;
            if (this.trailingLineRef) {
              this.candleSeries.removePriceLine(this.trailingLineRef);
            }
            this.trailingLineRef = this.candleSeries.createPriceLine({
              price: newTs,
              color: '#fb923c',
              lineWidth: 2,
              lineStyle: LightweightCharts.LineStyle.LargeDashed,
              axisLabelVisible: true,
              title: `TRAIL ${this.levels.trailing_pullback_pct}%`,
            });
          }
        }
      } catch (e) {
        this.liveStatusText = 'OFFLINE';
      }
    },
  };
}
</script>
</x-app-layout>

