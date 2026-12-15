<?php

namespace Tests\Feature;

use App\Models\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ArchiveIntradayPricesTest extends TestCase
{
    use RefreshDatabase;

    public function test_archive_intraday_command_stores_15m_bars(): void
    {
        Stock::factory()->create([
            'code' => 'BUMI',
            'is_active' => true,
            'yahoo_symbol' => 'BUMI.JK',
        ]);

        $mockTimestamp = 1794906000; // unix timestamp

        Http::fake([
            'https://query1.finance.yahoo.com/*' => Http::response([
                'chart' => [
                    'result' => [
                        [
                            'timestamp' => [$mockTimestamp],
                            'indicators' => [
                                'quote' => [
                                    [
                                        'open' => [132.0],
                                        'high' => [135.0],
                                        'low' => [130.0],
                                        'close' => [134.0],
                                        'volume' => [1500000],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->artisan('stocks:archive-intraday --days=1 --stock=BUMI --no-index')
            ->assertExitCode(0);

        $this->assertDatabaseHas('intraday_prices', [
            'stock_code' => 'BUMI',
            'interval' => '15m',
            'open' => 132.0,
            'high' => 135.0,
            'low' => 130.0,
            'close' => 134.0,
            'volume' => 1500000,
        ]);

        // Test idempotency on second run
        $this->artisan('stocks:archive-intraday --days=1 --stock=BUMI --no-index')
            ->assertExitCode(0);

        $this->assertSame(1, DB::table('intraday_prices')->where('stock_code', 'BUMI')->count());
    }

    private function okResponse(): array
    {
        return ['chart' => ['result' => [[
            'timestamp' => [1794906000],
            'indicators' => ['quote' => [['open' => [132.0], 'high' => [135.0], 'low' => [130.0], 'close' => [134.0], 'volume' => [1500000]]]],
        ]]]];
    }

    public function test_failed_symbol_is_retried_and_saved(): void
    {
        Stock::factory()->create(['code' => 'BUMI', 'is_active' => true, 'yahoo_symbol' => 'BUMI.JK']);

        Http::fake(['https://query1.finance.yahoo.com/*' => Http::sequence()
            ->push('', 429)                       // putaran pertama: ditolak (throttle)
            ->push($this->okResponse(), 200)]);   // putaran ulang: berhasil

        $this->artisan('stocks:archive-intraday --days=1 --stock=BUMI --no-index --retries=2')->assertExitCode(0);

        $this->assertSame(1, DB::table('intraday_prices')->where('stock_code', 'BUMI')->count());
    }

    public function test_repair_skips_symbols_whose_bars_are_already_complete(): void
    {
        Stock::factory()->create(['code' => 'BUMI', 'is_active' => true, 'yahoo_symbol' => 'BUMI.JK']);
        $day = now('Asia/Jakarta')->toDateString();
        $rows = [];
        for ($i = 0; $i < 24; $i++) {
            $rows[] = ['stock_code' => 'BUMI', 'interval' => '15m', 'bar_time' => $day.' '.sprintf('%02d:%02d:00', 9 + intdiv($i, 4), ($i % 4) * 15),
                'open' => 1, 'high' => 1, 'low' => 1, 'close' => 1, 'volume' => 1, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('intraday_prices')->insert($rows);
        Http::fake();

        $this->artisan('stocks:archive-intraday --days=1 --stock=BUMI --no-index --repair')->assertExitCode(0);

        Http::assertNothingSent();
    }
}
