<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ config('app.name', 'Sentimena') }}</title>

    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Syne:wght@400;600;700&family=DM+Mono:wght@400;500&display=swap">
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="trade-dark-ui" x-data="appShell()" x-init="$store.universalSearch.init()">
    <div class="min-h-screen flex app-shell">
        {{-- Sidebar --}}
        <aside class="app-sidebar hidden lg:flex lg:flex-col fixed inset-y-0" :class="desktopSidebarOpen ? 'app-sidebar-expanded' : 'app-sidebar-collapsed'">
            <div class="app-sidebar-brand">
                <div class="app-logo-mark h-10 w-10 flex items-center justify-center">
                    SI
                </div>
                <div class="app-sidebar-brand-copy" x-show="desktopSidebarOpen" x-transition.opacity.duration.150ms>
                    <div class="app-brand-kicker">Sentimena</div>
                    <div class="app-brand-title">IDX Sentiment</div>
                </div>
            </div>
            <nav class="app-sidebar-nav flex-1 px-0 py-4 space-y-1 text-sm">
                @php
                    $nav = [
                        ['label' => 'Dashboard', 'route' => 'dashboard', 'href' => route('dashboard'), 'icon' => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001 1h4a1 1 0 001-1m-6 0V9m0 12h6'],
                        ['label' => 'Berita Terkini', 'route' => 'news.index', 'href' => route('news.index'), 'icon' => 'M4 6h16M4 10h16M4 14h10m-4 4h4'],
                        ['label' => 'Market Intelligence', 'route' => 'market-intelligence.*', 'href' => route('market-intelligence.index'), 'icon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
                        ['label' => 'Watchlist', 'route' => 'watchlist.index', 'href' => route('watchlist.index'), 'icon' => 'M5 4h14a1 1 0 011 1v10a1 1 0 01-.553.894l-6.894 3.447a1 1 0 01-.894 0L4.765 15.96A1 1 0 014 15V5a1 1 0 011-1z'],
                        ['label' => 'Prediksi', 'route' => 'analytics.index', 'href' => route('analytics.index'), 'icon' => 'M3 17l6-6 4 4 8-8'],
                        ['label' => 'Market Alerts', 'route' => 'market-alerts.*', 'href' => route('market-alerts.index'), 'icon' => 'M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9'],
                        ['label' => 'Evaluasi Model', 'route' => 'evaluasi.index', 'href' => route('evaluasi.index'), 'icon' => 'M9 17v-6h6v6m-7 4h8a2 2 0 002-2v-8l-5-5H9a2 2 0 00-2 2v11a2 2 0 002 2z'],
                        ['label' => 'Audit Sentimen', 'route' => 'evaluasi.sentimen', 'href' => route('evaluasi.sentimen'), 'icon' => 'M12 8c1.656 0 3-1.567 3-3.5S13.656 1 12 1 9 2.567 9 4.5 10.344 8 12 8zm0 0v6m0 0l-4 9m4-9l4 9'],
                        ['label' => 'Backtest DSS', 'route' => 'backtest.index', 'href' => route('backtest.index'), 'icon' => 'M4 12h16m-8-8v16'],
                        ['label' => 'Lab Pola', 'route' => 'pola.*', 'href' => route('pola.index'), 'icon' => 'M7 21V9m5 12V3m5 18v-8M4 21h16'],
                        ['label' => 'Rencana Trade', 'route' => 'rencana-trade.*', 'href' => route('rencana-trade.index'), 'icon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 012-2h2a2 2 0 012 2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 14l2 2 4-4'],
                        ['label' => 'Trade Journal', 'route' => 'trades.index', 'href' => route('trades.index'), 'icon' => 'M9 7h6m-6 4h6m-9 4h12M5 5a2 2 0 012-2h10a2 2 0 012 2v14a2 2 0 01-2 2H7a2 2 0 01-2-2V5z'],
                        ['label' => 'Live Monitor', 'route' => 'trades.live', 'href' => route('trades.live'), 'icon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
                        ['label' => 'Signal Radar', 'route' => 'trades.radar', 'href' => route('trades.radar'), 'icon' => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z'],
                        ['label' => 'Radar Log', 'route' => 'trades.radar-log', 'href' => route('trades.radar-log'), 'icon' => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4'],
                        ['label' => 'BSJP Tracker', 'route' => 'trades.bsjp-tracker*', 'href' => route('trades.bsjp-tracker'), 'icon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
                    ];
                    if (auth()->user()?->isAdmin()) {
                        $nav[] = ['label' => 'Admin Users', 'route' => 'admin.users.*', 'href' => route('admin.users.index'), 'icon' => 'M17 20h5v-2a4 4 0 00-4-4h-1M9 20H4v-2a4 4 0 014-4h1m0-4a4 4 0 100-8 4 4 0 000 8zm8 0a3 3 0 100-6 3 3 0 000 6z'];
                        $nav[] = ['label' => 'Admin Stocks', 'route' => 'admin.stocks.*', 'href' => route('admin.stocks.index'), 'icon' => 'M4 19V5m0 14h16M8 17V9m4 8V7m4 10v-5'];
                    }
                @endphp
                @foreach($nav as $item)
                    @php $active = request()->routeIs($item['route']); @endphp
                    <a href="{{ $item['href'] }}"
                       class="app-nav-item {{ $active ? 'app-nav-item-active' : '' }}"
                       :title="desktopSidebarOpen ? '' : '{{ $item['label'] }}'">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $item['icon'] }}" />
                        </svg>
                        <span class="app-nav-label" x-show="desktopSidebarOpen" x-transition.opacity.duration.150ms>{{ $item['label'] }}</span>
                    </a>
                @endforeach
            </nav>
            <div class="app-sidebar-footer">
                <div class="app-sidebar-user" x-show="desktopSidebarOpen" x-transition.opacity.duration.150ms>
                    <div class="section-label">Masuk sebagai</div>
                    <div class="text-sm font-semibold mt-1">{{ auth()->user()->name ?? 'User' }}</div>
                    <div class="text-[11px] text-slate-500">{{ auth()->user()->email ?? '' }}</div>
                    <div class="mt-3 flex items-center gap-2 text-[11px]">
                        @if(auth()->user()?->isAdmin())
                            <a href="{{ route('admin.index') }}" class="app-link-info">Admin</a>
                        @endif
                        <form method="POST" action="{{ route('logout') }}" class="inline">
                            @csrf
                            <button type="submit" class="app-link-danger">Logout</button>
                        </form>
                    </div>
                </div>
                <button type="button"
                        class="app-sidebar-toggle"
                        x-on:click="toggleDesktopSidebar()"
                        :aria-label="desktopSidebarOpen ? 'Collapse sidebar' : 'Expand sidebar'"
                        :title="desktopSidebarOpen ? 'Collapse sidebar' : 'Expand sidebar'">
                    <svg class="h-4 w-4 transition-transform duration-200" :class="desktopSidebarOpen ? '' : 'rotate-180'" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                    </svg>
                    <span class="app-sidebar-toggle-label" x-show="desktopSidebarOpen" x-transition.opacity.duration.150ms>Collapse</span>
                </button>
            </div>
        </aside>

        {{-- Mobile overlay --}}
        <div x-show="mobileSidebarOpen" x-cloak class="app-mobile-overlay fixed inset-0 lg:hidden" x-on:click="mobileSidebarOpen = false"></div>
        <aside x-show="mobileSidebarOpen" x-cloak x-transition
               class="app-sidebar fixed inset-y-0 left-0 w-[220px] lg:hidden z-50">
            <div class="px-4 py-4 flex items-center justify-between border-b border-white/10">
                <div class="flex items-center gap-3">
                    <div class="app-logo-mark h-10 w-10 flex items-center justify-center">
                        SI
                    </div>
                    <div>
                        <div class="app-brand-kicker">Sentimena</div>
                        <div class="app-brand-title">IDX Sentiment</div>
                    </div>
                </div>
                <button x-on:click="mobileSidebarOpen = false" class="text-slate-400 hover:text-slate-100">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
            <nav class="px-0 py-4 space-y-1 text-sm">
                @foreach($nav as $item)
                    @php $active = request()->routeIs($item['route']); @endphp
                    <a href="{{ $item['href'] }}"
                       class="app-nav-item {{ $active ? 'app-nav-item-active' : '' }}">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $item['icon'] }}" />
                        </svg>
                        <span>{{ $item['label'] }}</span>
                    </a>
                @endforeach
            </nav>
        </aside>

        {{-- Content --}}
        <div class="flex-1 min-w-0 app-content-shell flex flex-col min-h-screen" :style="desktopContentStyle">
            <header class="app-topbar sticky top-0 z-30 px-4 lg:px-6">
                <div class="app-topbar-row flex items-center gap-4">
                    <button class="lg:hidden text-slate-200" x-on:click="mobileSidebarOpen = true">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                        </svg>
                    </button>
                    <div class="flex-1 min-w-0 relative" x-data x-on:click.away="$store.universalSearch.close()">
                        <div class="app-search universal-search-trigger px-4" :class="$store.universalSearch.isOpen ? 'universal-search-trigger-active' : ''">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m21 21-5.2-5.2m0 0a7 7 0 1 0-9.9-9.9 7 7 0 0 0 9.9 9.9Z"/>
                            </svg>
                            <input type="text"
                                   x-ref="universalSearchInput"
                                   x-model="$store.universalSearch.query"
                                   x-on:focus="$store.universalSearch.open()"
                                   x-on:input.debounce.300ms="$store.universalSearch.search()"
                                   x-on:keydown.escape.prevent="$store.universalSearch.close()"
                                   x-on:keydown.arrow-down.prevent="$store.universalSearch.move(1)"
                                   x-on:keydown.arrow-up.prevent="$store.universalSearch.move(-1)"
                                   x-on:keydown.enter.prevent="$store.universalSearch.openSelected()"
                                   placeholder="Cari saham, berita, halaman, atau aksi cepat..."
                                   class="app-search-input focus:outline-none px-3 flex-1"
                                   data-universal-search-input>
                            <button type="button"
                                    x-show="$store.universalSearch.query.length"
                                    x-on:click="$store.universalSearch.clear()"
                                    class="universal-search-clear"
                                    aria-label="Bersihkan pencarian">
                                ×
                            </button>
                            <div x-show="$store.universalSearch.isLoading" class="universal-search-spinner" aria-label="Loading"></div>
                            <kbd x-show="!$store.universalSearch.isLoading" class="universal-search-shortcut hidden sm:inline-flex">Ctrl K</kbd>
                        </div>
                        <div x-show="$store.universalSearch.isOpen"
                             x-transition:enter="universal-search-enter"
                             x-transition:enter-start="universal-search-enter-start"
                             x-transition:enter-end="universal-search-enter-end"
                             x-transition:leave="universal-search-leave"
                             x-transition:leave-start="universal-search-leave-start"
                             x-transition:leave-end="universal-search-leave-end"
                             class="universal-search-panel absolute mt-2 w-full overflow-hidden"
                             x-cloak>
                            <div class="universal-search-header">
                                <div>
                                    <div class="universal-search-heading">Universal Search</div>
                                    <div class="universal-search-description">Cari saham, berita, halaman, atau aksi cepat.</div>
                                </div>
                                <div class="universal-search-hint hidden sm:block">Contoh: BBCA, TLKM, evaluasi, backtest</div>
                            </div>

                            <div class="universal-search-section">
                                <div class="universal-search-section-title" x-text="$store.universalSearch.query.length ? 'Mencari Untuk' : 'Filter Berdasarkan'"></div>
                                <div class="universal-search-chip-row">
                                    <template x-for="filter in $store.universalSearch.filters" :key="filter.key">
                                        <button type="button"
                                                class="universal-search-chip"
                                                :class="$store.universalSearch.activeFilters.includes(filter.key) ? 'universal-search-chip-active' : ''"
                                                x-on:click="$store.universalSearch.toggleFilter(filter.key)">
                                            <span x-text="filter.label"></span><span x-show="$store.universalSearch.query.length && $store.universalSearch.activeFilters.includes(filter.key)">×</span>
                                        </button>
                                    </template>
                                    <button type="button" x-show="$store.universalSearch.query.length" class="universal-search-chip universal-search-chip-muted" x-on:click="$store.universalSearch.resetFilters()">Tambah filter</button>
                                </div>
                            </div>

                            <template x-if="!$store.universalSearch.query.length">
                                <div>
                                    <div class="universal-search-section">
                                        <div class="universal-search-section-title">Rekomendasi</div>
                                        <div class="universal-search-chip-row">
                                            <template x-for="item in $store.universalSearch.quickChips" :key="item.label">
                                                <button type="button" class="universal-search-chip universal-search-chip-active" x-on:click="$store.universalSearch.useQuickChip(item)">
                                                    <span x-text="item.label"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </div>

                                    <div class="universal-search-section" x-show="$store.universalSearch.history.length">
                                        <div class="universal-search-section-head">
                                            <div class="universal-search-section-title">Riwayat</div>
                                            <button type="button" class="universal-search-link" x-on:click="$store.universalSearch.clearHistory()">Hapus riwayat</button>
                                        </div>
                                        <template x-for="(item, index) in $store.universalSearch.history" :key="`history-${index}-${item.url}`">
                                            <button type="button" class="universal-search-item" x-on:click="$store.universalSearch.openItem(item)">
                                                <div class="universal-search-icon" :class="$store.universalSearch.iconClass(item.type)" x-text="$store.universalSearch.iconFor(item.type)"></div>
                                                <div class="min-w-0 flex-1 text-left">
                                                    <div class="universal-search-title" x-text="item.title"></div>
                                                    <div class="universal-search-subtitle" x-text="item.subtitle"></div>
                                                </div>
                                                <span class="universal-search-badge" x-text="item.label"></span>
                                            </button>
                                        </template>
                                    </div>

                                    <div class="universal-search-section">
                                        <div class="universal-search-section-title">Aksi Cepat</div>
                                        <template x-for="(item, index) in $store.universalSearch.defaultActions" :key="`default-${index}-${item.url}`">
                                            <button type="button" class="universal-search-item" x-on:click="$store.universalSearch.openItem(item)">
                                                <div class="universal-search-icon" :class="$store.universalSearch.iconClass(item.type)" x-text="$store.universalSearch.iconFor(item.type)"></div>
                                                <div class="min-w-0 flex-1 text-left">
                                                    <div class="universal-search-title" x-text="item.title"></div>
                                                    <div class="universal-search-subtitle" x-text="item.subtitle"></div>
                                                </div>
                                                <span class="universal-search-badge">Aksi</span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </template>

                            <template x-if="$store.universalSearch.query.length">
                                <div>
                                    <div x-show="$store.universalSearch.isLoading" class="universal-search-state">Mencari hasil...</div>
                                    <div x-show="$store.universalSearch.error" class="universal-search-state universal-search-state-error">Gagal memuat hasil. Coba lagi.</div>
                                    <div x-show="!$store.universalSearch.isLoading && !$store.universalSearch.error && !$store.universalSearch.hasResults()" class="universal-search-empty">
                                        <x-heroicon-o-magnifying-glass-circle class="w-8 h-8 mx-auto mb-2 text-slate-600" />
                                        <div class="font-semibold">Tidak ada hasil untuk "<span x-text="$store.universalSearch.query"></span>"</div>
                                        <p>Coba cari kode saham seperti BBCA, TLKM, ASII, nama perusahaan, judul berita, atau nama halaman.</p>
                                    </div>
                                    <template x-for="section in $store.universalSearch.sections" :key="section.key">
                                        <div class="universal-search-section" x-show="$store.universalSearch.results[section.key]?.length">
                                            <div class="universal-search-section-title" x-text="section.label"></div>
                                            <template x-for="item in $store.universalSearch.results[section.key]" :key="`${item.type}-${item.url}-${item.title}`">
                                                <button type="button" class="universal-search-item" :class="$store.universalSearch.isSelected(item) ? 'universal-search-item-active' : ''" x-on:click="$store.universalSearch.openItem(item)">
                                                    <div class="universal-search-icon" :class="$store.universalSearch.iconClass(item.type)" x-text="$store.universalSearch.iconFor(item.type)"></div>
                                                    <div class="min-w-0 flex-1 text-left">
                                                        <div class="universal-search-title" x-html="$store.universalSearch.highlightMatch(item.title)"></div>
                                                        <div class="universal-search-subtitle" x-html="$store.universalSearch.highlightMatch(item.subtitle)"></div>
                                                    </div>
                                                    <span class="universal-search-badge" x-text="item.meta || item.label"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </template>
                            <div class="universal-search-footer">
                                <span>↑↓ Pilih</span>
                                <span>Enter Buka</span>
                                <span>Esc Tutup</span>
                            </div>
                        </div>
                    </div>
                    <div class="hidden md:flex items-center gap-3 text-[11px]" x-data="marketClock()" x-init="start()">
                        <a href="{{ route('health') }}" target="_blank"
                           class="hidden lg:inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-medium bg-emerald-500/10 text-emerald-400 border border-emerald-500/30 hover:bg-emerald-500/20 transition"
                           title="Lihat status kesehatan sistem & 5 servis">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>
                            <span>Sistem: Aktif</span>
                        </a>
                        <div class="topbar-chip">
                            Market: <span class="font-semibold" :class="statusClass" x-text="statusLabel"></span>
                        </div>
                        <div class="topbar-chip topbar-chip-mono" x-text="timeText + ' WIB'"></div>
                    </div>
                    <div class="relative" x-data="{ open: false }">
                        <button class="app-user-trigger flex items-center gap-3 focus:outline-none" x-on:click="open = !open">
                            <div class="text-right text-sm">
                                <div class="font-semibold">{{ auth()->user()->name ?? 'User' }}</div>
                                <div class="text-[11px] text-slate-500">{{ auth()->user()->email ?? '' }}</div>
                            </div>
                            <div class="app-avatar h-10 w-10 rounded-full flex items-center justify-center uppercase">
                                {{ strtoupper(substr(auth()->user()->name ?? 'U', 0, 2)) }}
                            </div>
                        </button>
                        <div x-show="open" x-cloak x-transition
                             class="app-user-menu absolute right-0 mt-2 w-48 overflow-hidden">
                            <a href="{{ route('profile.edit') }}" class="block px-4 py-2 text-sm">Profil</a>
                            @if(auth()->user()?->isAdmin())
                                <a href="{{ route('admin.index') }}" class="block px-4 py-2 text-sm">Admin &amp; Jalankan Manual</a>
                            @endif
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="w-full text-left px-4 py-2 text-sm">Logout</button>
                            </form>
                        </div>
                    </div>
                </div>
            </header>

            <div class="ticker-strip w-full sticky top-[52px] z-20">
                <div class="ticker-strip-track">
                    <iframe
                        scrolling="no"
                        allowtransparency="true"
                        frameborder="0"
                        src="https://www.tradingview-widget.com/embed-widget/ticker-tape/?locale=en#%7B%22symbols%22%3A%5B%7B%22proName%22%3A%22IDX%3ABBCA%22%2C%22title%22%3A%22BBCA%22%7D%2C%7B%22proName%22%3A%22IDX%3ABBRI%22%2C%22title%22%3A%22BBRI%22%7D%2C%7B%22proName%22%3A%22IDX%3ABMRI%22%2C%22title%22%3A%22BMRI%22%7D%2C%7B%22proName%22%3A%22IDX%3ATLKM%22%2C%22title%22%3A%22TLKM%22%7D%2C%7B%22proName%22%3A%22IDX%3AASII%22%2C%22title%22%3A%22ASII%22%7D%2C%7B%22proName%22%3A%22IDX%3AGOTO%22%2C%22title%22%3A%22GOTO%22%7D%2C%7B%22proName%22%3A%22IDX%3AADRO%22%2C%22title%22%3A%22ADRO%22%7D%2C%7B%22proName%22%3A%22IDX%3AUNVR%22%2C%22title%22%3A%22UNVR%22%7D%2C%7B%22proName%22%3A%22IDX%3AINDF%22%2C%22title%22%3A%22INDF%22%7D%2C%7B%22proName%22%3A%22IDX%3AICBP%22%2C%22title%22%3A%22ICBP%22%7D%2C%7B%22proName%22%3A%22IDX%3ABUMI%22%2C%22title%22%3A%22BUMI%22%7D%2C%7B%22proName%22%3A%22IDX%3ADEWA%22%2C%22title%22%3A%22DEWA%22%7D%2C%7B%22proName%22%3A%22IDX%3ACOMPOSITE%22%2C%22title%22%3A%22IHSG%22%7D%2C%7B%22proName%22%3A%22FOREXCOM%3AUSDIDR%22%2C%22title%22%3A%22USD%2FIDR%22%7D%5D%2C%22colorTheme%22%3A%22dark%22%2C%22isTransparent%22%3Atrue%2C%22displayMode%22%3A%22adaptive%22%2C%22width%22%3A%22100%25%22%2C%22height%22%3A44%7D"
                        title="Ticker Tape"
                        style="display:block; height:44px; width:100%;">
                    </iframe>
                </div>
            </div>

            <main class="flex-1">
                <div class="app-main-shell mx-auto px-4 lg:px-8 py-6 pt-4">
                    <div class="hidden lg:block" x-show="!desktopSidebarOpen" x-cloak>
                        <button type="button"
                                class="content-sidebar-expand"
                                x-on:click="toggleDesktopSidebar(true)"
                                aria-label="Expand sidebar">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                            </svg>
                        </button>
                    </div>
                    {{ $slot }}
                </div>
            </main>
        </div>
    </div>
    <script>
        document.addEventListener('alpine:init', () => {
            window.appShell = function () {
                return {
                    mobileSidebarOpen: false,
                    desktopSidebarOpen: true,
                    init() {
                        const saved = localStorage.getItem('sentimena_sidebar_open');
                        this.desktopSidebarOpen = saved === null ? true : saved === 'true';
                    },
                    get desktopContentStyle() {
                        return window.innerWidth >= 1024
                            ? `margin-left: ${this.desktopSidebarOpen ? 'var(--sidebar-width-open)' : 'var(--sidebar-width-collapsed)'}; transition: var(--transition-sidebar);`
                            : '';
                    },
                    toggleDesktopSidebar(forceState = null) {
                        this.desktopSidebarOpen = typeof forceState === 'boolean'
                            ? forceState
                            : !this.desktopSidebarOpen;
                        localStorage.setItem('sentimena_sidebar_open', String(this.desktopSidebarOpen));
                    },
                };
            };

            window.marketClock = function () {
                return {
                    statusLabel: 'CLOSED',
                    statusClass: 'text-slate-400',
                    timeText: '',
                    start() {
                        this.update();
                        setInterval(() => this.update(), 1000);
                    },
                    update() {
                        const nowJkt = new Date(new Date().toLocaleString('en-US', { timeZone: 'Asia/Jakarta' }));
                        this.timeText = nowJkt.toLocaleString('id-ID', {
                            timeZone: 'Asia/Jakarta',
                            day: '2-digit',
                            month: 'short',
                            year: 'numeric',
                            hour: '2-digit',
                            minute: '2-digit',
                            second: '2-digit',
                            hour12: false,
                        });

                        const day = nowJkt.getDay(); // 0 Sunday, 6 Saturday
                        const h = nowJkt.getHours();
                        const m = nowJkt.getMinutes();
                        const openMorning = (h > 9 || (h === 9 && m >= 0)) && (h < 12 || (h === 12 && m === 0));
                        const openAfternoon = (h > 13 || (h === 13 && m >= 30)) && (h < 15 || (h === 15 && m === 0));
                        const onBreak = (h === 12) || (h === 13 && m < 30);

                        if (day === 0 || day === 6) {
                            this.statusLabel = 'CLOSED';
                            this.statusClass = 'text-slate-400';
                        } else if (openMorning || openAfternoon) {
                            this.statusLabel = 'OPEN';
                            this.statusClass = 'text-green-400';
                        } else if (onBreak) {
                            this.statusLabel = 'BREAK';
                            this.statusClass = 'text-amber-400';
                        } else {
                            this.statusLabel = 'CLOSED';
                            this.statusClass = 'text-slate-400';
                        }
                    },
                };
            };
        });
    </script>
    @stack('scripts')
</body>
</html>
