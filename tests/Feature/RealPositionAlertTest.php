<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\Trade;
use App\Services\Trading\RealPositionAlertService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RealPositionAlertTest extends TestCase
{
    /** @var list<array{0: string, 1: float, 2: float, 3: float}> bar Yahoo: [waktu WIB, high, low, close] */
    private array $bars = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.chat_ids' => ['111']]);
        Carbon::setTestNow(Carbon::parse('2026-12-15 11:00:00', 'Asia/Jakarta'));
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.telegram.org')) {
                return Http::response(['ok' => true]);
            }
            $q = ['open' => [], 'high' => [], 'low' => [], 'close' => [], 'volume' => []];
            $ts = [];
            foreach ($this->bars as [$at, $high, $low, $close]) {
                $ts[] = Carbon::parse($at, 'Asia/Jakarta')->getTimestamp();
                foreach (['open' => $close, 'high' => $high, 'low' => $low, 'close' => $close, 'volume' => 1000] as $k => $v) {
                    $q[$k][] = $v;
                }
            }

            return Http::response(['chart' => ['result' => [['meta' => [], 'timestamp' => $ts, 'indicators' => ['quote' => [$q]]]]]]);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function trade(array $override = [], string $recordedAt = '2026-12-14 10:00:00'): Trade
    {
        $stock = Stock::firstWhere('code', 'XTST') ?? Stock::factory()->create(['code' => 'XTST']);
        $trade = Trade::factory()->create($override + [
            'user_id' => $this->user()->id, 'stock_id' => $stock->id, 'ticker' => 'XTST', 'is_real' => true,
            'status' => 'open', 'entry_price' => 1000, 'stop_loss' => 950, 'target_1' => 1100, 'lot_size' => 3400,
            'entry_date' => '2026-12-14',
        ]);
        DB::table('trades')->where('id', $trade->id)->update([
            'created_at' => Carbon::parse($recordedAt, 'Asia/Jakarta')->timezone(config('app.timezone'))->toDateTimeString(),
        ]);

        return $trade;
    }

    /** @return list<string> isi pesan Telegram yang dikirim */
    private function runAlerts(bool $dryRun = false): array
    {
        Cache::flush();
        app(RealPositionAlertService::class)->run($dryRun);

        return Http::recorded(fn ($r) => str_contains($r->url(), 'api.telegram.org'))
            ->map(fn (array $pair) => $pair[0]['text'])->values()->all();
    }

    public function test_sends_stop_once_and_again_only_when_stop_changes(): void
    {
        $trade = $this->trade();
        $this->bars = [['2026-12-14 11:00:00', 1010, 945, 960]];

        $sent = $this->runAlerts();

        $this->assertCount(1, $sent);
        $this->assertStringContainsString('STOP TERSENTUH: XTST', $sent[0]);
        $this->assertStringContainsString('34 lot', $sent[0]);
        $this->assertStringContainsString('rugi sekitar Rp197.200', $sent[0]);
        $this->assertCount(1, $this->runAlerts());
        $this->assertSame('open', $trade->fresh()->status);

        $trade->update(['stop_loss' => 955]);
        $this->assertCount(2, $this->runAlerts());
    }

    public function test_sends_target(): void
    {
        $this->trade();
        $this->bars = [['2026-12-15 09:05:00', 1105, 1040, 1090]];

        $sent = $this->runAlerts();

        $this->assertCount(1, $sent);
        $this->assertStringContainsString('TARGET TERSENTUH: XTST', $sent[0]);
    }

    public function test_ignores_price_before_the_trade_was_recorded(): void
    {
        $this->trade();
        $this->bars = [['2026-12-14 09:00:00', 1200, 900, 1000], ['2026-12-14 10:05:00', 1010, 990, 1000]];

        $this->assertSame([], $this->runAlerts());
    }

    public function test_trade_recorded_later_is_checked_from_the_day_after_entry(): void
    {
        $this->trade([], '2026-12-15 08:00:00');
        $this->bars = [['2026-12-14 14:00:00', 1010, 900, 1000], ['2026-12-15 09:00:00', 1010, 990, 1000]];

        $this->assertSame([], $this->runAlerts());
    }

    public function test_paper_closed_and_dry_run_send_nothing(): void
    {
        $this->trade(['is_real' => false]);
        $this->trade(['status' => 'closed']);
        $this->bars = [['2026-12-15 09:00:00', 1010, 900, 920]];
        $this->assertSame([], $this->runAlerts());

        $this->trade();
        $this->assertSame([], $this->runAlerts(dryRun: true));
        Storage::disk('local')->assertMissing(RealPositionAlertService::STATE_FILE);
    }

    public function test_command_is_scheduled(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command);

        $this->assertTrue($commands->contains(fn (string $c) => str_contains($c, 'trades:alert-real-positions')));
    }
}
