<?php

namespace Tests\Feature;

use App\Models\NewsArticle;
use App\Models\StockPrice;
use App\Models\User;
use App\Services\Scheduling\RecorderStatusService;
use App\Services\System\SchedulerProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RecorderStatusTest extends TestCase
{
    private const DAYS = ['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-07'];   // Selasa .. Senin

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/recorder_test_'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config([
            'prediction.log_path' => $this->dir.'/prediction.jsonl',
            'recorders.paths' => [
                'basket_log' => $this->dir.'/basket.jsonl',
                'patterns_latest' => $this->dir.'/patterns.json',
                'patterns_stop_latest' => $this->dir.'/patterns_stop.json',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_everything_current_is_reported_ok(): void
    {
        $this->seedRecords(self::DAYS);

        $report = $this->report('2026-12-07 21:00');

        $this->assertSame('ok', $report['overall'], json_encode($report['rows']));
        $this->assertCount(10, $report['rows']);
    }

    public function test_yesterdays_data_is_fine_before_todays_due_time(): void
    {
        $this->seedRecords(array_slice(self::DAYS, 0, 4));

        $this->assertSame('ok', $this->report('2026-12-07 14:00')['overall']);
    }

    public function test_temporary_yahoo_rows_do_not_hide_a_missing_idx_summary(): void
    {
        $this->seedRecords(self::DAYS);
        DB::table('idx_daily_summaries')->where('trade_date', 'like', '2026-12-07%')->update(['source' => 'yahoo_live_sync']);

        $row = $this->row($this->report('2026-12-07 21:00'), 'idx_summary');

        $this->assertSame('late', $row['status']);
        $this->assertStringContainsString('07 Dec', $row['note']);
    }

    public function test_a_gap_in_the_middle_is_flagged(): void
    {
        $this->seedRecords(self::DAYS);
        $this->writeBasket(array_values(array_diff(self::DAYS, ['2026-12-03'])));

        $row = $this->row($this->report('2026-12-07 21:00'), 'basket');

        $this->assertSame('warn', $row['status']);
        $this->assertSame('Bolong: 03 Dec.', $row['note']);
    }

    public function test_weekday_without_prices_is_only_a_warning(): void
    {
        $this->seedRecords(array_slice(self::DAYS, 0, 4));

        $report = $this->report('2026-12-07 21:00');

        $this->assertSame('warn', $this->row($report, 'prices')['status']);
        $this->assertSame('warn', $this->row($report, 'basket')['status']);
        $this->assertSame(0, $report['late']);
    }

    public function test_late_prediction_entries_are_not_counted(): void
    {
        $this->seedRecords(self::DAYS);
        $this->writePredictions(array_slice(self::DAYS, 0, 4), lateDates: ['2026-12-07']);

        $this->assertSame('late', $this->row($this->report('2026-12-07 21:00'), 'prediction_log')['status']);
    }

    public function test_silent_scheduler_is_flagged(): void
    {
        $this->seedRecords(self::DAYS);

        $report = $this->report('2026-12-07 21:00', heartbeat: false);

        $this->assertSame('late', $this->row($report, 'scheduler')['status']);
        $this->assertSame('late', $report['overall']);
    }

    public function test_dashboard_shows_the_panel(): void
    {
        $this->seedStock('BBCA');

        $this->actingAs(User::factory()->create())->get('/dashboard')
            ->assertOk()
            ->assertSee('data-testid="recorder-status"', false)
            ->assertSee('Tebakan harian model');
    }

    private function report(string $at, bool $heartbeat = true): array
    {
        $now = CarbonImmutable::parse($at, 'Asia/Jakarta');
        $this->travelTo($now);
        if ($heartbeat) {
            app(SchedulerProbe::class)->recordHeartbeat();
        }
        NewsArticle::factory()->create(['created_at' => $now->subHour()]);

        return app(RecorderStatusService::class)->report($now);
    }

    private function row(array $report, string $key): array
    {
        return collect($report['rows'])->firstWhere('key', $key);
    }

    private function seedRecords(array $days): void
    {
        $stock = $this->seedStock('AAAA');
        foreach ($days as $day) {
            StockPrice::factory()->create(['stock_id' => $stock->id, 'price_date' => $day, 'interval_type' => '1d', 'source' => 'yahoo']);
            foreach (['15m', '5m'] as $interval) {
                DB::table('intraday_prices')->insert(['stock_code' => 'AAAA', 'interval' => $interval, 'bar_time' => $day.' 16:00:00',
                    'open' => 1, 'high' => 1, 'low' => 1, 'close' => 1, 'volume' => 1, 'source' => 'test']);
            }
            DB::table('idx_daily_summaries')->insert(['trade_date' => $day, 'stock_code' => 'AAAA', 'source' => 'idx_scrape']);
        }
        $this->writePredictions($days);
        $this->writeBasket($days);
        foreach (['patterns', 'patterns_stop'] as $name) {
            File::put($this->dir."/{$name}.json", json_encode(['data_date' => end($days)]));
        }
    }

    private function writePredictions(array $days, array $lateDates = []): void
    {
        $lines = '';
        foreach ([...$days, ...$lateDates] as $day) {
            $lines .= json_encode(['feature_date' => $day, 'status' => 'ok', 'late' => in_array($day, $lateDates, true)])."\n";
        }
        File::put($this->dir.'/prediction.jsonl', $lines);
    }

    private function writeBasket(array $days): void
    {
        File::put($this->dir.'/basket.jsonl', implode('', array_map(fn ($d) => json_encode(['data_date' => $d])."\n", $days)));
    }
}
