<?php

namespace Tests\Feature;

use App\Models\StockPrice;
use App\Models\SystemSetting;
use App\Models\Trade;
use App\Models\UserWatchlist;
use App\Services\MarketData\MarketStatusService;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * Kontrak invarian angka untuk UI1 Fase F2.
 * Ditulis dan diverifikasi hijau SEBELUM tampilan Dashboard dan Trade Journal diubah,
 * lalu dijalankan ulang setelah penerapan komponen <x-ui.*> untuk memastikan angka tidak berubah.
 */
class F2DashboardAndTradeJournalParityTest extends TestCase
{
    public function test_dashboard_displayed_numbers_remain_identical(): void
    {
        $user = $this->user();
        $bbca = $this->seedStock('BBCA', ['company_name' => 'Bank Central Asia Tbk', 'sector' => 'Keuangan']);
        $tlkm = $this->seedStock('TLKM', ['company_name' => 'Telkom Indonesia Tbk', 'sector' => 'Infrastruktur']);
        UserWatchlist::create(['user_id' => $user->id, 'stock_id' => $tlkm->id]);

        StockPrice::factory()->create([
            'stock_id' => $bbca->id,
            'price_date' => Carbon::parse('2026-12-03'),
            'open' => 8950,
            'high' => 9050,
            'low' => 8900,
            'close' => 9000,
            'volume' => 1_800_000,
            'interval_type' => '1d',
        ]);
        StockPrice::factory()->create([
            'stock_id' => $bbca->id,
            'price_date' => Carbon::parse('2026-12-04'),
            'open' => 9050,
            'high' => 9200,
            'low' => 8950,
            'close' => 9150,
            'volume' => 2_500_000,
            'interval_type' => '1d',
        ]);
        StockPrice::factory()->create([
            'stock_id' => $tlkm->id,
            'price_date' => Carbon::parse('2026-12-04'),
            'open' => 3000,
            'high' => 3100,
            'low' => 2980,
            'close' => 3060,
            'volume' => 5_000_000,
            'interval_type' => '1d',
        ]);

        // 3 positif, 1 netral, 1 negatif (= 5 tersedia: 60%, 20%, 20%), 1 unavailable.
        for ($i = 1; $i <= 3; $i++) {
            $this->seedArticle($bbca, [
                'title' => "Berita positif BBCA #{$i}",
                'sentiment_label' => 'positive',
                'sentiment_score' => 0.7,
                'sentiment_method' => 'rule_based',
            ]);
        }
        $this->seedArticle($bbca, [
            'title' => 'Berita netral BBCA',
            'sentiment_label' => 'neutral',
            'sentiment_score' => 0.0,
            'sentiment_method' => 'rule_based',
        ]);
        $this->seedArticle($bbca, [
            'title' => 'Berita negatif BBCA',
            'sentiment_label' => 'negative',
            'sentiment_score' => -0.6,
            'sentiment_method' => 'rule_based',
        ]);
        $this->seedArticle($bbca, [
            'title' => 'Berita unavailable BBCA',
            'sentiment_label' => 'neutral',
            'sentiment_score' => null,
            'sentiment_method' => 'python_unavailable',
        ]);

        $this->app->instance(MarketStatusService::class, new class extends MarketStatusService
        {
            public function __construct() {}

            public function status(): array
            {
                return [
                    'available' => true,
                    'status' => 'TREN NAIK',
                    'severity' => 'emerald',
                    'headline' => 'Filter tren IHSG hidup: MA50 di atas MA200 dan IHSG di atas MA50',
                    'description' => 'Status dihitung otomatis dari penutupan IHSG.',
                    'tanggal' => '2026-12-04',
                    'close' => 7123.45,
                    'change_pct' => 1.25,
                    'vs_ma20' => -0.50,
                    'vs_ma50' => 2.10,
                    'rsi14' => 58.4,
                    'sumber' => 'test-fixture',
                    'breadth' => [
                        'gainers_pct' => 61.5,
                        'near_arb_count' => 3,
                    ],
                ];
            }
        });

        $response = $this->actingAs($user)->get('/dashboard?code=BBCA');

        $response->assertOk();

        // Status pasar IHSG (server-side, format Indonesia)
        $response->assertSeeText('STATUS: TREN NAIK');
        $response->assertSeeText('IHSG 7.123,45');
        $response->assertSeeText('+1,25%');
        $response->assertSeeText('−0,50%');
        $response->assertSeeText('+2,10%');
        $response->assertSeeText('RSI(14) 58,4');
        $response->assertSeeText('61,5% saham naik');
        $response->assertSeeText('3 mendekati ARB');

        // Harga & OHLCV awal (SSR yang tetap selaras dengan Alpine priceQuote)
        $response->assertSeeText('9,150.00');
        $response->assertSeeText('1.67%');
        $response->assertSeeText('9,050.00');
        $response->assertSeeText('9,200.00');
        $response->assertSeeText('8,950.00');
        $response->assertSeeText('2,500,000');

        // 4 kartu metrik sentimen & distribusi kanan
        $response->assertSeeText('Sentimen Positif');
        $response->assertSeeText('60%');
        $response->assertSeeText('Artikel: 3');
        $response->assertSeeText('Sentimen Netral');
        $response->assertSeeText('20%');
        $response->assertSeeText('Artikel: 1');
        $response->assertSeeText('Sentimen Negatif');
        $response->assertSeeText('Sentimen Unavailable');
        $response->assertSeeText('60.0%');
        $response->assertSeeText('20.0%');
        $response->assertSeeText('Total Berita Dianalisis');

        // Ringkasan jumlah berita
        $response->assertSeeText('3 positif');
        $response->assertSeeText('2 netral'); // 1 netral + 1 unavailable (sentiment_label=neutral)
        $response->assertSeeText('1 negatif');

        // Watchlist sidebar (TLKM: 3060, +2.00%)
        $response->assertSeeText('TLKM');
        $response->assertSeeText('3,060.00');
        $response->assertSeeText('+2.00%');
    }

