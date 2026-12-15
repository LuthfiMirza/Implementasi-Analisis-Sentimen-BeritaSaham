<x-app-layout>
<div class="space-y-5" x-data="polaLab({ rows: @js($rows), marks: @js((object) $marks), showUrl: '{{ url('/pola') }}' })">

  {{-- ── JUDUL ── --}}
  <div class="flex flex-wrap items-end justify-between gap-3">
    <div>
      <h1 class="text-xl font-bold text-slate-100 flex items-center gap-2"><x-heroicon-o-chart-bar class="w-5 h-5 text-cyan-300" /> Lab Pola</h1>
      <p class="text-xs text-slate-400 mt-1">Buka chart saham mana saja tanpa harus ada trade, tandai Beli/Jual/Posisi, lalu kumpulkan polanya di sini.</p>
    </div>
    <form onsubmit="event.preventDefault(); const v=this.code.value.trim().toUpperCase(); if(v) location.href='{{ url('/pola') }}/'+encodeURIComponent(v);"
          class="flex items-center gap-2">
      <input name="code" list="polaStocks" autofocus placeholder="ketik kode saham, mis. DEWA" autocomplete="off"
             class="rounded-lg border border-slate-700 px-3 py-2 text-sm" style="width:240px;background:#0b1120;color:#e2e8f0">
      <button class="inline-flex items-center gap-1 px-3 py-2 rounded-lg border border-cyan-500/50 text-cyan-200 hover:bg-cyan-500/10 text-sm">
        <x-heroicon-o-magnifying-glass class="w-4 h-4" /> Buka chart
      </button>
      <datalist id="polaStocks">
        @foreach($stocks as $s)<option value="{{ $s->code }}">{{ $s->company_name }}</option>@endforeach
      </datalist>
    </form>
  </div>

  {{-- ── RADAR HARI INI ── --}}
  @php
    $polaWarna = ['pantul-support' => 'text-emerald-300', 'higher-low' => 'text-emerald-300', 'tembus-atas' => 'text-cyan-300',
      'pantul-jatuh-tajam' => 'text-cyan-300', 'retest-setelah-tembus' => 'text-sky-300', 'jebol-support' => 'text-rose-300', 'lainnya' => 'text-slate-500'];
    $fmtPct = fn ($x) => ($x >= 0 ? '+' : '−').number_format(abs($x), 1, ',', '.').'%';
  @endphp
  <x-ui.page-explainer :sources="['yahoo_daily', 'manual']">
      <p>Tempat membuka grafik saham mana pun, memberi tanda beli/jual sendiri, dan melihat bentuk pola yang dikenali otomatis.</p>
      <p>Uji sebelumnya: label pola otomatis tidak lebih baik daripada beli acak. Anggap sebagai keterangan, bukan sinyal.</p>
  </x-ui.page-explainer>

  <div class="glass-card rounded-2xl p-4 border border-slate-800">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
      <h2 class="text-sm font-bold text-slate-200 flex items-center gap-2"><x-heroicon-o-signal class="w-4 h-4 text-cyan-300" /> Radar hari ini</h2>
      <span class="text-[11px] text-slate-500">data sampai {{ $radar['tanggal'] ?? '-' }}</span>
    </div>
    <div class="mb-3 rounded-xl border border-amber-500/30 bg-amber-500/5 px-3 py-2 text-[11px] text-amber-200 flex gap-2">
      <x-heroicon-o-exclamation-triangle class="w-4 h-4 shrink-0" />
      <span>Radar ini <b>daftar kandidat untuk kamu nilai sendiri</b>, bukan sinyal beli. Aturan mekanis "beli di support setelah jatuh tajam"
        sudah diuji 2 Des 2026 di 103 saham dan <b>gagal</b> (net −1,05%/trade, sama dengan saham turun pelan). Gunakan untuk memilih chart yang dibuka,
        lalu pasang tanda Beli hanya kalau kamu melihat setup-nya langsung (uji maju).</span>
    </div>

    <h3 class="text-xs font-semibold text-slate-300 mb-1">Jatuh tajam bervolume (turun ≥{{ number_format(abs(\App\Services\Trading\PatternRadarService::CRASH_PCT), 0) }}% sehari, volume ≥{{ number_format(\App\Services\Trading\PatternRadarService::VOL_MULT, 0) }}× rata-rata) dalam {{ \App\Services\Trading\PatternRadarService::BASE_DAYS }} hari bursa terakhir</h3>
    @if(count($radar['baru']) + count($radar['dasar']) === 0)
      <p class="text-[11px] text-slate-500 mb-3">Tidak ada saham likuid (≥ Rp20 miliar/hari) yang jatuh tajam bervolume dalam periode itu, jadi belum ada kandidat di blok ini. Itu normal; kejadian ini jarang (mis. 16 Okt 2026).</p>
    @else
      <div class="overflow-x-auto mb-3">
        <table class="w-full text-xs">
          <thead><tr class="text-slate-500 border-b border-slate-800">
            <th class="text-left py-1 pr-3 font-medium">Saham</th><th class="text-left py-1 pr-3 font-medium">Status</th>
            <th class="text-right py-1 pr-3 font-medium">Harga</th><th class="text-left py-1 pr-3 font-medium">Jatuh</th>
            <th class="text-right py-1 pr-3 font-medium">Volume</th><th class="text-right py-1 pr-3 font-medium">Support</th>
            <th class="text-right py-1 pr-3 font-medium">Jarak</th><th class="text-right py-1 pr-3 font-medium">Antrean</th>
            <th class="text-right py-1 pr-3 font-medium">Batal di</th><th class="text-right py-1 font-medium">Tandaku</th>
          </tr></thead>
          <tbody>
            @foreach(array_merge($radar['baru'], $radar['dasar']) as $r)
              <tr class="border-b border-slate-800/60 hover:bg-slate-800/30">
                <td class="py-1.5 pr-3"><a href="{{ route('pola.show', $r['kode']) }}" class="font-semibold text-cyan-300 hover:underline">{{ $r['kode'] }}</a></td>
                <td class="py-1.5 pr-3 whitespace-nowrap">
                  @if($r['hari_lalu'] <= \App\Services\Trading\PatternRadarService::NEW_DAYS)
                    <span class="{{ $r['masih_turun'] ? 'text-rose-300' : 'text-amber-200' }}">{{ $r['hari_lalu'] === 0 ? 'jatuh hari ini' : 'baru jatuh' }} • {{ $r['masih_turun'] ? 'masih membuat low baru' : 'low belum tertembus' }}</span>
                  @else
                    <span class="text-emerald-300">dasar bertahan {{ $r['hari_lalu'] }} hari</span>
                  @endif
                  @if($r['putus'])<span class="text-rose-400"> • support putus</span>@endif
                </td>
                <td class="py-1.5 pr-3 text-right font-mono">{{ number_format($r['harga'], 0, ',', '.') }}</td>
                <td class="py-1.5 pr-3 whitespace-nowrap">{{ substr($r['tgl_jatuh'], 5) }} <span class="text-rose-300 font-mono">{{ $fmtPct($r['turun']) }}</span></td>
                <td class="py-1.5 pr-3 text-right font-mono">{{ number_format($r['vol_x'], 1, ',', '.') }}×</td>
                <td class="py-1.5 pr-3 text-right font-mono">{{ number_format($r['support'], 0, ',', '.') }}</td>
                <td class="py-1.5 pr-3 text-right font-mono">{{ $fmtPct($r['jarak']) }}</td>
                <td class="py-1.5 pr-3 text-right font-mono text-slate-300">{{ number_format($r['antrean'], 0, ',', '.') }}</td>
                <td class="py-1.5 pr-3 text-right font-mono text-slate-500">{{ number_format($r['batal_di'], 0, ',', '.') }}</td>
                <td class="py-1.5 text-right font-mono text-slate-400">{{ ($marks[$r['kode']]['buy'] ?? 0) }}B</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
      <p class="text-[11px] text-slate-500 mb-3">Support = low terendah sejak hari jatuh. Antrean = support × 1,01 (dibulatkan tick); Batal di = support − 2,5%. Keduanya hanya titik acuan rencanamu, bukan perintah.</p>
    @endif

    <h3 class="text-xs font-semibold text-slate-300 mb-1">Posisi harga terakhir saham swing ({{ count($posisi) }} saham yang lolos daftar di bawah)</h3>
    <p class="text-[11px] text-slate-500 mb-2">Label pola = aturan yang sama dengan jurnal, dihitung seandainya kamu menandai Beli di harga penutupan terakhir. Urut dari yang paling dekat low 10 hari. Ingat: tanda lama yang labelnya sama pun tidak unggul dari beli acak.</p>
    <div class="overflow-x-auto">
      <table class="w-full text-xs">
        <thead><tr class="text-slate-500 border-b border-slate-800">
          <th class="text-left py-1 pr-3 font-medium">Saham</th><th class="text-right py-1 pr-3 font-medium">Harga</th>
          <th class="text-right py-1 pr-3 font-medium">Hari ini</th><th class="text-left py-1 pr-3 font-medium">Pola sekarang</th>
          <th class="text-right py-1 pr-3 font-medium">Dari low 10h</th><th class="text-right py-1 pr-3 font-medium">Dari high 5h</th>
          <th class="text-right py-1 pr-3 font-medium">Dari MA20</th><th class="text-right py-1 font-medium">Tandaku</th>
        </tr></thead>
        <tbody>
          @foreach($posisi as $r)
            <tr class="border-b border-slate-800/60 hover:bg-slate-800/30" title="{{ $r['alasan'] }}">
              <td class="py-1.5 pr-3"><a href="{{ route('pola.show', $r['kode']) }}" class="font-semibold text-cyan-300 hover:underline">{{ $r['kode'] }}</a></td>
              <td class="py-1.5 pr-3 text-right font-mono">{{ number_format($r['harga'], 0, ',', '.') }}</td>
              <td class="py-1.5 pr-3 text-right font-mono {{ $r['hari_ini'] >= 0 ? 'text-emerald-300' : 'text-rose-300' }}">{{ $fmtPct($r['hari_ini']) }}</td>
              <td class="py-1.5 pr-3 {{ $polaWarna[$r['pola']] ?? 'text-slate-400' }}">{{ $r['pola'] }}</td>
              <td class="py-1.5 pr-3 text-right font-mono">{{ $fmtPct($r['vs_low10']) }}</td>
              <td class="py-1.5 pr-3 text-right font-mono">{{ $fmtPct($r['vs_high5']) }}</td>
              <td class="py-1.5 pr-3 text-right font-mono">{{ $fmtPct($r['vs_ma20']) }}</td>
              <td class="py-1.5 text-right font-mono text-slate-400">{{ ($marks[$r['kode']]['buy'] ?? 0) }}B</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </div>

  {{-- ── DAFTAR SAHAM ── --}}
  <div class="glass-card rounded-2xl p-4 border border-slate-800">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
      <h2 class="text-sm font-bold text-slate-200">Saham yang enak di-swing (mirip BUMI)</h2>
      <div class="flex items-center gap-3 text-[11px] text-slate-400">
        <label class="inline-flex items-center gap-1 cursor-pointer">
          <input type="checkbox" x-model="onlyPass" class="rounded border-slate-600 bg-slate-900 text-cyan-500"> hanya yang lolos syarat
        </label>
        <input x-model="q" placeholder="saring kode…" class="rounded border border-slate-700 px-2 py-1 text-xs" style="width:120px;background:#0b1120;color:#e2e8f0">
      </div>
    </div>
    <p class="text-[11px] text-slate-500 mb-3">
      Dihitung dari {{ $criteria['window'] }} hari bursa terakhir. Syarat lolos: nilai transaksi median ≥ Rp{{ number_format($criteria['value'], 0) }} miliar/hari,
      naik-turun harian rata-rata ≥ {{ number_format($criteria['range'], 1, ',', '.') }}%, harga ≥ Rp{{ number_format($criteria['price'], 0) }}.
      Urutan skor = lebih banyak ayunan & pantulan, lebih "datar" (efisiensi kecil) = lebih atas. Klik judul kolom untuk mengurutkan.
    </p>
    <div class="mb-3 rounded-xl border border-amber-500/30 bg-amber-500/5 px-3 py-2 text-[11px] text-amber-200 flex gap-2">
      <x-heroicon-o-exclamation-triangle class="w-4 h-4 shrink-0" />
      <span>Ini <b>gambaran apa yang sudah terjadi</b>, bukan sinyal beli. Perhatikan kolom "60 hari": banyak saham di sini sedang turun tajam,
        jadi gerak "naik-turun" itu terjadi di pasar yang melemah. Pakai daftar ini untuk dipelajari dan ditandai.</span>
    </div>
    <div class="overflow-x-auto">
      <table class="w-full text-xs">
        <thead>
          <tr class="text-slate-500 border-b border-slate-800">
            <template x-for="c in columns" :key="c.key">
              <th class="py-1.5 pr-3 font-medium cursor-pointer select-none whitespace-nowrap" :class="c.right ? 'text-right' : 'text-left'"
                  @click="sortBy(c.key)" :title="c.title || ''">
                <span x-text="c.label"></span><span x-show="sortKey === c.key" x-text="sortDir > 0 ? ' ▲' : ' ▼'"></span>
              </th>
            </template>
            <th class="py-1.5"></th>
          </tr>
        </thead>
        <tbody>
          <template x-for="r in visible" :key="r.kode">
            <tr class="border-b border-slate-800/60 hover:bg-slate-800/30">
              <td class="py-1.5 pr-3">
                <a :href="showUrl + '/' + r.kode" class="font-semibold text-cyan-300 hover:underline" x-text="r.kode"></a>
                <span x-show="!r.lolos" class="ml-1 text-[10px] text-slate-500">(tidak lolos)</span>
              </td>
              <td class="py-1.5 pr-3 text-right font-mono" x-text="fmt(r.harga, 0)"></td>
              <td class="py-1.5 pr-3 text-right font-mono" x-text="fmt(r.nilai_m, 0)"></td>
              <td class="py-1.5 pr-3 text-right font-mono" x-text="fmt(r.range_harian, 1) + '%'"></td>
              <td class="py-1.5 pr-3 text-right font-mono" x-text="r.ayunan"></td>
              <td class="py-1.5 pr-3 text-right font-mono" x-text="r.pantul + '/' + r.dip"></td>
              <td class="py-1.5 pr-3 text-right font-mono" x-text="fmt(r.efisiensi, 2)"></td>
              <td class="py-1.5 pr-3 text-right font-mono" :class="r.chg60 >= 0 ? 'text-emerald-300' : 'text-rose-300'" x-text="(r.chg60 >= 0 ? '+' : '') + fmt(r.chg60, 0) + '%'"></td>
              <td class="py-1.5 pr-3">
                <div class="relative h-1.5 rounded bg-slate-800" style="width:80px" :title="'posisi ' + r.posisi + '% dari rentang 60 hari'">
                  <div class="absolute top-0 h-1.5 w-1.5 rounded-full bg-cyan-300" :style="'left:calc(' + r.posisi + '% - 3px)'"></div>
                </div>
              </td>
              <td class="py-1.5 pr-3 text-center" x-text="r.data5m ? 'ada' : '-'" :class="r.data5m ? 'text-emerald-300' : 'text-slate-600'"></td>
              <td class="py-1.5 pr-3 text-right font-mono text-slate-300" x-text="markText(r.kode)"></td>
              <td class="py-1.5 pr-3 text-right font-mono text-slate-500" x-text="fmt(r.skor, 1)"></td>
              <td class="py-1.5 text-right">
                <a :href="showUrl + '/' + r.kode" class="px-2 py-0.5 rounded border border-slate-700 text-slate-300 hover:bg-slate-800">chart</a>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
      <p x-show="visible.length === 0" class="text-xs text-slate-500 py-3">Tidak ada saham yang cocok.</p>
    </div>
  </div>

  {{-- ── JURNAL GABUNGAN ── --}}
  <div class="glass-card rounded-2xl p-4 border border-slate-800 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="text-sm font-bold text-slate-200">Jurnal tanda saya (semua saham)</h2>
      <span class="inline-flex items-center gap-1 text-[11px] text-emerald-300">
        <x-heroicon-o-lock-closed class="w-3.5 h-3.5" />
        Aturan terkunci {{ rtrim(rtrim(number_format($locked['pct'], 1, ',', ''), '0'), ',') }}% → {{ rtrim(rtrim(number_format($locked['tight_pct'], 1, ',', ''), '0'), ',') }}% setelah +{{ rtrim(rtrim(number_format($locked['tight_after'], 1, ',', ''), '0'), ',') }}%
      </span>
    </div>

    <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/5 px-3 py-2 text-[11px] text-slate-300">
      Uji maju: <b class="text-slate-100">{{ $journal['forward']['n'] }}</b> dari target 20–30 tanda
      @if($journal['forward']['n'])
        • rata-rata <span class="{{ $journal['forward']['avg'] >= 0 ? 'text-emerald-300' : 'text-rose-300' }}">{{ ($journal['forward']['avg'] >= 0 ? '+' : '').number_format($journal['forward']['avg'], 2, ',', '.') }}%</span>
        • untung {{ $journal['forward']['win'] }}%
      @endif
      <span class="text-slate-500">— dihitung dari tanda Beli mulai 2 Des 2026 yang dipasang paling lambat 3 hari setelah candle-nya, di saham mana pun.</span>
    </div>

    @if(count($journal['by_pattern']))
      <div>
        <h3 class="text-xs font-semibold text-slate-300 mb-1.5">Ringkasan per pola (aturan terkunci, semua saham)</h3>
        <table class="w-full text-xs">
          <thead><tr class="text-slate-500 border-b border-slate-800">
            <th class="text-left py-1 pr-3 font-medium">Pola</th><th class="text-right py-1 pr-3 font-medium">Tanda</th>
            <th class="text-right py-1 pr-3 font-medium">Uji maju</th><th class="text-right py-1 pr-3 font-medium">Rata-rata</th>
            <th class="text-right py-1 pr-3 font-medium">Untung</th><th class="text-left py-1 font-medium">Saham</th>
          </tr></thead>
          <tbody>
            @foreach($journal['by_pattern'] as $g)
              <tr class="border-b border-slate-800/60">
                <td class="py-1 pr-3 text-slate-200">{{ $g['pola'] }}</td>
                <td class="py-1 pr-3 text-right font-mono">{{ $g['n'] }}</td>
                <td class="py-1 pr-3 text-right font-mono text-emerald-300">{{ $g['fwd'] }}</td>
                <td class="py-1 pr-3 text-right font-mono {{ $g['avg'] >= 0 ? 'text-emerald-300' : 'text-rose-300' }}">{{ ($g['avg'] >= 0 ? '+' : '').number_format($g['avg'], 2, ',', '.') }}%</td>
                <td class="py-1 pr-3 text-right font-mono">{{ $g['win_pct'] }}%</td>
                <td class="py-1 text-slate-400">{{ $g['saham'] }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif

    <div>
      <h3 class="text-xs font-semibold text-slate-300 mb-1.5">Tanda Beli ({{ count($journal['buys']) }})</h3>
      @if(count($journal['buys']) === 0)
        <p class="text-xs text-slate-500">Belum ada. Buka chart saham, pilih <span class="text-cyan-300">Beli</span>, lalu klik candle.</p>
      @else
        <div class="overflow-x-auto">
          <table class="w-full text-xs">
            <thead><tr class="text-slate-500 border-b border-slate-800">
              <th class="text-left py-1 pr-3 font-medium">Saham</th><th class="text-left py-1 pr-3 font-medium">Waktu</th>
              <th class="text-right py-1 pr-3 font-medium">Harga</th><th class="text-left py-1 pr-3 font-medium">Pola</th>
              <th class="text-left py-1 pr-3 font-medium">Keluar (aturan terkunci)</th><th class="text-right py-1 font-medium">Hasil</th>
            </tr></thead>
            <tbody>
              @foreach($journal['buys'] as $b)
                <tr class="border-b border-slate-800/60">
                  <td class="py-1 pr-3"><a href="{{ route('pola.show', $b['kode']) }}" class="font-semibold text-cyan-300 hover:underline">{{ $b['kode'] }}</a></td>
                  <td class="py-1 pr-3 font-mono text-slate-300 whitespace-nowrap">{{ $b['waktu'] }}
                    @if($b['uji_maju'])<span class="ml-1 px-1 rounded border border-emerald-500/40 text-emerald-300 text-[10px]">uji maju</span>@endif
                  </td>
                  <td class="py-1 pr-3 text-right font-mono">{{ number_format($b['harga'], 0, ',', '.') }}</td>
                  <td class="py-1 pr-3 text-slate-300">{{ $b['pola'] ?: '—' }}</td>
                  <td class="py-1 pr-3 font-mono text-slate-400 whitespace-nowrap">
                    @if($b['keluar'])
                      {{ substr($b['keluar']['time'], 0, 16) }} @ {{ number_format($b['keluar']['price'], 0, ',', '.') }}{{ $b['keluar']['gap'] ? ' (gap)' : '' }}
                    @elseif($b['hasil'] !== null)
                      <span class="text-sky-300">masih jalan{{ $b['stop_now'] ? ' • stop '.number_format($b['stop_now'], 0, ',', '.') : '' }}</span>
                    @else
                      <span class="text-slate-600">tidak ada data</span>
                    @endif
                  </td>
                  <td class="py-1 text-right font-mono {{ ($b['hasil'] ?? 0) >= 0 ? 'text-emerald-300' : 'text-rose-300' }}">
                    {{ $b['hasil'] === null ? '-' : (($b['hasil'] >= 0 ? '+' : '').number_format($b['hasil'], 2, ',', '.').'%') }}
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </div>

    @if(count($journal['positions']))
      <div>
        <h3 class="text-xs font-semibold text-slate-300 mb-1.5">Kotak Posisi ({{ count($journal['positions']) }})</h3>
        <div class="overflow-x-auto">
          <table class="w-full text-xs">
            <thead><tr class="text-slate-500 border-b border-slate-800">
              <th class="text-left py-1 pr-3 font-medium">Saham</th><th class="text-left py-1 pr-3 font-medium">Masuk</th>
              <th class="text-left py-1 pr-3 font-medium">Rencana</th><th class="text-left py-1 pr-3 font-medium">Keluar</th>
              <th class="text-left py-1 pr-3 font-medium">Pola</th><th class="text-right py-1 font-medium">Hasil</th>
            </tr></thead>
            <tbody>
              @foreach($journal['positions'] as $p)
                @php
                  $m = $p['meta'];
                  $reason = $p['keluar'] ? (['tp' => 'kena target', 'sl' => 'kena stop', 'trail' => 'kena trailing', 'end' => 'batas waktu'][$p['keluar']['reason']] ?? '') : null;
                @endphp
                <tr class="border-b border-slate-800/60">
                  <td class="py-1 pr-3"><a href="{{ route('pola.show', $p['kode']) }}" class="font-semibold text-cyan-300 hover:underline">{{ $p['kode'] }}</a></td>
                  <td class="py-1 pr-3 font-mono text-slate-300 whitespace-nowrap">{{ $p['waktu'] }} @ {{ number_format($p['harga'], 0, ',', '.') }}</td>
                  <td class="py-1 pr-3 font-mono text-slate-400 whitespace-nowrap">
                    T {{ number_format((float) ($m['tp'] ?? 0), 0, ',', '.') }} • S {{ number_format((float) ($m['sl'] ?? 0), 0, ',', '.') }}{{ ($m['trail_pct'] ?? 0) > 0 ? ' • TS '.$m['trail_pct'].'%' : '' }}
                  </td>
                  <td class="py-1 pr-3 font-mono text-slate-400 whitespace-nowrap">
                    @if($p['keluar']) {{ substr($p['keluar']['time'], 0, 16) }} @ {{ number_format($p['keluar']['price'], 0, ',', '.') }} • {{ $reason }}
                    @elseif($p['hasil'] !== null) <span class="text-sky-300">masih jalan</span>
                    @else <span class="text-slate-600">tidak ada data</span> @endif
                  </td>
                  <td class="py-1 pr-3 text-slate-300">{{ $p['pola'] ?: '—' }}</td>
                  <td class="py-1 text-right font-mono {{ ($p['hasil'] ?? 0) >= 0 ? 'text-emerald-300' : 'text-rose-300' }}">
                    {{ $p['hasil'] === null ? '-' : (($p['hasil'] >= 0 ? '+' : '').number_format($p['hasil'], 2, ',', '.').'%') }}
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>
    @endif
    <p class="text-[11px] text-slate-500">Pola diisi di tabel "Tanda saya" pada chart tiap saham. Hasil belum dipotong biaya.</p>
  </div>
</div>

<script>
function polaLab(cfg) {
  return {
    rows: cfg.rows || [],
    marks: cfg.marks || {},
    showUrl: cfg.showUrl,
    onlyPass: true,
    q: '',
    sortKey: null,
    sortDir: -1,
    columns: [
      { key: 'kode', label: 'Saham' },
      { key: 'harga', label: 'Harga', right: true },
      { key: 'nilai_m', label: 'Nilai/hari (Rp M)', right: true, title: 'median nilai transaksi harian, miliar rupiah' },
      { key: 'range_harian', label: 'Naik-turun harian', right: true, title: 'rata-rata (high − low) / close kemarin' },
      { key: 'ayunan', label: 'Ayunan ≥8%', right: true, title: 'berapa kali harga berbalik arah minimal 8% dalam 60 hari' },
      { key: 'pantul', label: 'Koreksi→pantul', right: true, title: 'turun ≥8% dari high 5 hari, lalu dalam 10 hari naik ≥8% (berhasil/kejadian)' },
      { key: 'efisiensi', label: 'Efisiensi', right: true, title: 'kecil = gerak bolak-balik (sideways), besar = searah (tren)' },
      { key: 'chg60', label: '60 hari', right: true },
      { key: 'posisi', label: 'Posisi di rentang', title: 'kiri = dekat harga terendah 60 hari, kanan = dekat tertinggi' },
      { key: 'data5m', label: 'Data 5m' },
      { key: 'tanda', label: 'Tanda saya', right: true, title: 'B = tanda Beli, P = kotak Posisi' },
      { key: 'skor', label: 'Skor', right: true },
    ],
    get visible() {
      const q = this.q.trim().toUpperCase();
      let xs = this.rows.filter((r) => (!this.onlyPass || r.lolos) && (!q || r.kode.includes(q)));
      if (this.sortKey) {
        const k = this.sortKey, d = this.sortDir;
        const val = (r) => (k === 'tanda' ? this.markCount(r.kode) : r[k]);
        xs = xs.slice().sort((a, b) => (val(a) > val(b) ? d : val(a) < val(b) ? -d : 0));
      }
      return xs;
    },
    sortBy(k) { if (this.sortKey === k) this.sortDir = -this.sortDir; else { this.sortKey = k; this.sortDir = k === 'kode' ? 1 : -1; } },
    markCount(code) { const m = this.marks[code] || {}; return (m.buy || 0) + (m.position || 0); },
    markText(code) { const m = this.marks[code] || {}; const parts = []; if (m.buy) parts.push(m.buy + 'B'); if (m.position) parts.push(m.position + 'P'); return parts.join(' ') || '-'; },
    fmt(v, d) { return Number(v).toLocaleString('id-ID', { minimumFractionDigits: d, maximumFractionDigits: d }); },
  };
}
</script>
</x-app-layout>
