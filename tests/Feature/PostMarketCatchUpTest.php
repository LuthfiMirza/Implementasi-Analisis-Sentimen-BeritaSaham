<?php

namespace Tests\Feature;

use App\Models\StockPrice;
use App\Services\Scheduling\PostMarketCatchUpService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PostMarketCatchUpTest extends TestCase
{
    private const DAY = '2026-12-02';   // Rabu

    private string $storage;

    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/catchup_test_'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app/forward_basket');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /** Runner palsu: mencatat command, dan bisa "menghasilkan data" seperti command aslinya. */
    private function service(array $effects = []): PostMarketCatchUpService
    {
        return new PostMarketCatchUpService(function (string $cmd) use ($effects) {
            $this->ran[] = $cmd;
            foreach ($effects as $needle => $fx) {
                if ($cmd === $needle) {
                    $fx();
                }
            }

            return 0;
        });
    }

    private function at(string $hm): Carbon
    {
        return Carbon::parse(self::DAY.' '.$hm, 'Asia/Jakarta');
    }

    private function daily(string $date, int $n = 5): void
    {
        for ($i = 0; $i < $n; $i++) {
            $stock = $this->seedStock('S'.$i.substr(md5($date), 0, 3));
            StockPrice::factory()->create(['stock_id' => $stock->id, 'price_date' => $date, 'interval_type' => '1d', 'source' => 'yahoo']);
        }
    }

    private function bar(string $interval, string $time): void
    {
        DB::table('intraday_prices')->insert(['stock_code' => 'IHSG', 'interval' => $interval, 'bar_time' => $time,
            'open' => 1, 'high' => 1, 'low' => 1, 'close' => 1, 'volume' => 1, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function basketLog(string $date): void
    {
        File::append($this->storage.'/app/forward_basket/log.jsonl', json_encode(['portfolio' => 'FWD-R6', 'data_date' => $date])."\n");
    }

    public function test_nothing_runs_before_due_time_or_when_everything_is_present(): void
    {
        $this->daily('2026-12-01');
        $this->assertSame([], $this->service()->run($this->at('15:20')));
        $this->assertSame([], $this->ran);

        $this->daily(self::DAY);
        $this->bar('15m', self::DAY.' 16:00:00');
        $this->bar('5m', self::DAY.' 16:10:00');
        $this->basketLog(self::DAY);
        $this->service()->run($this->at('21:00'));
        $this->assertSame([], $this->ran);
    }

    public function test_missed_evening_is_caught_up_in_order_like_2_dec(): void
    {
        $this->daily('2026-12-01');   // hanya data kemarin: semua job sore terlewat

        $svc = $this->service([
            'stocks:fetch-history --days=1' => fn () => $this->daily(self::DAY),
            'stocks:archive-intraday --days=5' => fn () => $this->bar('15m', self::DAY.' 16:00:00'),
            'stocks:archive-intraday --days=5 --interval=5m' => fn () => $this->bar('5m', self::DAY.' 16:10:00'),
            'research:forward-basket' => fn () => $this->basketLog(self::DAY),
        ]);

        // bangun 18:23 (sebelum jatuh tempo forward-basket 19:20)
        $svc->run($this->at('18:23'));
        $this->assertSame([
            'stocks:fetch-history --days=1',
            'stocks:archive-intraday --days=5',
            'stocks:archive-intraday --days=5 --interval=5m',
            'trades:sync-forward-marks',
        ], $this->ran);

        $this->ran = [];
        $svc->run($this->at('18:24'));
        $this->assertSame([], $this->ran);   // data sudah ada, tidak diulang

        $svc->run($this->at('19:25'));
        $this->assertSame(['research:forward-basket'], $this->ran);
        $this->assertTrue($svc->basketLogged(self::DAY));
    }

    public function test_holiday_without_daily_data_only_retries_fetch_history_three_times_spaced(): void
    {
        $this->daily('2026-12-01');
        $svc = $this->service();   // fetch-history tidak menghasilkan data (libur)

        foreach (['16:00', '16:10', '16:31', '17:05', '17:40', '22:00'] as $t) {
            $svc->run($this->at($t));
        }
        $this->assertSame(array_fill(0, 3, 'stocks:fetch-history --days=1'), $this->ran);   // 16:00, 16:31, 17:05
        $this->assertFileExists($this->storage.'/app/scheduler_catchup/'.self::DAY.'.json');
    }

    public function test_session1_bars_alone_do_not_count_as_archived(): void
    {
        $this->daily('2026-12-01');
        $this->daily(self::DAY);
        $this->bar('15m', self::DAY.' 12:00:00');   // arsip 12:10 sesi 1 saja

        $this->assertFalse($this->service()->intradayComplete('15m', self::DAY));
        $this->bar('15m', self::DAY.' 15:45:00');
        $this->assertTrue($this->service()->intradayComplete('15m', self::DAY));
    }

    public function test_weekend_does_nothing_and_command_is_scheduled_every_minute_in_the_evening(): void
    {
        $this->assertSame([], $this->service()->run(Carbon::parse('2026-12-05 19:00', 'Asia/Jakarta')));

        $this->artisan('scheduler:catch-up', ['--dry-run' => true])->assertSuccessful();

        $e = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'scheduler:catch-up'));
        $this->assertNotNull($e);
        $this->assertSame('* * * * 1-5', $e->expression);
        $this->assertTrue($e->runInBackground);
    }
}
