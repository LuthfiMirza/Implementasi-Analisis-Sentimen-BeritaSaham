@php
    // Membuka form "Catat Trade Baru" di /trades dengan angka rencana; tidak ada yang tersimpan sebelum dikonfirmasi.
    $catatUrl = function (string $ticker, $entry, $stop, $target, $lots, string $date) use ($stockIds): ?string {
        if (! isset($stockIds[$ticker]) || $lots < 1) {
            return null;
        }

        return route('trades.index', [
            'dari' => 'rencana', 'stock_id' => $stockIds[$ticker], 'entry_price' => $entry, 'stop_loss' => $stop,
            'target_1' => $target, 'lot' => $lots, 'rr_ratio' => $entry > $stop ? round(($target - $entry) / ($entry - $stop), 1) : null,
            'notes' => 'Dari Rencana Trade '.$date,
        ]);
    };
    $rp = fn ($x) => ($x < 0 ? '-' : '').'Rp'.number_format(abs($x), 0, ',', '.');
    $num = fn ($x) => number_format($x, 0, ',', '.');
    $pct = fn ($x, $d = 1) => ($x > 0 ? '+' : '').number_format($x * 100, $d, ',', '.').'%';
    $val = fn ($k, $default = '') => $form[$k] ?? $default;
    $field = 'w-full text-sm bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-slate-200 focus:outline-none focus:border-sky-500';
    $statusLabel = ['target' => 'Kena target', 'stop' => 'Kena stop', 'waktu' => 'Waktu habis', 'berjalan' => 'Berjalan', 'menunggu' => 'Menunggu data'];
