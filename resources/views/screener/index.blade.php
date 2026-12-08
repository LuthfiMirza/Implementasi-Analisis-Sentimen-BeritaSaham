@php
    use App\Support\IndonesianNumber;
    use Illuminate\Support\Carbon;

    $fmtNum = fn ($v, int $d = 2, bool $trim = false) => IndonesianNumber::format(is_numeric($v) ? (float) $v : null, $d, $trim);
    $fmtPrice = fn ($v) => is_numeric($v) ? IndonesianNumber::format((float) $v, ((float) $v == floor((float) $v)) ? 0 : 2) : '—';
    $fmtMcap = function ($v): string {
        if (! is_numeric($v) || (float) $v <= 0) {
            return '—';
        }
        $val = (float) $v;
        if ($val >= 1_000_000_000_000) {
            return 'Rp'.IndonesianNumber::format($val / 1_000_000_000_000, 2).' T';
        }
        if ($val >= 1_000_000_000) {
            return 'Rp'.IndonesianNumber::format($val / 1_000_000_000, 1).' M';
        }
        return 'Rp'.IndonesianNumber::format($val / 1_000_000, 0).' jt';
    };

    $idxDateLabel = $latest_idx_date ? Carbon::parse($latest_idx_date)->format('d M Y') : 'belum tersedia';
    $fundDateLabel = $latest_fundamentals_date ? Carbon::parse($latest_fundamentals_date)->format('d M Y') : 'belum tersedia';

    $inputClass = 'w-full text-xs bg-slate-900/90 border border-ui-border rounded-lg px-2.5 py-1.5 text-slate-200 placeholder-slate-500 focus:outline-none focus:border-sky-500 font-mono tabular-nums';

    $sortUrl = function (string $col) use ($sort, $dir): string {
        $nextDir = ($sort === $col && $dir === 'desc') ? 'asc' : (($sort === $col && $dir === 'asc') ? 'desc' : ($col === 'code' ? 'asc' : 'desc'));
        return request()->fullUrlWithQuery(['sort' => $col, 'dir' => $nextDir, 'page' => 1]);
    };

    $hasAnyFilter = $filters['q'] !== '' || $filters['sector'] !== '' || $active_preset !== null
        || collect($filters)->except(['q', 'sector'])->contains(fn ($v) => $v !== null);
@endphp

