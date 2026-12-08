@php
    use App\Support\IndonesianNumber;
    use Illuminate\Support\Carbon;

    $signed = fn ($v) => $v === null ? '—' : ($v > 0 ? '+' : '').IndonesianNumber::format((float) $v, 1).'%';
    $num = fn ($v, $d = 1) => $v === null ? '—' : IndonesianNumber::format((float) $v, $d);
    $tgl = fn ($v) => $v ? Carbon::parse($v)->format('d M Y') : '—';
    $ihsg = $ranking['ihsg'];
    $labels = ['momentum' => 'Momentum', 'fundamental' => 'Fundamental', 'likuiditas' => 'Likuiditas', 'sentimen' => 'Berita'];
@endphp

<x-app-layout>
    <div class="space-y-5 max-w-7xl mx-auto">
        <x-ui.section-header kicker="Peringkat" title="Skor Saham" tag="h1"
            subtitle="Peringkat 0–100 dari rumus tetap. Belum terbukti menghasilkan untung.">
            <x-slot:icon>
                <x-heroicon-o-trophy class="w-6 h-6 text-sky-400 shrink-0" />
            </x-slot:icon>
            @if($ranking['date'])
                <x-slot:actions>
                    <x-ui.badge variant="warning" size="sm" :pill="false"><span>Peringkat, belum terbukti</span></x-ui.badge>
                    <x-ui.badge variant="info" size="sm" :pill="false"><span>Data penutupan {{ $tgl($ranking['date']) }}</span></x-ui.badge>
                </x-slot:actions>
            @endif
        </x-ui.section-header>

        <x-ui.card tone="info" padding="p-4">
            <div class="flex items-start gap-2.5 text-xs text-slate-300 leading-relaxed">
                <x-heroicon-o-information-circle class="w-5 h-5 text-sky-400 shrink-0 mt-0.5" />
                <div class="space-y-1">
                    <p class="font-semibold text-slate-100">Apa artinya halaman ini?</p>
                    <p>Skor membandingkan saham satu sama lain: <strong>
                        @foreach($weights as $k => $w){{ $labels[$k] }} {{ $w }}%{{ $loop->last ? '' : ', ' }}@endforeach</strong>.
                        Momentum = kenaikan harga sekitar 6 bulan; fundamental = ROE tinggi, PER dan PBV rendah; likuiditas = ramainya transaksi; berita = porsi berita positif dikurangi negatif 30 hari.</p>
                    <p>Ini rumus biasa, bukan kecerdasan buatan, dan <strong>bukan saran beli</strong>. Belum bisa diuji ke masa lalu karena data fundamental hanya ada versi hari ini, jadi 10 teratas dicatat tiap minggu ke
                        <a href="{{ route('rapor.index') }}" class="text-sky-400 hover:underline">Rapor Akurasi</a> dan baru dinilai paling cepat Juni 2027.</p>
                    <p>Strategi sejenis (keranjang momentum R6) pernah turun hampir 54% dari puncaknya.</p>
                    <x-ui.data-source :types="['idx_eod', 'fundamental_weekly', 'news']" class="pt-1" />
                </div>
            </div>
        </x-ui.card>

        <x-ui.card padding="p-4">
            <div class="flex items-start gap-2.5">
                <x-heroicon-o-funnel class="w-5 h-5 text-slate-400 shrink-0 mt-0.5" />
                <div class="text-xs text-slate-300 space-y-1">
                    <p class="text-sm font-semibold text-slate-100">Smart Pick: 10 teratas saat <x-ui.term k="sma">tren IHSG naik</x-ui.term></p>
                    @if($ihsg['on'] === true)
                        <p>Rata-rata 50 hari IHSG ({{ $num($ihsg['sma50'], 0) }}) di atas rata-rata 200 hari ({{ $num($ihsg['sma200'], 0) }}): tren naik, Smart Pick = 10 teratas di tabel bawah.</p>
                    @elseif($ihsg['on'] === false)
                        <p><strong>Smart Pick kosong.</strong> Rata-rata 50 hari IHSG ({{ $num($ihsg['sma50'], 0) }}) di bawah rata-rata 200 hari ({{ $num($ihsg['sma200'], 0) }}). Dalam riset R5, menahan diri saat kondisi ini mengurangi kerugian terdalam kira-kira setengahnya.</p>
                    @else
                        <p><strong>Smart Pick kosong.</strong> Data IHSG belum sampai tanggal {{ $tgl($ranking['date']) }} (terakhir {{ $tgl($ihsg['last_date']) }}).</p>
                    @endif
                    @if($smartPick)
                        <p class="font-semibold text-slate-100">{{ implode(', ', array_column($smartPick, 'code')) }}</p>
                    @endif
                </div>
            </div>
        </x-ui.card>

        <x-ui.card padding="p-4">
            <h2 class="text-sm font-semibold text-slate-100">Peringkat ({{ count($ranking['items']) }} saham)</h2>
            <p class="text-xs text-slate-500 mb-3">
                Hanya saham papan reguler dengan transaksi rata-rata ≥ Rp10 miliar sehari dan riwayat harga 6 bulan.
                @if($ranking['skipped_no_fundamental'] > 0)
                    {{ $ranking['skipped_no_fundamental'] }} saham tidak dinilai karena data fundamentalnya kurang.
                @endif
                Angka fundamental dari Yahoo Finance, bisa salah; cek di <a href="{{ route('screener.index') }}" class="text-sky-400 hover:underline">Screener</a>.
            </p>
            @if($ranking['items'])
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[860px] text-xs">
                        <thead class="text-slate-500 text-left">
                            <tr>
                                <th class="py-1">#</th><th>Saham</th><th class="text-right">Skor</th>
                                @foreach($labels as $label)<th class="text-right">{{ $label }}</th>@endforeach
                                <th class="text-right">Naik 6 bln</th><th class="text-right"><x-ui.term k="roe">ROE</x-ui.term></th><th class="text-right"><x-ui.term k="per">PER</x-ui.term></th><th class="text-right"><x-ui.term k="pbv">PBV</x-ui.term></th><th class="text-right">Berita</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-ui-border/60 text-slate-300 tabular-nums">
                            @foreach($ranking['items'] as $i => $item)
                                <tr @class(['bg-sky-500/5' => $i < 10])>
                                    <td class="py-1.5 text-slate-500">{{ $i + 1 }}</td>
                                    <td><span class="font-semibold text-slate-100">{{ $item['code'] }}</span> <span class="text-slate-500">{{ \Illuminate\Support\Str::limit($item['name'], 28) }}</span></td>
                                    <td class="text-right font-semibold text-slate-100">{{ $num($item['score']) }}</td>
                                    @foreach(array_keys($labels) as $k)<td class="text-right">{{ $item['scores'][$k] }}</td>@endforeach
                                    <td class="text-right">{{ $signed($item['return_126']) }}</td>
                                    <td class="text-right">{{ $item['roe'] === null ? '—' : $num($item['roe']).'%' }}</td>
                                    <td class="text-right">{{ $num($item['per']) }}</td>
                                    <td class="text-right">{{ $num($item['pbv'], 2) }}</td>
                                    <td class="text-right">{{ $item['news_count'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-slate-300">Belum ada peringkat: butuh minimal 127 hari data harian IDX.</p>
            @endif
        </x-ui.card>
    </div>
</x-app-layout>
