@php
    $groups = [
        'Pasar' => [
            ['Dashboard', 'dashboard', 'home'],
            ['Berita', 'news.index', 'newspaper'],
            ['Efek Berita', 'berita-efek.index', 'presentation-chart-line'],
            ['Market Alerts', 'market-alerts.index', 'bell', 'market-alerts.*'],
            ['Market Intelligence', 'market-intelligence.index', 'globe-alt', 'market-intelligence.*'],
        ],
        'Saham' => [
            ['Screener', 'screener.index', 'funnel'],
            ['Chart Saham', 'pola.index', 'chart-bar-square', 'pola.show'],
            ['Skor Saham', 'skor-saham.index', 'trophy'],
            ['Radar ARA', 'radar-ara.index', 'signal'],
            ['Jejak Dana Besar', 'jejak-dana.index', 'banknotes'],
            ['Rapor Akurasi', 'rapor.index', 'shield-check'],
            ['Watchlist', 'watchlist.index', 'bookmark'],
            ['Prediksi', 'analytics.index', 'chart-bar'],
        ],
        'Trading' => [
            ['Rencana Trade', 'rencana-trade.index', 'clipboard-document-list'],
            ['Uji Maju', 'uji-maju.index', 'eye'],
            ['Disiplin', 'disiplin.index', 'check-badge'],
            ['Trade Journal', 'trades.index', 'book-open', ['trades.index', 'trades.show', 'trades.laporan', 'trades.portfolio', 'trades.portofolio', 'trade-journal.*']],
            ['Live Monitor', 'trades.live', 'bolt'],
            ['Signal Radar', 'trades.radar', 'signal'],
            ['Radar Log', 'trades.radar-log', 'queue-list'],
            ['BSJP Tracker', 'trades.bsjp-tracker', 'clock'],
        ],
        'Riset' => [
            ['Arsip Riset', 'arsip-riset.index', 'archive-box'],
            ['Lab Pola', 'pola.index', 'beaker', 'pola.index'],
            ['Backtest DSS', 'backtest.index', 'calculator', 'backtest.*'],
            ['Evaluasi Model', 'evaluasi.index', 'scale', ['evaluasi.index', 'evaluasi.show']],
            ['Audit Sentimen', 'evaluasi.sentimen', 'magnifying-glass-circle'],
        ],
        'Bantuan' => [
            ['Glosarium', 'glosarium.index', 'academic-cap'],
        ],
    ];
    if (auth()->user()?->isAdmin()) {
        $groups['Admin'] = [
            ['Admin Users', 'admin.users.index', 'users', 'admin.users.*'],
            ['Admin Stocks', 'admin.stocks.index', 'building-office', 'admin.stocks.*'],
        ];
    }
    $expanded = $compact ? 'desktopSidebarOpen' : 'true';
@endphp
<nav aria-label="Navigasi utama" class="app-sidebar-nav slim-scrollbar min-h-0 flex-1 overflow-y-auto py-3 text-sm">
    @foreach($groups as $group => $items)
        @php
            $isActive = fn ($item) => request()->routeIs(...(array) ($item[3] ?? $item[1]));
            $open = $group !== 'Riset' || collect($items)->contains($isActive);
        @endphp
        <section aria-label="{{ $group }}" x-data="{ open: @js($open) }">
            <button type="button" x-show="{{ $expanded }}" @click="open = !open" :aria-expanded="open"
                    class="flex w-full items-center justify-between px-4 py-2 text-xs font-semibold text-slate-400 hover:text-white">
                {{ $group }} <x-heroicon-o-chevron-down class="h-3 w-3" ::class="open || '-rotate-90'" />
            </button>
            <div x-show="open || !{{ $expanded }}">
                @foreach($items as $item)
                    @php([$label, $route, $icon] = $item)
                    <a href="{{ route($route) }}" aria-label="{{ $label }}{{ $label === 'Prediksi' ? ' (riset, akurasi lemah)' : '' }}"
                       title="{{ $label }}{{ $label === 'Prediksi' ? ' (riset, akurasi lemah)' : '' }}"
                       @if($isActive($item)) aria-current="page" @endif
                       class="app-nav-item {{ $isActive($item) ? 'app-nav-item-active' : '' }}">
                        <x-dynamic-component :component="'heroicon-o-'.$icon" class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span class="app-nav-label" x-show="{{ $expanded }}">{{ $label }}@if($label === 'Prediksi')<small class="block text-slate-400">riset, akurasi lemah</small>@endif</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endforeach
</nav>
