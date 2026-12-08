@php
    use App\Support\IndonesianNumber;
    use Illuminate\Support\Carbon;

    $pct = fn ($v) => $v === null ? '—' : ($v > 0 ? '+' : '').IndonesianNumber::format((float) $v, 2).'%';
    $tgl = fn ($v) => $v ? Carbon::parse($v)->format('d M Y') : '—';
    $windowLabel = ['-3' => '3 hari sebelum', '0' => 'Hari berita', '+1' => '1 hari sesudah', '+3' => '3 hari sesudah', '+5' => '5 hari sesudah'];
@endphp

<x-app-layout>
    <div class="space-y-5 max-w-7xl mx-auto">
        <x-ui.section-header kicker="Riset Informasi" title="Efek Berita ke Harga" tag="h1"
            subtitle="Apakah saham bergerak berbeda setelah berita positif atau negatif, dibanding saham likuid lain pada hari yang sama.">
            <x-slot:icon>
                <x-heroicon-o-presentation-chart-line class="w-6 h-6 text-sky-400 shrink-0" />
            </x-slot:icon>
            @if($result)
                <x-slot:actions>
                    <x-ui.badge variant="info" size="sm" :pill="false">
                        <span>Data IDX {{ $tgl($result['idx_date_range']['min']) }} – {{ $tgl($result['idx_date_range']['max']) }}</span>
                    </x-ui.badge>
                </x-slot:actions>
            @endif
        </x-ui.section-header>

        <x-ui.card tone="info" padding="p-4">
            <div class="flex items-start gap-2.5 text-xs text-slate-300 leading-relaxed">
                <x-heroicon-o-information-circle class="w-5 h-5 text-sky-400 shrink-0 mt-0.5" />
                <div class="space-y-1">
                    <p class="font-semibold text-slate-100">Apa artinya halaman ini?</p>
                    <p>Angka di tabel adalah <strong>selisih hasil saham dibanding median saham likuid</strong> pada hari yang sama. "Sesudah" dihitung dari harga buka hari bursa setelah berita. Ini <strong>bukan saran beli atau jual</strong>.</p>
                    <p>"Terbukti" hanya bila lolos koreksi uji berganda, searah di separuh awal dan akhir periode, dan lebih besar dari biaya 0,8%. Selain itu ditulis tidak terbukti.</p>
                    <p>Bandingkan juga kolom "3 hari sebelum" dan "Hari berita": bila harga sudah bergerak di situ, berita kemungkinan mengikuti harga.</p>
                    <p><strong>Nol bukan titik netral.</strong> Rata-rata dibanding median cenderung positif walau tanpa berita, jadi bandingkan dengan kolom "Tanggal acak" (saham yang sama pada hari tanpa berita).</p>
                    <p>Batasan: label positif/negatif berasal dari model dan bisa salah, jam terbit sebagian berita tidak diketahui, dan periode datanya masih pendek.</p>
                    <x-ui.data-source :types="['idx_eod', 'news', 'research']" class="pt-1" />
                </div>
            </div>
        </x-ui.card>

        @if(! $result)
            <x-ui.card padding="p-4">
                <p class="text-sm text-slate-300">Hasil belum tersedia. Jalankan <code>php artisan news:sc3-effect</code>.</p>
            </x-ui.card>
        @else
            @foreach(['Semua saham' => $result['overall_groups'], 'Per sektor (sampel minimal 30)' => $result['sector_groups']] as $title => $groups)
                <x-ui.card padding="p-4">
                    <h2 class="text-sm font-semibold text-slate-100 mb-3">{{ $title }}</h2>
                    @forelse($groups as $g)
                        <div class="mb-4 last:mb-0">
                            <p class="text-xs font-semibold text-slate-200 mb-1">{{ $g['label'] }} <span class="text-slate-500">({{ IndonesianNumber::format($g['total_events'], 0) }} kejadian)</span></p>
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[640px] text-xs">
                                    <thead class="text-slate-500 text-left">
                                        <tr><th class="py-1">Jendela</th><th class="text-right">Sampel</th><th class="text-right">Selisih vs pasar</th><th class="text-right">Rentang 95%</th><th class="text-right">Tanggal acak</th><th class="pl-3">Kesimpulan</th></tr>
                                    </thead>
                                    <tbody class="divide-y divide-ui-border/60 text-slate-300 tabular-nums">
                                        @foreach(['-3', '0', '+1', '+3', '+5'] as $w)
                                            @php $d = $g['windows'][$w]; @endphp
                                            <tr>
                                                <td class="py-1">{{ $windowLabel[$w] }}</td>
                                                <td class="text-right">{{ IndonesianNumber::format($d['n'], 0) }}</td>
                                                <td class="text-right">{{ $pct($d['mean_ar_pct']) }}</td>
                                                <td class="text-right text-slate-500">{{ $d['ci95_low_pct'] === null ? '—' : $pct($d['ci95_low_pct']).' s/d '.$pct($d['ci95_high_pct']) }}</td>
                                                <td class="text-right text-slate-500">{{ $pct($d['placebo_mean_ar_pct']) }}</td>
                                                <td class="pl-3">{{ $d['verdict'] ? ucfirst($d['verdict']) : 'Hanya gambaran' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @empty
                        <p class="text-xs text-slate-400">Belum ada sektor dengan sampel cukup.</p>
                    @endforelse
                </x-ui.card>
            @endforeach

            <x-ui.card padding="p-4">
                <h2 class="text-sm font-semibold text-slate-100">Mood berita harian</h2>
                <p class="text-xs text-slate-500 mb-3">30 hari terakhir. Gambaran suasana pemberitaan, bukan sinyal.</p>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[420px] text-xs tabular-nums">
                        <thead class="text-slate-500 text-left"><tr><th class="py-1">Tanggal</th><th class="text-right">Berita</th><th class="text-right">Positif</th><th class="text-right">Netral</th><th class="text-right">Negatif</th></tr></thead>
                        <tbody class="divide-y divide-ui-border/60 text-slate-300">
                            @foreach(array_reverse(array_slice($result['daily_mood'], -30)) as $m)
                                <tr><td class="py-1">{{ $tgl($m['date']) }}</td><td class="text-right">{{ $m['total'] }}</td><td class="text-right">{{ IndonesianNumber::format($m['positive_pct'], 0) }}%</td><td class="text-right">{{ IndonesianNumber::format($m['neutral_pct'], 0) }}%</td><td class="text-right">{{ IndonesianNumber::format($m['negative_pct'], 0) }}%</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.card>

            <x-ui.card padding="p-4">
                <h2 class="text-sm font-semibold text-slate-100">Komoditas dan saham terkait</h2>
                <p class="text-xs text-slate-500 mb-3">Korelasi, bukan sebab-akibat dan bukan sinyal. Nilai 0 berarti tidak berhubungan, 1 berarti bergerak searah sempurna.</p>
                @if($result['commodities']['pairs'] === [])
                    <p class="text-xs text-slate-400">Harga komoditas tidak tersedia.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[560px] text-xs tabular-nums">
                            <thead class="text-slate-500 text-left"><tr><th class="py-1">Komoditas</th><th>Saham</th><th class="text-right">Hari sama</th><th class="text-right">Sehari kemudian</th><th class="text-right">Hari</th></tr></thead>
                            <tbody class="divide-y divide-ui-border/60 text-slate-300">
                                @foreach($result['commodities']['pairs'] as $c)
                                    <tr><td class="py-1">{{ $c['commodity_name'] }}</td><td class="text-slate-500">{{ implode(', ', $c['tickers']) }}</td><td class="text-right">{{ $c['same_day_r'] === null ? '—' : IndonesianNumber::format($c['same_day_r'], 2) }}</td><td class="text-right">{{ $c['lag1_r'] === null ? '—' : IndonesianNumber::format($c['lag1_r'], 2) }}</td><td class="text-right">{{ $c['same_day_n'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @foreach($result['commodities']['unavailable'] as $u)
                    <p class="mt-2 text-[11px] text-slate-500">{{ $u['commodity'] }}: tidak ditampilkan, sumber harian tidak tersedia.</p>
                @endforeach
            </x-ui.card>
        @endif
    </div>
</x-app-layout>
