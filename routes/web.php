<?php

use App\Http\Controllers\Admin\NewsArticleController as AdminNewsArticleController;
use App\Http\Controllers\Admin\NewsController as AdminNewsController;
use App\Http\Controllers\Admin\NewsSourceController as AdminNewsSourceController;
use App\Http\Controllers\Admin\StockController as AdminStockController;
use App\Http\Controllers\Admin\SystemController as AdminSystemController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AraRadarController;
use App\Http\Controllers\BacktestController;
use App\Http\Controllers\BsjpTradeController;
use App\Http\Controllers\ChartAnnotationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EvaluasiController;
use App\Http\Controllers\FootprintController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\MarketAlertController;
use App\Http\Controllers\MarketIntelligenceController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\NewsEffectController;
use App\Http\Controllers\PatternLabController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RaporController;
use App\Http\Controllers\RencanaTradeController;
use App\Http\Controllers\ScreenerController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SentimentValidationController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\TradeController;
use App\Http\Controllers\TradeJournalController;
use App\Http\Controllers\WatchlistController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('dashboard'));
Route::get('/health', [HealthController::class, 'index'])->name('health');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/universal-search', SearchController::class)->name('search.universal');
    Route::get('/stocks/search', [StockController::class, 'search'])->name('stocks.search');
    Route::get('/stocks/{code}', [StockController::class, 'show'])->name('stocks.show');
    Route::get('/screener', [ScreenerController::class, 'index'])->name('screener.index');
    Route::get('/berita-efek', [NewsEffectController::class, 'index'])->name('berita-efek.index');
    Route::get('/radar-ara', [AraRadarController::class, 'index'])->name('radar-ara.index');
    Route::get('/jejak-dana', [FootprintController::class, 'index'])->name('jejak-dana.index');
    Route::get('/rapor', [RaporController::class, 'index'])->name('rapor.index');
    Route::get('/watchlist', [WatchlistController::class, 'index'])->name('watchlist.index');
    Route::post('/watchlist', [WatchlistController::class, 'store'])->name('watchlist.store');
    Route::delete('/watchlist/{stock}', [WatchlistController::class, 'destroy'])->name('watchlist.destroy');
    Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
    Route::get('/market-alerts', [MarketAlertController::class, 'index'])->name('market-alerts.index');
    Route::get('/market-alerts/data', [MarketAlertController::class, 'data'])->name('market-alerts.data');
    Route::get('/market-alerts/foreign-history', [MarketAlertController::class, 'foreignHistory'])->name('market-alerts.foreign-history');
    Route::get('/market-intelligence', [MarketIntelligenceController::class, 'index'])->name('market-intelligence.index');
    Route::get('/market-intelligence/{slug}', [MarketIntelligenceController::class, 'show'])->name('market-intelligence.show');
    Route::get('/news', [NewsController::class, 'index'])->name('news.index');
    Route::get('/sentiment-validation', [SentimentValidationController::class, 'index'])->name('sentiment-validation.index');
    Route::get('/sentiment-validation/next', [SentimentValidationController::class, 'next'])->name('sentiment-validation.next');
    Route::get('/sentiment-validation/active-learning', [SentimentValidationController::class, 'activeLearning'])->name('sentiment-validation.active-learning');
    Route::get('/sentiment-validation/active-learning/next', [SentimentValidationController::class, 'activeLearningNext'])->name('sentiment-validation.active-learning.next');
    Route::get('/sentiment-validation/representative', [SentimentValidationController::class, 'representativeSample'])->name('sentiment-validation.representative');
    Route::get('/sentiment-validation/representative/next', [SentimentValidationController::class, 'representativeSampleNext'])->name('sentiment-validation.representative.next');
    Route::post('/sentiment-validation/label', [SentimentValidationController::class, 'store'])->name('sentiment-validation.store');
    Route::get('/sentiment-validation/summary', [SentimentValidationController::class, 'summary'])->name('sentiment-validation.summary');
    Route::get('/evaluasi', [EvaluasiController::class, 'index'])->name('evaluasi.index');
    Route::get('/evaluasi/sentimen', [EvaluasiController::class, 'sentimen'])->name('evaluasi.sentimen');
    Route::get('/evaluasi/{code}', [EvaluasiController::class, 'show'])->name('evaluasi.show');
    Route::get('/trades', [TradeController::class, 'index'])->name('trades.index');
    Route::get('/trades/live', [TradeController::class, 'live'])->name('trades.live');
    Route::get('/trades/live-data', [TradeController::class, 'liveData'])->name('trades.live-data');
    Route::get('/trades/radar', [TradeController::class, 'radar'])->name('trades.radar');
    Route::get('/trades/radar-data', [TradeController::class, 'radarData'])->name('trades.radar-data');
    Route::post('/trades/radar/sync', [TradeController::class, 'radarSync'])->name('trades.radar.sync');
    Route::get('/trades/radar-log', [TradeController::class, 'radarLog'])->name('trades.radar-log');
    Route::post('/trades/radar-log/{log}/fill', [TradeController::class, 'radarLogFill'])->name('trades.radar-log.fill');
    Route::post('/trades/radar-log/{log}/skip', [TradeController::class, 'radarLogSkip'])->name('trades.radar-log.skip');
    Route::post('/trades/radar-log/{log}/exit', [TradeController::class, 'radarLogExit'])->name('trades.radar-log.exit');
    Route::get('/trades/bsjp-tracker', [BsjpTradeController::class, 'index'])->name('trades.bsjp-tracker');
    Route::post('/trades/bsjp-tracker/buy', [BsjpTradeController::class, 'buy'])->name('trades.bsjp-tracker.buy');
    Route::post('/trades/bsjp-tracker/{log}/update', [BsjpTradeController::class, 'update'])->name('trades.bsjp-tracker.update');
    Route::delete('/trades/bsjp-tracker/{log}', [BsjpTradeController::class, 'destroy'])->name('trades.bsjp-tracker.destroy');
    Route::post('/trades/bsjp-tracker/{log}/sell', [BsjpTradeController::class, 'sell'])->name('trades.bsjp-tracker.sell');
    Route::post('/trades/bsjp-tracker/{log}/skip', [BsjpTradeController::class, 'skip'])->name('trades.bsjp-tracker.skip');
    Route::get('/trades/laporan', [TradeController::class, 'laporan'])->name('trades.laporan');
    Route::get('/trades/portfolio', [TradeController::class, 'stockbitPortfolio'])->name('trades.portfolio');
    Route::get('/trades/portofolio', [TradeController::class, 'stockbitPortfolio'])->name('trades.portofolio');
    Route::post('/trades', [TradeController::class, 'store'])->name('trades.store');
    Route::post('/trades/position-sizing', [TradeController::class, 'updatePositionSizing'])->name('trades.position-sizing');
    Route::get('/trades/{trade}', [TradeController::class, 'show'])->whereNumber('trade')->name('trades.show');
    Route::get('/trades/{trade}/chart-data', [TradeController::class, 'chartData'])->whereNumber('trade')->name('trades.chart-data');
    Route::post('/trades/{trade}/close', [TradeController::class, 'close'])->name('trades.close');
    Route::patch('/trades/{trade}/real', [TradeController::class, 'toggleReal'])->whereNumber('trade')->name('trades.toggle-real');
    Route::get('/rencana-trade', [RencanaTradeController::class, 'index'])->name('rencana-trade.index');
    Route::post('/rencana-trade', [RencanaTradeController::class, 'store'])->name('rencana-trade.store');
    Route::get('/pola', [PatternLabController::class, 'index'])->name('pola.index');
    Route::get('/pola/{code}', [PatternLabController::class, 'show'])->where('code', '[A-Za-z0-9]{2,8}')->name('pola.show');
    Route::get('/pola/{code}/chart-data', [PatternLabController::class, 'chartData'])->where('code', '[A-Za-z0-9]{2,8}')->name('pola.chart-data');
    Route::get('/chart-annotations', [ChartAnnotationController::class, 'index'])->name('chart-annotations.index');
    Route::get('/chart-annotations/trailing', [ChartAnnotationController::class, 'trailing'])->name('chart-annotations.trailing');
    Route::get('/chart-annotations/positions', [ChartAnnotationController::class, 'positions'])->name('chart-annotations.positions');
    Route::post('/chart-annotations', [ChartAnnotationController::class, 'store'])->name('chart-annotations.store');
    Route::patch('/chart-annotations/{annotation}', [ChartAnnotationController::class, 'update'])->whereNumber('annotation')->name('chart-annotations.update');
    Route::delete('/chart-annotations/{annotation}', [ChartAnnotationController::class, 'destroy'])->whereNumber('annotation')->name('chart-annotations.destroy');
    Route::delete('/trades/{trade}', [TradeController::class, 'destroy'])->name('trades.destroy');
    Route::prefix('trade-journal')->name('trade-journal.')->group(function () {
        Route::get('/', [TradeJournalController::class, 'index'])->name('index');
        Route::get('/create', [TradeJournalController::class, 'create'])->name('create');
        Route::post('/', [TradeJournalController::class, 'store'])->name('store');
        Route::get('/{trade}/edit', [TradeJournalController::class, 'edit'])->name('edit');
        Route::patch('/{trade}', [TradeJournalController::class, 'update'])->name('update');
        Route::delete('/{trade}', [TradeJournalController::class, 'destroy'])->name('destroy');
        Route::patch('/{trade}/close', [TradeJournalController::class, 'close'])->name('close');
    });
    Route::post('/api/news/refresh/{code}', [NewsController::class, 'refresh'])->name('news.refresh');
    Route::get('/backtest', [BacktestController::class, 'index'])->name('backtest.index');
    Route::get('/backtest/all', [BacktestController::class, 'all'])->name('backtest.all');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::prefix('admin')
    ->middleware(['auth', 'admin'])
    ->name('admin.')
    ->group(function () {
        Route::get('/', [AdminSystemController::class, 'index'])->name('index');
        Route::resource('users', AdminUserController::class)->except(['show', 'create', 'store']);
        Route::patch('stocks/{stock}/fundamental', [AdminStockController::class, 'updateFundamental'])->name('stocks.fundamental.update');
        Route::resource('stocks', AdminStockController::class);
        Route::resource('news', AdminNewsController::class)->only(['index', 'show', 'destroy']);
        Route::resource('news-sources', AdminNewsSourceController::class);
        Route::resource('news-articles', AdminNewsArticleController::class);
        Route::post('system', [AdminSystemController::class, 'update'])->name('system.update');
        Route::post('system/run', [AdminSystemController::class, 'runTask'])->name('system.run');
    });

require __DIR__.'/auth.php';
