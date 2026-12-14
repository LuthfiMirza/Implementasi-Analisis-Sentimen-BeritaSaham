<x-app-layout>
    @php
        $pricePoints = $price_series->map(fn ($p) => [
            'date' => $p->price_date?->format('d M'),
            'close' => $p->close,
        ]);

        $sentimentBreakdown = [
            ['key' => 'positive', 'label' => 'Positif', 'count' => $sentiment_summary['positive'], 'pct' => (float) $sentiment_summary['positive_pct'], 'color' => '#22c55e'],
            ['key' => 'neutral', 'label' => 'Netral', 'count' => $sentiment_summary['neutral'], 'pct' => (float) $sentiment_summary['neutral_pct'], 'color' => '#f59e0b'],
            ['key' => 'negative', 'label' => 'Negatif', 'count' => $sentiment_summary['negative'], 'pct' => (float) $sentiment_summary['negative_pct'], 'color' => '#ef4444'],
        ];

        $totalAnalyzed = collect($sentimentBreakdown)->sum('count');
        $circumference = 2 * pi() * 36;
        $offset = 0;
        $donutSegments = collect($sentimentBreakdown)->map(function ($item) use (&$offset, $circumference) {
            $length = $item['pct'] <= 0 ? 0 : ($item['pct'] / 100) * $circumference;
            $segment = $item + [
                'length' => $length,
                'offset' => $offset,
            ];
            $offset += $length;

            return $segment;
        });
    @endphp

    <div x-data="dashboardPage()" class="dashboard-page space-y-4">
        @if(($watchlist_alerts ?? collect())->isNotEmpty())
            <div class="dashboard-alert px-4 py-3 text-sm">
                <div class="font-semibold mb-1">Alert Watchlist</div>
                <div class="space-y-1">
                    @foreach($watchlist_alerts as $alert)
                        <div>• {{ $alert['stock']->code }}: {{ $alert['negative_alert_count'] }} berita negatif dalam 24 jam terakhir.</div>
                    @endforeach
                </div>
            </div>
        @endif

        <x-ui.page-explainer :sources="['yahoo_delayed', 'yahoo_daily', 'news']">
            <p>Ringkasan satu saham: kondisi pasar dari IHSG, harga terakhir, grafik harga, dan suasana berita.</p>
            <p>Harga selama jam bursa diambil dari Yahoo dan tertunda sekitar 15 menit. Status pasar dan label berita adalah gambaran, <strong>bukan saran beli atau jual</strong>.</p>
        </x-ui.page-explainer>

        {{-- Status pasar: dihitung otomatis dari penutupan IHSG (MarketStatusService), bukan teks tetap --}}
        @php
            $ms = $marketStatus ?? ['available' => false, 'severity' => 'amber', 'status' => 'DATA BELUM ADA', 'headline' => '', 'description' => ''];
            $msCardTone = match ($ms['severity'] ?? 'amber') {
                'rose' => 'down',
                'emerald' => 'up',
                default => 'warn',
            };
            $msBadgeVariant = match ($ms['severity'] ?? 'amber') {
                'rose' => 'turun',
                'emerald' => 'naik',
                default => 'peringatan',
            };
            $msIconTone = match ($ms['severity'] ?? 'amber') {
                'rose' => 'bg-ui-down/15 text-ui-down border-ui-down/35',
                'emerald' => 'bg-ui-up/15 text-ui-up border-ui-up/35',
                default => 'bg-ui-warn/15 text-ui-warn border-ui-warn/35',
            };
        @endphp
        <x-ui.card :tone="$msCardTone" padding="p-4 sm:p-5" class="flex flex-col md:flex-row md:items-center justify-between gap-4 shadow-xl">
            <div class="flex items-start sm:items-center gap-3.5">
                <div class="w-11 h-11 rounded-xl border {{ $msIconTone }} flex items-center justify-center shrink-0 mt-0.5 sm:mt-0">
                    <x-heroicon-o-chart-bar class="w-6 h-6" />
                </div>
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.badge :variant="$msBadgeVariant" class="px-2.5 tracking-wider uppercase font-bold">
                            STATUS: {{ $ms['status'] }}
                        </x-ui.badge>
                        @if($ms['available'] ?? false)
                            <span class="text-[11px] text-slate-400 font-mono tabular-nums">
                                IHSG {{ number_format($ms['close'], 2, ',', '.') }} (<x-ui.price-change :value="$ms['change_pct']" :decimals="2" />) • MA20 <x-ui.price-change :value="$ms['vs_ma20']" :decimals="2" /> • MA50 <x-ui.price-change :value="$ms['vs_ma50']" :decimals="2" /> • RSI(14) {{ $ms['rsi14'] !== null ? number_format($ms['rsi14'], 1, ',', '.') : '-' }}
                                @if(!empty($ms['breadth']['gainers_pct'])) • {{ number_format($ms['breadth']['gainers_pct'], 1, ',', '.') }}% saham naik @endif
                                @if(isset($ms['breadth']['near_arb_count'])) • {{ $ms['breadth']['near_arb_count'] }} mendekati ARB @endif
                            </span>
                            <span class="text-[10px] text-slate-500">data {{ $ms['tanggal'] }} • {{ $ms['sumber'] }}</span>
                        @endif
                    </div>
                    <h3 class="text-sm sm:text-base font-bold text-white mt-1">{{ $ms['headline'] }}</h3>
                    <p class="text-xs text-slate-400 mt-0.5 max-w-2xl leading-relaxed">{{ $ms['description'] }}</p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <a href="{{ route('market-intelligence.index') }}"
                   class="inline-flex items-center gap-1 px-3 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-300 font-semibold text-xs border border-slate-700 transition">
                    <span>Riset Pasar</span>
                </a>
            </div>
        </x-ui.card>

        @include('dashboard.partials.recorder-status', ['recorderStatus' => $recorderStatus ?? null])

        {{-- Quick Hub Banner: Signal Radar --}}
        <x-ui.card tone="info" padding="p-4" class="flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-ui-info/10 border border-ui-info/30 flex items-center justify-center text-ui-info shrink-0">
                    <x-heroicon-o-signal class="w-6 h-6" />
                </div>
                <div>
                    <div class="flex items-center gap-2">
                        <span class="text-sm font-bold text-slate-100">Signal Radar Live</span>
                        <x-ui.badge variant="info">NEW: TINS Bottom-to-Top</x-ui.badge>
                    </div>
                    <p class="text-xs text-slate-400 mt-0.5">
                        Pantau radar sinyal live: strategi TINS Bottom-to-Top Swing, GABUNGAN Mean-Reversion, dan MOMENTUM dengan harga tertunda ±15 menit.
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route('trades.radar') }}"
                   class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-cyan-500 hover:bg-cyan-400 text-slate-900 font-semibold text-xs transition shadow-sm">
                    <span>Buka Signal Radar</span>
                    <x-heroicon-o-arrow-right class="w-3.5 h-3.5" />
                </a>
            </div>
        </x-ui.card>

        <div class="dashboard-workspace">
            <div class="dashboard-watchlist-shell">
                @include('dashboard.partials.sidebar', ['watchlist' => $watchlist, 'stocks' => $stocks, 'watchlistInsights' => $watchlist_insights ?? collect()])
            </div>

            <div class="dashboard-content-row">
                @php
                    $initialQuote = [
                        'stock_code' => $stock->code,
                        'last' => isset($live_quote['last']) ? (float) $live_quote['last'] : ($latest_price?->close !== null ? (float) $latest_price->close : null),
                        'open' => isset($live_quote['open']) ? (float) $live_quote['open'] : ($latest_price?->open !== null ? (float) $latest_price->open : null),
                        'high' => isset($live_quote['high']) ? (float) $live_quote['high'] : ($latest_price?->high !== null ? (float) $latest_price->high : null),
                        'low' => isset($live_quote['low']) ? (float) $live_quote['low'] : ($latest_price?->low !== null ? (float) $latest_price->low : null),
                        'volume' => isset($live_quote['volume']) ? (int) $live_quote['volume'] : ($latest_price?->volume !== null ? (int) $latest_price->volume : null),
                        'change_percent' => $live_quote['change_percent'] ?? $price_change_pct,
                        'source' => $live_quote['source'] ?? 'snapshot',
                        'is_live' => $live_quote['is_live'] ?? false,
                        'fetched_at' => $live_quote['fetched_at'] ?? ($latest_price?->price_date?->toDateTimeString()),
                    ];
                @endphp

                <div class="dashboard-main-column">
                    <div x-data="priceQuote({{ json_encode($initialQuote) }}, {{ json_encode($price_change_pct) }})" x-init="startPolling('/api/stocks/{{ $stock->code }}/quote')" class="space-y-4">
                        <x-ui.card padding="p-5" class="panel-frame panel-frame-lg space-y-5">
                            <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                                <div>
                                    <div class="section-label">Saham Aktif</div>
                                    <div class="flex items-center gap-3 flex-wrap">
                                        <h1 class="stock-symbol-badge">{{ $stock->code }}</h1>
                                        <span class="stock-company-name">{{ $stock->company_name }}</span>
                                    </div>
                                    <div class="stock-sector">{{ $stock->sector ?? 'Sektor tidak diketahui' }}</div>
                                </div>
                                <div class="text-right space-y-1">
                                    <div class="flex items-center justify-end gap-2 flex-wrap">
                                        <div class="price-display" x-text="formatNumber(quote.last)">{{ $initialQuote['last'] ? number_format($initialQuote['last'], 2) : '-' }}</div>
                                        <span class="status-badge" :class="quote.is_live ? 'status-badge-live' : 'status-badge-closed'">
                                            <span x-text="quote.is_live ? 'Backend Live' : 'Backend Snapshot'"></span>
                                        </span>
                                        <span class="market-state-badge">
                                            <span class="market-status-dot animate-pulse" :class="marketStatus().dot"></span>
                                            <span :class="marketStatus().color" x-text="marketStatus().label">BEI</span>
                                        </span>
                                        @if($chart_mode === 'tradingview')
                                            <x-ui.badge variant="info" class="tracking-wider uppercase">
                                                Live Chart: TradingView
                                            </x-ui.badge>
                                        @endif
                                    </div>
                                    <div class="price-change" :class="changePercent() >= 0 ? 'text-green-400' : 'text-rose-400'" x-text="formatPercent(changePercent())">
                                        {{ $price_change_pct ? number_format($price_change_pct, 2).'%' : '0.00%' }}
                                    </div>
                                    <div class="quote-caption leading-snug">
                                        <span x-text="'Sumber kartu: ' + (quote.source ?? 'backend') + ' • data per ' + (quote.fetched_at ? new Date(quote.fetched_at).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) + ' WIB' : 'sekarang')"></span>
                                    </div>
                                    @if($chart_mode === 'tradingview')
                                        <div class="quote-source-note leading-snug">Harga acuan live: TradingView (chart di bawah).</div>
                                    @endif
                                </div>
                            </div>

                            <div class="ohlcv-grid">
                                <div class="ohlcv-cell">
                                    <p class="ohlcv-label">Open</p>
                                    <p class="ohlcv-value" x-text="quote.open != null ? formatNumber(quote.open) : '—'">{{ $initialQuote['open'] ? number_format($initialQuote['open'], 2) : '—' }}</p>
                                </div>
                                <div class="ohlcv-cell">
                                    <p class="ohlcv-label">High</p>
                                    <p class="ohlcv-value" :class="quote.high != null ? 'text-green-400' : 'text-slate-500'" x-text="quote.high != null ? formatNumber(quote.high) : '—'">{{ $initialQuote['high'] ? number_format($initialQuote['high'], 2) : '—' }}</p>
                                </div>
                                <div class="ohlcv-cell">
                                    <p class="ohlcv-label">Low</p>
                                    <p class="ohlcv-value" :class="quote.low != null ? 'text-rose-400' : 'text-slate-500'" x-text="quote.low != null ? formatNumber(quote.low) : '—'">{{ $initialQuote['low'] ? number_format($initialQuote['low'], 2) : '—' }}</p>
                                </div>
                                <div class="ohlcv-cell">
                                    <p class="ohlcv-label">Volume</p>
                                    <p class="ohlcv-value" x-text="quote.volume != null ? formatVolume(quote.volume) : '—'">{{ $initialQuote['volume'] ? number_format($initialQuote['volume']) : '—' }}</p>
                                </div>
                            </div>
                            <div class="quote-source-note leading-snug">
                                <span x-text="quote.is_live ? 'Kartu: backend live • Chart live: TradingView.' : 'Kartu: snapshot backend terakhir • Acuan live: TradingView (chart di bawah).'"></span>
                            </div>
                        </x-ui.card>

                        <x-ui.card padding="p-5" class="panel-frame panel-frame-lg">
                            <x-ui.section-header kicker="Harga" title="Tren Harga" tag="h3" :bordered="true" class="panel-header-chart">
                                <x-slot:actions>
                                    <div class="chart-toolbar">
                                        <x-timeframe-tabs class="timeframe-tabs" :active="$interval" :code="$stock->code" routeName="dashboard" />
                                        <button type="button"
                                                class="panel-action-button panel-action-button-compact hidden lg:inline-flex"
                                                @click="toggleRightPanel()"
                                                :aria-pressed="rightPanelOpen">
                                            <x-heroicon-o-chevron-left class="h-3.5 w-3.5 transition-transform duration-200" ::class="rightPanelOpen ? '' : 'rotate-180'" />
                                            <span x-text="rightPanelOpen ? 'Sembunyikan Panel' : 'Tampilkan Panel'">Sembunyikan Panel</span>
                                        </button>
                                    </div>
                                </x-slot:actions>
                            </x-ui.section-header>

                            @if($chart_mode === 'internal')
                                <canvas id="priceChart" class="chart-canvas"></canvas>
                            @else
                                @php
                                    $tvInterval = match($interval) {
                                        '1w' => 'W',
                                        '1m', '3m' => 'M',
                                        default => 'D',
                                    };
                                @endphp
                                <div class="chart-frame chart-frame-live">
                                    <iframe src="https://s.tradingview.com/widgetembed/?symbol={{ urlencode($stock->tradingview_symbol ?? (config('dashboard.tradingview_exchange').':'.$stock->code)) }}&interval={{ $tvInterval }}&symboledit=1&saveimage=0&toolbarbg=0a0c10&studies=[]&theme=dark"
                                            class="w-full h-full rounded-[10px]" allowtransparency="true" frameborder="0"></iframe>
                                </div>
                            @endif
                        </x-ui.card>

                        <div class="dashboard-metrics-grid">
                            <x-ui.stat class="metric-panel" label="Sentimen Positif" :value="$sentiment_summary['positive_pct'].'%'" :hint="'Artikel: '.$sentiment_summary['positive']" />
                            <x-ui.stat class="metric-panel" label="Sentimen Netral" :value="$sentiment_summary['neutral_pct'].'%'" :hint="'Artikel: '.$sentiment_summary['neutral']" />
                            <x-ui.stat class="metric-panel" label="Sentimen Negatif" :value="$sentiment_summary['negative_pct'].'%'" :hint="'Artikel: '.$sentiment_summary['negative']" />
                            <x-ui.stat class="metric-panel" label="Sentimen Unavailable" :value="$sentiment_summary['sentiment_unavailable_count']" :hint="'Tidak dihitung ke distribusi'" />
                        </div>

                        <x-ui.card padding="p-5" class="panel-frame panel-frame-lg">
                            <x-ui.section-header kicker="Insight Otomatis" title="Narasi Singkat" tag="h3" :bordered="true">
                                <x-slot:actions>
                                    <a href="{{ route('analytics.index', ['code' => $stock->code]) }}" class="panel-action-link">Lihat analytics</a>
                                </x-slot:actions>
                            </x-ui.section-header>
                            <p class="panel-body-copy">{{ $insight }}</p>
                            <div class="mt-4 grid grid-cols-1 md:grid-cols-2 gap-[14px]">
                                @if($sentiment_summary['top_positive'])
                                    <x-ui.card padding="p-4" class="panel-frame">
                                        <p class="metric-label">Headline Positif</p>
                                        <p class="headline-card-title">{{ Str::limit($sentiment_summary['top_positive']->title, 80) }}</p>
                                    </x-ui.card>
                                @endif
                                @if($sentiment_summary['top_negative'])
                                    <x-ui.card padding="p-4" class="panel-frame">
                                        <p class="metric-label">Headline Negatif</p>
                                        <p class="headline-card-title">{{ Str::limit($sentiment_summary['top_negative']->title, 80) }}</p>
                                    </x-ui.card>
                                @endif
                            </div>
                        </x-ui.card>
                    </div>
                </div>

                <div class="dashboard-right-shell" :class="rightPanelOpen ? 'is-open' : 'is-collapsed'">
                    <div class="dashboard-right-column">
                        <x-ui.card padding="p-5" class="panel-frame dashboard-right-panel-card">
                            <x-ui.section-header kicker="Sentimen" title="Distribusi" tag="h3" :bordered="true" />

                            <div class="sentiment-distribution-layout">
                                <div class="sentiment-donut-block">
                                    <div class="sentiment-donut-wrap">
                                        <svg viewBox="0 0 96 96" class="sentiment-donut-chart" aria-label="Distribusi sentimen">
                                            <circle cx="48" cy="48" r="36" class="sentiment-donut-track"></circle>
                                            @foreach($donutSegments as $segment)
                                                @if($segment['length'] > 0)
                                                    <circle
                                                        cx="48"
                                                        cy="48"
                                                        r="36"
                                                        class="sentiment-donut-segment"
                                                        stroke="{{ $segment['color'] }}"
                                                        stroke-dasharray="{{ number_format($segment['length'], 2, '.', '') }} {{ number_format(max($circumference - $segment['length'], 0), 2, '.', '') }}"
                                                        stroke-dashoffset="-{{ number_format($segment['offset'], 2, '.', '') }}">
                                                    </circle>
                                                @endif
                                            @endforeach
                                        </svg>
                                        <div class="sentiment-donut-center">
                                            <span class="sentiment-donut-total">{{ $totalAnalyzed }}</span>
                                            <span class="sentiment-donut-caption">Berita</span>
                                        </div>
                                    </div>
                                </div>

                                <div class="sentiment-legend">
                                    @foreach($sentimentBreakdown as $item)
                                        <div class="sentiment-legend-item">
                                            <span class="sentiment-dot" style="background-color: {{ $item['color'] }}"></span>
                                            <span class="sentiment-legend-label">{{ $item['label'] }}</span>
                                            <span class="sentiment-legend-value">{{ number_format($item['pct'], 1) }}%</span>
                                        </div>
                                    @endforeach
                                </div>

                                <div class="sentiment-progress-list">
                                    @foreach($sentimentBreakdown as $item)
                                        <div class="sentiment-progress-item">
                                            <div class="sentiment-progress-head">
                                                <span class="sentiment-progress-label">{{ $item['label'] }}</span>
                                                <span class="sentiment-progress-count">{{ $item['count'] }}</span>
                                            </div>
                                            <div class="sentiment-progress-bar">
                                                <div class="sentiment-progress-fill" style="width: {{ $item['pct'] }}%; background-color: {{ $item['color'] }}"></div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>

                                <div class="sentiment-summary-card">
                                    <p class="section-label">Total Berita Dianalisis</p>
                                    <p class="sentiment-summary-value">{{ number_format($totalAnalyzed) }}</p>
                                </div>
                            </div>
                        </x-ui.card>

                        <x-ui.card padding="p-5" class="panel-frame dashboard-right-panel-card flex-1 flex flex-col min-h-[360px]" x-data="newsRefresh('{{ $stock->code }}')">
                            <x-ui.section-header title="Berita Terkini" tag="h3" :bordered="true">
                                <x-slot:meta>
                                    <p class="panel-meta mt-0.5" x-text="lastRefreshed">
                                        {{ now()->format('d M H:i') }}
                                    </p>
                                </x-slot:meta>
                                <x-slot:actions>
                                    <a href="{{ route('news.index', ['code' => $stock->code]) }}" class="panel-action-link">Lihat semua</a>
                                    <button @click="refresh()"
                                            :disabled="loading"
                                            class="panel-action-button disabled:cursor-wait">
                                        <x-heroicon-o-arrow-path class="h-3 w-3" ::class="loading ? 'animate-spin' : ''" />
                                        <span x-text="loading ? 'Fetching...' : 'Refresh'">Refresh</span>
                                    </button>
                                </x-slot:actions>
                            </x-ui.section-header>

                            <div x-show="savedCount !== null" x-cloak
                                 class="status-message status-message-success mb-2"
                                 x-text="savedCount + ' artikel baru disimpan'">
                            </div>

                            <div x-show="error" x-cloak
                                 class="status-message status-message-error mb-2"
                                 x-text="error">
                            </div>

                            <div class="news-counts mb-3">
                                <span class="news-count text-green-400">▲ {{ $news->where('sentiment_label', 'positive')->count() }} positif</span>
                                <span class="news-count text-amber-400">◆ {{ $news->where('sentiment_label', 'neutral')->count() }} netral</span>
                                <span class="news-count text-rose-400">▼ {{ $news->where('sentiment_label', 'negative')->count() }} negatif</span>
                            </div>

                            <div class="news-list-shell overflow-hidden flex-1">
                                <div class="dashboard-news-scroll max-h-[520px] overflow-y-auto" id="newsContainer">
                                    <div id="serverArticles">
                                        @forelse($news as $article)
                                            @php
                                                $sent = $article->sentiment_label ?? 'neutral';
                                                $sentLabel = $sent === 'positive' ? 'Positif' : ($sent === 'negative' ? 'Negatif' : 'Netral');
                                                $sentClass = $sent === 'positive' ? 'news-chip news-chip-positive' : ($sent === 'negative' ? 'news-chip news-chip-negative' : 'news-chip news-chip-neutral');
                                                $sourceLabel = match($article->source_provider) {
                                                    'rss_local' => 'CNBC ID',
                                                    'gnews' => 'GNews',
                                                    'gdelt' => 'GDELT',
                                                    default => $article->source_provider ?? 'RSS',
                                                };
                                                $stars = match($article->relevance_band) {
                                                    'high' => '★★★',
                                                    'medium' => '★★',
                                                    default => '★',
                                                };
                                                $diffHours = now()->diffInHours($article->published_at);
                                                $timeAgo = $diffHours < 1 ? 'baru saja'
                                                    : ($diffHours < 24 ? $diffHours.' jam lalu'
                                                    : now()->diffInDays($article->published_at).' hari lalu');
                                            @endphp
                                            <a href="{{ $article->source_url ?? '#' }}" target="_blank" rel="noopener"
                                               class="news-item group border-b border-white/10 {{ $article->sentiment_label === 'positive' ? 'news-item-positive' : ($article->sentiment_label === 'negative' ? 'news-item-negative' : 'news-item-neutral') }}">
                                                <div class="flex items-center gap-2 mb-1 flex-wrap">
                                                    <span class="{{ $sentClass }}">
                                                        {{ $sentLabel }}
                                                    </span>
                                                    <span class="news-source">{{ $sourceLabel }}</span>
                                                    <span class="news-quality">{{ $stars }}</span>
                                                    <span class="news-timestamp ml-auto">{{ $timeAgo }}</span>
                                                </div>
                                                <p class="news-title">
                                                    {{ $article->title }}
                                                </p>
                                            </a>
                                        @empty
                                            <x-ui.empty-state compact title="Belum ada berita. Klik Refresh untuk fetch terbaru." />
                                        @endforelse
                                    </div>

                                    <div id="alpineArticles" style="display:none">
                                        <template x-if="articles.length > 0">
                                            <template x-for="article in articles" :key="article.url">
                                                <a :href="article.url || '#'" target="_blank"
                                                   class="news-item border-b border-white/10"
                                                   :class="article.sentiment === 'positive' ? 'news-item-positive' : (article.sentiment === 'negative' ? 'news-item-negative' : 'news-item-neutral')">
                                                    <div class="flex items-center gap-2 mb-1 flex-wrap">
                                                        <span
                                                            :class="{
                                                                'news-chip news-chip-positive': article.sentiment === 'positive',
                                                                'news-chip news-chip-negative': article.sentiment === 'negative',
                                                                'news-chip news-chip-neutral': article.sentiment !== 'positive' && article.sentiment !== 'negative'
                                                            }"
                                                            x-text="article.sentiment === 'positive' ? 'Positif' : (article.sentiment === 'negative' ? 'Negatif' : 'Netral')">
                                                        </span>
                                                        <span class="news-source" x-text="article.source || 'RSS'"></span>
                                                        <span class="news-quality"
                                                              x-text="article.quality === 'high' ? '★★★' : (article.quality === 'medium' ? '★★' : '★')">
                                                        </span>
                                                        <span class="news-timestamp ml-auto" x-text="article.relative || article.published"></span>
                                                    </div>
                                                    <p class="news-title" x-text="article.title"></p>
                                                </a>
                                            </template>
                                        </template>
                                        <template x-if="articles.length === 0">
                                            <div class="news-empty-state">
                                                Tidak ada artikel baru ditemukan.
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </x-ui.card>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if($chart_mode === 'internal')
        @push('scripts')
            <script>
                const priceSeries = @json($pricePoints);
                const ctx = document.getElementById('priceChart');
                if (ctx && priceSeries.length) {
                    const gradient = ctx.getContext('2d').createLinearGradient(0, 0, 0, 280);
                    gradient.addColorStop(0, 'rgba(59, 130, 246, 0.28)');
                    gradient.addColorStop(1, 'rgba(26, 30, 40, 0)');

                    new window.Chart(ctx, {
                        type: 'line',
                        data: {
                            labels: priceSeries.map(p => p.date),
                            datasets: [{
                                label: 'Close',
                                data: priceSeries.map(p => p.close),
                                borderColor: '#3b82f6',
                                borderWidth: 2,
                                fill: true,
                                backgroundColor: gradient,
                                tension: 0.4,
                                pointRadius: 0,
                            }],
                        },
                        options: {
                            maintainAspectRatio: false,
                            plugins: { legend: { display: false } },
                            scales: {
                                x: { ticks: { color: '#7c8299' }, grid: { display: false } },
                                y: { ticks: { color: '#7c8299' }, grid: { color: 'rgba(255,255,255,0.07)' } },
                            },
                        },
                    });
                }
            </script>
        @endpush
    @endif

    @push('scripts')
    <script>
    function newsRefresh(stockCode) {
        return {
            loading: false,
            refreshed: false,
            articles: [],
            savedCount: null,
            error: null,
            lastRefreshed: 'Terakhir: baru saja',

            async refresh() {
                this.loading = true;
                this.error = null;
                this.savedCount = null;

                try {
                    const res = await fetch(`/api/news/refresh/${stockCode}`, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                        },
                    });

                    if (!res.ok) throw new Error('Gagal fetch berita');

                    const data = await res.json();
                    this.articles = data.articles || [];
                    this.savedCount = data.saved;
                    this.refreshed = true;
                    const srv = document.getElementById('serverArticles');
                    const alp = document.getElementById('alpineArticles');
                    if (srv) srv.style.display = 'none';
                    if (alp) alp.style.display = 'block';

                    const now = new Date();
                    this.lastRefreshed = 'Diperbarui: ' +
                        now.toLocaleDateString('id-ID', { day: '2-digit', month: 'short' }) +
                        ' ' + now.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });

                    setTimeout(() => { this.savedCount = null; }, 5000);
                } catch (e) {
                    this.error = e.message || 'Terjadi kesalahan saat refresh berita';
                } finally {
                    this.loading = false;
                }
            }
        }
    }
    </script>
    @endpush
</x-app-layout>
