<x-app-layout>
    <div class="flex flex-col gap-4">
        <x-ui.page-explainer :sources="['news']">
            <p>Kumpulan berita saham dari beberapa portal. Setiap berita diberi label <x-ui.term k="sentimen">positif, netral, atau negatif</x-ui.term> oleh model, dan labelnya bisa salah.</p>
            <p>Uji efek berita (halaman Efek Berita) belum menemukan berita yang terbukti menggerakkan harga cukup besar untuk ditradingkan.</p>
        </x-ui.page-explainer>

        <x-panel padding="p-6">
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                <div>
                    <p class="text-xs uppercase text-slate-400">Berita Pasar</p>
                    <h1 class="text-2xl font-bold">
                        Feed Terkini
                        <span class="ml-2 text-sm font-normal text-slate-400">
                            {{ $articles->total() }} artikel
                        </span>
                    </h1>
                    <p class="text-sm text-slate-400">Filter emiten, sentimen, tanggal, sumber, metode, kualitas, dan urutkan berdasarkan kualitas atau tanggal berita.</p>
                    @php
                        $currentSort = $filters['sort'] ?? 'date_desc';
                        $isLatestSort = in_array($currentSort, ['date_desc', 'recent'], true);
                    @endphp
                    <div class="flex gap-2 mt-3">
                        <a href="{{ request()->fullUrlWithQuery(['sort' => 'date_desc']) }}"
                           class="px-3 py-1.5 rounded-full text-xs font-semibold transition inline-flex items-center gap-1 {{ $isLatestSort ? 'bg-sky-500 text-slate-900' : 'bg-slate-800 border border-slate-700 text-slate-300 hover:bg-slate-700' }}">
                            <x-heroicon-o-clock class="w-3.5 h-3.5" /> Berita Terbaru
                        </a>
                        <a href="{{ request()->fullUrlWithQuery(['sort' => 'quality']) }}"
                           class="px-3 py-1.5 rounded-full text-xs font-semibold transition inline-flex items-center gap-1 {{ $currentSort === 'quality' ? 'bg-sky-500 text-slate-900' : 'bg-slate-800 border border-slate-700 text-slate-300 hover:bg-slate-700' }}">
                            <x-heroicon-o-star class="w-3.5 h-3.5" /> Kualitas Tertinggi
                        </a>
                    </div>
                </div>
                <form method="GET" class="w-full">
                    <div class="space-y-3 w-full">
                        {{-- Fase CP: emiten dipilih lewat chip di bawah (bukan select di sini) -- dikirim
                             sebagai hidden input supaya tetap ikut ter-submit kalau user pencet
                             "Terapkan" setelah ganti filter lain. --}}
                        <input type="hidden" name="code" value="{{ $activeCode }}">
                        <div class="flex flex-wrap gap-2 items-center">
                            <select name="sentiment" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-slate-200">
                                <option value="">Semua Sentimen</option>
                                <option value="positive" @selected(($filters['sentiment'] ?? '') === 'positive')>▲ Positif</option>
                                <option value="neutral" @selected(($filters['sentiment'] ?? '') === 'neutral')>◆ Netral</option>
                                <option value="negative" @selected(($filters['sentiment'] ?? '') === 'negative')>▼ Negatif</option>
                                <option value="unavailable" @selected(($filters['sentiment'] ?? '') === 'unavailable')>• Unavailable</option>
                            </select>

                            <select name="quality" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-slate-200">
                                <option value="">Semua Kualitas</option>
                                <option value="high" @selected(($filters['quality'] ?? '') === 'high')>★ High</option>
                                <option value="medium" @selected(($filters['quality'] ?? '') === 'medium')>◈ Medium</option>
                                <option value="low" @selected(($filters['quality'] ?? '') === 'low')>◇ Low</option>
                            </select>

                            <select name="sort" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-slate-200">
                                <option value="quality" @selected(($filters['sort'] ?? 'quality') === 'quality')>Sort: Kualitas</option>
                                <option value="date_desc" @selected(in_array(($filters['sort'] ?? ''), ['date_desc', 'recent'], true))>Sort: Tanggal Terbaru</option>
                                <option value="date_asc" @selected(($filters['sort'] ?? '') === 'date_asc')>Sort: Tanggal Terlama</option>
                                <option value="sentiment" @selected(($filters['sort'] ?? '') === 'sentiment')>Sort: Sentimen</option>
                            </select>

                            <button type="submit"
                                    class="px-4 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-900 font-semibold text-sm transition">
                                Terapkan
                            </button>

                            <button type="button"
                                    onclick="document.getElementById('advFilters').classList.toggle('hidden')"
                                    class="px-3 py-2 rounded-lg border border-slate-700 bg-slate-800 hover:bg-slate-700 text-slate-400 text-sm transition">
                                Filter lanjutan ▾
                            </button>
                        </div>

                        <div id="advFilters" class="hidden flex flex-wrap gap-2 items-center pt-1 border-t border-slate-800">
                            <select name="source" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-slate-200">
                                <option value="">Semua Sumber</option>
                                @foreach($sources as $source)
                                    <option value="{{ $source->id }}" @selected(($filters['source'] ?? '') == $source->id)>{{ $source->name }}</option>
                                @endforeach
                            </select>

                            <select name="method" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-slate-200">
                                <option value="">Metode Sentimen</option>
                                <option value="python" @selected(($filters['method'] ?? '') === 'python')>Python NLP</option>
                                <option value="python_unavailable" @selected(($filters['method'] ?? '') === 'python_unavailable')>Python Unavailable</option>
                                <option value="rule_based" @selected(($filters['method'] ?? '') === 'rule_based')>Rule-based</option>
                                <option value="hybrid_fallback" @selected(($filters['method'] ?? '') === 'hybrid_fallback')>Hybrid</option>
                            </select>

                            <select name="relevance" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-slate-200">
                                <option value="">Relevansi</option>
                                <option value="high" @selected(($filters['relevance'] ?? '') === 'high')>High</option>
                                <option value="medium" @selected(($filters['relevance'] ?? '') === 'medium')>Medium</option>
                            </select>

                            <input type="date" name="date" value="{{ $filters['date'] ?? '' }}"
                                   class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-slate-200">

                            <div class="relative min-w-[200px]">
                                <x-heroicon-o-magnifying-glass class="w-4 h-4 text-slate-500 absolute left-2.5 top-1/2 -translate-y-1/2" />
                                <input type="text" name="q" value="{{ $filters['q'] ?? '' }}"
                                       placeholder="Cari judul..."
                                       class="bg-slate-800 border border-slate-700 rounded-lg pl-8 pr-3 py-2 text-sm text-slate-200 w-full">
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </x-panel>

        {{-- ── CHIP FILTER EMITEN (Fase CP) ── --}}
        {{-- Ganti dropdown "Semua Emiten" -- link langsung navigasi (bukan submit form terpisah),
             preserve query lain via fullUrlWithQuery, pola sama dgn toggle sort di atas. --}}
        <div class="flex gap-2 overflow-x-auto pb-1 -mx-1 px-1">
            <a href="{{ request()->fullUrlWithQuery(['code' => null]) }}"
               class="shrink-0 px-3.5 py-1.5 rounded-full text-xs font-semibold transition whitespace-nowrap
                      {{ ! $activeCode ? 'bg-sky-500 text-slate-900' : 'bg-slate-800 border border-slate-700 text-slate-300 hover:bg-slate-700' }}">
                Semua
            </a>
            @foreach($stocks as $stock)
                <a href="{{ request()->fullUrlWithQuery(['code' => $stock->code]) }}"
                   class="shrink-0 px-3.5 py-1.5 rounded-full text-xs font-medium transition whitespace-nowrap
                          {{ $activeCode === $stock->code ? 'bg-sky-500 text-slate-900' : 'bg-slate-800 border border-slate-700 text-slate-300 hover:bg-slate-700' }}">
                    {{ $stock->code }}
                </a>
            @endforeach
        </div>

        {{-- ── GRID KARTU BERITA (Fase CP) ── --}}
        {{-- Gambar 16:9 di atas + badge sentimen/ticker melayang, ganti list flat lama.
             26% artikel punya image_url asli -- sisanya placeholder gradient + inisial ticker
             (bukan ikon kecil ala list lama) supaya tetap enak dilihat, bukan terasa "rusak". --}}
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            @forelse($articles as $article)
                @php
                    $displaySentiment = ($article->sentiment_method ?? null) === 'python_unavailable'
                        ? 'unavailable'
                        : ($article->sentiment_label ?? 'neutral');
                    $cardTicker = $article->stock?->code ?? 'GEN';
                @endphp
                <div class="rounded-xl overflow-hidden bg-slate-900/50 border border-slate-800 hover:border-slate-600 transition flex flex-col">
                    <div class="relative h-36 shrink-0 bg-slate-800">
                        @if($article->image_url)
                            <img src="{{ $article->image_url }}" alt="" loading="lazy"
                                 class="w-full h-full object-cover"
                                 onerror="this.style.display='none'; this.nextElementSibling.classList.remove('hidden');">
                            <div class="hidden absolute inset-0 items-center justify-center bg-gradient-to-br from-slate-800 to-slate-900">
                                <span class="text-2xl font-extrabold text-slate-700 tracking-wide">{{ $cardTicker }}</span>
                            </div>
                        @else
                            <div class="absolute inset-0 flex items-center justify-center bg-gradient-to-br from-slate-800 to-slate-900">
                                <span class="text-2xl font-extrabold text-slate-700 tracking-wide">{{ $cardTicker }}</span>
                            </div>
                        @endif
                        <span class="absolute top-2 left-2 px-1.5 py-0.5 rounded bg-slate-950/80 backdrop-blur-sm text-slate-100 text-[10px] font-bold">
                            {{ $cardTicker }}
                        </span>
                        <x-sentiment-badge :label="$displaySentiment" class="absolute top-2 right-2 backdrop-blur-sm shadow-sm" />
                    </div>

                    <div class="p-3 flex flex-col flex-1">
                        <h3 class="text-[13px] font-semibold leading-snug text-slate-100 line-clamp-2 min-h-[2.4em]">
                            {{ $article->title }}
                        </h3>
                        <div class="flex items-center justify-between mt-2">
                            <p class="text-[10px] text-slate-500 truncate pr-2">
                                {{ $article->source?->name ?? 'Sumber' }} • {{ $article->published_at?->format('d M') }}
                            </p>
                            <span class="shrink-0 text-[9px] px-1.5 py-0.5 rounded-full border border-slate-700 bg-slate-800/70 text-slate-400">
                                {{ $article->quality_band ? ucfirst($article->quality_band) : '?' }}
                            </span>
                        </div>

                        <details class="mt-2 group">
                            <summary class="text-[10px] text-slate-600 cursor-pointer select-none hover:text-slate-400 list-none flex items-center gap-1">
                                <span class="group-open:rotate-90 transition-transform">▸</span> Detail teknis
                            </summary>
                            <div class="flex flex-wrap items-center gap-1.5 mt-2 text-[10px] text-slate-400">
                                @if($article->ml_sentiment_label && $article->rule_sentiment_label)
                                    <span class="px-1.5 py-0.5 rounded bg-purple-500/10 border border-purple-500/20 text-purple-300">
                                        ML: {{ ucfirst($article->ml_sentiment_label) }} ({{ round(($article->ml_confidence ?? 0) * 100) }}%)
                                    </span>
                                    <span class="px-1.5 py-0.5 rounded bg-slate-800 border border-slate-700 text-slate-400">
                                        Rule: {{ ucfirst($article->rule_sentiment_label) }}
                                    </span>
                                    @if($article->ml_rule_agree === false)
                                        <span class="px-1.5 py-0.5 rounded bg-amber-500/10 border border-amber-500/20 text-amber-400 inline-flex items-center gap-0.5">
                                            <x-heroicon-o-bolt class="w-3 h-3" /> Berbeda
                                        </span>
                                    @endif
                                @endif
                                <span class="px-1.5 py-0.5 rounded-full border border-slate-700 bg-slate-800/50">
                                    Skor: {{ ($article->sentiment_method ?? null) === 'python_unavailable' ? 'unavailable' : ($article->sentiment_score ?? '-') }}
                                </span>
                                <span class="px-1.5 py-0.5 rounded-full border border-slate-700 bg-slate-800/50">{{ $article->sentiment_method ?? 'python_unavailable' }}</span>
                                <span class="px-1.5 py-0.5 rounded-full border border-emerald-700/60 bg-emerald-900/30 text-emerald-100">Relevansi: {{ $article->relevance_band ?? '-' }}</span>
                                <span class="px-1.5 py-0.5 rounded-full border border-indigo-700/60 bg-indigo-900/30 text-indigo-100">Q: {{ $article->final_quality_score ?? '-' }}</span>
                            </div>
                        </details>

                        <a href="{{ $article->source_url }}" target="_blank"
                           class="mt-auto pt-3 inline-flex items-center gap-1 text-[11px] font-medium text-sky-400 hover:text-sky-300">
                            Baca selengkapnya →
                        </a>
                    </div>
                </div>
            @empty
                <x-panel padding="p-6" class="col-span-full">
                    <p class="text-sm text-slate-400">Tidak ada berita dengan filter ini. Coba ubah emiten, tanggal, atau metode sentimen.</p>
                </x-panel>
            @endforelse
        </div>

        <div class="mt-6">
            <div class="flex flex-col items-center gap-3">
                <div class="text-xs text-slate-500">
                    Showing {{ $articles->firstItem() ?? 0 }} to {{ $articles->lastItem() ?? 0 }} of {{ $articles->total() }} results
                </div>
                <div class="bg-slate-900/80 border border-slate-800 rounded-xl shadow-lg shadow-slate-900/40 px-3 py-2">
                    {{ $articles->appends(request()->query())->onEachSide(1)->links('components.pagination-dark') }}
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
