<?php

namespace Tests\Feature;

use App\Models\IdxDailySummary;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncBsjpLiveCommandTest extends TestCase
{
    private const YESTERDAY = '2026-12-02';

    private const TODAY = '2026-12-03';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Respons Yahoo 3 bar; command menyinkronkan 2 bar terakhir (kemarin & hari ini). */
    private function fakeYahoo(float $todayClose = 130.0): void
    {
        $ts = array_map(
            fn (string $d) => Carbon::parse($d.' 09:00:00', 'Asia/Jakarta')->getTimestamp(),
            ['2026-12-01', self::YESTERDAY, self::TODAY],
        );
        Http::fake(['*' => Http::response(['chart' => ['result' => [[
            'timestamp' => $ts,
            'indicators' => ['quote' => [[
                'open' => [100, 110, 120], 'high' => [105, 118, 135], 'low' => [99, 108, 119],
                'close' => [102, 115, $todayClose], 'volume' => [1000, 2000, 3000],
            ]]],
        ]]]])]);
    }

    private function row(string $code, string $date, string $source): IdxDailySummary
    {
        return IdxDailySummary::create([
            'trade_date' => $date, 'stock_code' => $code, 'previous' => 500, 'open' => 500, 'high' => 520, 'low' => 490,
            'close' => 510, 'volume' => 77_000, 'value' => 39_000_000, 'foreign_buy' => 900, 'foreign_sell' => 100,
            'foreign_net' => 800, 'foreign_net_value' => 408_000, 'source' => $source,
        ]);
    }

    private function find(string $code, string $date): ?IdxDailySummary
    {
        return IdxDailySummary::where('stock_code', $code)->whereDate('trade_date', $date)->first();
    }

    public function test_official_rows_are_never_overwritten_and_today_is_filled_from_yahoo(): void
    {
        $this->seedStock('BBCA');
        $this->row('BBCA', self::YESTERDAY, 'idx_scrape');
        $this->fakeYahoo();

        $this->artisan('trade:sync-bsjp-live')
            ->expectsOutputToContain('1 dilewati karena tanggalnya sudah punya data resmi')
            ->assertSuccessful();

        $old = $this->find('BBCA', self::YESTERDAY);
        $this->assertSame('idx_scrape', $old->source);
        $this->assertEqualsWithDelta(510.0, (float) $old->close, 0.001);
        $this->assertSame(77_000, (int) $old->volume);
        $this->assertSame(800, (int) $old->foreign_net);

        $today = $this->find('BBCA', self::TODAY);
        $this->assertSame('yahoo_live_sync', $today->source);
        $this->assertEqualsWithDelta(130.0, (float) $today->close, 0.001);
        $this->assertEqualsWithDelta(115.0, (float) $today->previous, 0.001);
    }

    public function test_date_with_official_data_gets_no_extra_yahoo_rows(): void
    {
        $this->seedStock('BBCA');
        $this->seedStock('SUSP');   // tidak ada di ringkasan resmi (tidak diperdagangkan)
        $this->row('BBCA', self::TODAY, 'idx_manual');
        $this->fakeYahoo();

        $this->artisan('trade:sync-bsjp-live')->assertSuccessful();

        $this->assertNull($this->find('SUSP', self::TODAY));
        $this->assertSame('idx_manual', $this->find('BBCA', self::TODAY)->source);
        $this->assertSame('yahoo_live_sync', $this->find('SUSP', self::YESTERDAY)->source);   // hari tanpa data resmi tetap diisi
    }

    public function test_rerun_updates_its_own_live_rows_without_duplicates(): void
    {
        $this->seedStock('BBCA');
        $this->row('BBCA', self::TODAY, 'yahoo_live_sync');   // dibuat lewat model (format tanggal berbeda di sqlite)
        $this->fakeYahoo(140.0);

        $this->artisan('trade:sync-bsjp-live')->assertSuccessful();
        $this->artisan('trade:sync-bsjp-live')->assertSuccessful();

        $this->assertSame(1, IdxDailySummary::where('stock_code', 'BBCA')->whereDate('trade_date', self::TODAY)->count());
        $this->assertEqualsWithDelta(140.0, (float) $this->find('BBCA', self::TODAY)->close, 0.001);
        $this->assertSame(1, IdxDailySummary::where('stock_code', 'BBCA')->whereDate('trade_date', self::YESTERDAY)->count());
    }
}