<x-app-layout>
    <div class="space-y-5 max-w-7xl mx-auto">
        {{-- Header & Kesegaran Data --}}
        <x-ui.section-header
            kicker="Informasi Fundamental & Likuiditas"
            title="Stock Screener IDX"
            tag="h1"
            subtitle="Saring seluruh saham tercatat berdasarkan rasio laporan keuangan dan nilai transaksi harian IDX."
        >
            <x-slot:icon>
                <x-heroicon-o-funnel class="w-6 h-6 text-sky-400 shrink-0" />
            </x-slot:icon>
            <x-slot:actions>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <x-ui.badge variant="info" size="sm" :pill="false">
                        <x-heroicon-o-building-library class="w-3.5 h-3.5 shrink-0" />
                        <span>Harga per tanggal {{ $idxDateLabel }} (IDX)</span>
                    </x-ui.badge>
                    <x-ui.badge variant="neutral" size="sm" :pill="false">
                        <x-heroicon-o-document-chart-bar class="w-3.5 h-3.5 shrink-0" />
                        <span>Fundamental diambil tanggal {{ $fundDateLabel }} (Yahoo)</span>
                    </x-ui.badge>
                </div>
            </x-slot:actions>
        </x-ui.section-header>

        {{-- Kotak Apa Artinya? (Ramah Pemula & Jujur) --}}
        <x-ui.card tone="info" padding="p-4" x-data="{ openHelp: false }">
            <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                <div class="flex items-start gap-2.5 text-xs text-slate-300 leading-relaxed">
                    <x-heroicon-o-information-circle class="w-5 h-5 text-sky-400 shrink-0 mt-0.5" />
                    <div>
                        <p class="font-semibold text-slate-100">Apa artinya halaman ini?</p>
                        <p class="mt-0.5 text-slate-300">
                            Screener ini hanyalah <strong>alat penyaring data keuangan dan transaksi</strong>, <strong>bukan saran beli atau jual</strong>, serta tidak memuat skor maupun peringkat rekomendasi.
                            Saham dengan rasio murah bisa saja sedang mengalami penurunan bisnis, dan saham dengan data kosong otomatis tidak diikutkan pada filter angka yang Anda pilih.
                        </p>
                        <x-ui.data-source :types="['idx_eod', 'fundamental_weekly']" class="pt-1" />
                    </div>
                </div>
                <button type="button" @click="openHelp = !openHelp" class="shrink-0 inline-flex items-center gap-1 text-xs font-medium text-sky-400 hover:text-sky-300">
                    <span>Penjelasan istilah</span>
                    <x-heroicon-o-chevron-down class="w-3.5 h-3.5 transition-transform" ::class="openHelp && 'rotate-180'" />
                </button>
            </div>
            <div x-show="openHelp" x-cloak class="mt-3 pt-3 border-t border-ui-border/70 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5 text-xs text-slate-400">
                <div><strong class="text-slate-200">PER (Price to Earnings):</strong> Harga saham dibagi laba bersih per saham setahun terakhir. Makin kecil berarti harga makin rendah dibanding labanya (kosong bila perusahaan merugi).</div>
                <div><strong class="text-slate-200">PBV (Price to Book Value):</strong> Harga saham dibagi modal bersih (ekuitas) per saham. PBV 1x artinya harga pasar setara nilai buku bersih perusahaan.</div>
                <div><strong class="text-slate-200">ROE & ROA:</strong> Persentase laba bersih dibanding modal sendiri (ROE) atau total aset (ROA). Menggambarkan efisiensi perusahaan menghasilkan laba.</div>
                <div><strong class="text-slate-200">DER (Debt to Equity):</strong> Total utang berbunga dibagi modal sendiri (dalam kali). DER 0,5x artinya utang setengah dari modal bersih.</div>
                <div><strong class="text-slate-200">NPM & Div. Yield:</strong> NPM adalah persentase laba bersih dari pendapatan. Dividend yield adalah pembagian dividen setahun dibagi harga saham.</div>
                <div><strong class="text-slate-200">Market Cap & Likuiditas 20H:</strong> Nilai pasar perusahaan (harga close IDX × saham beredar) dan rata-rata nilai transaksi harian selama 20 hari bursa terakhir.</div>
            </div>
        </x-ui.card>

        @if(! $schema_status['has_sc1_columns'])
            <x-ui.card tone="warn" padding="p-3">
                <p class="text-xs text-amber-300 flex items-center gap-2">
                    <x-heroicon-o-exclamation-triangle class="w-4 h-4 shrink-0" />
                    <span>Sebagian kolom fundamental tambahan ({{ implode(', ', $schema_status['missing_columns']) }}) belum aktif di database ini dan ditampilkan sebagai kosong.</span>
                </p>
            </x-ui.card>
        @endif

        {{-- Preset Cepat --}}
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-xs text-slate-400 font-medium mr-1 flex items-center gap-1">
                <x-heroicon-o-adjustments-horizontal class="w-4 h-4" /> Preset filter:
            </span>
            <a href="{{ route('screener.index') }}"
               class="px-3 py-1.5 rounded-lg text-xs font-medium border transition {{ $active_preset === null && ! $hasAnyFilter ? 'bg-sky-500/20 text-sky-300 border-sky-500/40' : 'bg-slate-900/70 text-slate-300 border-ui-border hover:border-slate-600' }}">
                Semua saham
            </a>
            @foreach($presets as $key => $preset)
                <a href="{{ route('screener.index', ['preset' => $key]) }}"
                   title="{{ $preset['description'] }}"
                   class="px-3 py-1.5 rounded-lg text-xs font-medium border transition {{ $active_preset === $key ? 'bg-sky-500/20 text-sky-300 border-sky-500/40' : 'bg-slate-900/70 text-slate-300 border-ui-border hover:border-slate-600' }}">
                    <span>{{ $preset['label'] }}</span>
                    <span class="text-[11px] text-slate-400 ml-1 hidden sm:inline">({{ $preset['description'] }})</span>
                </a>
            @endforeach
        </div>

        {{-- Form Filter --}}
        <form method="GET" action="{{ route('screener.index') }}" class="glass-card rounded-2xl border border-ui-border p-4 space-y-4">
            <input type="hidden" name="sort" value="{{ $sort }}">
            <input type="hidden" name="dir" value="{{ $dir }}">

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <label class="text-xs text-slate-400 space-y-1">
                    <span>Cari kode / nama emiten</span>
                    <input type="text" name="q" value="{{ $filters['q'] }}" placeholder="Mis. BBCA, Astra..."
                           class="w-full text-xs bg-slate-900/90 border border-ui-border rounded-lg px-2.5 py-1.5 text-slate-200 placeholder-slate-500 focus:outline-none focus:border-sky-500">
                </label>

                <label class="text-xs text-slate-400 space-y-1">
                    <span>Sektor</span>
                    <select name="sector" class="w-full text-xs bg-slate-900/90 border border-ui-border rounded-lg px-2.5 py-1.5 text-slate-200 focus:outline-none focus:border-sky-500">
                        <option value="">Semua sektor</option>
                        @foreach($sectors as $sec)
                            <option value="{{ $sec }}" @selected($filters['sector'] === $sec)>{{ $sec }}</option>
                        @endforeach
                    </select>
                </label>

                <div class="text-xs text-slate-400 space-y-1">
                    <span>Market Cap (Rp Miliar)</span>
                    <div class="grid grid-cols-2 gap-1.5">
                        <input type="number" step="any" name="mcap_min" value="{{ $filters['mcap_min'] }}" placeholder="Min (M)" class="{{ $inputClass }}">
                        <input type="number" step="any" name="mcap_max" value="{{ $filters['mcap_max'] }}" placeholder="Maks (M)" class="{{ $inputClass }}">
                    </div>
                </div>

                <div class="text-xs text-slate-400 space-y-1">
                    <span>Likuiditas rata-rata 20H (Rp Miliar)</span>
                    <div class="grid grid-cols-2 gap-1.5">
                        <input type="number" step="any" name="liq_min" value="{{ $filters['liq_min'] }}" placeholder="Min (M)" class="{{ $inputClass }}">
                        <input type="number" step="any" name="liq_max" value="{{ $filters['liq_max'] }}" placeholder="Maks (M)" class="{{ $inputClass }}">
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3">
                @foreach([
                    ['PER (x)', 'per_min', 'per_max'],
                    ['PBV (x)', 'pbv_min', 'pbv_max'],
                    ['ROE (%)', 'roe_min', 'roe_max'],
                    ['ROA (%)', 'roa_min', 'roa_max'],
                    ['DER (x)', 'der_min', 'der_max'],
                    ['NPM (%)', 'npm_min', 'npm_max'],
                    ['Div. Yield (%)', 'dy_min', 'dy_max'],
                ] as [$label, $minKey, $maxKey])
                    <div class="text-xs text-slate-400 space-y-1">
                        <span>{{ $label }}</span>
                        <div class="grid grid-cols-2 gap-1">
                            <input type="number" step="any" name="{{ $minKey }}" value="{{ $filters[$minKey] }}" placeholder="Min" class="{{ $inputClass }}">
                            <input type="number" step="any" name="{{ $maxKey }}" value="{{ $filters[$maxKey] }}" placeholder="Maks" class="{{ $inputClass }}">
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-ui-border/60">
                <div class="text-xs text-slate-400 flex flex-wrap items-center gap-x-4 gap-y-1">
                    <span>
                        Menampilkan <strong class="text-slate-100 font-mono tabular-nums">{{ IndonesianNumber::format($paginator->total(), 0) }}</strong>
                        dari <strong class="text-slate-200 font-mono tabular-nums">{{ IndonesianNumber::format($total_stocks, 0) }}</strong> saham
                    </span>
                    @if($excluded_null_count > 0)
                        <span class="text-amber-300 flex items-center gap-1" data-screener-excluded-null>
                            <x-heroicon-o-eye-slash class="w-3.5 h-3.5 shrink-0" />
                            <span>
                                <strong>{{ IndonesianNumber::format($excluded_null_count, 0) }}</strong> saham tidak lolos karena data kosong
                                @if($excluded_by_metric !== [])
                                    ({{ collect($excluded_by_metric)->map(fn ($cnt, $lbl) => "{$lbl}: {$cnt}")->implode(', ') }})
                                @endif
                            </span>
                        </span>
                    @endif
                </div>

                <div class="flex items-center gap-2">
                    @if($hasAnyFilter)
                        <a href="{{ route('screener.index') }}" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-ui-border bg-slate-900 text-slate-300 hover:text-white text-xs">
                            <x-heroicon-o-x-mark class="w-3.5 h-3.5" /> Reset
                        </a>
                    @endif
                    <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-xs transition">
                        <x-heroicon-o-funnel class="w-3.5 h-3.5" /> Terapkan Filter
                    </button>
                </div>
            </div>
        </form>

        {{-- Tabel Hasil --}}
        @if($paginator->count() === 0)
            <x-ui.empty-state
                :card="true"
                title="Tidak ada saham yang memenuhi filter ini"
                description="Longgarkan batas angka filter atau reset filter. Ingat bahwa saham yang datanya kosong (NULL) otomatis tidak diloloskan pada filter angka terkait."
            >
                <x-slot:icon>
                    <x-heroicon-o-magnifying-glass class="w-8 h-8" />
                </x-slot:icon>
            </x-ui.empty-state>
        @else
            <x-ui.table :dense="true">
                <x-slot:head>
                    <tr>
                        @php
                            $columns = [
                                ['code', 'Kode / Emiten', false],
                                ['sector', 'Sektor', false],
                                ['close', 'Close IDX', true],
                                ['pct_change', '% Hari', true],
                                ['market_cap', 'Market Cap', true],
                                ['avg_value_20d', 'Nilai 20H', true],
                                ['per', 'PER', true],
                                ['pbv', 'PBV', true],
                                ['roe', 'ROE', true],
                                ['roa', 'ROA', true],
                                ['der', 'DER', true],
                                ['npm', 'NPM', true],
                                ['dividend_yield', 'Div. Yield', true],
                                ['report', 'Lap. Keu', false],
                            ];
                        @endphp
                        @foreach($columns as [$colKey, $colLabel, $isNum])
                            <th @if($isNum) data-numeric @endif @if($tip = \App\Support\Glossary::text($colKey === 'avg_value_20d' ? 'likuiditas' : $colKey)) title="{{ $tip }}" class="cursor-help" @endif>
                                @if(! in_array($colKey, ['sector', 'report'], true))
                                    <a href="{{ $sortUrl($colKey) }}" class="inline-flex items-center gap-1 hover:text-slate-100 {{ $sort === $colKey ? 'text-sky-400' : '' }}">
                                        <span>{{ $colLabel }}</span>
                                        @if($sort === $colKey)
                                            @if($dir === 'asc')
                                                <x-heroicon-o-chevron-up class="w-3 h-3" />
                                            @else
                                                <x-heroicon-o-chevron-down class="w-3 h-3" />
                                            @endif
                                        @endif
                                    </a>
                                @else
                                    <span>{{ $colLabel }}</span>
                                @endif
                            </th>
                        @endforeach
                    </tr>
                </x-slot:head>

                @foreach($paginator as $row)
                    <tr class="hover:bg-ui-hover/40 transition">
                        <td>
                            <div class="flex items-center gap-1.5">
                                <a href="{{ route('stocks.show', $row->code) }}" class="font-bold text-slate-100 hover:text-sky-400 font-mono">
                                    {{ $row->code }}
                                </a>
                                @if(! empty($row->financial_currency) && $row->financial_currency !== 'IDR')
                                    <span class="text-[10px] px-1.5 py-0.2 rounded bg-slate-800 text-amber-300 border border-amber-500/30 font-mono"
                                          title="Laporan keuangan dalam {{ $row->financial_currency }}; nilai buku dikonversi dengan kurs spot Yahoo">
                                        {{ $row->financial_currency }}
                                    </span>
                                @endif
                            </div>
                            <div class="text-[11px] text-slate-400 truncate max-w-[190px]" title="{{ $row->company_name }}">
                                {{ $row->company_name }}
                            </div>
                        </td>
                        <td class="text-slate-300 text-[11px]">
                            {{ $row->sector ?: '—' }}
                        </td>
                        <td data-numeric class="text-slate-100 font-medium">
                            {{ $fmtPrice($row->idx_close) }}
                        </td>
                        <td data-numeric>
                            <x-ui.price-change :value="$row->idx_pct_change" :decimals="2" suffix="%" />
                        </td>
                        <td data-numeric class="text-slate-200">
                            {{ $fmtMcap($row->market_cap) }}
                        </td>
                        <td data-numeric class="text-slate-300">
                            {{ $fmtMcap($row->avg_value_20d) }}
                        </td>
                        <td data-numeric>{{ $row->per !== null ? $fmtNum($row->per, 2).'x' : '—' }}</td>
                        <td data-numeric>{{ $row->pbv !== null ? $fmtNum($row->pbv, 2).'x' : '—' }}</td>
                        <td data-numeric class="{{ $row->roe !== null && $row->roe < 0 ? 'text-ui-down' : '' }}">
                            {{ $row->roe !== null ? $fmtNum($row->roe, 1).'%' : '—' }}
                        </td>
                        <td data-numeric class="{{ $row->roa !== null && $row->roa < 0 ? 'text-ui-down' : '' }}">
                            {{ $row->roa !== null ? $fmtNum($row->roa, 1).'%' : '—' }}
                        </td>
                        <td data-numeric>{{ $row->der !== null ? $fmtNum($row->der, 2).'x' : '—' }}</td>
                        <td data-numeric class="{{ $row->npm !== null && $row->npm < 0 ? 'text-ui-down' : '' }}">
                            {{ $row->npm !== null ? $fmtNum($row->npm, 1).'%' : '—' }}
                        </td>
                        <td data-numeric>{{ $row->dividend_yield !== null ? $fmtNum($row->dividend_yield, 2).'%' : '—' }}</td>
                        <td class="text-[11px] text-slate-400 font-mono">
                            {{ $row->financial_report_date ? Carbon::parse($row->financial_report_date)->format('M Y') : '—' }}
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>

            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-1">
                <p class="text-xs text-slate-400">
                    Baris {{ IndonesianNumber::format($paginator->firstItem() ?? 0, 0) }}–{{ IndonesianNumber::format($paginator->lastItem() ?? 0, 0) }}
                    dari {{ IndonesianNumber::format($paginator->total(), 0) }} saham
                </p>
                <div>
                    {{ $paginator->links('components.pagination-dark') }}
                </div>
            </div>
        @endif
    </div>
</x-app-layout>
