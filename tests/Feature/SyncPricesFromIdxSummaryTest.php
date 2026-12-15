<?php

namespace Tests\Feature;

use App\Models\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SyncPricesFromIdxSummaryTest extends TestCase
{
    use RefreshDatabase;

    private function makeStockWithBar(string $code, float $lastClose): int
    {
        $id = Stock::factory()->create(['code' => $code])->id;
        DB::table('stock_prices')->insert(['stock_id' => $id, 'price_date' => '2026-12-07 00:00:00', 'open' => $lastClose, 'high' => $lastClose,
            'low' => $lastClose, 'close' => $lastClose, 'volume' => 1000, 'source' => 'sc0_backfill', 'interval_type' => '1d']);

        return $id;
    }

    private function summary(string $code, string $date, array $v): void
    {
        DB::table('idx_daily_summaries')->insert(['trade_date' => $date, 'stock_code' => $code, 'previous' => $v['previous'], 'open' => $v['open'],
            'high' => $v['high'], 'low' => $v['low'], 'close' => $v['close'], 'volume' => $v['volume'], 'source' => 'idx_scrape']);
    }

    public function test_it_adds_new_days_fills_missing_open_and_is_idempotent(): void
    {
        $id = $this->makeStockWithBar('AAAA', 100);
        $this->summary('AAAA', '2026-12-07', ['previous' => 99, 'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100, 'volume' => 1000]);
        $this->summary('AAAA', '2026-12-08', ['previous' => 100, 'open' => 0, 'high' => 104, 'low' => 99, 'close' => 103, 'volume' => 5000]);

        $this->artisan('prices:sync-idx-summary --write')->assertExitCode(0);

        $row = DB::table('stock_prices')->where('stock_id', $id)->where('price_date', '2026-12-08 00:00:00')->first();
        $this->assertSame('idx_summary', $row->source);
        $this->assertEquals(100.0, (float) $row->open);   // open=0 -> penutupan kemarin (dalam rentang low-high)
        $this->assertEquals(103.0, (float) $row->close);

        $this->artisan('prices:sync-idx-summary --write')->assertExitCode(0);
        $this->assertSame(2, DB::table('stock_prices')->where('stock_id', $id)->count());
    }

    public function test_it_skips_codes_whose_last_close_does_not_match_idx_possible_split(): void
    {
        $id = $this->makeStockWithBar('BBBB', 100);
        $this->summary('BBBB', '2026-12-07', ['previous' => 400, 'open' => 400, 'high' => 410, 'low' => 395, 'close' => 400, 'volume' => 1000]);
        $this->summary('BBBB', '2026-12-08', ['previous' => 400, 'open' => 402, 'high' => 405, 'low' => 399, 'close' => 404, 'volume' => 5000]);

        $this->artisan('prices:sync-idx-summary --write')->assertExitCode(0);

        $this->assertSame(1, DB::table('stock_prices')->where('stock_id', $id)->count());
    }
}
