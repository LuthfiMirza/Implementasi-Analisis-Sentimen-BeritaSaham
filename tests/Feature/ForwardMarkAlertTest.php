<?php

namespace Tests\Feature;

use App\Models\ChartAnnotation;
use App\Models\Trade;
use App\Services\Trading\ForwardMarkAlertService;
use App\Services\Trading\ForwardMarkTradeSyncService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ForwardMarkAlertTest extends TestCase
{
    private const DAY = '2026-12-03';

    /** @var list<array{0: string, 1: float, 2: float, 3: float, 4: float}> bar Yahoo berjalan: [jam, o, h, l, c] */
    private array $yahooBars = [];

    private bool $yahooDown = false;

    private int $telegramStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.chat_ids' => ['111', null]]);
        Carbon::setTestNow(Carbon::parse(self::DAY.' 11:00:00', 'Asia/Jakarta'));
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                return Http::response(['ok' => $this->telegramStatus === 200], $this->telegramStatus);
            }
            if ($this->yahooDown) {
                return Http::response('down', 500);
            }
            $q = ['open' => [], 'high' => [], 'low' => [], 'close' => [], 'volume' => []];
            $ts = [];
            foreach ($this->yahooBars as [$t, $o, $h, $l, $c]) {
                $ts[] = Carbon::parse(self::DAY.' '.$t, 'Asia/Jakarta')->getTimestamp();
                foreach (['open' => $o, 'high' => $h, 'low' => $l, 'close' => $c, 'volume' => 1000] as $k => $v) {
                    $q[$k][] = $v;
                }
            }

            return Http::response(['chart' => ['result' => [['meta' => [], 'timestamp' => $ts, 'indicators' => ['quote' => [$q]]]]]]);
        });
        $this->seedStock('XTST');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function mark(float $price = 100, ?string $placedAt = null): ChartAnnotation
    {
        $a = ChartAnnotation::create(['user_id' => $this->user()->id, 'stock_code' => 'XTST', 'kind' => 'buy', 'timeframe' => '5m',
            'bar_date' => self::DAY, 'bar_time' => self::DAY.' 09:00:00', 'price' => $price, 'note' => 'higher-low']);
        DB::table('chart_annotations')->where('id', $a->id)->update(['created_at' => $placedAt ?? self::DAY.' 10:00:00']);

        return $a->fresh();
    }

    /** @return list<string> */
    private function run_(bool $dryRun = false): array
    {
        Cache::flush();   // bar Yahoo di-cache 20 detik

        return app()->make(ForwardMarkAlertService::class)->run($dryRun);
    }

    /** @return list<string> isi pesan Telegram yang dikirim */
    private function telegrams(): array
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), 'api.telegram.org'))->map(fn ($pair) => $pair[0]['text'])->values()->all();
    }

    public function test_pullback_smaller_than_locked_five_percent_sends_nothing(): void
    {
        $this->mark();
        // puncak +4%, mundur 3,8%: aturan 2%/3,5% lama akan bunyi, aturan terkunci tidak
        $this->yahooBars = [['09:00', 100, 101, 99, 100], ['09:05', 100, 104, 100, 103], ['09:10', 103, 103, 100, 100]];

        $lines = $this->run_();

        $this->assertSame([], $this->telegrams());
        $this->assertStringContainsString('level jual 98', $lines[0]);
    }

    public function test_exit_on_running_bars_is_sent_once_without_closing_the_trade(): void
    {
        $a = $this->mark();
        $this->yahooBars = [['09:00', 100, 101, 99, 100], ['09:05', 100, 104, 100, 103], ['09:10', 103, 103, 97, 98]];
        $trade = Trade::factory()->create(['ticker' => 'XTST', 'strategy_label' => ForwardMarkTradeSyncService::LABEL,
            'status' => 'open', 'is_real' => false, 'notes' => "PAPER [tanda#{$a->id}]"]);

        $this->run_();
        $this->run_();

        $sent = $this->telegrams();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('TITIK JUAL TERCAPAI: XTST', $sent[0]);
        $this->assertStringContainsString('Rp98', $sent[0]);   // puncak 104 x 95% = 98,8 -> fraksi 98
        $this->assertStringNotContainsString('otomatis ditutup', $sent[0]);
        $this->assertSame('open', $trade->fresh()->status);
        $this->assertSame(0, DB::table('intraday_prices')->count());
    }

    public function test_tightening_after_ten_percent_is_announced_once_then_exit_uses_the_tight_level(): void
    {
        $this->mark();
        $this->yahooBars = [['09:00', 100, 101, 99, 100], ['09:05', 100, 112, 100, 111]];
        $this->run_();
        $this->run_();

        $this->assertCount(1, $this->telegrams());
        $this->assertStringContainsString('TRAILING DIRAPATKAN', $this->telegrams()[0]);
        $this->assertStringContainsString('Rp109', $this->telegrams()[0]);   // 112 x 97,5% = 109,2

        $this->yahooBars[] = ['09:10', 111, 111, 108, 108];
        $this->run_();

        $this->assertCount(2, $this->telegrams());
        $this->assertStringContainsString('+9.00%', $this->telegrams()[1]);
    }

    public function test_archive_bars_alone_still_work_when_live_data_fails(): void
    {
        $this->mark();
        $this->yahooDown = true;
        foreach ([['09:00', 100, 101, 99, 100], ['09:05', 100, 100, 94, 94]] as [$t, $o, $h, $l, $c]) {
            DB::table('intraday_prices')->insert(['stock_code' => 'XTST', 'interval' => '5m', 'bar_time' => self::DAY." {$t}:00",
                'open' => $o, 'high' => $h, 'low' => $l, 'close' => $c, 'volume' => 1, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        }

        $lines = $this->run_();

        $this->assertCount(1, $this->telegrams());
        $this->assertStringContainsString('data live gagal', $lines[0]);
    }

    public function test_dry_run_and_failed_delivery_are_not_recorded_as_sent(): void
    {
        $this->mark();
        $this->yahooBars = [['09:00', 100, 101, 99, 100], ['09:05', 100, 100, 94, 94]];

        $this->run_(true);
        $this->assertSame([], $this->telegrams());
        Storage::disk('local')->assertMissing(ForwardMarkAlertService::STATE_FILE);

        $this->telegramStatus = 500;
        $this->run_();
        Storage::disk('local')->assertMissing(ForwardMarkAlertService::STATE_FILE);

        $this->telegramStatus = 200;
        $this->run_();
        $this->run_();
        $this->assertCount(2, $this->telegrams());   // satu gagal + satu berhasil, lalu berhenti
    }

    public function test_marks_that_are_not_forward_tests_or_closed_on_an_earlier_day_are_ignored(): void
    {
        $this->yahooBars = [['09:00', 100, 101, 99, 100], ['09:05', 100, 100, 94, 94]];
        $this->mark(100, '2026-12-20 10:00:00');          // dipasang jauh sesudahnya: bukan uji maju
        $closed = $this->mark();
        Trade::factory()->create(['ticker' => 'XTST', 'strategy_label' => ForwardMarkTradeSyncService::LABEL, 'status' => 'closed',
            'exit_date' => '2026-12-02 15:00:00', 'is_real' => false, 'notes' => "PAPER [tanda#{$closed->id}]"]);

        $this->artisan('trades:alert-forward-marks')->expectsOutputToContain('Tidak ada tanda uji maju')->assertSuccessful();

        $this->assertSame([], $this->telegrams());
    }

    public function test_command_is_scheduled_during_market_hours(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'trades:alert-forward-marks'));

        $this->assertNotNull($event);
        $this->assertSame('*/15 * * * 1-5', $event->expression);
    }
}
