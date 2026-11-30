<?php

namespace Tests\Feature;

use App\Models\SkippedSignal;
use App\Models\Trade;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RestateHonestPnlCommandTest extends TestCase
{
    private function seedBrpt15mBars(): void
    {
        $rows = [
            ['2026-10-19 16:00:00', 1195, 1195, 1195, 1195],
            ['2026-10-20 09:00:00', 1195, 1225, 1165, 1185],
            ['2026-10-20 09:15:00', 1185, 1195, 1150, 1180],
            ['2026-10-21 09:15:00', 1445, 1510, 1440, 1465],
        ];

        foreach ($rows as [$barTime, $o, $h, $l, $c]) {
            DB::table('intraday_prices')->insert([
                'stock_code' => 'BRPT',
                'interval' => '15m',
                'bar_time' => $barTime,
                'open' => $o,
                'high' => $h,
                'low' => $l,
                'close' => $c,
                'volume' => 100000,
                'source' => 'yahoo_chart',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function test_dry_run_does_not_write_honest_columns_to_database(): void
    {
        $user = $this->user();
        $stock = $this->seedStock('BRPT');
        $this->seedBrpt15mBars();

        $trade = Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'ticker' => 'BRPT',
            'strategy_label' => 'gabungan',
            'entry_date' => '2026-10-19',
            'exit_date' => '2026-10-27',
            'entry_price' => 1195,
            'exit_price' => 1479.80,
            'pnl_percent' => 23.83,
            'pnl_total' => 2383000,
            'result' => 'trailing_stop',
            'notes' => 'LIVE — sinyal otomatis GABUNGAN',
            'is_real' => false,
        ]);

        $this->artisan('trades:restate-honest-pnl', ['--dry-run' => true])
            ->expectsOutputToContain('[DRY-RUN]')
            ->assertExitCode(0);

        $trade->refresh();
        $this->assertNull($trade->honest_exit_price);
        $this->assertNull($trade->honest_method);
        $this->assertNull($trade->honest_computed_at);
    }

    public function test_write_populates_honest_columns_without_altering_legacy_or_real_or_simulasi(): void
    {
        $user = $this->user();
        $stock = $this->seedStock('BRPT');
        $this->seedBrpt15mBars();

        $forwardTrade = Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'ticker' => 'BRPT',
            'strategy_label' => 'gabungan',
            'entry_date' => '2026-10-19',
            'exit_date' => '2026-10-27',
            'entry_price' => 1195,
            'exit_price' => 1479.80,
            'pnl_percent' => 23.83,
            'pnl_total' => 2383000,
            'result' => 'trailing_stop',
            'notes' => 'LIVE — sinyal otomatis GABUNGAN',
            'is_real' => false,
        ]);

        $no15mTrade = Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'ticker' => 'BRPT',
            'strategy_label' => 'gabungan',
            'entry_date' => '2026-08-12',
            'exit_date' => '2026-08-26',
            'entry_price' => 1860,
            'exit_price' => 1823,
            'pnl_percent' => -1.99,
            'pnl_total' => -199000,
            'result' => 'stop_loss',
            'notes' => 'LIVE — sinyal otomatis GABUNGAN',
            'is_real' => false,
        ]);

        $realTrade = Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'ticker' => 'BRPT',
            'strategy_label' => 'gabungan',
            'entry_date' => '2026-10-19',
            'exit_date' => '2026-10-27',
            'entry_price' => 1195,
            'exit_price' => 1479.80,
            'pnl_percent' => 23.83,
            'pnl_total' => 2383000,
            'result' => 'trailing_stop',
            'notes' => 'Transaksi riil Stockbit',
            'is_real' => true,
        ]);

        $simTrade = Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'ticker' => 'BRPT',
            'strategy_label' => 'gabungan',
            'entry_date' => '2026-10-19',
            'exit_date' => '2026-10-27',
            'entry_price' => 1195,
            'exit_price' => 1479.80,
            'pnl_percent' => 23.83,
            'pnl_total' => 2383000,
            'result' => 'trailing_stop',
            'notes' => 'SIMULASI BACKTEST historis',
            'is_real' => false,
        ]);

        $this->artisan('trades:restate-honest-pnl', ['--write' => true, '--fee' => '0.8'])
            ->expectsOutputToContain('Selesai (--write): 2 trade forward paper diperbarui')
            ->assertExitCode(0);

        $forwardTrade->refresh();
        // Legacy columns strictly untouched
        $this->assertEquals(1479.80, $forwardTrade->exit_price);
        $this->assertEquals(23.83, $forwardTrade->pnl_percent);
        $this->assertEquals(2383000, $forwardTrade->pnl_total);
        $this->assertSame('trailing_stop', $forwardTrade->result);
        $this->assertSame('2026-10-27', $forwardTrade->exit_date->toDateString());

        // Honest columns accurately populated via exit_engine.py
        $this->assertEquals(1185.0, $forwardTrade->honest_exit_price);
        $this->assertSame('2026-10-20 09:00:00', $forwardTrade->honest_exit_at->format('Y-m-d H:i:s'));
        $this->assertSame('trailing_stop', $forwardTrade->honest_result);
        $this->assertEqualsWithDelta(-0.837, $forwardTrade->honest_pnl_percent, 0.01);
        $this->assertEqualsWithDelta(-1.637, $forwardTrade->honest_pnl_percent_net, 0.01);
        $this->assertEquals(0.8, $forwardTrade->honest_fee_pct);
        $this->assertSame('exit_engine_v1_15m', $forwardTrade->honest_method);
        $this->assertNotNull($forwardTrade->honest_note);
        $this->assertNotNull($forwardTrade->honest_computed_at);

        // Pre-15m trade marked no_15m_data with NULL numbers
        $no15mTrade->refresh();
        $this->assertSame('no_15m_data', $no15mTrade->honest_method);
        $this->assertNull($no15mTrade->honest_exit_price);
        $this->assertNull($no15mTrade->honest_pnl_percent);
        $this->assertNull($no15mTrade->honest_pnl_percent_net);

        // Real and SIMULASI trades strictly skipped
        $realTrade->refresh();
        $this->assertNull($realTrade->honest_method);
        $this->assertNull($realTrade->honest_exit_price);

        $simTrade->refresh();
        $this->assertNull($simTrade->honest_method);
        $this->assertNull($simTrade->honest_exit_price);
    }

    public function test_laporan_and_show_render_honest_pnl_banner_comparison_and_skipped_signals(): void
    {
        $user = $this->user();
        $stock = $this->seedStock('BRPT');

        $trade = Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'ticker' => 'BRPT',
            'strategy_label' => 'gabungan',
            'entry_date' => '2026-10-19',
            'exit_date' => '2026-10-27',
            'entry_price' => 1195,
            'exit_price' => 1479.80,
            'lot_size' => 8300,
            'position_value' => 9918500,
            'pnl_percent' => 23.83,
            'pnl_total' => 2363840,
            'result' => 'trailing_stop',
            'notes' => 'LIVE — sinyal otomatis GABUNGAN',
            'is_real' => false,
            'honest_exit_price' => 1185.0,
            'honest_exit_at' => '2026-10-20 09:00:00',
            'honest_result' => 'trailing_stop',
            'honest_pnl_percent' => -0.837,
            'honest_pnl_percent_net' => -1.637,
            'honest_fee_pct' => 0.8,
            'honest_method' => 'exit_engine_v1_15m',
            'honest_note' => 'lama TS +23.8%, jujur TS -0.8% (net -1.6%)',
            'honest_computed_at' => now(),
        ]);

        SkippedSignal::create([
            'ticker' => 'BUMI',
            'strategy_label' => 'gabungan',
            'trigger_date' => '2026-10-13',
            'entry_date' => '2026-10-14',
            'entry_price' => 125,
            'signal_type' => 'drawdown',
            'reason' => SkippedSignal::REASON_MAX_CONCURRENT,
            'detail' => 'Sudah 3 posisi terbuka',
        ]);

        $laporan = $this->actingAs($user)->get('/trades/laporan');
        $laporan->assertOk();
        $laporan->assertSee('Angka forward sebelum 1 Des 2026 dihitung ulang karena bug mesin exit', false);
        $laporan->assertSee('Forward jujur (setelah biaya)', false);
        $laporan->assertSee('angka lama (termasuk backtest, sebelum restatement):', false);
        $laporan->assertSee('Realized Gain (Jujur Net)', false);
        $laporan->assertSee('Realized Loss (Jujur Net)', false);
        $laporan->assertSee('episode jujur', false);
        $laporan->assertSee('Avg R:R (angka lama)', false);
        $laporan->assertSee('Tercatat (lama)', false);
        $laporan->assertSee('Jujur (setelah biaya)', false);
        $laporan->assertSee('angka lama:', false);
        $laporan->assertSee('Sinyal Dilewati (skipped_signals)', false);
        $laporan->assertSee('max_concurrent', false);

        $show = $this->actingAs($user)->get(route('trades.show', $trade));
        $show->assertOk();
        $show->assertSee('Audit P&amp;L Jujur (15m Kronologis)', false);
        $show->assertSee('lama TS +23.8%, jujur TS -0.8% (net -1.6%)', false);
    }

    public function test_laporan_still_returns_200_when_no_honest_data_exists(): void
    {
        $user = $this->user();
        $stock = $this->seedStock('BUMI');

        Trade::factory()->closeState()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'ticker' => 'BUMI',
            'strategy_label' => 'gabungan',
            'entry_date' => '2026-08-12',
            'exit_date' => '2026-08-15',
            'entry_price' => 150,
            'exit_price' => 165,
            'pnl_percent' => 10.0,
            'pnl_total' => 1000000,
            'result' => 'trailing_stop',
            'honest_method' => null,
            'honest_pnl_percent_net' => null,
        ]);

        $response = $this->actingAs($user)->get('/trades/laporan');
        $response->assertOk();
        $response->assertDontSee('Forward jujur (setelah biaya)', false);
        $response->assertSee('Total Equity (GABUNGAN (resmi))', false);
    }
}
