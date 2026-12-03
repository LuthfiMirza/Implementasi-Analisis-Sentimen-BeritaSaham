<?php

namespace Tests\Feature;

use App\Services\MarketData\YahooLiveBarsService;
use App\Services\Trading\TradeChartService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LiveChartDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:17:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedArchive(): void
    {
        for ($i = 0; $i < 6; $i++) {
            DB::table('intraday_prices')->insert(['stock_code' => 'XTST', 'interval' => '15m',
                'bar_time' => Carbon::parse('2026-12-02 14:45:00')->addMinutes(15 * $i)->toDateTimeString(),
                'open' => 488, 'high' => 492, 'low' => 486, 'close' => 488, 'volume' => 1000, 'source' => 'test',
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function fakeYahoo(): void
    {
        $t = fn (string $s) => Carbon::parse($s, 'Asia/Jakarta')->getTimestamp();
        Http::fake(['*' => Http::response(['chart' => ['result' => [[
            'meta' => ['regularMarketPrice' => 500, 'regularMarketTime' => $t('2026-12-03 10:07:02')],
            // bar berjalan dikirim dua kali: 10:00 (rata interval) dan cuplikan 10:07:02
            'timestamp' => [$t('2026-12-03 09:00:00'), $t('2026-12-03 10:00:00'), $t('2026-12-03 10:07:02')],
            'indicators' => ['quote' => [[
                'open' => [492, 500, 500], 'high' => [510, 505, 500], 'low' => [490, 500, 495],
                'close' => [505, 505, 500], 'volume' => [4000, 200, 0],
            ]]],
        ]]]])]);
    }

    public function test_forming_bar_snapshot_is_merged_into_its_bar(): void
    {
        $this->seedStock('XTST');
        $this->fakeYahoo();

        $r = app(YahooLiveBarsService::class)->fetch('XTST', '15m');

        $this->assertTrue($r['ok']);
        $this->assertSame(['2026-12-03 09:00:00', '2026-12-03 10:00:00'], array_keys($r['bars']));
        $bar = $r['bars']['2026-12-03 10:00:00'];
        $this->assertSame([500.0, 505.0, 495.0, 500.0, 200.0], array_values($bar));
        $this->assertSame('2026-12-03 10:07:02', $r['market_time']);
    }

    public function test_live_payload_appends_new_candles_without_changing_yesterday_or_writing_to_database(): void
    {
        $stock = $this->seedStock('XTST');
        $this->seedArchive();
        $this->fakeYahoo();
        $charts = app(TradeChartService::class);

        $plain = $charts->buildStockPayload($stock, '15m');
        $this->assertCount(6, $plain['candles']);
        $this->assertNull($plain['live']);
        Http::assertNothingSent();

        $live = $charts->buildStockPayload($stock, '15m', true);
        $this->assertCount(8, $live['candles']);
        $this->assertSame($plain['candles'][5], $live['candles'][5]);   // candle penutupan kemarin utuh, tidak diregangkan
        $this->assertEqualsWithDelta(500.0, $live['candles'][7]['close'], 0.001);
        $this->assertSame(500.0, $live['live']['price']);
        $this->assertSame(6, DB::table('intraday_prices')->count());     // arsip riset tidak disentuh
    }

    public function test_live_failure_keeps_archive_chart(): void
    {
        $stock = $this->seedStock('XTST');
        $this->seedArchive();
        Http::fake(['*' => Http::response('down', 500)]);

        $p = app(TradeChartService::class)->buildStockPayload($stock, '15m', true);

        $this->assertCount(6, $p['candles']);
        $this->assertFalse($p['live']['ok']);
    }

    public function test_endpoint_accepts_live_flag_and_page_shows_live_button(): void
    {
        $this->seedStock('XTST');
        $this->seedArchive();
        $this->fakeYahoo();
        $user = $this->user();

        $this->actingAs($user)->getJson('/pola/XTST/chart-data?tf=15m&live=1')->assertOk()->assertJsonPath('live.ok', true)->assertJsonCount(8, 'candles');
        $this->actingAs($user)->get('/pola/XTST')->assertOk()->assertSee('toggleLive()', false);
    }
}