@endphp
<x-app-layout>
<div class="space-y-6">
    <div>
        <p class="text-xs text-slate-500 uppercase font-medium tracking-wider">Sebelum Membeli</p>
        <h1 class="text-2xl font-bold text-slate-100 mt-0.5 flex items-center gap-2">
            <x-heroicon-o-clipboard-document-check class="w-6 h-6" /> Rencana Trade
        </h1>
        <p class="text-sm text-slate-400 mt-1">Hitung jumlah lot dari rugi yang sanggup ditanggung, titik impas, dan riwayat rencana yang sama.</p>
    </div>

    <x-ui.page-explainer :sources="['yahoo_daily', 'manual']">
        <p>Isi harga beli, batas rugi, dan modal; halaman menghitung jumlah lot supaya rugi terburuk tetap sesuai yang kamu tetapkan, plus titik impas setelah <x-ui.term k="biaya">biaya</x-ui.term>.</p>
        <p>Rencana disimpan dan hasilnya dicek otomatis dari harga harian.</p>
    </x-ui.page-explainer>

    <div class="glass-card border border-amber-500/30 bg-amber-500/[0.04] rounded-2xl p-4">
        <p class="text-sm text-amber-300 flex items-start gap-2">
            <x-heroicon-o-exclamation-triangle class="w-4 h-4 shrink-0 mt-0.5" />
            <span>Alat disiplin, <strong>bukan ramalan atau saran beli</strong>. Angka peluang sengaja tidak ditampilkan
                karena tidak lolos uji kejujuran, dan dari 11 strategi yang diuji tidak ada yang terbukti untung setelah biaya.</span>
        </p>
    </div>

    <form method="POST" action="{{ route('rencana-trade.store') }}" class="glass-card rounded-2xl p-5">
        @csrf
        <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
            <label class="text-xs text-slate-400 space-y-1">Kode saham
                <input name="ticker" list="daftar-saham" required maxlength="12" value="{{ $val('ticker') }}" class="{{ $field }} uppercase" placeholder="BUMI">
            </label>
            <label class="text-xs text-slate-400 space-y-1">Harga beli
                <input name="entry" type="number" step="any" required value="{{ $val('entry') }}" class="{{ $field }}">
            </label>
            <label class="text-xs text-slate-400 space-y-1">Harga stop
                <input name="stop" type="number" step="any" required value="{{ $val('stop') }}" class="{{ $field }}">
            </label>
            <label class="text-xs text-slate-400 space-y-1">Harga target
                <input name="target" type="number" step="any" required value="{{ $val('target') }}" class="{{ $field }}">
            </label>
            <label class="text-xs text-slate-400 space-y-1">Maksimal ditahan (hari bursa)
                <input name="days" type="number" min="1" max="60" required value="{{ $val('days', 10) }}" class="{{ $field }}">
            </label>
            <label class="text-xs text-slate-400 space-y-1">Modal (Rp)
                <input name="capital" type="number" required value="{{ $val('capital', 18000000) }}" class="{{ $field }}">
            </label>
            <label class="text-xs text-slate-400 space-y-1">Rugi maksimum (Rp)
                <input name="max_loss" type="number" required value="{{ $val('max_loss', 360000) }}" class="{{ $field }}">
            </label>
            <label class="text-xs text-slate-400 space-y-1">Sinyal asal (opsional)
                <select name="strategy" class="{{ $field }}">
                    <option value="">Tanpa sinyal</option>
                    @foreach ($strategies as $code => $s)
                        <option value="{{ $code }}" @selected($val('strategy') === $code)>{{ $code }} {{ $s['nama'] }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <datalist id="daftar-saham">
            @foreach ($stocks as $code)
                <option value="{{ $code }}"></option>
            @endforeach
        </datalist>
        <div class="mt-4 flex flex-wrap items-center gap-3">
            <button class="px-4 py-2 rounded-lg bg-sky-500 text-slate-900 font-semibold text-sm">Hitung rencana</button>
            <span class="text-xs text-slate-500">Variasi rencana dicoba hari ini: <span class="font-mono text-slate-300">{{ $triedToday }}</span></span>
        </div>
        @if ($errors->any() || $error)
            <ul class="mt-3 text-sm text-rose-400 list-disc pl-5">
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
                @if ($error)
                    <li>{{ $error }}</li>
                @endif
            </ul>
        @endif
    </form>

    @php
        $lim = $riskLimit['limits'];
        $limitSet = $lim['max_positions'] !== null || $lim['weekly_loss'] !== null;
        $weeklyUsed = $riskLimit['realized_loss'] + $riskLimit['open_risk'];
    @endphp
    <div class="glass-card rounded-2xl p-5 {{ $riskLimit['halted'] ? 'border border-rose-500/40' : '' }}">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="text-sm font-semibold text-slate-200 flex items-center gap-1.5">
                <x-heroicon-o-shield-check class="w-4 h-4" /> Batas risiko gabungan
            </h2>
            <span class="text-xs text-slate-500">Pekan sejak {{ \Illuminate\Support\Carbon::parse($riskLimit['week_start'])->format('d/m/Y') }}, hanya trade riil</span>
        </div>
        <p class="text-xs text-slate-500 mt-1">Batas yang kamu tetapkan sendiri untuk semua posisi sekaligus. Hanya memberi peringatan; tidak memblokir apa pun.</p>

        @if ($riskLimit['halted'])
            <p class="mt-3 text-sm text-rose-300 flex items-start gap-2">
                <x-heroicon-o-hand-raised class="w-4 h-4 shrink-0 mt-0.5" />
                <span>Batas rugi pekan ini tercapai. Menurut aturanmu sendiri, berhenti dulu sampai pekan depan.</span>
            </p>
        @endif

        <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mt-4">
            @foreach ([
                ['Posisi riil terbuka', $num($riskLimit['open_count']).($lim['max_positions'] !== null ? ' / '.$num($lim['max_positions']) : ''), $lim['max_positions'] === null ? 'batas belum diatur' : 'batas jumlah posisi'],
                ['Rugi terealisasi pekan ini', $rp($riskLimit['realized_loss']), $riskLimit['realized_net'] > 0 ? 'pekan ini masih untung '.$rp($riskLimit['realized_net']) : 'sesudah biaya'],
                ['Rugi bila semua kena stop', $rp($riskLimit['open_risk']), 'posisi terbuka; tanpa stop dihitung rugi penuh'],
                ['Batas rugi pekan', $lim['weekly_loss'] === null ? 'Belum diatur' : $rp($lim['weekly_loss']), $lim['weekly_loss'] === null ? '' : 'terpakai '.$rp($weeklyUsed).' ('.number_format($weeklyUsed / $lim['weekly_loss'] * 100, 0).'%)'],
            ] as [$label, $value, $note])
                <div class="rounded-xl bg-slate-900/60 border border-slate-800 p-3">
                    <div class="text-[11px] uppercase tracking-wider text-slate-500">{{ $label }}</div>
                    <div class="text-lg font-semibold font-mono text-slate-100">{{ $value }}</div>
                    <div class="text-[11px] text-slate-500">{{ $note }}</div>
                </div>
            @endforeach
        </div>

        <form method="POST" action="{{ route('rencana-trade.limits') }}" class="mt-4 flex flex-wrap items-end gap-3">
            @csrf
            <label class="block">
                <span class="block text-xs text-slate-400 mb-1">Maksimal posisi terbuka</span>
                <input type="number" name="max_positions" min="1" max="50" value="{{ old('max_positions', $lim['max_positions']) }}" placeholder="mis. 3" class="{{ $field }} w-40">
            </label>
            <label class="block">
                <span class="block text-xs text-slate-400 mb-1">Batas rugi per pekan (Rp)</span>
                <input type="number" name="weekly_loss" min="1000" step="1000" value="{{ old('weekly_loss', $lim['weekly_loss'] !== null ? (int) $lim['weekly_loss'] : null) }}" placeholder="mis. 500000" class="{{ $field }} w-52">
            </label>
            <button class="px-4 py-2 rounded-lg border border-slate-600 text-slate-200 hover:bg-slate-800 text-sm font-semibold">Simpan batas</button>
            @if ($limitSet)
                <span class="text-xs text-slate-500">Kosongkan keduanya lalu simpan untuk menghapus batas.</span>
            @endif
        </form>
        @error('max_positions') <p class="mt-2 text-sm text-rose-400">{{ $message }}</p> @enderror
        @error('weekly_loss') <p class="mt-2 text-sm text-rose-400">{{ $message }}</p> @enderror
    </div>

    @if ($result)
        @php $size = $result['size']; $data = $result['data']; $input = $result['input']; @endphp

        @if ($result['warnings'])
            <div class="glass-card border border-rose-500/30 rounded-2xl p-4">
                <h2 class="text-sm font-semibold text-rose-300 mb-2">Peringatan</h2>
                <ul class="space-y-1.5 text-sm text-slate-300">
                    @foreach ($result['warnings'] as $warning)
                        <li class="flex items-start gap-2"><x-heroicon-o-exclamation-circle class="w-4 h-4 shrink-0 mt-0.5 text-rose-400" />{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="glass-card rounded-2xl p-5">
            <h2 class="text-sm font-semibold text-slate-200 mb-3">{{ $input['ticker'] }}: ukuran posisi
                <span class="text-xs font-normal text-slate-500">close terakhir {{ $num($data['close']) }} ({{ $data['data_date'] }})</span></h2>
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                @foreach ([
                    ['Boleh beli', $num($size['lots']).' lot', $rp($size['value']).' ('.number_format($size['capital_share'] * 100, 0).'% modal)'],
                    ['Stop', $num($size['stop']), $pct(-$size['stop_pct'])],
                    ['Target', $num($size['target']), $pct($size['target_pct'])],
                    ['Titik impas', $size['breakeven'] === null ? 'Tidak ada' : number_format($size['breakeven'] * 100, 0).'%', $size['breakeven'] === null ? 'target tidak menutup biaya 0,8%' : 'minimal sesering ini target harus kena, bukan stop'],
                    ['Rugi bila kena stop', $rp($size['loss_at_stop']), 'sudah termasuk biaya'],
                    ['Untung bila kena target', $rp($size['gain_at_target']), 'sudah dipotong biaya'],
                    ['Batas dari rugi maksimum', $num($size['lots_by_risk']).' lot', ''],
                    ['Batas dari modal', $num($size['lots_by_cash']).' lot', ''],
                ] as [$label, $value, $note])
                    <div class="rounded-xl bg-slate-900/60 border border-slate-800 p-3">
                        <div class="text-[11px] uppercase tracking-wider text-slate-500">{{ $label }}</div>
                        <div class="text-lg font-semibold font-mono text-slate-100">{{ $value }}</div>
                        <div class="text-[11px] text-slate-500">{{ $note }}</div>
                    </div>
                @endforeach
            </div>
            @if ($url = $catatUrl($input['ticker'], $size['entry'], $size['stop'], $size['target'], $size['lots'], now('Asia/Jakarta')->toDateString()))
                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <a href="{{ $url }}" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border border-sky-500/40 text-sky-300 hover:bg-sky-500/10 font-semibold text-sm">
                        <x-heroicon-o-pencil-square class="w-4 h-4" /> Catat sebagai trade
                    </a>
                    <span class="text-xs text-slate-500">Tekan setelah benar-benar membeli. Cek lagi harga dan lot sebelum menyimpan.</span>
                </div>
            @endif
        </div>

        <div class="glass-card rounded-2xl p-5">
            <h2 class="text-sm font-semibold text-slate-200">Riwayat rencana yang sama</h2>
            <p class="text-xs text-slate-500 mt-1 mb-3">Rencana dengan jarak stop, target, dan lama tahan yang sama "dipasang" di setiap hari yang lalu.
                Ini catatan kejadian, <strong>bukan ramalan</strong>: dalam uji riset, riwayat seperti ini pun bisa meleset jauh.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm [&_td]:px-2 [&_th]:px-2">
                    <thead class="text-xs text-slate-500 text-right">
                        <tr><th class="text-left py-1">Hari terakhir</th><th>Percobaan</th><th>Kena target</th><th>Kena stop</th><th>Waktu habis</th><th>Rata-rata bersih</th><th>Rata-rata saat stop</th><th>Rp per posisi ini (rata saat stop)</th></tr>
                    </thead>
                    <tbody class="font-mono text-slate-300 text-right whitespace-nowrap">
                        @foreach ($data['riwayat'] as $h)
                            <tr class="border-t border-slate-800">
                                <td class="text-left py-1.5">{{ $h['jendela'] }}</td>
                                @if ($h['n'] === 0)
                                    <td colspan="7" class="text-slate-500">data tidak cukup</td>
                                @else
                                    <td>{{ $num($h['n']) }}</td>
                                    <td>{{ $num($h['target']) }} kali</td>
                                    <td>{{ $num($h['stop']) }} kali</td>
                                    <td>{{ $num($h['waktu']) }} kali</td>
                                    <td class="{{ $h['rata_net'] > 0 ? 'text-emerald-400' : 'text-rose-400' }}">{{ $pct($h['rata_net'], 2) }}</td>
                                    <td>{{ $h['rata_net_saat_stop'] === null ? '-' : $pct($h['rata_net_saat_stop'], 2) }}</td>
                                    <td>{{ $h['rata_net_saat_stop'] === null ? '-' : $rp($h['rata_net_saat_stop'] * $size['value']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        @if ($result['profile'])
            @php $p = $result['profile']; $r = $p['risiko']; @endphp
            <div class="glass-card rounded-2xl p-5">
                <h2 class="text-sm font-semibold text-slate-200">Profil strategi asal: {{ $input['strategy'] }} {{ $p['nama'] }}</h2>
                <p class="text-xs text-slate-500 mt-1">Hasil uji riset 2021&ndash;2026 di saham likuid dengan cara jual strategi itu sendiri, bukan dengan stop/target di atas.</p>
                <ul class="mt-3 text-sm text-slate-300 space-y-1">
                    <li>{{ $num($p['n']) }} trade, rata-rata bersih {{ $pct($p['net'], 2) }} per trade (2021&ndash;23: {{ $pct($p['net_p1'], 2) }}, 2024&ndash;26: {{ $pct($p['net_p2'], 2) }}), PF {{ number_format($p['pf'], 2, ',', '.') }}</li>
                    @if ($r)
                        <li>Simulasi 100 trade, modal Rp18 juta, 25% per trade: modal akhir tengah {{ $rp($r['akhir_median']) }}; turun terdalam tengah {{ $pct($r['dd_median'], 0) }}, 5% skenario terburuk {{ $pct($r['dd_p95'], 0) }}; rugi beruntun tengah {{ number_format($r['beruntun_median'], 0) }} kali</li>
                    @endif
                    <li class="text-amber-300">Keputusan riset: {{ $p['keputusan'] }}</li>
                </ul>
            </div>
        @endif
    @endif

    <div class="glass-card rounded-2xl p-5">
        <h2 class="text-sm font-semibold text-slate-200 mb-1">Rencana yang pernah dihitung</h2>
        <p class="text-xs text-slate-500 mb-3">20 terakhir. Hasil dihitung dari hari bursa sesudah tanggal data, seolah dibeli di harga rencana. Ini bukan catatan transaksi.</p>
        @if (! $history)
            <p class="text-sm text-slate-500">Belum ada rencana.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm [&_td]:px-2 [&_th]:px-2">
                    <thead class="text-xs text-slate-500 text-right">
                        <tr><th class="text-left py-1">Dicatat</th><th class="text-left">Saham</th><th>Beli</th><th>Stop</th><th>Target</th><th>Hari</th><th>Lot</th><th class="text-left pl-4">Hasil kemudian</th><th>Bersih</th><th><span class="sr-only">Aksi</span></th></tr>
                    </thead>
                    <tbody class="font-mono text-slate-300 text-right whitespace-nowrap">
                        @foreach ($history as $row)
                            @php $o = $outcomes[$row['id']] ?? null; @endphp
                            <tr class="border-t border-slate-800">
                                <td class="text-left py-1.5">{{ $row['date'] }}</td>
                                <td class="text-left">{{ $row['ticker'] }}</td>
                                <td>{{ $num($row['entry']) }}</td>
                                <td>{{ $num($row['stop']) }}</td>
                                <td>{{ $num($row['target']) }}</td>
                                <td>{{ $row['days'] }}</td>
                                <td>{{ $num($row['lots']) }}</td>
                                <td class="text-left pl-4">{{ $o ? ($statusLabel[$o['status']] ?? $o['status']) : 'Tidak bisa dibaca' }}</td>
                                <td>{{ isset($o['net']) ? $pct($o['net'], 2) : '-' }}</td>
                                <td>
                                    @if ($url = $catatUrl($row['ticker'], $row['entry'], $row['stop'], $row['target'], $row['lots'], $row['date']))
                                        <a href="{{ $url }}" class="font-sans text-xs text-sky-400 hover:text-sky-300">Catat</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
</x-app-layout>
