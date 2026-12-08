@php
    use App\Models\RaporPickEvaluation;
    use App\Models\RaporPickLog;
    use App\Support\IndonesianNumber;
    use Illuminate\Support\Carbon;

    $fmtPrice = fn ($v) => is_numeric($v) && (float) $v > 0
        ? IndonesianNumber::format((float) $v, ((float) $v == floor((float) $v)) ? 0 : 2)
        : '—';

    $idxDateLabel = $latest_idx_date ? Carbon::parse($latest_idx_date)->format('d M Y') : 'belum tersedia';
    $evalAtLabel = $latest_evaluated_at ? Carbon::parse($latest_evaluated_at)->format('d M Y H:i') : 'belum dievaluasi';

    $statusBadgeMap = [
        RaporPickEvaluation::STATUS_COMPLETED => ['label' => 'Selesai', 'variant' => 'info'],
        RaporPickEvaluation::STATUS_PENDING => ['label' => 'Menunggu', 'variant' => 'neutral'],
        RaporPickEvaluation::STATUS_UNFILLED => ['label' => 'Tidak terisi (open 0)', 'variant' => 'peringatan'],
        RaporPickEvaluation::STATUS_MISSING_DATA => ['label' => 'Suspensi / data hilang', 'variant' => 'turun'],
    ];
@endphp

