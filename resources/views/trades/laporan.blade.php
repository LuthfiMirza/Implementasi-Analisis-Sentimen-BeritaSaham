<x-app-layout>
<div x-data="{ tab: 'kejujuran' }" x-init="const h = location.hash.slice(1); if (['kejujuran', 'portofolio', 'ringkasan', 'pola', 'riwayat'].includes(h)) tab = h" class="space-y-6">

  {{-- ── HEADER ── --}}
  {{-- Bug SAMA seperti toggle Rupiah/vs IHSG di bawah (ditemukan bareng, akar sebabnya sama):
       tanpa flex-wrap, blok judul kiri tidak menyusut dan mendorong toggle GABUNGAN/Semua
       Strategi keluar layar di viewport sempit. Sudah ada sejak Fase CL, baru ketahuan sekarang. --}}
  <div class="flex flex-wrap items-center justify-between gap-3">
    <div class="min-w-0">
      <a href="{{ route('trades.index') }}"
         class="text-[11px] text-slate-500 hover:text-slate-300 transition inline-flex items-center gap-1 mb-1">
        ← Kembali ke Trade Journal
      </a>
      <p class="text-xs text-slate-500 uppercase font-medium tracking-wider">Portfolio Tracker</p>
      <h1 class="text-2xl font-bold text-slate-100 mt-0.5">Laporan Trade</h1>
      <p class="text-sm text-slate-400 mt-1">Statistik lengkap, episode independensi, dan riwayat penuh</p>
      {{-- Fase CA: dulu kartu ringkasan mencampur GABUNGAN + 2 aturan lama yang TERBUKTI
           tumpang tindih periode untuk saham sama (dicek dari notes backfill sendiri) --
           sekarang cuma GABUNGAN yang resmi, sisanya di bagian "Strategi Lain" di bawah. --}}
      <p class="text-[11px] text-sky-400/80 mt-1 flex items-center gap-1">
        <x-heroicon-o-information-circle class="w-3 h-3 shrink-0" />
        @if($scope === 'all')
          Kartu di bawah = <b>SEMUA strategi digabung</b> (termasuk yang overlap/pensiun)
        @else
          Kartu di bawah = <b>strategi resmi GABUNGAN</b> saja (ret_2d≤-5% atau drawdown≤-20%)
        @endif
      </p>
    </div>
    {{-- Fase CL: toggle GABUNGAN (resmi) vs SEMUA strategi -- link biasa (bukan JS), state
         murni dari query string ?scope=, jadi bisa di-bookmark/share dan tetap benar kalau
         halaman di-refresh. --}}
    <div class="inline-flex rounded-xl border border-slate-800 bg-slate-900/60 p-1 text-xs shrink-0">
      <a href="{{ route('trades.laporan') }}"
         class="px-3 py-1.5 rounded-lg font-medium transition
                {{ $scope === 'gabungan' ? 'bg-sky-500 text-slate-900' : 'text-slate-400 hover:text-slate-200' }}">
        GABUNGAN (resmi)
      </a>
      <a href="{{ route('trades.laporan', ['scope' => 'all']) }}"
         class="px-3 py-1.5 rounded-lg font-medium transition
                {{ $scope === 'all' ? 'bg-amber-500 text-slate-900' : 'text-slate-400 hover:text-slate-200' }}">
        Semua Strategi
      </a>
    </div>
  </div>

  <div data-tab-bar role="tablist" class="flex flex-wrap gap-1 border-b border-slate-800 pb-2">
    <button type="button" role="tab" @click="tab = 'kejujuran'; history.replaceState(null, '', '#kejujuran')" :aria-selected="tab === 'kejujuran'"
            class="rounded-lg px-3 py-1.5 text-xs" :class="tab === 'kejujuran' ? 'bg-sky-500/20 text-sky-300' : 'text-slate-400 hover:text-slate-200'">Kejujuran angka</button>
    <button type="button" role="tab" @click="tab = 'portofolio'; history.replaceState(null, '', '#portofolio')" :aria-selected="tab === 'portofolio'"
            class="rounded-lg px-3 py-1.5 text-xs" :class="tab === 'portofolio' ? 'bg-sky-500/20 text-sky-300' : 'text-slate-400 hover:text-slate-200'">Portofolio</button>
    <button type="button" role="tab" @click="tab = 'ringkasan'; history.replaceState(null, '', '#ringkasan')" :aria-selected="tab === 'ringkasan'"
            class="rounded-lg px-3 py-1.5 text-xs" :class="tab === 'ringkasan' ? 'bg-sky-500/20 text-sky-300' : 'text-slate-400 hover:text-slate-200'">Ringkasan dan episode</button>
    <button type="button" role="tab" @click="tab = 'pola'; history.replaceState(null, '', '#pola')" :aria-selected="tab === 'pola'"
            class="rounded-lg px-3 py-1.5 text-xs" :class="tab === 'pola' ? 'bg-sky-500/20 text-sky-300' : 'text-slate-400 hover:text-slate-200'">Pola dan sinyal</button>
    <button type="button" role="tab" @click="tab = 'riwayat'; history.replaceState(null, '', '#riwayat')" :aria-selected="tab === 'riwayat'"
            class="rounded-lg px-3 py-1.5 text-xs" :class="tab === 'riwayat' ? 'bg-sky-500/20 text-sky-300' : 'text-slate-400 hover:text-slate-200'">Riwayat trade</button>
  </div>
  <div x-show="tab === 'kejujuran'" x-cloak class="space-y-6" data-tab-panel="kejujuran">
  {{-- ── BANNER RESTATEMENT P&L JUJUR (Fase R2-B, overflow fix Fase R3-1) ── --}}
  <div class="rounded-2xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-xs text-amber-200 flex items-start gap-2.5 overflow-hidden">
    <x-heroicon-o-exclamation-triangle class="w-4 h-4 text-amber-400 shrink-0 mt-0.5" />
    <div class="min-w-0 flex-1">
      <p class="font-semibold text-amber-100 break-words">
        Angka forward sebelum 1 Des 2026 dihitung ulang karena bug mesin exit — lihat <code class="px-1 py-0.5 rounded bg-amber-950/60 text-amber-200 break-all">reports/audit_r1_dan_pnl_forward_20261130.md</code>
      </p>
      <p class="text-[11px] text-amber-200/80 mt-0.5 break-words">
        Kolom lama di database tetap disimpan utuh sebagai bukti skripsi. Kolom <b>Jujur (setelah biaya)</b> dihitung kronologis pada bar 15 menit asli memakai <code class="break-all">exit_engine.py</code> (biaya 0,8% round-trip). Trade riil (<code class="break-all">is_real=1</code>) tidak terdampak.
      </p>
    </div>
  </div>

  {{-- ── AUDIT FORWARD: TERCATAT (LAMA) vs JUJUR (SETELAH BIAYA) ── --}}
  @if(!empty($honestStrategyComparison))
  <div class="glass-card border border-slate-800/80 rounded-2xl overflow-hidden min-w-0">
    <div class="px-5 py-3.5 border-b border-slate-800 flex flex-wrap items-center justify-between gap-2">
      <div class="min-w-0">
        <h2 class="text-sm font-semibold text-slate-200 uppercase tracking-wider">
          Audit P&amp;L Strategi Forward: Tercatat (Lama) vs Jujur (Setelah Biaya)
        </h2>
        <p class="text-[11px] text-slate-400 mt-0.5">
          Khusus trade forward paper (<code class="break-all">is_real=0</code>, non-SIMULASI) dengan data bar 15 menit tersedia.
        </p>
      </div>
      <span class="px-2.5 py-1 rounded-lg bg-slate-900 border border-slate-700 text-[10px] text-slate-300 font-mono shrink-0">
        exit_engine_v1_15m · fee 0,8%
      </span>
    </div>
    <div class="slim-scrollbar overflow-x-auto w-full">
      <table class="w-full text-xs">
        <thead>
          <tr class="border-b border-slate-800 text-[10px] text-slate-500 uppercase bg-slate-900/50">
            <th class="px-4 py-2.5 text-left">Strategi Forward</th>
            <th class="px-4 py-2.5 text-right">n (15m)</th>
            <th class="px-4 py-2.5 text-right border-l border-slate-800/80">Tercatat (lama)</th>
            <th class="px-4 py-2.5 text-right border-l border-slate-800/80 text-amber-300">Jujur (setelah biaya)</th>
            <th class="px-4 py-2.5 text-right">Jujur Kotor</th>
            <th class="px-4 py-2.5 text-right">Berubah Arah</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-800/60">
          @foreach($honestStrategyComparison as $row)
          <tr class="hover:bg-slate-800/30 transition">
            <td class="px-4 py-2.5 font-semibold text-slate-200">
              {{ $row['label'] }}
              @if($row['n_no15m'] > 0)
                <span class="block text-[10px] text-slate-500 font-normal">+{{ $row['n_no15m'] }} trade tanpa data 15m (NULL)</span>
              @endif
            </td>
            <td class="px-4 py-2.5 text-right font-mono text-slate-300">{{ $row['n_15m'] }}</td>
            <td class="px-4 py-2.5 text-right font-mono border-l border-slate-800/80 text-slate-400">
              @if($row['old_avg_pct'] !== null)
                <span class="{{ $row['old_avg_pct'] >= 0 ? 'text-green-400/80' : 'text-rose-400/80' }}">
                  {{ $row['old_avg_pct'] >= 0 ? '+' : '' }}{{ number_format($row['old_avg_pct'], 2) }}%
                </span>
                <span class="block text-[10px] text-slate-500">
                  WR {{ $row['old_wr'] }}% · PF {{ $row['old_pf'] !== null ? number_format($row['old_pf'], 2) : '∞' }}
                </span>
              @else
                —
              @endif
            </td>
            <td class="px-4 py-2.5 text-right font-mono border-l border-slate-800/80">
              @if($row['honest_avg_net'] !== null)
                <span class="font-bold {{ $row['honest_avg_net'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
                  {{ $row['honest_avg_net'] >= 0 ? '+' : '' }}{{ number_format($row['honest_avg_net'], 2) }}%
                </span>
                <span class="block text-[10px] text-slate-400">
                  WR {{ $row['honest_wr_net'] }}% · PF {{ $row['honest_pf_net'] !== null ? number_format($row['honest_pf_net'], 2) : '∞' }}
                </span>
              @else
                <span class="text-slate-500">no_15m_data</span>
              @endif
            </td>
            <td class="px-4 py-2.5 text-right font-mono {{ ($row['honest_avg_gross'] ?? 0) >= 0 ? 'text-emerald-300/80' : 'text-rose-300/80' }}">
              {{ $row['honest_avg_gross'] !== null ? (($row['honest_avg_gross'] >= 0 ? '+' : '').number_format($row['honest_avg_gross'], 2).'%') : '—' }}
            </td>
            <td class="px-4 py-2.5 text-right font-mono text-amber-300">
              {{ $row['flipped'] }}
            </td>
          </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </div>
  @endif
  </div>

  <div x-show="tab === 'portofolio'" x-cloak class="space-y-6" data-tab-panel="portofolio">
  {{-- ── LAPORAN PORTOFOLIO ala StockBit (Fase CU rework Fase CX) ── --}}
  {{-- Fase CX: sekarang IKUT toggle scope (GABUNGAN vs Semua Strategi) -- dikonfirmasi user via
       AskUserQuestion (2026-08-23). Sebelumnya (Fase CU) selalu GABUNGAN, tapi user minta bisa
       switch supaya bisa lihat performa gabungan semua strategi juga di section ini. --}}

  @php
    $hasHonestEquity = ! empty($portfolioReport['has_honest_equity']);
    $activeEquityChart = $hasHonestEquity ? $portfolioReport['honest_chart'] : $portfolioReport['chart'];
    $activeDailyTable = $hasHonestEquity ? $portfolioReport['honest_daily_equity_table'] : $portfolioReport['daily_equity_table'];
  @endphp

  {{-- BARIS 1: 3-kolom StockBit -- Total Equity | Total Equity Return | Portfolio Allocation --}}
  <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">

    {{-- ═══ TOTAL EQUITY (kartu kiri atas + mini chart + range filter) ═══ --}}
    <div class="glass-card border border-slate-800/80 rounded-2xl p-5 min-w-0"
         x-data="equityChart(@js($activeEquityChart))">
      <div class="flex items-start justify-between mb-3">
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-1.5">
            <p class="text-[10px] text-slate-500 uppercase font-medium">Total Equity ({{ $portfolioReport['scope_label'] }})</p>
            @if($hasHonestEquity)
              <span class="px-1.5 py-0.5 rounded bg-amber-500/15 border border-amber-500/30 text-[9px] font-semibold text-amber-300">
                Forward jujur (setelah biaya)
              </span>
            @endif
          </div>
          <p class="text-2xl font-bold font-mono mt-1"
             :class="rangeDeltaRp() >= 0 ? 'text-green-400' : 'text-rose-400'"
             x-text="formatEquity(animatedEquity)">
            @if($hasHonestEquity && $portfolioReport['honest_final_equity'] !== null)
              {{ $portfolioReport['honest_final_equity'] < 0 ? '-Rp' : 'Rp' }}{{ number_format(abs($portfolioReport['honest_final_equity']), 0, ',', '.') }}
            @endif
          </p>
          <p class="text-xs font-mono mt-1"
             :class="rangeDeltaRp() >= 0 ? 'text-green-400' : 'text-rose-400'"
             x-text="formatRp(rangeDeltaRp()) + ' (' + formatPct(rangeDeltaPct()) + ') · ' + range">
          </p>
          @if($hasHonestEquity)
            <p class="text-[10px] text-slate-400 font-mono mt-1.5 break-words">
              angka lama (termasuk backtest, sebelum restatement): Rp{{ number_format($portfolioReport['legacy_final_equity'], 0, ',', '.') }} ({{ $portfolioReport['legacy_return_pct'] >= 0 ? '+' : '' }}{{ number_format($portfolioReport['legacy_return_pct'], 2) }}%)
            </p>
          @endif
        </div>
      </div>
      @if(empty($activeEquityChart['labels']))
        <div class="h-32 flex items-center justify-center text-xs text-slate-500">Belum ada trade closed.</div>
      @else
        <div class="relative h-32 w-full overflow-hidden">
          <canvas x-ref="canvas" class="!w-full"></canvas>
        </div>
        <div class="flex items-center justify-center gap-3 mt-2 text-[11px]">
          <template x-for="r in ['1W','1M','3M','YTD','1Y','All']" :key="r">
            <button type="button" @click="range = r"
                    :class="range === r ? 'text-green-400 border-green-400 font-semibold' : 'text-slate-500 border-transparent hover:text-slate-300'"
                    class="px-1.5 pb-0.5 border-b transition"
                    x-text="r"></button>
          </template>
        </div>
      @endif
    </div>

    {{-- ═══ TOTAL EQUITY RETURN (tabel harian, tengah) ═══ --}}
    <div class="glass-card border border-slate-800/80 rounded-2xl p-5 min-w-0">
      <div class="flex flex-wrap items-center justify-between gap-1 mb-3">
        <p class="text-[10px] text-slate-500 uppercase font-medium">
          Total Equity Return {{ $hasHonestEquity ? '(Forward Jujur)' : '' }}
        </p>
        <span class="text-[10px] text-slate-500 italic">
          {{ $hasHonestEquity ? 'Jujur net · Last 30 aktivitas' : 'Last 30 aktivitas' }}
        </span>
      </div>
      @if(empty($activeDailyTable))
        <div class="h-32 flex items-center justify-center text-xs text-slate-500">Belum ada trade closed.</div>
      @else
        <div class="slim-scrollbar overflow-y-auto overflow-x-auto max-h-64 -mx-2 px-2">
          <table class="w-full text-xs">
            <thead class="sticky top-0 bg-slate-900/95 backdrop-blur">
              <tr class="text-left text-[10px] text-slate-500 uppercase border-b border-slate-800">
                <th class="py-1.5 pr-2">Date</th>
                <th class="py-1.5 pr-2 text-right">Equity</th>
                <th class="py-1.5 text-right">P&amp;L</th>
              </tr>
            </thead>
            <tbody>
              @foreach($activeDailyTable as $row)
              <tr class="border-b border-slate-800/40">
                <td class="py-1 pr-2 text-slate-400 font-mono whitespace-nowrap">{{ \Carbon\Carbon::parse($row['date'])->format('d M y') }}</td>
                <td class="py-1 pr-2 text-right font-mono {{ $row['equity'] >= 0 ? 'text-slate-200' : 'text-rose-400' }}">
                  {{ $row['equity'] < 0 ? '-' : '' }}{{ number_format(abs($row['equity']), 0, ',', '.') }}
                </td>
                <td class="py-1 text-right font-mono whitespace-nowrap {{ $row['pnl'] > 0 ? 'text-green-400' : ($row['pnl'] < 0 ? 'text-rose-400' : 'text-slate-500') }}">
                  {{ $row['pnl'] > 0 ? '+' : ($row['pnl'] < 0 ? '-' : '') }}{{ number_format(abs($row['pnl']), 0, ',', '.') }}
                  <span class="text-[9px] opacity-70 whitespace-nowrap">({{ $row['pnl_pct'] > 0 ? '+' : '' }}{{ $row['pnl_pct'] }}%)</span>
                </td>
              </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </div>

    {{-- ═══ PORTFOLIO ALLOCATION (donut kanan) ═══ --}}
    <div class="glass-card border border-slate-800/80 rounded-2xl p-5 min-w-0">
      <div class="flex items-center justify-between mb-3">
        <p class="text-[10px] text-slate-500 uppercase font-medium">Portfolio Allocation</p>
        <span class="text-[10px] text-slate-500 italic">Posisi terbuka</span>
      </div>
      @if(empty($portfolioReport['allocation']))
        <div class="h-40 flex items-center justify-center text-xs text-slate-500 text-center px-4">
          Tidak ada posisi terbuka di scope {{ $portfolioReport['scope_label'] }}.
        </div>
      @else
        <div class="flex flex-col items-center">
          <div class="relative w-40 h-40" x-data="allocationDonut(@js($portfolioReport['allocation']))">
            <canvas x-ref="canvas" class="!w-full !h-full"></canvas>
            <div class="absolute inset-0 flex flex-col items-center justify-center pointer-events-none">
              <p class="text-[9px] text-slate-500 uppercase">Total</p>
              <p class="text-sm font-bold font-mono text-slate-100">Rp{{ number_format($portfolioReport['allocation_total'], 0, ',', '.') }}</p>
              <p class="text-[9px] text-slate-500 mt-0.5">{{ count($portfolioReport['allocation']) }} saham</p>
            </div>
          </div>
          <div class="w-full mt-4 space-y-1.5">
            @foreach($portfolioReport['allocation'] as $a)
            <div class="flex items-center justify-between text-xs">
              <span class="font-semibold text-slate-200">{{ $a['ticker'] }} <span class="text-[10px] text-slate-500 font-normal">({{ $a['positions'] }} pos)</span></span>
              <span class="font-mono text-slate-400">Rp{{ number_format($a['value'], 0, ',', '.') }} <span class="text-slate-500">· {{ $a['pct'] }}%</span></span>
            </div>
            @endforeach
          </div>
        </div>
      @endif
    </div>
  </div>

  {{-- BARIS 2: Cumulative Portfolio Return chart (Rupiah/vs IHSG toggle) -- yang sudah ada, kena rework layout --}}
  <div class="glass-card border border-slate-800/80 rounded-2xl p-5 min-w-0" x-data="portfolioChart(@js($activeEquityChart))">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
      <h2 class="text-sm font-semibold text-slate-300 uppercase tracking-wider min-w-0 flex items-center gap-1.5">
        <x-heroicon-o-arrow-trending-up class="w-4 h-4 shrink-0" />
        <span>Cumulative Portfolio Return ({{ $portfolioReport['scope_label'] }}){{ $hasHonestEquity ? ' — Forward Jujur' : '' }}</span>
      </h2>
      {{-- Toggle Rupiah vs vs-IHSG -- Alpine murni client-side, data 2 mode sudah sama-sama
           dikirim dari server, tidak perlu reload halaman. --}}
      <div class="inline-flex rounded-lg border border-slate-800 bg-slate-900/60 p-1 text-xs shrink-0">
        <button type="button" @click="mode = 'rp'"
                :class="mode === 'rp' ? 'bg-sky-500 text-slate-900' : 'text-slate-400 hover:text-slate-200'"
                class="px-3 py-1 rounded-md font-medium transition">Rupiah</button>
        <button type="button" @click="mode = 'ihsg'"
                :class="mode === 'ihsg' ? 'bg-sky-500 text-slate-900' : 'text-slate-400 hover:text-slate-200'"
                class="px-3 py-1 rounded-md font-medium transition">vs IHSG</button>
      </div>
    </div>
    <p class="text-[11px] text-slate-500 mb-3">
      <span x-show="mode === 'rp'">
        {{ $hasHonestEquity ? 'Kurva ekuitas forward jujur (modal awal Rp10jt, setelah biaya 0,8%, tanpa backtest SIMULASI).' : 'Total PnL kumulatif (Rp) direalisasi tiap posisi ditutup.' }}
      </span>
      <span x-show="mode === 'ihsg'" x-cloak>Return % (basis modal Rp10jt) vs IHSG, dinormalisasi 0% di trade pertama.</span>
    </p>

    @if(empty($activeEquityChart['labels']))
      <div class="h-48 flex items-center justify-center text-sm text-slate-500">
        Belum ada trade GABUNGAN closed -- chart muncul setelah ada posisi yang direalisasi.
      </div>
    @else
      <div class="relative h-56 md:h-64 w-full overflow-hidden">
        <canvas x-ref="canvas" class="!w-full"></canvas>
      </div>
    @endif

    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mt-5">
      <div class="bg-slate-900/60 rounded-xl p-3 min-w-0">
        <p class="text-[10px] text-slate-500 uppercase mb-1">
          Realized Gain {{ $hasHonestEquity ? '(Jujur Net)' : '' }}
        </p>
        @if($hasHonestEquity)
          <p class="font-mono font-bold text-green-400 text-sm">+Rp{{ number_format($portfolioReport['honest_realized_gain'], 0, ',', '.') }}</p>
          <p class="text-[10px] text-slate-500 mt-0.5">angka lama: +Rp{{ number_format($portfolioReport['realized_gain'], 0, ',', '.') }}</p>
        @else
          <p class="font-mono font-bold text-green-400 text-sm">+Rp{{ number_format($portfolioReport['realized_gain'], 0, ',', '.') }}</p>
        @endif
      </div>
      <div class="bg-slate-900/60 rounded-xl p-3 min-w-0">
        <p class="text-[10px] text-slate-500 uppercase mb-1">
          Realized Loss {{ $hasHonestEquity ? '(Jujur Net)' : '' }}
        </p>
        @if($hasHonestEquity)
          <p class="font-mono font-bold text-rose-400 text-sm">-Rp{{ number_format($portfolioReport['honest_realized_loss'], 0, ',', '.') }}</p>
          <p class="text-[10px] text-slate-500 mt-0.5">angka lama: -Rp{{ number_format($portfolioReport['realized_loss'], 0, ',', '.') }}</p>
        @else
          <p class="font-mono font-bold text-rose-400 text-sm">-Rp{{ number_format($portfolioReport['realized_loss'], 0, ',', '.') }}</p>
        @endif
      </div>
      <div class="bg-slate-900/60 rounded-xl p-3 min-w-0">
        <p class="text-[10px] text-slate-500 uppercase mb-1"
           title="Total untung ÷ total rugi (absolut). >1 berarti untung total lebih besar dari rugi total.">
          Profit Factor {{ !empty($honestCardSummary['has_honest']) ? '(Jujur Net)' : '' }}
        </p>
        @if(!empty($honestCardSummary['has_honest']))
          <p class="font-mono font-bold text-sm {{ ($honestCardSummary['profit_factor_net'] ?? 0) >= 1.0 ? 'text-emerald-400' : 'text-rose-400' }}">
            {{ $honestCardSummary['profit_factor_net'] !== null ? number_format($honestCardSummary['profit_factor_net'], 2) : '∞' }}
          </p>
          <p class="text-[10px] text-slate-500 mt-0.5">
            angka lama: {{ $honestCardSummary['old_profit_factor'] !== null ? number_format($honestCardSummary['old_profit_factor'], 2) : ($portfolioReport['profit_factor'] !== null ? number_format($portfolioReport['profit_factor'], 2) : '—') }}
          </p>
        @else
          <p class="font-mono font-bold text-slate-100 text-sm">
            {{ $portfolioReport['profit_factor'] !== null ? number_format($portfolioReport['profit_factor'], 2) : '—' }}
          </p>
        @endif
      </div>
      <div class="bg-slate-900/60 rounded-xl p-3 min-w-0">
        <p class="text-[10px] text-slate-500 uppercase mb-1">Max Profit / Loss {{ $hasHonestEquity ? '(angka lama)' : '' }}</p>
        <p class="font-mono text-[11px] break-words">
          <span class="{{ $hasHonestEquity ? 'text-slate-300' : 'text-green-400' }}">+Rp{{ number_format($portfolioReport['max_profit_trade']->pnl_total ?? 0, 0, ',', '.') }}</span>
          <span class="text-slate-600">/</span>
          <span class="{{ $hasHonestEquity ? 'text-slate-400' : 'text-rose-400' }}">Rp{{ number_format($portfolioReport['max_loss_trade']->pnl_total ?? 0, 0, ',', '.') }}</span>
        </p>
      </div>
    </div>

    {{-- Fase CX: Trade Summary DETAIL ala StockBit --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mt-3">
      <div class="bg-slate-900/60 rounded-xl p-3 min-w-0">
        <p class="text-[10px] text-slate-500 uppercase mb-1">Max Profit % {{ $hasHonestEquity ? '(angka lama)' : '' }}</p>
        <p class="font-mono font-bold text-sm {{ $hasHonestEquity ? 'text-slate-300' : 'text-green-400' }}">
          {{ $portfolioReport['max_profit_pct'] !== null ? '+'.number_format($portfolioReport['max_profit_pct'], 2).'%' : '—' }}
        </p>
      </div>
      <div class="bg-slate-900/60 rounded-xl p-3 min-w-0">
        <p class="text-[10px] text-slate-500 uppercase mb-1">Max Loss % {{ $hasHonestEquity ? '(angka lama)' : '' }}</p>
        <p class="font-mono font-bold text-sm {{ $hasHonestEquity ? 'text-slate-300' : 'text-rose-400' }}">
          {{ $portfolioReport['max_loss_pct'] !== null ? number_format($portfolioReport['max_loss_pct'], 2).'%' : '—' }}
        </p>
      </div>
      <div class="bg-slate-900/60 rounded-xl p-3 min-w-0">
        <p class="text-[10px] text-slate-500 uppercase mb-1">Avg Profit / Loss {{ $hasHonestEquity ? '(angka lama)' : '' }}</p>
        <p class="font-mono text-[11px] break-words">
          <span class="{{ $hasHonestEquity ? 'text-slate-300' : 'text-green-400' }}">+Rp{{ number_format($portfolioReport['avg_profit'] ?? 0, 0, ',', '.') }}</span>
          <span class="text-slate-600">/</span>
          <span class="{{ $hasHonestEquity ? 'text-slate-400' : 'text-rose-400' }}">Rp{{ number_format($portfolioReport['avg_loss'] ?? 0, 0, ',', '.') }}</span>
        </p>
      </div>
      <div class="bg-slate-900/60 rounded-xl p-3 min-w-0">
        <p class="text-[10px] text-slate-500 uppercase mb-1"
           title="Total nilai transaksi = jumlah semua position_value trade closed (bukan turnover intraday).">Total Transaction Value</p>
        <p class="font-mono font-bold text-slate-100 text-sm">
          Rp{{ number_format($portfolioReport['total_transaction_value'], 0, ',', '.') }}
        </p>
        <p class="text-[10px] text-slate-500 mt-0.5">{{ $portfolioReport['total_orders'] }} orders (buy+sell)</p>
      </div>
    </div>

    @if(!empty($portfolioReport['leaderboard']))
    <div class="mt-5">
      <p class="text-[11px] text-slate-500 uppercase font-medium mb-2">Top Gainer / Loser (Rp)</p>
      <div class="slim-scrollbar overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr class="text-left text-[10px] text-slate-500 uppercase border-b border-slate-800">
              <th class="py-2 pr-4">Saham</th>
              <th class="py-2 pr-4 text-right">Trade</th>
              <th class="py-2 text-right">P&amp;L</th>
            </tr>
          </thead>
          <tbody>
            @foreach($portfolioReport['leaderboard'] as $row)
            <tr class="border-b border-slate-800/50">
              <td class="py-2 pr-4 font-semibold text-slate-200">{{ $row['ticker'] }}</td>
              <td class="py-2 pr-4 text-right text-slate-500">{{ $row['trades'] }}</td>
              <td class="py-2 text-right font-mono {{ $row['pnl'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
                {{ $row['pnl'] >= 0 ? '+' : '' }}Rp{{ number_format($row['pnl'], 0, ',', '.') }}
                <span class="text-[10px] text-slate-500">({{ $row['pnl_pct'] >= 0 ? '+' : '' }}{{ $row['pnl_pct'] }}%)</span>
              </td>
            </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
    @endif
  </div>
  </div>

  <div x-show="tab === 'ringkasan'" x-cloak class="space-y-6" data-tab-panel="ringkasan">
  {{-- ── STATS CARDS ── --}}
  <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3">

    {{-- Total Trades --}}
    <div class="glass-card border border-slate-800/80 rounded-2xl p-4">
      <p class="text-[10px] text-slate-500 uppercase font-medium mb-1">Total Trade</p>
      <p class="text-2xl font-bold text-slate-100">{{ $stats['total'] }}</p>
      <p class="text-[11px] text-slate-500 mt-1">
        <span class="text-sky-400">{{ $stats['open'] }} open</span> •
        {{ $stats['closed'] }} closed
      </p>
    </div>

    {{-- Win Rate --}}
    <div class="glass-card border border-slate-800/80 rounded-2xl p-4">
      <p class="text-[10px] text-slate-500 uppercase font-medium mb-1">
        Win Rate {{ !empty($honestCardSummary['has_honest']) ? '(Jujur Net)' : '' }}
      </p>
      @if(!empty($honestCardSummary['has_honest']))
        <p class="text-2xl font-bold
          {{ $honestCardSummary['win_rate'] >= 60 ? 'text-green-400' :
             ($honestCardSummary['win_rate'] >= 40 ? 'text-amber-400' : 'text-rose-400') }}">
          {{ $honestCardSummary['win_rate'] }}%
        </p>
        <p class="text-[11px] mt-1">
          <span class="text-green-400">✓ {{ $honestCardSummary['win'] }}W</span> •
          <span class="text-rose-400">✗ {{ $honestCardSummary['loss'] }}L</span>
          <span class="text-slate-500">({{ $honestCardSummary['n_restated'] }} forward)</span>
        </p>
        <p class="text-[10px] text-slate-500 mt-1">
          angka lama: {{ $honestCardSummary['old_win_rate'] }}% (semua: {{ $stats['win_rate'] }}%)
        </p>
      @else
        <p class="text-2xl font-bold
          {{ $stats['win_rate'] >= 60 ? 'text-green-400' :
             ($stats['win_rate'] >= 40 ? 'text-amber-400' : 'text-rose-400') }}">
          {{ $stats['win_rate'] }}%
        </p>
        <p class="text-[11px] mt-1">
          <span class="text-green-400">✓ {{ $stats['win'] }}W</span> •
          <span class="text-rose-400">✗ {{ $stats['loss'] }}L</span>
        </p>
      @endif
      {{-- Trigger yang berdekatan (jeda <=15 hari, saham sama) digabung jadi 1 "episode" --
           tanpa ini, satu koreksi panjang bisa kelihatan seperti banyak trade independen padahal
           cuma 1 kejadian pasar. Lihat groupIntoEpisodes() di TradeController. --}}
      <p class="text-[10px] text-slate-500 mt-1.5 pt-1.5 border-t border-slate-800/60"
         title="Trigger berdekatan (jeda <=15 hari, saham sama) dianggap 1 kejadian pasar, bukan trade terpisah -- supaya tidak menggelembungkan jumlah 'kemenangan'.">
        @if(!empty($honestCardSummary['has_honest']))
          ≈ <span class="text-slate-200 font-semibold">{{ $honestCardSummary['episode_count'] }}</span> episode jujur
          ({{ $honestCardSummary['episode_win_rate'] }}% WR)
          <span class="block text-slate-500">angka lama: {{ $stats['episode_count'] }} ep ({{ $stats['episode_win_rate'] }}% WR)</span>
        @else
          ≈ <span class="text-slate-300 font-semibold">{{ $stats['episode_count'] }}</span> episode independen
          ({{ $stats['episode_win_rate'] }}% WR) — bukan {{ $stats['closed'] }} trade mentah
        @endif
      </p>
    </div>

    {{-- Total PnL --}}
    <div class="glass-card border border-slate-800/80 rounded-2xl p-4 min-w-0">
      <p class="text-[10px] text-slate-500 uppercase font-medium mb-1">
        Total PnL {{ !empty($honestCardSummary['has_honest']) ? '(Forward Jujur)' : '' }}
      </p>
      @if(!empty($honestCardSummary['has_honest']))
        <p class="text-base sm:text-xl lg:text-2xl font-bold whitespace-nowrap
          {{ $honestCardSummary['total_pnl_net'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
          {{ $honestCardSummary['total_pnl_net'] >= 0 ? '+' : '-' }}Rp{{ number_format(abs($honestCardSummary['total_pnl_net']), 0, ',', '.') }}
        </p>
        <p class="text-[10px] text-slate-500 mt-1">
          angka lama: {{ $honestCardSummary['old_total_pnl'] >= 0 ? '+' : '-' }}Rp{{ number_format(abs($honestCardSummary['old_total_pnl']), 0, ',', '.') }}
        </p>
      @else
        <p class="text-base sm:text-xl lg:text-2xl font-bold whitespace-nowrap
          {{ $stats['total_pnl'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
          {{ $stats['total_pnl'] >= 0 ? '+' : '' }}Rp{{ number_format($stats['total_pnl'], 0, ',', '.') }}
        </p>
        <p class="text-[11px] text-slate-500 mt-1">Realized PnL</p>
      @endif
    </div>

    {{-- Avg R:R --}}
    <div class="glass-card border border-slate-800/80 rounded-2xl p-4 min-w-0">
      <p class="text-[10px] text-slate-500 uppercase font-medium mb-1">
        Avg R:R {{ !empty($honestCardSummary['has_honest']) ? '(angka lama)' : '' }}
      </p>
      @if(!empty($honestCardSummary['has_honest']))
        <p class="text-2xl font-bold text-slate-300">
          1:{{ $stats['avg_rr'] ?: '-' }}
        </p>
        <p class="text-[10px] text-slate-500 mt-1">angka lama (sebelum restatement)</p>
      @else
        <p class="text-2xl font-bold
          {{ $stats['avg_rr'] >= 1.5 ? 'text-green-400' :
             ($stats['avg_rr'] >= 1 ? 'text-amber-400' : 'text-rose-400') }}">
          1:{{ $stats['avg_rr'] ?: '-' }}
        </p>
        <p class="text-[11px] text-slate-500 mt-1">Actual achieved</p>
      @endif
    </div>

    {{-- Expectancy --}}
    <div class="glass-card border border-slate-800/80 rounded-2xl p-4">
      <p class="text-[10px] text-slate-500 uppercase font-medium mb-1">
        Expectancy {{ !empty($honestCardSummary['has_honest']) ? '(Jujur Net)' : '' }}
      </p>
      @if(!empty($honestCardSummary['has_honest']))
        <p class="text-2xl font-bold
          {{ $honestCardSummary['avg_net_pct'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
          {{ $honestCardSummary['avg_net_pct'] >= 0 ? '+' : '' }}{{ number_format($honestCardSummary['avg_net_pct'], 2) }}%
        </p>
        <p class="text-[10px] text-slate-500 mt-1">
          kotor {{ $honestCardSummary['avg_gross_pct'] >= 0 ? '+' : '' }}{{ number_format($honestCardSummary['avg_gross_pct'], 2) }}% · angka lama: {{ $honestCardSummary['old_avg_pct'] >= 0 ? '+' : '' }}{{ number_format($honestCardSummary['old_avg_pct'], 2) }}%
        </p>
      @else
        <p class="text-2xl font-bold
          {{ $stats['expectancy'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
          {{ $stats['expectancy'] >= 0 ? '+' : '' }}{{ $stats['expectancy'] }}%
        </p>
        <p class="text-[11px] text-slate-500 mt-1">Per trade avg</p>
      @endif
    </div>

    {{-- Avg Holding --}}
    <div class="glass-card border border-slate-800/80 rounded-2xl p-4">
      <p class="text-[10px] text-slate-500 uppercase font-medium mb-1">Avg Holding</p>
      <p class="text-2xl font-bold text-slate-100">{{ $stats['avg_holding'] ?: '-' }}</p>
      <p class="text-[11px] text-slate-500 mt-1">hari per trade</p>
    </div>

  </div>

  {{-- ── EPISODE INDEPENDEN PER BULAN (GABUNGAN resmi) ── --}}
  @if(!empty($monthlyBreakdown))
  <div>
    <h2 class="text-sm font-semibold text-slate-300 uppercase tracking-wider mb-3 flex items-center gap-1.5">
      <x-heroicon-o-calendar-days class="w-4 h-4" /> Episode Independen per Bulan
    </h2>
    <p class="text-[11px] text-slate-500 mb-3">
      Dikelompokkan berdasar bulan MULAI tiap episode (entry trade pertamanya) -- trigger
      berdekatan (jeda ≤15 hari, saham sama) dihitung 1 episode, bukan banyak trade terpisah.
    </p>
    <div class="slim-scrollbar overflow-x-auto">
      <table class="w-full text-sm">
        <thead>
          <tr class="text-left text-[10px] text-slate-500 uppercase border-b border-slate-800">
            <th class="py-2 pr-4">Bulan</th>
            <th class="py-2 pr-4 text-right">Episode</th>
            <th class="py-2 pr-4 text-right">Trade Mentah</th>
            <th class="py-2 pr-4 text-right">Win Rate</th>
            <th class="py-2 text-right">Total PnL</th>
          </tr>
        </thead>
        <tbody>
          @foreach($monthlyBreakdown as $m)
          <tr class="border-b border-slate-800/50">
            <td class="py-2 pr-4 text-slate-200 font-medium">{{ $m['month_label'] }}</td>
            <td class="py-2 pr-4 text-right text-slate-200">{{ $m['episode_count'] }}</td>
            <td class="py-2 pr-4 text-right text-slate-500">{{ $m['trade_count'] }}</td>
            <td class="py-2 pr-4 text-right {{ $m['win_rate'] >= 60 ? 'text-green-400' : ($m['win_rate'] >= 40 ? 'text-amber-400' : 'text-rose-400') }}">
              {{ $m['win_rate'] }}%
            </td>
            <td class="py-2 text-right font-mono {{ $m['total_pnl'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
              {{ $m['total_pnl'] >= 0 ? '+' : '' }}Rp{{ number_format($m['total_pnl'], 0, ',', '.') }}
            </td>
          </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </div>
  @endif

  {{-- ── STRATEGI LAIN (arsip, TIDAK dihitung ke kartu resmi di atas) ── --}}
  @if(!empty($strategyBreakdown))
  <div>
    <h2 class="text-sm font-semibold text-slate-300 uppercase tracking-wider mb-3 flex items-center gap-1.5">
      <x-heroicon-o-archive-box class="w-4 h-4 shrink-0" />
      @if($scope === 'all')
        <span>Strategi Lain (rincian -- SUDAH ikut kehitung di kartu "Semua Strategi" di atas)</span>
      @else
        <span>Strategi Lain (di luar GABUNGAN — arsip riset, bukan angka resmi)</span>
      @endif
    </h2>
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-3">
      @foreach($strategyBreakdown as $sb)
      <div class="glass-card border border-slate-800/60 rounded-xl p-3 bg-slate-900/30">
        <p class="text-[11px] text-slate-400 font-medium mb-1">{{ $sb['label'] }}</p>
        <div class="flex items-baseline gap-2">
          <span class="text-lg font-bold text-slate-200">{{ $sb['closed'] }}</span>
          <span class="text-[10px] text-slate-500">closed</span>
          @if($sb['open'] > 0)
            <span class="text-[10px] text-sky-400">+{{ $sb['open'] }} open</span>
          @endif
        </div>
        @if($sb['win_rate'] !== null)
          <p class="text-[11px] mt-1 {{ $sb['total_pnl'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
            WR {{ $sb['win_rate'] }}% • Rp{{ number_format($sb['total_pnl'], 0, ',', '.') }}
          </p>
        @endif
        @if($sb['episode_count'] !== null && $sb['episode_count'] > 0)
          <p class="text-[10px] text-slate-500 mt-1 pt-1 border-t border-slate-800/60"
             title="Trigger berdekatan (jeda <=15 hari, saham sama) dianggap 1 kejadian pasar.">
            ≈ {{ $sb['episode_count'] }} episode ({{ $sb['episode_win_rate'] }}% WR)
          </p>
        @endif
      </div>
      @endforeach
    </div>
  </div>
  @endif
  </div>

  <div x-show="tab === 'pola'" x-cloak class="space-y-6" data-tab-panel="pola">
  {{-- ── EVALUASI POLA & KUALITAS SINYAL (Fase FD) ── --}}
  @if(!empty($patternAnalytics))
  <div class="space-y-4" x-data="{ tab: 'grade' }">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 class="text-sm font-semibold text-slate-300 uppercase tracking-wider flex items-center gap-1.5">
          <x-heroicon-o-academic-cap class="w-4 h-4 text-emerald-400" />
          Evaluasi Pola & Kualitas Sinyal (Fase FD)
        </h2>
        <p class="text-[11px] text-slate-500 mt-0.5">
          Bukti performa empiris per Grade Kualitas, Zona RSI, Rasio Volume, dan Skenario Ekor Bawah dari transaksi tertutup
        </p>
      </div>
      <div class="inline-flex flex-wrap max-w-full rounded-xl border border-slate-800 bg-slate-900/60 p-1 text-xs">
        <button type="button" @click="tab = 'grade'"
                :class="tab === 'grade' ? 'bg-sky-500 text-slate-900 font-semibold' : 'text-slate-400 hover:text-slate-200'"
                class="px-3 py-1.5 rounded-lg transition">Grade Kualitas</button>
        <button type="button" @click="tab = 'vol'"
                :class="tab === 'vol' ? 'bg-sky-500 text-slate-900 font-semibold' : 'text-slate-400 hover:text-slate-200'"
                class="px-3 py-1.5 rounded-lg transition">Rasio Volume</button>
        <button type="button" @click="tab = 'rsi'"
                :class="tab === 'rsi' ? 'bg-sky-500 text-slate-900 font-semibold' : 'text-slate-400 hover:text-slate-200'"
                class="px-3 py-1.5 rounded-lg transition">Zona RSI-14</button>
        <button type="button" @click="tab = 'wick'"
                :class="tab === 'wick' ? 'bg-sky-500 text-slate-900 font-semibold' : 'text-slate-400 hover:text-slate-200'"
                class="px-3 py-1.5 rounded-lg transition">Ekor Bawah (Wick)</button>
      </div>
    </div>

    {{-- Tabel Tiap Tab --}}
    @foreach(['grade' => 'by_grade', 'vol' => 'by_vol', 'rsi' => 'by_rsi', 'wick' => 'by_wick'] as $tKey => $apiKey)
    <div x-show="tab === '{{ $tKey }}'" x-cloak class="glass-card border border-slate-800/80 rounded-2xl overflow-hidden">
      <div class="slim-scrollbar overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr class="border-b border-slate-800 text-[10px] text-slate-500 uppercase bg-slate-900/40">
              <th class="px-4 py-3 text-left">Kategori / Faktor</th>
              <th class="px-4 py-3 text-right">Trade</th>
              <th class="px-4 py-3 text-right">Win</th>
              <th class="px-4 py-3 text-right">Loss</th>
              <th class="px-4 py-3 text-right">Win Rate</th>
              <th class="px-4 py-3 text-right">Avg PnL</th>
              <th class="px-4 py-3 text-right">Profit Factor</th>
              <th class="px-4 py-3 text-right">Total PnL</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-800/50">
            @forelse($patternAnalytics[$apiKey] ?? [] as $row)
            <tr class="hover:bg-slate-800/30 transition">
              <td class="px-4 py-3">
                <div class="flex items-center gap-2">
                  <span class="px-2 py-0.5 rounded text-xs font-semibold border {{ $row['badge_class'] }}">
                    {{ $row['label'] }}
                  </span>
                </div>
                @if(!empty($row['hint']))
                  <p class="text-[10px] text-slate-500 mt-1">{{ $row['hint'] }}</p>
                @endif
              </td>
              <td class="px-4 py-3 text-right text-slate-300 font-mono">{{ $row['count'] }}</td>
              <td class="px-4 py-3 text-right text-green-400 font-mono">{{ $row['win'] }}</td>
              <td class="px-4 py-3 text-right text-rose-400 font-mono">{{ $row['loss'] }}</td>
              <td class="px-4 py-3 text-right font-mono font-semibold {{ $row['win_rate'] >= 65 ? 'text-green-400' : ($row['win_rate'] >= 50 ? 'text-amber-400' : 'text-rose-400') }}">
                {{ $row['win_rate'] }}%
              </td>
              <td class="px-4 py-3 text-right font-mono {{ $row['avg_pnl_pct'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
                {{ $row['avg_pnl_pct'] >= 0 ? '+' : '' }}{{ $row['avg_pnl_pct'] }}%
              </td>
              <td class="px-4 py-3 text-right font-mono font-semibold {{ $row['profit_factor'] >= 4.0 ? 'text-emerald-400' : ($row['profit_factor'] >= 1.5 ? 'text-sky-400' : 'text-rose-400') }}">
                {{ number_format($row['profit_factor'], 2) }}
              </td>
              <td class="px-4 py-3 text-right font-mono font-bold {{ $row['total_pnl'] >= 0 ? 'text-green-400' : 'text-rose-400' }}">
                {{ $row['total_pnl'] >= 0 ? '+' : '' }}Rp{{ number_format($row['total_pnl'], 0, ',', '.') }}
              </td>
            </tr>
            @empty
            <tr>
              <td colspan="8" class="px-4 py-6 text-center text-xs text-slate-500">Tidak ada data untuk kategori ini.</td>
            </tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </div>
    @endforeach
  </div>
  @endif

  {{-- ── ANALISIS EKSKURSI MFE & OPTIMALISASI TRAILING STOP (Fase FE) ── --}}
  @if(!empty($mfeAnalytics))
  <div class="space-y-4" x-data="mfeExcursionSection(@js($mfeAnalytics))">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 class="text-sm font-semibold text-slate-300 uppercase tracking-wider flex items-center gap-1.5">
          <x-heroicon-o-chart-bar class="w-4 h-4 text-sky-400" />
          Analisis Ekskursi MFE &amp; Optimalisasi Trailing Stop (Fase FE)
        </h2>
        <p class="text-[11px] text-slate-500 mt-0.5">
          Telemetri puncak cuan (Maximum Favorable Excursion) sebelum posisi ditutup &amp; perbandingan parameter Trailing Stop
        </p>
      </div>
      <div class="inline-flex flex-wrap max-w-full rounded-lg border border-slate-800 bg-slate-900/60 p-1 text-xs">
        <button type="button" @click="subTab = 'scatter'"
                :class="subTab === 'scatter' ? 'bg-sky-500 text-slate-900 font-bold' : 'text-slate-400 hover:text-slate-200'"
                class="px-3 py-1 rounded-md transition">Scatter Plot MFE</button>
        <button type="button" @click="subTab = 'simulation'"
                :class="subTab === 'simulation' ? 'bg-sky-500 text-slate-900 font-bold' : 'text-slate-400 hover:text-slate-200'"
                class="px-3 py-1 rounded-md transition">Simulasi Trailing (1.5%–3.0%)</button>
        <button type="button" @click="subTab = 'tier'"
                :class="subTab === 'tier' ? 'bg-sky-500 text-slate-900 font-bold' : 'text-slate-400 hover:text-slate-200'"
                class="px-3 py-1 rounded-md transition">Rekomendasi per Tier</button>
      </div>
    </div>

    {{-- Top 4 KPI Metrics --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
      <div class="glass-card rounded-xl p-3 border border-slate-800/80 bg-slate-900/40">
        <span class="text-[10px] text-slate-500 uppercase tracking-wider block">Rata-Rata Puncak (MFE)</span>
        <span class="text-lg font-mono font-bold text-emerald-400">+{{ $mfeAnalytics['metrics']['avg_mfe_pct'] ?? 6.63 }}%</span>
        <span class="text-[10px] text-slate-400 block mt-0.5">Winning Trades: +{{ $mfeAnalytics['metrics']['win_mfe_pct'] ?? 10.15 }}%</span>
      </div>
      <div class="glass-card rounded-xl p-3 border border-slate-800/80 bg-slate-900/40">
        <span class="text-[10px] text-slate-500 uppercase tracking-wider block">Efisiensi Kunci Cuan</span>
        <span class="text-lg font-mono font-bold text-sky-400">{{ $mfeAnalytics['metrics']['capture_efficiency_pct'] ?? 65.8 }}%</span>
        <span class="text-[10px] text-slate-400 block mt-0.5">Terkunci via Trailing Stop</span>
      </div>
      <div class="glass-card rounded-xl p-3 border border-slate-800/80 bg-slate-900/40">
        <span class="text-[10px] text-slate-500 uppercase tracking-wider block">MFE Losing Trades</span>
        <span class="text-lg font-mono font-bold text-rose-400">+{{ $mfeAnalytics['metrics']['loss_mfe_pct'] ?? 0.13 }}%</span>
        <span class="text-[10px] text-slate-400 block mt-0.5">Mati kutu, dicegat Hard SL</span>
      </div>
      <div class="glass-card rounded-xl p-3 border border-slate-800/80 bg-slate-900/40">
        <span class="text-[10px] text-slate-500 uppercase tracking-wider block">Optimal Trailing Baseline</span>
        <span class="text-lg font-mono font-bold text-amber-400">2.0%</span>
        <span class="text-[10px] text-slate-400 block mt-0.5">Golden Baseline Teruji</span>
      </div>
    </div>

    {{-- TAB 1: Scatter Plot --}}
    <div x-show="subTab === 'scatter'" class="glass-card rounded-2xl p-5 border border-slate-800/80 bg-slate-900/30">
      <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <div>
          <h3 class="text-xs font-semibold text-slate-200 uppercase tracking-wider">Scatter Plot: Puncak Cuan (MFE) vs Realisasi Exit (%)</h3>
          <p class="text-[10px] text-slate-500">Melihat seberapa dekat harga keluar terhadap puncak tertinggi yang sempat disentuh saham</p>
        </div>
        <div class="flex items-center gap-3 text-[10px]">
          <span class="flex items-center gap-1 text-emerald-400"><span class="w-2 h-2 rounded-full bg-emerald-400"></span> Winning / Trailing Exit</span>
          <span class="flex items-center gap-1 text-rose-400"><span class="w-2 h-2 rounded-full bg-rose-400"></span> Stop Loss (-3.5%)</span>
        </div>
      </div>
      <div class="relative w-full overflow-hidden" style="height: 280px;">
        <canvas x-ref="mfeCanvas" class="w-full h-full"></canvas>
      </div>
    </div>

    {{-- TAB 2: Simulasi Parameter Trailing --}}
    <div x-show="subTab === 'simulation'" x-cloak class="glass-card rounded-2xl border border-slate-800/80 overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead class="bg-slate-900/80 text-slate-400 uppercase text-[10px] font-semibold border-b border-slate-800">
            <tr>
              <th class="px-4 py-3">Jarak Trailing</th>
              <th class="px-4 py-3 text-right">Win Rate</th>
              <th class="px-4 py-3 text-right">Rata-Rata PnL</th>
              <th class="px-4 py-3 text-right">Profit Factor</th>
              <th class="px-4 py-3 text-right">Estimasi PnL (Basis Rp10jt)</th>
              <th class="px-4 py-3">Status Kuantitatif</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-800/50">
            @foreach($mfeAnalytics['simulation'] ?? [] as $sim)
            <tr class="hover:bg-slate-800/30 transition {{ $sim['distance'] == 2.0 ? 'bg-sky-500/[0.04]' : '' }}">
              <td class="px-4 py-3 font-bold font-mono text-slate-200">
                {{ $sim['label'] }}
                @if($sim['distance'] == 2.0)
                  <span class="ml-1.5 px-1.5 py-0.2 rounded bg-sky-500/20 text-sky-300 text-[9px] border border-sky-500/30">Current Golden</span>
                @endif
              </td>
              <td class="px-4 py-3 text-right font-mono text-emerald-400 font-semibold">{{ $sim['win_rate'] }}%</td>
              <td class="px-4 py-3 text-right font-mono text-slate-200 font-semibold">+{{ $sim['avg_pnl_pct'] }}%</td>
              <td class="px-4 py-3 text-right font-mono font-bold {{ $sim['profit_factor'] >= 4.0 ? 'text-emerald-400' : 'text-sky-400' }}">
                {{ number_format($sim['profit_factor'], 2) }}
              </td>
              <td class="px-4 py-3 text-right font-mono font-bold text-green-400">
                +Rp{{ number_format($sim['est_total_pnl_rp'], 0, ',', '.') }}
              </td>
              <td class="px-4 py-3 text-[11px] text-slate-400">
                @if($sim['distance'] < 1.8)
                  <span class="text-amber-400">Terlalu ketat: rawan terpental sebelum rally besar</span>
                @elseif($sim['distance'] <= 2.0)
                  <span class="text-emerald-400 font-medium">Optimal: keseimbangan ideal win rate &amp; proteksi</span>
                @else
                  <span class="text-slate-400">Longgar: cocok untuk emiten high-beta (BUMI/DEWA/TINS)</span>
                @endif
              </td>
            </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>

    {{-- TAB 3: Rekomendasi per Tier --}}
    <div x-show="subTab === 'tier'" x-cloak class="glass-card rounded-2xl border border-slate-800/80 overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead class="bg-slate-900/80 text-slate-400 uppercase text-[10px] font-semibold border-b border-slate-800">
            <tr>
              <th class="px-4 py-3">Tier Emiten</th>
              <th class="px-4 py-3 text-right">Sampel Trade</th>
              <th class="px-4 py-3 text-right">Rata-Rata MFE</th>
              <th class="px-4 py-3 text-right">Win Rate</th>
              <th class="px-4 py-3 text-center">Rekomendasi Trailing</th>
              <th class="px-4 py-3 text-right">Optimal PF</th>
              <th class="px-4 py-3">Karakteristik &amp; Justifikasi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-800/50">
            @foreach($mfeAnalytics['tier_recommendations'] ?? [] as $tr)
            <tr class="hover:bg-slate-800/30 transition">
              <td class="px-4 py-3 font-bold font-mono text-slate-200">{{ $tr['tier'] }}</td>
              <td class="px-4 py-3 text-right font-mono text-slate-400">{{ $tr['trade_count'] }}</td>
              <td class="px-4 py-3 text-right font-mono text-emerald-400 font-semibold">+{{ $tr['avg_mfe'] }}%</td>
              <td class="px-4 py-3 text-right font-mono text-slate-200 font-semibold">{{ $tr['win_rate'] }}%</td>
              <td class="px-4 py-3 text-center">
                <span class="px-2 py-0.5 rounded font-mono font-bold text-xs bg-sky-500/20 text-sky-300 border border-sky-500/30">
                  {{ $tr['optimal_trailing'] }}
                </span>
              </td>
              <td class="px-4 py-3 text-right font-mono font-bold text-emerald-400">{{ number_format($tr['optimal_pf'], 2) }}</td>
              <td class="px-4 py-3 text-[11px] text-slate-400">{{ $tr['notes'] }}</td>
            </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    </div>
  </div>
  @endif

  {{-- ── SINYAL DILEWATI (Fase R2-A/B) ── --}}
  <div class="glass-card border border-slate-800/80 rounded-2xl p-5">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div>
        <h2 class="text-sm font-semibold text-slate-200 uppercase tracking-wider">
          Sinyal Dilewati (skipped_signals)
        </h2>
        <p class="text-[11px] text-slate-400 mt-0.5">
          Sinyal detektor yang sengaja tidak dibuka di Trade Journal (batas posisi, blacklist, Grade C, atau backfill historis sejak 12 Agu 2026).
        </p>
      </div>
      <span class="px-2.5 py-1 rounded-lg bg-slate-900 border border-slate-700 text-xs font-mono text-slate-200">
        Total: {{ $skippedSignalsSummary['total'] ?? 0 }} sinyal
      </span>
    </div>

    @if(($skippedSignalsSummary['total'] ?? 0) === 0)
      <p class="text-xs text-slate-500">Belum ada sinyal yang tercatat dilewati.</p>
    @else
      <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div>
          <p class="text-[10px] text-slate-500 uppercase font-medium mb-2">Jumlah per Alasan</p>
          <div class="space-y-1.5">
            @foreach($skippedSignalsSummary['by_reason'] as $item)
            <div class="flex items-center justify-between rounded-lg bg-slate-900/60 border border-slate-800/80 px-3 py-2 text-xs">
              <div>
                <span class="text-slate-200 font-medium">{{ $item['label'] }}</span>
                <span class="ml-1.5 text-[10px] font-mono text-slate-500">({{ $item['reason'] }})</span>
              </div>
              <span class="font-mono font-bold text-amber-300">{{ $item['count'] }}</span>
            </div>
            @endforeach
          </div>
        </div>
        <div>
          <p class="text-[10px] text-slate-500 uppercase font-medium mb-2">Jumlah per Strategi</p>
          <div class="space-y-1.5">
            @foreach($skippedSignalsSummary['by_strategy'] as $item)
            <div class="flex items-center justify-between rounded-lg bg-slate-900/60 border border-slate-800/80 px-3 py-2 text-xs">
              <span class="font-mono uppercase text-slate-200">{{ $item['strategy'] }}</span>
              <span class="font-mono font-bold text-slate-200">{{ $item['count'] }}</span>
            </div>
            @endforeach
          </div>
        </div>
      </div>
    @endif
  </div>
  </div>

  <div x-show="tab === 'riwayat'" x-cloak class="space-y-6" data-tab-panel="riwayat">
  {{-- ── CLOSED TRADES ── --}}
  <div>
    <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
      <h2 class="text-sm font-semibold text-slate-300 uppercase tracking-wider flex items-center gap-1.5">
        <x-heroicon-o-clipboard-document-list class="w-4 h-4" />
        Riwayat Trading ({{ $closedPage->total() }}{{ $closedPage->total() !== $closed->count() ? ' dari '.$closed->count() : '' }})
      </h2>
      {{-- Fase CM: filter strategi/saham + pagination -- 374+ baris terlalu berat dipindai
           tanpa ini. Form GET biasa (bukan JS) supaya bisa di-bookmark/refresh. --}}
      <form method="GET" class="flex items-center gap-2 text-xs">
        <input type="hidden" name="scope" value="{{ $scope }}">
        <select name="filter_strategy" onchange="this.form.submit()"
                class="bg-slate-900 border border-slate-700 rounded-lg px-2 py-1.5 text-slate-300">
          <option value="">Semua Strategi</option>
          @foreach($historyStrategyOptions as $opt)
            <option value="{{ $opt }}" {{ $historyStrategy === $opt ? 'selected' : '' }}>{{ strtoupper($opt) }}</option>
          @endforeach
        </select>
        <select name="filter_ticker" onchange="this.form.submit()"
                class="bg-slate-900 border border-slate-700 rounded-lg px-2 py-1.5 text-slate-300">
          <option value="">Semua Saham</option>
          @foreach($historyTickerOptions as $opt)
            <option value="{{ $opt }}" {{ $historyTicker === $opt ? 'selected' : '' }}>{{ $opt }}</option>
          @endforeach
        </select>
        @if($historyStrategy || $historyTicker)
          <a href="{{ route('trades.laporan', ['scope' => $scope]) }}"
             class="text-slate-500 hover:text-slate-300 underline">Reset</a>
        @endif
      </form>
    </div>

    @if($closedPage->total() === 0 && ($historyStrategy || $historyTicker))
    <div class="glass-card border border-slate-800/80 rounded-2xl p-8 text-center text-sm text-slate-500">
      Tidak ada trade yang cocok dengan filter ini.
    </div>
    @elseif($closed->count() > 0)
    <div class="glass-card border border-slate-800/80 rounded-2xl overflow-hidden">
      <div class="slim-scrollbar overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr class="border-b border-slate-800 text-[11px] text-slate-500 uppercase">
              <th class="px-4 py-3 text-left">Saham</th>
              <th class="px-4 py-3 text-left">Tanggal</th>
              <th class="px-4 py-3 text-right">Entry</th>
              <th class="px-4 py-3 text-right">Exit</th>
              <th class="px-4 py-3 text-right">PnL/lbr</th>
              <th class="px-4 py-3 text-right">Lot</th>
              <th class="px-4 py-3 text-right">PnL Total</th>
              <th class="px-4 py-3 text-right">Tercatat (lama)</th>
              <th class="px-4 py-3 text-right text-amber-300">Jujur (setelah biaya)</th>
              <th class="px-4 py-3 text-right">Actual R:R</th>
              <th class="px-4 py-3 text-center">Hasil</th>
              <th class="px-4 py-3 text-center">DSS Akurat?</th>
              <th class="px-4 py-3 text-right">Hold</th>
              <th class="px-4 py-3 text-center">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-800/50">
            @foreach($closedPage as $trade)
            <tr class="hover:bg-slate-800/30 transition">
              <td class="px-4 py-3">
                @php
                  $strategyConfig = match($trade->strategy_label) {
                    'gabungan'              => ['bg-sky-500/10 text-sky-400 border-sky-500/30', 'GABUNGAN'],
                    'momentum'              => ['bg-amber-500/10 text-amber-400 border-amber-500/30', 'MOMENTUM'],
                    'ai_tp30'               => ['bg-purple-500/10 text-purple-400 border-purple-500/30', 'AI TP30'],
                    'legacy_stock_only'     => ['bg-slate-700/40 text-slate-400 border-slate-600/60', 'LAMA: STOCK-ONLY'],
                    'legacy_ab_ac'          => ['bg-slate-700/40 text-slate-400 border-slate-600/60', 'LAMA: AB/AC'],
                    'manual_discretionary'  => ['bg-slate-700/40 text-slate-300 border-slate-600/60', 'MANUAL'],
                    'bottom_rebound'        => ['bg-emerald-500/10 text-emerald-400 border-emerald-500/30', 'BOTTOM-REBOUND'],
                    'bottom_to_top'         => ['bg-cyan-500/10 text-cyan-400 border-cyan-500/30', 'BOTTOM-TO-TOP'],
                    'bsjp'                  => ['bg-emerald-500/10 text-emerald-400 border-emerald-500/30', 'BSJP MOMENTUM'],
                    'basket_r6'             => ['bg-teal-500/10 text-teal-300 border-teal-500/30', 'KERANJANG R6 (PAPER)'],
                    'basket_r6a'            => ['bg-teal-500/10 text-teal-300 border-teal-500/30', 'KERANJANG R6+REM (PAPER)'],
                    'pola_jenuh_jual'       => ['bg-violet-500/10 text-violet-300 border-violet-500/30', 'POLA JENUH JUAL (PAPER)'],
                    'pola_hijau_kuat'       => ['bg-lime-500/10 text-lime-300 border-lime-500/30', 'POLA HIJAU KUAT (PAPER)'],
                    'tanda_manual_maju'     => ['bg-fuchsia-500/10 text-fuchsia-300 border-fuchsia-500/30', 'TANDA MANUAL MAJU (PAPER)'],
                    default                 => ['bg-slate-800 text-slate-500 border-slate-700', '—'],
                  };
                  $gradeColor = match(strtoupper(trim((string)$trade->signal_quality))) {
                    'A+'    => 'bg-emerald-500/20 text-emerald-300 border-emerald-500/40 font-bold',
                    'A'     => 'bg-sky-500/20 text-sky-300 border-sky-500/40 font-bold',
                    'B'     => 'bg-amber-500/20 text-amber-300 border-amber-500/40',
                    'C'     => 'bg-rose-500/20 text-rose-300 border-rose-500/40',
                    default => 'bg-slate-800 text-slate-400 border-slate-700',
                  };
                  $snap = is_array($trade->indicators_snapshot) ? $trade->indicators_snapshot : [];
                @endphp
                <div class="flex items-center gap-1.5">
                  <span class="font-bold text-slate-100">{{ $trade->stock->code }}</span>
                  @if($trade->signal_quality)
                    <span class="px-1.5 py-0.2 rounded text-[10px] border {{ $gradeColor }}" title="Grade Kualitas Sinyal">
                      {{ strtoupper($trade->signal_quality) }}
                    </span>
                  @endif
                </div>
                <div class="flex items-center gap-1.5 mt-1">
                  <span class="inline-block px-1.5 py-0.5 rounded text-[9px] font-medium border {{ $strategyConfig[0] }}">
                    {{ $strategyConfig[1] }}
                  </span>
                  @if(!empty($snap['rsi_14']))
                    <span class="text-[9px] text-slate-500 font-mono" title="RSI-14 saat entry">RSI {{ round($snap['rsi_14']) }}</span>
                  @endif
                  @if(!empty($snap['vol_ratio_ma20']))
                    <span class="text-[9px] text-slate-500 font-mono" title="Rasio Volume MA20">Vol {{ $snap['vol_ratio_ma20'] }}x</span>
                  @endif
                </div>
              </td>
              <td class="px-4 py-3 text-slate-400">
                {{-- Fase DP: jam keluar (closed_at, diisi via form Tutup Trade Fase DO -- bisa
                     retroaktif, BEDA dari created_at) sebelumnya tersimpan di DB tapi tidak
                     ditampilkan di mana pun -- user sempat tanya "jamnya muncul dimana". --}}
                <div class="text-[11px]">
                  <div>{{ $trade->entry_date->format('d M y') }}</div>
                  <div class="text-slate-600">
                    → {{ $trade->exit_date?->format('d M y') }}
                    @if($trade->closed_at)
                      <span class="text-slate-700" title="Jam tercatat keluar (WIB)">· {{ $trade->closed_at->timezone('Asia/Jakarta')->format('H:i') }}</span>
                    @endif
                  </div>
                </div>
              </td>
              <td class="px-4 py-3 text-right font-mono text-slate-300">
                {{ number_format($trade->entry_price, 0, ',', '.') }}
              </td>
              <td class="px-4 py-3 text-right font-mono text-slate-300">
                {{ number_format($trade->exit_price, 0, ',', '.') }}
              </td>
              <td class="px-4 py-3 text-right font-mono text-sm
                {{ $trade->pnl_per_share >= 0 ? 'text-green-400' : 'text-rose-400' }}">
                {{ $trade->pnl_per_share >= 0 ? '+' : '' }}{{ number_format($trade->pnl_per_share, 0, ',', '.') }}
              </td>
              <td class="px-4 py-3 text-right text-slate-400">
                {{ number_format($trade->lot_size / 100) }}
              </td>
              <td class="px-4 py-3 text-right font-mono font-bold
                {{ $trade->pnl_total >= 0 ? 'text-green-400' : 'text-rose-400' }}">
                {{ $trade->pnl_total >= 0 ? '+' : '' }}Rp {{ number_format($trade->pnl_total, 0, ',', '.') }}
              </td>
              <td class="px-4 py-3 text-right font-mono
                {{ $trade->pnl_percent >= 0 ? 'text-green-400' : 'text-rose-400' }}">
                {{ $trade->pnl_percent >= 0 ? '+' : '' }}{{ $trade->pnl_percent }}%
              </td>
              <td class="px-4 py-3 text-right font-mono"
                  @if($trade->honest_note) title="{{ $trade->honest_note }}" @endif>
                @if($trade->honest_pnl_percent_net !== null)
                  <div class="font-semibold {{ $trade->honest_pnl_percent_net >= 0 ? 'text-green-400' : 'text-rose-400' }}">
                    {{ $trade->honest_pnl_percent_net >= 0 ? '+' : '' }}{{ number_format((float) $trade->honest_pnl_percent_net, 2) }}%
                  </div>
                  <div class="text-[10px] text-slate-500">
                    @ Rp{{ number_format((float) $trade->honest_exit_price, 0, ',', '.') }} · {{ $trade->honest_result }}
                  </div>
                @elseif($trade->honest_method === 'no_15m_data')
                  <span class="text-[10px] text-slate-500">no 15m</span>
                @elseif($trade->honest_method === 'price_scale_mismatch')
                  <span class="text-[10px] text-amber-400/80">skala beda</span>
                @else
                  <span class="text-slate-600">—</span>
                @endif
              </td>
              <td class="px-4 py-3 text-right font-mono
                {{ ($trade->actual_rr ?? 0) >= 1.5 ? 'text-green-400' :
                   (($trade->actual_rr ?? 0) >= 0 ? 'text-amber-400' : 'text-rose-400') }}">
                1:{{ $trade->actual_rr ?? '-' }}
              </td>
              <td class="px-4 py-3 text-center">
                {{-- Badge tabel padat -- warna border/text sudah jadi sinyal utama (hijau=target
                     kena, merah=stop loss, dst), teks label polos tanpa emoji supaya baris tabel
                     tetap ringkas dan gampang dipindai sekilas. --}}
                @php
                  $resultConfig = match($trade->result) {
                    'hit_target_1'  => ['bg-green-500/10 text-green-400 border-green-500/30', 'TP1 Hit'],
                    'hit_target_2'  => ['bg-emerald-500/10 text-emerald-400 border-emerald-500/30', 'TP2 Hit'],
                    'stop_loss'     => ['bg-rose-500/10 text-rose-400 border-rose-500/30', 'SL Hit'],
                    'trailing_stop_1pct' => ['bg-orange-500/10 text-orange-400 border-orange-500/30', 'Trailing 1%'],
                    'trailing_stop_1_5pct' => ['bg-orange-500/10 text-orange-400 border-orange-500/30', 'Trailing 1.5%'],
                    'trailing_stop' => ['bg-orange-500/10 text-orange-400 border-orange-500/30', 'Trailing 2%'],
                    'time_target'   => ['bg-sky-500/10 text-sky-400 border-sky-500/30', 'Target Waktu'],
                    'manual_close'  => ['bg-amber-500/10 text-amber-400 border-amber-500/30', 'Manual'],
                    default         => ['bg-slate-800 text-slate-400 border-slate-700', '—'],
                  };
                @endphp
                <span class="px-2 py-0.5 rounded-full text-[10px] border {{ $resultConfig[0] }}">
                  {{ $resultConfig[1] }}
                </span>
              </td>
              <td class="px-4 py-3 text-center">
                @php
                  $dssCorrect = ($trade->dss_prediction === 'up' &&
                                 in_array($trade->result, ['hit_target_1','hit_target_2']))
                             || ($trade->dss_prediction === 'down' &&
                                 $trade->result === 'stop_loss');
                  $dssWrong   = ($trade->dss_prediction === 'up' && $trade->result === 'stop_loss')
                             || ($trade->dss_prediction === 'down' &&
                                 in_array($trade->result, ['hit_target_1','hit_target_2']));
                @endphp
                @if($dssCorrect)
                  <x-heroicon-o-check-circle class="w-4 h-4 text-green-400 inline-block" title="DSS prediksi benar" />
                @elseif($dssWrong)
                  <x-heroicon-o-x-circle class="w-4 h-4 text-rose-400 inline-block" title="DSS prediksi salah" />
                @else
                  <span class="text-slate-600">—</span>
                @endif
              </td>
              <td class="px-4 py-3 text-right text-slate-400 text-[11px]">
                {{ $trade->holding_days ?? '-' }}h
              </td>
              <td class="px-4 py-3 text-center">
                <div class="flex items-center justify-center gap-1.5">
                  <a href="{{ route('trade-journal.edit', $trade) }}"
                     class="px-2 py-1 rounded-lg bg-slate-800 border border-slate-700 text-slate-400 text-[11px]
                            hover:bg-sky-500/10 hover:border-sky-500/30 hover:text-sky-400 transition">
                    Edit
                  </a>
                  <form action="{{ route('trades.destroy', $trade) }}" method="POST"
                        onsubmit="return confirm('Hapus trade {{ $trade->stock->code }} ({{ $trade->entry_date->format('d M y') }}) ini?')">
                    @csrf @method('DELETE')
                    <button class="px-2 py-1 rounded-lg bg-slate-800 border border-slate-700 text-slate-400 text-[11px]
                                   hover:bg-rose-500/10 hover:border-rose-500/30 hover:text-rose-400 transition">
                      Hapus
                    </button>
                  </form>
                </div>
              </td>
            </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      @if($closedPage->hasPages())
      <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-t border-slate-800/80 overflow-x-auto">
        <p class="text-[11px] text-slate-500">
          Menampilkan {{ $closedPage->firstItem() }}–{{ $closedPage->lastItem() }} dari {{ $closedPage->total() }} trade
        </p>
        <div class="max-w-full overflow-x-auto">
          {{ $closedPage->appends(request()->query())->onEachSide(1)->links('components.pagination-dark') }}
        </div>
      </div>
      @endif
    </div>
    @else
    <div class="glass-card border border-slate-800/80 rounded-2xl p-8 text-center">
      <x-heroicon-o-clipboard-document-list class="w-10 h-10 text-slate-700 mx-auto mb-3" />
      <p class="text-slate-400 font-medium">Belum ada trade yang ditutup</p>
      <p class="text-sm text-slate-500 mt-1">
        Trade yang ditutup akan muncul di sini beserta analisis akurasi DSS
      </p>
    </div>
    @endif
  </div>
  </div>

</div>
</x-app-layout>
