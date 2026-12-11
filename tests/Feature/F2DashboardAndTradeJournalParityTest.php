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
 * lalu dijalankan ulang setelah penerapan komponen <x-ui.*>. Kartu forward paper memakai angka F2b.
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

    public function test_trade_journal_shows_honest_cards_and_preserves_operational_numbers_and_bs8(): void
    {
        $user = $this->user();
        $bbca = $this->seedStock('BBCA', ['company_name' => 'Bank Central Asia Tbk', 'sector' => 'Keuangan']);
        $dssa = $this->seedStock('DSSA', ['company_name' => 'Dian Swastatika Tbk', 'sector' => 'Energy']);

        SystemSetting::updateOrCreate(['key' => 'position_sizing_capital'], ['value' => ['value' => 30_000_000]]);
        SystemSetting::updateOrCreate(['key' => 'position_sizing_risk_pct'], ['value' => ['value' => 1.5]]);

        // 3 trade forward paper: PnL jujur -400.000 + 200.000 - 100.000, 1 menang dari 3 trade, 0 dari 2 episode.
        Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $bbca->id,
            'ticker' => 'BBCA',
            'strategy_label' => 'gabungan',
            'is_real' => false,
            'entry_date' => '2026-09-01',
            'exit_date' => '2026-09-05',
            'pnl_total' => 1_200_000,
            'position_value' => 10_000_000,
            'honest_method' => 'exit_engine_v1_15m',
            'honest_fee_pct' => 0.8,
            'honest_pnl_percent_net' => -4.0,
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
            'position_value' => 20_000_000,
            'honest_method' => 'exit_engine_v1_15m',
            'honest_fee_pct' => 0.8,
            'honest_pnl_percent_net' => 1.0,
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
            'position_value' => 5_000_000,
            'honest_method' => 'exit_engine_v1_15m',
            'honest_fee_pct' => 0.8,
            'honest_pnl_percent_net' => -2.0,
            'pnl_percent' => -3.0,
        ]);

        $otherClosed = [
            'user_id' => $user->id,
            'stock_id' => $bbca->id,
            'ticker' => 'BBCA',
            'strategy_label' => 'gabungan',
            'is_real' => false,
            'entry_date' => '2026-08-05',
            'exit_date' => '2026-08-06',
            'pnl_total' => 9_000_000,
            'pnl_percent' => 90.0,
        ];
        Trade::factory()->closeState()->create($otherClosed + [
            'notes' => 'SIMULASI backtest lama',
            'honest_method' => 'exit_engine_v1_15m',
            'honest_pnl_percent_net' => 89.2,
        ]);
        Trade::factory()->closeState()->create($otherClosed + ['honest_method' => 'no_15m_data']);
        Trade::factory()->closeState()->create($otherClosed);

        // 1 closed real trade: +Rp750.000 (1W 0L, WR 100%)
        Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $dssa->id,
            'ticker' => 'DSSA',
            'strategy_label' => 'gabungan',
            'is_real' => true,
            'honest_method' => 'exit_engine_v1_15m',
            'honest_pnl_percent_net' => 6.7,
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

            $response->assertSeeTextInOrder([
                'setelah biaya 0,8%',
                'n = 3',
                'Total PnL (GABUNGAN)',
                '−Rp300.000',
                'hitungan lama (menggelembung): +Rp1.500.000',
                'Win Rate',
                '33,3%',
                '1W',
                '2L',
                'hitungan lama (menggelembung): 66,7%',
                'Episode Independen',
                '2',
                'WR episode 0%',
                'hitungan lama (menggelembung): WR episode 50%',
                'SIMULASI backtest tidak dihitung: 1',
                'Forward paper belum punya hitungan jujur: 2',
            ]);
            $response->assertDontSeeText('Realized •');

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
            $this->assertMatchesRegularExpression('/data-ui-variant="netral"[^>]*>GRADE A<\/span>/', $response->getContent());
            $response->assertSeeText('skor lama, bukan bukti untung');
            $response->assertSeeText('GRADE B');
            $response->assertSeeText('RIIL');
            $response->assertSeeText('PAPER');
            $response->assertSeeText('Lihat Chart');
        } finally {
            @unlink($bs8Path);
        }
    }

    public function test_trade_journal_does_not_fall_back_to_old_totals_without_honest_results(): void
    {
        $user = $this->user();
        $stock = $this->seedStock('BBCA');
        Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'ticker' => 'BBCA',
            'strategy_label' => 'gabungan',
            'is_real' => false,
            'pnl_total' => 1_234_567,
            'honest_method' => null,
            'honest_pnl_percent_net' => null,
        ]);

        $response = $this->actingAs($user)->get('/trades')
            ->assertOk()
            ->assertSeeText('Forward paper belum punya hitungan jujur: 1')
            ->assertDontSeeText('hitungan lama (menggelembung)')
            ->assertDontSeeText('Rp1.234.567');

        $this->assertSame(3, substr_count($response->getContent(), 'belum ada hitungan jujur'));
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