<x-app-layout>
    <div class="space-y-5 max-w-7xl mx-auto">
        {{-- Header --}}
        <x-ui.section-header
            kicker="Audit Jujur & Append-Only"
            title="Rapor Akurasi Sinyal"
            tag="h1"
            subtitle="Catatan pick berantai hash SHA-256 yang dikunci sebelum hasilnya diketahui, dihitung sesudah biaya 0,8% dan dibandingkan dengan saham likuid acak."
        >
            <x-slot:icon>
                <x-heroicon-o-shield-check class="w-6 h-6 text-sky-400 shrink-0" />
            </x-slot:icon>
            <x-slot:actions>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <x-ui.badge variant="info" size="sm" :pill="false">
                        <x-heroicon-o-building-library class="w-3.5 h-3.5 shrink-0" />
                        <span>Harga EOD per {{ $idxDateLabel }} (IDX)</span>
                    </x-ui.badge>
                    @if($schema_ready)
                        <x-ui.badge :variant="$chain_status['valid'] ? 'naik' : 'turun'" size="sm" :pill="false">
                            <x-heroicon-o-link class="w-3.5 h-3.5 shrink-0" />
                            <span>
                                Rantai hash: {{ $chain_status['valid'] ? 'Utuh ('.IndonesianNumber::format($chain_status['checked'], 0).' baris)' : 'RUSAK di #'.$chain_status['broken_at_id'] }}
                            </span>
                        </x-ui.badge>
                    @endif
                </div>
            </x-slot:actions>
        </x-ui.section-header>

        {{-- Kotak Apa artinya? --}}
        <x-ui.card tone="info" padding="p-4" x-data="{ openHelp: false }">
            <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                <div class="flex items-start gap-2.5 text-xs text-slate-300 leading-relaxed">
                    <x-heroicon-o-information-circle class="w-5 h-5 text-sky-400 shrink-0 mt-0.5" />
                    <div>
                        <p class="font-semibold text-slate-100">Apa artinya halaman ini?</p>
                        <p class="mt-0.5 text-slate-300">
                            Halaman ini adalah <strong>rapor pencatatan otomatis yang tidak bisa diedit atau dihapus belakangan</strong>, <strong>bukan saran beli atau jual</strong>.
                            Sebuah sinyal hanya diakui <strong>Forward</strong> bila tercatat di sistem sebelum jam <strong>09:00 WIB</strong> pada hari bursa masuk; catatan susulan dipisahkan sebagai <strong>Tidak terverifikasi</strong> dan tidak dihitung di angka utama.
                        </p>
                        <x-ui.data-source :types="['idx_eod', 'research']" class="pt-1" />
                    </div>
                </div>
                <button type="button" @click="openHelp = !openHelp" class="shrink-0 inline-flex items-center gap-1 text-xs font-medium text-sky-400 hover:text-sky-300">
                    <span>Cara hitung rapor</span>
                    <x-heroicon-o-chevron-down class="w-3.5 h-3.5 transition-transform" ::class="openHelp && 'rotate-180'" />
                </button>
            </div>
            <div x-show="openHelp" x-cloak class="mt-3 pt-3 border-t border-ui-border/70 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5 text-xs text-slate-400">
                <div><strong class="text-slate-200">Harga Masuk & Keluar:</strong> Masuk pada harga pembukaan (<em>open</em>) hari bursa pertama setelah tanggal sinyal, dan keluar pada penutupan (<em>close</em>) hari bursa ke-1, ke-3, ke-5, atau ke-10. Bila IDX menulis <em>open</em> kosong padahal ada transaksi, dipakai rasio harga buka Yahoo; tanpa transaksi dicatat "tidak terisi".</div>
                <div><strong class="text-slate-200">Aturan Seragam:</strong> Semua sumber diukur dengan cara yang sama (beli di pembukaan besoknya, jual setelah sekian hari). Ini bukan hasil aturan jual-beli asli tiap strategi: BSJP misalnya aslinya beli sore dan jual besok pagi. Pick saham yang sama pada hari berdekatan saling tumpang tindih, jadi rentang keyakinan sebenarnya lebih lebar.</div>
                <div><strong class="text-slate-200">Biaya & Stock Split:</strong> Setiap hasil sudah dipotong biaya transaksi pulang-pergi <strong>0,8%</strong>. Return dihitung berantai (<em>close / previous</em> resmi IDX) agar pemecahan saham (<em>split</em>) tidak merusak angka.</div>
                <div><strong class="text-slate-200">Batas Sampel & Pembanding:</strong> Bila sampel selesai di bawah <strong>30 kejadian</strong>, tingkat menang disembunyikan dan ditulis "sampel belum cukup" agar angka kebetulan tidak tampak meyakinkan. Hasil selalu diadu dengan rata-rata saham likuid acak di hari yang sama.</div>
            </div>
        </x-ui.card>

        @if(! $schema_ready)
            <x-ui.card tone="warn" padding="p-4">
                <p class="text-xs text-amber-300 flex items-center gap-2">
                    <x-heroicon-o-exclamation-triangle class="w-4 h-4 shrink-0" />
                    <span>Tabel rapor (<code>rapor_pick_logs</code> & <code>rapor_pick_evaluations</code>) belum di-migrate di database ini. Halaman tetap aktif dalam mode kosong sampai migration SC2 dijalankan.</span>
                </p>
            </x-ui.card>
        @elseif(! $chain_status['valid'])
            <x-ui.card tone="down" padding="p-4">
                <p class="text-xs text-rose-300 flex items-center gap-2">
                    <x-heroicon-o-exclamation-circle class="w-4 h-4 shrink-0" />
                    <span>Peringatan integritas: {{ $chain_status['reason'] }}</span>
                </p>
            </x-ui.card>
        @endif

        {{-- Pemilih Horizon Evaluasi --}}
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs text-slate-400 font-medium flex items-center gap-1">
                    <x-heroicon-o-clock class="w-4 h-4" /> Jangka waktu pegang (hari bursa):
                </span>
                @foreach($horizons as $h)
                    <a href="{{ request()->fullUrlWithQuery(['horizon' => $h, 'page' => 1]) }}"
                       class="px-3 py-1.5 rounded-lg text-xs font-semibold border transition font-mono {{ $horizon === $h ? 'bg-sky-500/20 text-sky-300 border-sky-500/40' : 'bg-slate-900/70 text-slate-300 border-ui-border hover:border-slate-600' }}">
                        {{ $h }} Hari
                    </a>
                @endforeach
            </div>
            <span class="text-xs text-slate-400">
                Evaluasi terakhir: <span class="font-mono text-slate-300">{{ $evalAtLabel }}</span>
            </span>
        </div>

        {{-- Tabel Ringkasan per Sumber (Hanya Pick Forward) --}}
        <div class="space-y-2">
            <h2 class="text-sm font-semibold text-slate-200 flex items-center gap-1.5">
                <x-heroicon-o-chart-bar-square class="w-4 h-4 text-sky-400" />
                <span>Ringkasan Kinerja Forward per Sumber (Horizon {{ $horizon }} Hari Bursa, Sesudah Biaya 0,8%)</span>
            </h2>
            <x-ui.table :dense="false">
                <x-slot:head>
                    <tr>
                        <th>Sumber Sinyal</th>
                        <th data-numeric>Pick Forward</th>
                        <th data-numeric>Selesai</th>
                        <th data-numeric>Menunggu / Gagal Isi</th>
                        <th>Tingkat Menang</th>
                        <th data-numeric>Rata-rata Net</th>
                        <th data-numeric>Median Net</th>
                        <th data-numeric>Selisih vs Acak</th>
                        <th data-numeric>Interval Keyakinan 95%</th>
                        <th data-numeric>Tak Terverifikasi (Dipisah)</th>
                    </tr>
                </x-slot:head>

                @foreach($summaries as $src => $s)
                    <tr class="hover:bg-ui-hover/40 transition" data-rapor-source="{{ $src }}">
                        <td>
                            <div class="font-semibold text-slate-100">{{ $s['label'] }}</div>
                            <div class="text-[11px] text-slate-400 font-mono">{{ $s['origin'] }}</div>
                        </td>
                        <td data-numeric class="text-slate-100 font-semibold">
                            {{ IndonesianNumber::format($s['forward_total'], 0) }}
                        </td>
                        <td data-numeric class="text-slate-200">
                            {{ IndonesianNumber::format($s['forward_completed'], 0) }}
                        </td>
                        <td data-numeric class="text-slate-400 text-[11px]">
                            {{ IndonesianNumber::format($s['forward_pending'], 0) }} tunggu ·
                            {{ IndonesianNumber::format($s['forward_unfilled'], 0) }} tak isi ·
                            {{ IndonesianNumber::format($s['forward_missing_data'], 0) }} hilang
                        </td>
                        <td>
                            @if($s['sample_sufficient'] && $s['win_rate_pct'] !== null)
                                <span class="font-mono tabular-nums font-semibold text-slate-100">
                                    {{ IndonesianNumber::format($s['win_rate_pct'], 1) }}%
                                </span>
                                <span class="text-[11px] text-slate-400 ml-1">(n={{ $s['forward_completed'] }})</span>
                            @else
                                <x-ui.badge variant="peringatan" size="sm" :pill="false">
                                    <span>sampel belum cukup ({{ $s['forward_completed'] }}/{{ $s['min_sample'] }})</span>
                                </x-ui.badge>
                            @endif
                        </td>
                        <td data-numeric>
                            <x-ui.price-change :value="$s['mean_net_pct']" :decimals="2" suffix="%" />
                        </td>
                        <td data-numeric>
                            <x-ui.price-change :value="$s['median_net_pct']" :decimals="2" suffix="%" />
                        </td>
                        <td data-numeric>
                            <x-ui.price-change :value="$s['mean_vs_random_pct']" :decimals="2" suffix=" pp" />
                        </td>
                        <td data-numeric class="text-slate-300 text-[11px]">
                            @if($s['ci95_low_pct'] !== null && $s['ci95_high_pct'] !== null)
                                [{{ IndonesianNumber::signedChange($s['ci95_low_pct'], 2) }}, {{ IndonesianNumber::signedChange($s['ci95_high_pct'], 2) }}]
                            @else
                                —
                            @endif
                        </td>
                        <td data-numeric class="text-amber-300">
                            @if($s['unverified_total'] > 0)
                                <a href="{{ request()->fullUrlWithQuery(['source' => $src, 'verification' => 'tidak_terverifikasi', 'page' => 1]) }}"
                                   class="underline decoration-amber-500/50 hover:text-amber-200">
                                    {{ IndonesianNumber::format($s['unverified_total'], 0) }} baris
                                </a>
                            @else
                                <span class="text-slate-500">0</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        </div>

        {{-- Catatan Alasan Verifikasi per Sumber --}}
        <x-ui.card padding="p-4">
            <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-300 mb-2.5 flex items-center gap-1.5">
                <x-heroicon-o-document-magnifying-glass class="w-4 h-4 text-slate-400" />
                <span>Aturan Cap Waktu per Sumber (Batas Forward: Sebelum 09:00 WIB Hari Masuk)</span>
            </h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs text-slate-400">
                @foreach($catalog as $srcKey => $meta)
                    <div class="rounded-xl border border-ui-border/70 bg-slate-900/40 p-3">
                        <div class="font-semibold text-slate-200">{{ $meta['label'] }}</div>
                        <p class="mt-1 leading-relaxed">{{ $meta['verify_note'] }}</p>
                    </div>
                @endforeach
            </div>
        </x-ui.card>

        {{-- Filter & Daftar Pick Lengkap (Termasuk yang Rugi dan Tidak Terverifikasi) --}}
        <div class="space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <h2 class="text-sm font-semibold text-slate-200 flex items-center gap-1.5">
                    <x-heroicon-o-queue-list class="w-4 h-4 text-sky-400" />
                    <span>Daftar Lengkap Seluruh Pick (Termasuk yang Rugi & Gagal Isi)</span>
                </h2>

                <form method="GET" action="{{ route('rapor.index') }}" class="flex flex-wrap items-center gap-2 text-xs">
                    <input type="hidden" name="horizon" value="{{ $horizon }}">
                    <select name="source" class="bg-slate-900 border border-ui-border rounded-lg px-2.5 py-1.5 text-slate-200 text-xs focus:outline-none focus:border-sky-500">
                        <option value="">Semua sumber</option>
                        @foreach($catalog as $srcKey => $meta)
                            <option value="{{ $srcKey }}" @selected($source_filter === $srcKey)>{{ $meta['label'] }}</option>
                        @endforeach
                    </select>
                    <select name="verification" class="bg-slate-900 border border-ui-border rounded-lg px-2.5 py-1.5 text-slate-200 text-xs focus:outline-none focus:border-sky-500">
                        <option value="all" @selected($verification_filter === 'all')>Semua status cap waktu</option>
                        <option value="forward" @selected($verification_filter === 'forward')>Hanya Forward (&lt;09:00 WIB)</option>
                        <option value="tidak_terverifikasi" @selected($verification_filter === 'tidak_terverifikasi')>Tidak terverifikasi (terpisah)</option>
                    </select>
                    <button type="submit" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold">
                        <x-heroicon-o-funnel class="w-3.5 h-3.5" /> Saring
                    </button>
                    @if($source_filter !== '' || $verification_filter !== 'all')
                        <a href="{{ route('rapor.index', ['horizon' => $horizon]) }}" class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-ui-border bg-slate-900 text-slate-300 hover:text-white">
                            <x-heroicon-o-x-mark class="w-3.5 h-3.5" /> Reset
                        </a>
                    @endif
                </form>
            </div>

            @if($paginator->count() === 0)
                <x-ui.empty-state
                    :card="true"
                    title="Belum ada catatan pick pada saringan ini"
                    description="Catatan pick hanya ditambahkan oleh rapor:collect --write dan dievaluasi oleh rapor:evaluate --write."
                >
                    <x-slot:icon>
                        <x-heroicon-o-inbox class="w-8 h-8" />
                    </x-slot:icon>
                </x-ui.empty-state>
            @else
                <x-ui.table :dense="true">
                    <x-slot:head>
                        <tr>
                            <th>Tgl Sinyal</th>
                            <th>Ticker</th>
                            <th>Sumber / Aturan</th>
                            <th>Cap Waktu (WIB)</th>
                            <th>Verifikasi</th>
                            <th>Status {{ $horizon }}H</th>
                            <th>Masuk (Open)</th>
                            <th>Keluar (Close)</th>
                            <th data-numeric>Net (-0,8%)</th>
                            <th data-numeric>Acak Likuid</th>
                            <th data-numeric>IHSG</th>
                            <th>Hash</th>
                        </tr>
                    </x-slot:head>

                    @foreach($paginator as $row)
                        @php
                            $isForward = $row->verification_status === RaporPickLog::STATUS_FORWARD;
                            $evStatus = $row->eval_status ?? RaporPickEvaluation::STATUS_PENDING;
                            $stMeta = $statusBadgeMap[$evStatus] ?? ['label' => $evStatus, 'variant' => 'neutral'];
                        @endphp
                        <tr class="hover:bg-ui-hover/40 transition {{ ! $isForward ? 'opacity-80 bg-amber-500/[0.02]' : '' }}">
                            <td class="font-mono text-slate-200">
                                {{ substr((string) $row->signal_date, 0, 10) }}
                            </td>
                            <td>
                                <a href="{{ route('stocks.show', $row->ticker) }}" class="font-bold font-mono text-slate-100 hover:text-sky-400">
                                    {{ $row->ticker }}
                                </a>
                            </td>
                            <td>
                                <div class="text-slate-200">{{ $catalog[$row->source]['label'] ?? $row->source }}</div>
                                <div class="text-[11px] text-slate-500 font-mono">{{ $row->rule_version }}</div>
                            </td>
                            <td class="font-mono text-[11px] text-slate-300" title="{{ $row->verification_reason }}">
                                {{ Carbon::parse($row->recorded_at)->format('Y-m-d H:i:s') }}
                            </td>
                            <td>
                                @if($isForward)
                                    <x-ui.badge variant="naik" size="sm" :pill="false" title="{{ $row->verification_reason }}">
                                        <span>Forward</span>
                                    </x-ui.badge>
                                @else
                                    <x-ui.badge variant="peringatan" size="sm" :pill="false" title="{{ $row->verification_reason }}">
                                        <span>Tidak terverifikasi</span>
                                    </x-ui.badge>
                                @endif
                            </td>
                            <td>
                                <x-ui.badge :variant="$stMeta['variant']" size="sm" :pill="false" title="{{ $row->eval_notes }}">
                                    <span>{{ $stMeta['label'] }}</span>
                                </x-ui.badge>
                            </td>
                            <td class="font-mono text-[11px] text-slate-300">
                                @if($row->entry_date)
                                    {{ substr((string) $row->entry_date, 0, 10) }} @ {{ $fmtPrice($row->entry_open) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="font-mono text-[11px] text-slate-300">
                                @if($row->exit_date && $row->exit_close)
                                    {{ substr((string) $row->exit_date, 0, 10) }} @ {{ $fmtPrice($row->exit_close) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td data-numeric>
                                <x-ui.price-change :value="$row->net_return_pct" :decimals="2" suffix="%" />
                            </td>
                            <td data-numeric>
                                <x-ui.price-change :value="$row->random_net_return_pct" :decimals="2" suffix="%" />
                            </td>
                            <td data-numeric>
                                <x-ui.price-change :value="$row->ihsg_return_pct" :decimals="2" suffix="%" />
                            </td>
                            <td class="font-mono text-[11px] text-slate-500" title="{{ $row->row_hash }}">
                                {{ substr((string) $row->row_hash, 0, 10) }}
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>

                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-1">
                    <p class="text-xs text-slate-400">
                        Baris {{ IndonesianNumber::format($paginator->firstItem() ?? 0, 0) }}–{{ IndonesianNumber::format($paginator->lastItem() ?? 0, 0) }}
                        dari {{ IndonesianNumber::format($paginator->total(), 0) }} pick
                    </p>
                    <div>
                        {{ $paginator->links('components.pagination-dark') }}
                    </div>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
