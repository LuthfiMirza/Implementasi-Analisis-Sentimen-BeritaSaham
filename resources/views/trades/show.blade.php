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
    'tanda_manual_maju'     => ['bg-fuchsia-500/10 text-fuchsia-300 border-fuchsia-500/30', 'TANDA MANUAL MAJU (PAPER)'],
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
       lockedRule: @js(\App\Services\Trading\ChartTrailingStopService::LOCKED_RULE + ['lock_date' => \App\Services\Trading\ChartTrailingStopService::LOCK_DATE]),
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

    @if(($trade->strategy_label ?? '') === \App\Services\Trading\ForwardMarkTradeSyncService::LABEL)
    {{-- Tanda manual uji maju: aturan jual terkunci (trailing, tanpa target) --}}
    <div class="glass-card rounded-2xl p-3.5 border border-rose-500/20">
      <p class="text-[11px] text-rose-400 uppercase tracking-wider font-medium"
         x-text="levels.mark?.exit ? 'Titik Jual Tercapai' : 'Level Jual'"></p>
      <p class="text-xl font-bold text-rose-300 mt-1"
         x-text="'Rp ' + formatNum(levels.mark?.exit ? levels.mark.exit.price : levels.stop_loss)"></p>
      <p class="text-xs text-slate-400 mt-0.5">
        <span x-show="!levels.mark?.exit" x-text="(levels.sl_pct > 0 ? '+' : '') + levels.sl_pct.toFixed(2) + '% dari entry' + (distanceToSlPct !== null ? ' • Jarak ' + distanceToSlPct.toFixed(2) + '%' : '')"></span>
        <span x-show="levels.mark?.exit" x-text="'pada ' + (levels.mark?.exit?.time ?? '')"></span>
      </p>
    </div>

    <div class="glass-card rounded-2xl p-3.5 border border-amber-500/20">
      <p class="text-[11px] text-amber-400 uppercase tracking-wider font-medium">Puncak sejak beli</p>
      <p class="text-xl font-bold text-amber-300 mt-1" x-text="'Rp ' + formatNum(levels.peak_price)"></p>
      <p class="text-xs text-slate-400 mt-0.5">
        <span class="text-emerald-400" x-text="'+' + levels.mfe_pct.toFixed(2) + '%'"></span>
        <span x-text="' • trailing ' + levels.trailing_pullback_pct + '%'"></span>
        <span x-show="!levels.mark?.tightened" x-text="', jadi ' + levels.mark?.tight_pct + '% bila puncak ≥ Rp ' + formatNum(levels.mark?.tighten_price)"></span>
      </p>
    </div>

    <div class="glass-card rounded-2xl p-3.5 border border-emerald-500/20">
      <p class="text-[11px] text-emerald-400 uppercase tracking-wider font-medium">Target Profit</p>
      <p class="text-xl font-bold text-emerald-300 mt-1">Tanpa target</p>
      <p class="text-xs text-slate-400 mt-0.5">
        Keluar lewat level jual. Stop awal <span x-text="'Rp ' + formatNum(levels.mark?.initial_stop)"></span>
      </p>
      <p class="text-[10px] text-slate-500 mt-0.5"
         x-text="levels.mark?.as_of ? ('data s/d ' + levels.mark.as_of.slice(0, 16) + (levels.mark.live ? ' (Yahoo, tertunda ±10 mnt)' : ' (arsip)')) : 'belum ada data setelah beli'"></p>
    </div>
    @else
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
    @endif
  </div>

  @include('charts.partials.chart-workspace')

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

@include('charts.partials.chart-script')
</x-app-layout>

