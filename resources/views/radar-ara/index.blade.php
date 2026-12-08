@php
    use App\Support\IndonesianNumber;
    use Illuminate\Support\Carbon;

    $pct = fn ($v, $d = 1) => $v === null ? '—' : IndonesianNumber::format((float) $v, $d).'%';
    $signed = fn ($v) => $v === null ? '—' : ($v > 0 ? '+' : '').IndonesianNumber::format((float) $v, 2).'%';
    $tgl = fn ($v) => $v ? Carbon::parse($v)->format('d M Y') : '—';
@endphp

<x-app-layout>
    <div class="space-y-5 max-w-7xl mx-auto">
        <x-ui.section-header kicker="Pemantau Harian" title="Radar ARA" tag="h1"
            subtitle="Saham yang tutup di atau dekat batas atas harian (ARA), atau volumenya melonjak.">
            <x-slot:icon>
                <x-heroicon-o-signal class="w-6 h-6 text-sky-400 shrink-0" />
            </x-slot:icon>
            @if($radar['date'])
                <x-slot:actions>
                    <x-ui.badge variant="info" size="sm" :pill="false">
                        <span>Data penutupan {{ $tgl($radar['date']) }}</span>
                    </x-ui.badge>
                </x-slot:actions>
            @endif
        </x-ui.section-header>

        <x-ui.card tone="info" padding="p-4">
            <div class="flex items-start gap-2.5 text-xs text-slate-300 leading-relaxed">
                <x-heroicon-o-information-circle class="w-5 h-5 text-sky-400 shrink-0 mt-0.5" />
                <div class="space-y-1">
                    <p class="font-semibold text-slate-100">Apa artinya halaman ini?</p>
                    <p><strong><x-ui.term k="ara">ARA</x-ui.term></strong> adalah kenaikan maksimal satu hari yang diizinkan bursa: 35% (harga Rp11–200), 25% (di atas Rp200 sampai Rp5.000), 20% (di atas Rp5.000).</p>
                    <p>Daftar di bawah hanya <strong>catatan apa yang sudah terjadi</strong>, bukan saran beli.</p>
                    <p>Saham yang baru ARA memang lebih sering ARA lagi daripada saham rata-rata, tetapi <strong>itu tidak sama dengan untung</strong>: lihat kolom hasil bila dibeli besok paginya.</p>
                    <p>Hanya saham papan reguler dengan transaksi minimal Rp1 miliar. Papan akselerasi dan pemantauan khusus tidak dimasukkan (pembagian papan disimpulkan dari data harian IDX).</p>
                    <x-ui.data-source :types="['idx_eod', 'research']" class="pt-1" />
                </div>
            </div>
        </x-ui.card>

        <x-ui.card padding="p-4">
            <h2 class="text-sm font-semibold text-slate-100">Apa yang terjadi besoknya, dulu</h2>
            @if($study)
                <p class="text-xs text-slate-500 mb-3">
                    Frekuensi masa lalu {{ $tgl($study['date_range']['min']) }} – {{ $tgl($study['date_range']['max']) }}, bukan peluang untuk saham tertentu.
                    Hasil beli sudah dipotong biaya 0,8%.
                </p>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[720px] text-xs">
                        <thead class="text-slate-500 text-left">
                            <tr>
                                <th class="py-1">Kategori</th>
                                <th class="text-right">Kejadian</th>
                                <th class="text-right">Besok tutup ARA</th>
                                <th class="text-right"><x-ui.term k="tingkat_dasar">Semua saham</x-ui.term></th>
                                <th class="text-right">Beli buka besok, jual sore</th>
                                <th class="text-right">Jual hari ke-5</th>
                                <th class="pl-3">Layak ditradingkan?</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-ui-border/60 text-slate-300 tabular-nums">
                            @foreach($study['categories'] as $c)
                                <tr>
                                    <td class="py-1.5">{{ $c['label'] }}</td>
                                    <td class="text-right">{{ IndonesianNumber::format($c['events'], 0) }}</td>
                                    <td class="text-right">{{ $pct($c['metrics']['close_ara']['value']) }}</td>
                                    <td class="text-right text-slate-500">{{ $pct($c['metrics']['close_ara']['base']) }}</td>
                                    <td class="text-right">{{ $signed($c['metrics']['r1']['value']) }}</td>
                                    <td class="text-right">{{ $signed($c['metrics']['r5']['value']) }}</td>
                                    <td class="pl-3">{{ ($c['useful']['r1'] || $c['useful']['r5']) ? 'Lolos uji awal, belum diuji maju' : 'Tidak terbukti' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-slate-500 mt-3">
                    Rata-rata per kejadian. Periodenya baru sekitar enam bulan. Uji maju dicatat di
                    <a href="{{ route('rapor.index') }}" class="text-sky-400 hover:underline">Rapor Akurasi</a>.
                </p>
            @else
                <p class="text-sm text-slate-300 mt-2">Hasil belum tersedia. Jalankan <code>php artisan radar:sc4-ara</code>.</p>
            @endif
        </x-ui.card>

        <x-ui.card padding="p-4">
            <h2 class="text-sm font-semibold text-slate-100 mb-3">Masuk radar ({{ count($radar['items']) }} saham)</h2>
            @if($radar['items'])
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[640px] text-xs">
                        <thead class="text-slate-500 text-left">
                            <tr><th class="py-1">Saham</th><th class="text-right">Tutup</th><th class="text-right">Naik</th><th class="text-right">Batas</th><th class="text-right">Volume vs 20 hari</th><th class="text-right">Nilai (miliar)</th><th class="pl-3">Alasan</th></tr>
                        </thead>
                        <tbody class="divide-y divide-ui-border/60 text-slate-300 tabular-nums">
                            @foreach($radar['items'] as $item)
                                <tr>
                                    <td class="py-1.5 font-semibold text-slate-100">{{ $item['code'] }}</td>
                                    <td class="text-right">{{ IndonesianNumber::format($item['close'], 0) }}</td>
                                    <td class="text-right">{{ $signed($item['change_pct']) }}</td>
                                    <td class="text-right text-slate-500">{{ $item['limit_pct'] }}%</td>
                                    <td class="text-right">{{ $item['volume_multiple'] === null ? '—' : IndonesianNumber::format($item['volume_multiple'], 1).'×' }}</td>
                                    <td class="text-right">{{ IndonesianNumber::format($item['value'] / 1e9, 1) }}</td>
                                    <td class="pl-3">{{ implode(', ', array_map(fn ($k) => $categories[$k], $item['categories'])) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-slate-300">Tidak ada saham yang masuk radar, atau data harian belum tersedia.</p>
            @endif
        </x-ui.card>
    </div>
</x-app-layout>
