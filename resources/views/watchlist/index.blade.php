<x-app-layout>
    <div class="mb-4">
        <x-ui.page-explainer :sources="['yahoo_daily', 'news']">
            <p>Daftar saham pilihanmu sendiri untuk dipantau. Menambah saham ke sini tidak mengubah perhitungan apa pun.</p>
            <p>Dashboard akan memberi tanda bila saham di sini mendapat banyak berita negatif dalam 24 jam.</p>
        </x-ui.page-explainer>

    </div>
    <x-panel padding="p-6">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3 mb-4">
            <div>
                <p class="text-xs uppercase text-slate-400">Watchlist</p>
                <h1 class="text-2xl font-bold">Pantau Saham Favorit</h1>
                <p class="text-sm text-slate-400">Tambah atau hapus saham dari watchlist pribadi Anda.</p>
            </div>
            <div class="flex flex-col gap-2">
                <form method="GET" class="flex items-center gap-2">
                    <input type="text" name="q" value="{{ $search }}" placeholder="Cari watchlist..." class="bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                    <button class="px-3 py-2 rounded-lg bg-slate-800 border border-slate-700 text-sm">Cari</button>
                </form>
                <form method="POST" action="{{ route('watchlist.store') }}" class="flex items-center gap-3">
                    @csrf
                    <select name="stock_id" class="bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm">
                        @foreach($stocks as $stock)
                            <option value="{{ $stock->id }}">{{ $stock->code }} - {{ $stock->company_name }}</option>
                        @endforeach
                    </select>
                    <button class="px-4 py-2 rounded-lg bg-sky-500 text-slate-900 font-semibold">Tambah</button>
                </form>
            </div>
        </div>

        @if (session('status'))
            <div class="mb-4 text-sm text-green-400">{{ session('status') }}</div>
        @endif

        @if($items->isEmpty())
            <p class="text-sm text-slate-400">Watchlist kosong. Tambahkan saham untuk mulai memantau.</p>
        @else
        @php
            $latestDate = $metrics->pluck('date')->filter()->max();
            $unfinished = $latestDate && $latestDate->isToday() && now('Asia/Jakarta')->format('Hi') < '1615';
        @endphp
        <div x-data="watchlistSort()" x-init="restore()">
            <x-ui.table>
                <x-slot:head>
                    <tr>
                        @foreach(['code' => 'Saham', 'close' => 'Harga', 'change' => 'Hari ini', 'ratio' => 'Volume rel.', 'value' => 'Nilai transaksi', 'news' => 'Berita 3 hari'] as $key => $label)
                            <th class="{{ in_array($key, ['code', 'news'], true) ? 'text-left' : 'text-right' }}" :aria-sort="key === '{{ $key }}' ? (dir > 0 ? 'ascending' : 'descending') : 'none'">
                                <button type="button" class="inline-flex items-center gap-1 uppercase hover:text-slate-200" @click="sort('{{ $key }}')">
                                    {{ $label }}
                                    <x-heroicon-o-chevron-up-down class="h-3 w-3" />
                                </button>
                            </th>
                        @endforeach
                        <th class="text-left">20 hari</th>
                        <th class="text-left">Model</th>
                        <th></th>
                    </tr>
                </x-slot:head>
                @foreach($items as $item)
                    @php
                        $stock = $item['stock'];
                        $m = $metrics[$stock->id];
                        $spark = $m['spark'];
                        $low = $spark ? min($spark) : 0;
                        $range = $spark ? max($spark) - $low : 0;
                        $points = collect($spark)->map(fn ($v, $i) => round($i * (80 / max(1, count($spark) - 1)), 1).','.round($range > 0 ? 22 - (($v - $low) / $range) * 20 : 12, 1))->implode(' ');
                        $up = count($spark) > 1 && end($spark) >= $spark[0];
                        $newsScore = $m['positive'] - $m['negative'];
                    @endphp
                    <tr data-row data-code="{{ $stock->code }}" data-close="{{ $m['close'] }}" data-change="{{ $m['change_pct'] }}"
                        data-ratio="{{ $m['volume_ratio'] }}" data-value="{{ $m['value'] }}" data-news="{{ $newsScore }}">
                        <td>
                            <a href="{{ route('stocks.show', $stock->code) }}" class="font-bold text-slate-100 hover:text-sky-300">{{ $stock->code }}</a>
                            <span class="block text-[11px] text-slate-500">{{ \Illuminate\Support\Str::limit($stock->company_name, 28) }}</span>
                        </td>
                        <td data-numeric>{{ $m['close'] === null ? '—' : number_format($m['close'], 0, ',', '.') }}</td>
                        <td data-numeric><x-ui.price-change :value="$m['change_pct']" /></td>
                        <td data-numeric>{{ $m['volume_ratio'] === null ? '—' : number_format($m['volume_ratio'], 2, ',', '.').'×' }}</td>
                        <td data-numeric>{{ \App\Support\IndonesianNumber::rupiahShort($m['value']) }}</td>
                        <td>
                            <span class="text-green-400">{{ $m['positive'] }} positif</span> ·
                            <span class="text-rose-400">{{ $m['negative'] }} negatif</span>
                            @if($item['negative_alert'])
                                <span class="block text-[11px] text-rose-300">Lonjakan berita negatif ({{ $item['negative_alert_count'] }}) dalam 24 jam.</span>
                            @endif
                        </td>
                        <td>
                            @if(count($spark) > 1)
                                <svg viewBox="0 0 80 24" class="h-6 w-20" role="img" aria-label="Pergerakan 20 hari {{ $stock->code }}: {{ $up ? 'naik' : 'turun' }}">
                                    <polyline fill="none" stroke="currentColor" stroke-width="1.5" class="{{ $up ? 'text-green-400' : 'text-rose-400' }}" points="{{ $points }}" />
                                </svg>
                            @else
                                —
                            @endif
                        </td>
                        <td class="text-slate-400">{{ \App\Support\PredictionDisplay::statusLabel($item['decision']['status'] ?? null) }}</td>
                        <td>
                            <form method="POST" action="{{ route('watchlist.destroy', $stock) }}">
                                @csrf
                                @method('DELETE')
                                <button class="text-slate-500 hover:text-rose-300" aria-label="Hapus {{ $stock->code }} dari watchlist" title="Hapus dari watchlist">
                                    <x-heroicon-o-trash class="h-4 w-4" />
                                </button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        </div>
        <p class="mt-2 text-[11px] text-slate-500">
            Data harian{{ $latestDate ? ' s/d '.$latestDate->format('d/m/Y') : '' }}{{ $unfinished ? ' (hari ini, belum final)' : '' }}.
            Nilai transaksi = harga tutup × volume. Label model hanya hasil riset, bukan saran beli.
        </p>
        <script>
            function watchlistSort() {
                return {
                    key: 'code',
                    dir: 1,
                    restore() {
                        try {
                            const saved = JSON.parse(localStorage.getItem('keysignal_watchlist_sort'));
                            if (saved && saved.key) { this.key = saved.key; this.dir = saved.dir; this.apply(); }
                        } catch (e) { /* urutan default dipakai */ }
                    },
                    sort(key) {
                        this.dir = this.key === key ? -this.dir : (key === 'code' ? 1 : -1);
                        this.key = key;
                        localStorage.setItem('keysignal_watchlist_sort', JSON.stringify({ key: this.key, dir: this.dir }));
                        this.apply();
                    },
                    apply() {
                        const body = this.$root.querySelector('tbody');
                        const value = (row) => row.dataset[this.key];
                        [...body.querySelectorAll('tr[data-row]')].sort((a, b) => {
                            const x = value(a), y = value(b);
                            if (x === '' || y === '') return (x === '') - (y === ''); // kosong selalu di bawah
                            const diff = this.key === 'code' ? x.localeCompare(y) : Number(x) - Number(y);
                            return diff * this.dir || a.dataset.code.localeCompare(b.dataset.code);
                        }).forEach((row) => body.appendChild(row));
                    },
                };
            }
        </script>
        @endif

        <div class="mt-4">
            @include('watchlist.partials.technical-ranking', ['technicalRanking' => $technicalRanking ?? []])
        </div>
    </x-panel>
</x-app-layout>