    public function test_trade_journal_displayed_numbers_and_bs8_box_remain_identical(): void
    {
        $user = $this->user();
        $bbca = $this->seedStock('BBCA', ['company_name' => 'Bank Central Asia Tbk', 'sector' => 'Keuangan']);
        $dssa = $this->seedStock('DSSA', ['company_name' => 'Dian Swastatika Tbk', 'sector' => 'Energy']);

        SystemSetting::updateOrCreate(['key' => 'position_sizing_capital'], ['value' => ['value' => 30_000_000]]);
        SystemSetting::updateOrCreate(['key' => 'position_sizing_risk_pct'], ['value' => ['value' => 1.5]]);

        // 3 trade closed gabungan -> 2 episode independen (jeda > 15 hari), 2W 1L, WR 66.7%, Total PnL +Rp1.500.000
        Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $bbca->id,
            'ticker' => 'BBCA',
            'strategy_label' => 'gabungan',
            'is_real' => false,
            'entry_date' => '2026-09-01',
            'exit_date' => '2026-09-05',
            'pnl_total' => 1_200_000,
            'pnl_percent' => 12.0,
        ]);
        Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $bbca->id,
            'ticker' => 'BBCA',
            'strategy_label' => 'gabungan',
            'is_real' => false,
            'entry_date' => '2026-09-04',
            'exit_date' => '2026-09-08',
            'pnl_total' => 600_000,
            'pnl_percent' => 6.0,
        ]);
        Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $bbca->id,
            'ticker' => 'BBCA',
            'strategy_label' => 'gabungan',
            'is_real' => false,
            'entry_date' => '2026-10-05',
            'exit_date' => '2026-10-10',
            'pnl_total' => -300_000,
            'pnl_percent' => -3.0,
        ]);

        // 1 closed real trade: +Rp750.000 (1W 0L, WR 100%)
        Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $dssa->id,
            'ticker' => 'DSSA',
            'strategy_label' => 'manual_discretionary',
            'is_real' => true,
            'entry_date' => '2026-11-01',
            'exit_date' => '2026-11-05',
            'pnl_total' => 750_000,
            'pnl_percent' => 7.5,
        ]);

        // 2 open positions (total exposure Rp30.000.000 = 100% modal -> OVER-EXPOSED; Energy 70%, Keuangan 30%)
        Trade::factory()->create([
            'user_id' => $user->id,
            'stock_id' => $bbca->id,
            'ticker' => 'BBCA',
            'strategy_label' => 'gabungan',
            'status' => 'open',
            'is_real' => true,
            'entry_date' => '2026-12-02',
            'trade_date' => '2026-12-02',
            'entry_price' => 9000,
            'stop_loss' => 8600,
            'target_1' => 9800,
            'target_2' => 10200,
            'lot_size' => 1000,
            'position_value' => 9_000_000,
            'dss_score' => 78,
            'dss_prediction' => 'up',
            'rr_ratio' => 2.0,
            'signal_quality' => 'A',
        ]);
        Trade::factory()->create([
            'user_id' => $user->id,
            'stock_id' => $dssa->id,
            'ticker' => 'DSSA',
            'strategy_label' => 'momentum',
            'status' => 'open',
            'is_real' => false,
            'entry_date' => '2026-12-03',
            'trade_date' => '2026-12-03',
            'entry_price' => 1050,
            'stop_loss' => 980,
            'target_1' => 1190,
            'target_2' => null,
            'lot_size' => 20000,
            'position_value' => 21_000_000,
            'dss_score' => null,
            'dss_prediction' => 'flat',
            'rr_ratio' => null,
            'signal_quality' => 'B',
        ]);

        // Fixture B-S8 (< 40 pasangan -> rata-rata disembunyikan)
        $bs8Path = tempnam(sys_get_temp_dir(), 'f2bs8');
        file_put_contents($bs8Path, json_encode([
            'data_date' => '2026-12-04',
            'summary' => ['pairs' => 6, 'avg_stop_pct' => 1.23, 'avg_no_stop_pct' => -4.56],
            'trades' => [
                ['ticker' => 'AAAA', 'status' => 'open', 'base_status' => 'open', 'entry_price' => 289, 'mark_price' => 300, 'mark_pct' => 3.8, 'days_held' => 8],
            ],
        ]));
        config(['forward_stop_test.latest_path' => $bs8Path]);

        try {
            $response = $this->actingAs($user)->get('/trades');

            $response->assertOk();

            // 3 kartu preview GABUNGAN
            $response->assertSeeText('+Rp1.500.000');
            $response->assertSeeText('Realized • 3 trade');
            $response->assertSeeText('66.7%');
            $response->assertSeeText('2W');
            $response->assertSeeText('1L');
            $response->assertSeeText('50% WR • dari 3 trade mentah');

            // Kartu Transaksi Riil
            $response->assertSeeText('Transaksi Riil (dieksekusi di broker)');
            $response->assertSeeText('+Rp750.000');
            $response->assertSeeText('1 closed • 1 open');
            $response->assertSeeText('WR 100%');

            // Position Sizing
            $response->assertSeeText('Rp30.000.000');
            $response->assertSeeText('1.5%');
            $response->assertSeeText('Rp450.000');

            // Total Exposure
            $response->assertSeeText('OVER-EXPOSED');
            $response->assertSee('data-ui-variant="turun"', false); // tingkat bahaya tetap merah, beda dari waspada
            $response->assertSeeText('= 100% dari modal Rp30.000.000');
            $response->assertSeeText('Energy');
            $response->assertSeeText('70%');
            $response->assertSeeText('Keuangan');
            $response->assertSeeText('30%');

            // Kotak Uji B-S8 (perilaku tidak boleh berubah)
            $response->assertSeeText('Uji coba tanpa uang, bukan saran beli');
            $response->assertSeeText('6 dari 40');
            $response->assertSeeInOrder(['AAAA', '289', '265', '300', '3,8%', '8/20']);
            $response->assertDontSeeText('Rata-rata per trade setelah biaya');

            // Posisi Terbuka
            $response->assertSeeText('Posisi Terbuka (2)');
            $response->assertSeeText('9.000');
            $response->assertSeeText('8.600');
            $response->assertSeeText('9.800');
            $response->assertSeeText('10.200');
            $response->assertSeeText('10 Lot');
            $response->assertSeeText('1,000 lbr');
            $response->assertSeeText('78/100');
            $response->assertSeeText('1:2');
            $response->assertSeeText('GRADE A');
            $response->assertSeeText('GRADE B');
            $response->assertSeeText('RIIL');
            $response->assertSeeText('PAPER');
            $response->assertSeeText('Lihat Chart');
        } finally {
            @unlink($bs8Path);
        }
    }

    public function test_trade_journal_empty_state_renders_for_user_without_trades(): void
    {
        $user = $this->user();

        $this->actingAs($user)->get('/trades')
            ->assertOk()
            ->assertSeeText('Belum Ada Trade Tercatat')
            ->assertSeeText('+ Catat Trade Pertama');
    }
}
