@php
    use App\Support\IndonesianNumber;
    use Illuminate\Support\Carbon;

    $signed = fn ($v, $d = 2) => $v === null ? '—' : ($v > 0 ? '+' : '').IndonesianNumber::format((float) $v, $d).'%';
    $kali = fn ($v) => $v === null ? '—' : IndonesianNumber::format((float) $v, 1).'×';
    $miliar = fn ($v) => ($v > 0 ? '+' : '').IndonesianNumber::format($v / 1e9, 1);
    $tgl = fn ($v) => $v ? Carbon::parse($v)->format('d M Y') : '—';
@endphp

<x-app-layout>
    <div class="space-y-5 max-w-7xl mx-auto">
        <x-ui.section-header kicker="Pemantau Harian" title="Jejak Dana Besar (proksi)" tag="h1"
            subtitle="Arus asing dan ukuran transaksi dari ringkasan harian IDX.">
            <x-slot:icon>
                <x-heroicon-o-banknotes class="w-6 h-6 text-sky-400 shrink-0" />
            </x-slot:icon>
            @if($date)
                <x-slot:actions>
                    <x-ui.badge variant="info" size="sm" :pill="false">
                        <span>Data penutupan {{ $tgl($date) }}</span>
                    </x-ui.badge>
                </x-slot:actions>
            @endif
        </x-ui.section-header>

        <x-ui.card tone="info" padding="p-4">
            <div class="flex items-start gap-2.5 text-xs text-slate-300 leading-relaxed">
                <x-heroicon-o-information-circle class="w-5 h-5 text-sky-400 shrink-0 mt-0.5" />
                <div class="space-y-1">
                    <p class="font-semibold text-slate-100">Apa artinya halaman ini?</p>
                    <p><strong><x-ui.term k="net_asing">Asing beli/jual besar</x-ui.term></strong>: selisih beli dan jual investor asing minimal 10% dari volume dan minimal Rp1 miliar. Nilai rupiahnya perkiraan (lembar × harga tutup).</p>
                    <p><strong>Transaksi rata-rata besar</strong>: nilai per transaksi jauh di atas kebiasaan saham itu, tanda ada pihak bermodal besar. Siapa orangnya tidak diketahui.</p>
                    <p>Ini <strong>bukan bandarmology</strong> (kami tidak punya data broker) dan <strong>bukan saran beli</strong>. Uji sebelumnya: mengikuti net beli asing tidak menghasilkan untung setelah biaya.</p>
                    <x-ui.data-source :types="['idx_eod', 'research']" class="pt-1" />
                </div>
            </div>
        </x-ui.card>

        <x-ui.card padding="p-4">
            <h2 class="text-sm font-semibold text-slate-100">Dulu, apa yang terjadi sesudahnya</h2>
            @if($study)
                <p class="text-xs text-slate-500 mb-3">
                    Rata-rata per kejadian {{ $tgl($study['date_range']['min']) }} – {{ $tgl($study['date_range']['max']) }}, dibeli di harga buka besoknya, sudah dipotong biaya 0,8%.
                </p>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[680px] text-xs">
                        <thead class="text-slate-500 text-left">
                            <tr><th class="py-1">Jejak</th><th class="text-right">Kejadian</th><th class="text-right">Jual sore itu</th><th class="text-right">Saham pada umumnya</th><th class="text-right">Jual hari ke-5</th><th class="text-right">Saham pada umumnya</th><th class="pl-3">Layak ditradingkan?</th></tr>
                        </thead>
                        <tbody class="divide-y divide-ui-border/60 text-slate-300 tabular-nums">
                            @foreach($study['categories'] as $c)
                                <tr>
                                    <td class="py-1.5">{{ $c['label'] }}</td>
                                    <td class="text-right">{{ IndonesianNumber::format($c['events'], 0) }}</td>
                                    <td class="text-right">{{ $signed($c['metrics']['r1']['value']) }}</td>
                                    <td class="text-right text-slate-500">{{ $signed($c['metrics']['r1']['base']) }}</td>
                                    <td class="text-right">{{ $signed($c['metrics']['r5']['value']) }}</td>
                                    <td class="text-right text-slate-500">{{ $signed($c['metrics']['r5']['base']) }}</td>
                                    <td class="pl-3">{{ ($c['useful']['r1'] || $c['useful']['r5']) ? 'Lolos uji awal, belum diuji maju' : 'Tidak terbukti' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-slate-500 mt-3">Lebih baik daripada saham pada umumnya belum berarti untung: lihat apakah angkanya di atas nol, dan periodenya baru sekitar enam bulan.</p>
            @else
                <p class="text-sm text-slate-300 mt-2">Hasil belum tersedia. Jalankan <code>php artisan radar:sc5-jejak</code>.</p>
            @endif
        </x-ui.card>

        @foreach($sections as $section)
            <x-ui.card padding="p-4">
                <h2 class="text-sm font-semibold text-slate-100">{{ $section['label'] }}</h2>
                <p class="text-xs text-slate-500 mb-3">{{ $section['total'] }} saham{{ $section['total'] > count($section['items']) ? ', ditampilkan '.count($section['items']).' teratas' : '' }}</p>
                @if($section['items'])
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[720px] text-xs">
                            <thead class="text-slate-500 text-left">
                                <tr><th class="py-1">Saham</th><th class="text-right">Tutup</th><th class="text-right">Perubahan</th><th class="text-right"><x-ui.term k="net_asing">Net asing</x-ui.term> (miliar)</th><th class="text-right">% volume</th><th class="text-right">Hari beli beruntun</th><th class="text-right">Per transaksi (juta)</th><th class="text-right">vs biasanya</th><th class="text-right">Volume vs 20 hari</th></tr>
                            </thead>
                            <tbody class="divide-y divide-ui-border/60 text-slate-300 tabular-nums">
                                @foreach($section['items'] as $item)
                                    <tr>
                                        <td class="py-1.5 font-semibold text-slate-100">{{ $item['code'] }}</td>
                                        <td class="text-right">{{ IndonesianNumber::format($item['close'], 0) }}</td>
                                        <td class="text-right">{{ $signed($item['change_pct']) }}</td>
                                        <td class="text-right">{{ $miliar($item['net_value']) }}</td>
                                        <td class="text-right">{{ $signed($item['net_share_pct'], 1) }}</td>
                                        <td class="text-right">{{ $item['streak'] >= 20 ? '≥20' : $item['streak'] }}</td>
                                        <td class="text-right">{{ $item['per_trade'] === null ? '—' : IndonesianNumber::format($item['per_trade'] / 1e6, 1) }}</td>
                                        <td class="text-right">{{ $kali($item['per_trade_multiple']) }}</td>
                                        <td class="text-right">{{ $kali($item['volume_multiple']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-xs text-slate-400">Tidak ada pada hari ini.</p>
                @endif
            </x-ui.card>
        @endforeach
    </div>
</x-app-layout>
