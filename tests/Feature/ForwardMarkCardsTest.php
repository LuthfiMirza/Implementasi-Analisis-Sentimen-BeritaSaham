<?php

namespace Tests\Feature;

use App\Models\ChartAnnotation;
use App\Models\Trade;
use App\Services\Trading\ForwardMarkTradeSyncService;
use App\Services\Trading\TradeChartService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Kartu & garis chart trade tanda manual harus mengikuti aturan jual terkunci, bukan stop/target generik. */
class ForwardMarkCardsTest extends TestCase
{
    private const DAY = '2026-12-03';

    /** @var list<array{0: string, 1: float, 2: float, 3: float, 4: float}> */
    private array $bars = [['09:00', 268, 270, 266, 268], ['09:05', 268, 282, 268, 280], ['09:10', 280, 280, 276, 278]];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse(self::DAY.' 11:00:00', 'Asia/Jakarta'));
        Http::fake(function ($request) {
            if (! str_contains($request->url(), 'finance.yahoo.com')) {
                return Http::response('', 404);
            }
            $ts = [];
            $q = ['open' => [], 'high' => [], 'low' => [], 'close' => [], 'volume' => []];
            foreach ($this->bars as [$t, $o, $h, $l, $c]) {
                $ts[] = Carbon::parse(self::DAY.' '.$t, 'Asia/Jakarta')->getTimestamp();
                foreach (['open' => $o, 'high' => $h, 'low' => $l, 'close' => $c, 'volume' => 1000] as $k => $v) {
                    $q[$k][] = $v;
                }
            }

            return Http::response(['chart' => ['result' => [['meta' => ['regularMarketPrice' => 278], 'timestamp' => $ts, 'indicators' => ['quote' => [$q]]]]]]);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function trade(int $userId): Trade
    {
        $stock = $this->seedStock('XTST');

        return Trade::factory()->create([
            'user_id' => $userId, 'stock_id' => $stock->id, 'ticker' => 'XTST', 'strategy_label' => ForwardMarkTradeSyncService::LABEL,
            'entry_price' => 268, 'stop_loss' => 254, 'target_1' => 0, 'lot_size' => 100, 'quantity' => 100, 'status' => 'open',
            'entry_date' => self::DAY, 'trade_date' => self::DAY, 'is_real' => false,
            'indicators_snapshot' => ['bar_time' => self::DAY.' 09:00:00'],
        ]);
    }

    public function test_chart_levels_follow_the_locked_rule_including_the_entry_day_and_have_no_target(): void
    {
        $trade = $this->trade($this->user()->id);

        $levels = app(TradeChartService::class)->buildChartPayload($trade, '1d')['levels'];

        $this->assertSame('tanda_manual', $levels['rule']);
        $this->assertEqualsWithDelta(282.0, $levels['peak_price'], 0.001);
        $this->assertEqualsWithDelta(266.0, $levels['stop_loss'], 0.001);   // 282 x 95% = 267,9 -> fraksi 266
        $this->assertNull($levels['target_1']);
        $this->assertFalse($levels['trailing_active']);
        $this->assertSame('LEVEL JUAL', $levels['stop_title']);
        $this->assertEqualsWithDelta(254.0, $levels['mark']['initial_stop'], 0.001);
        $this->assertEqualsWithDelta(296.0, $levels['mark']['tighten_price'], 0.001);
        $this->assertNull($levels['mark']['exit']);
    }

    public function test_buy_arrow_sits_on_the_marked_candle(): void
    {
        $trade = $this->trade($this->user()->id);
        foreach (['14:45', '15:00', '15:15', '15:30', '15:45'] as $t) {   // chart intraday butuh minimal 5 bar arsip
            DB::table('intraday_prices')->insert(['stock_code' => 'XTST', 'interval' => '15m', 'bar_time' => "2026-12-02 {$t}:00",
                'open' => 268, 'high' => 270, 'low' => 266, 'close' => 268, 'volume' => 1, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->bars = [['09:00', 268, 270, 266, 268], ['09:15', 268, 282, 268, 280], ['09:30', 280, 280, 276, 278]];

        $p = app(TradeChartService::class)->buildChartPayload($trade, '15m', true);

        $buy = collect($p['markers'])->first(fn (array $m) => str_starts_with($m['text'], 'BUY'));
        $this->assertSame(Carbon::parse(self::DAY.' 09:00:00', 'UTC')->timestamp, $buy['time']);
    }

    public function test_reached_exit_is_shown_and_trade_stays_open(): void
    {
        $trade = $this->trade($this->user()->id);
        $this->bars[] = ['09:15', 276, 276, 264, 264];

        $levels = app(TradeChartService::class)->buildChartPayload($trade, '1d')['levels'];

        $this->assertSame('TITIK JUAL TERCAPAI', $levels['stop_title']);
        $this->assertEqualsWithDelta(266.0, $levels['mark']['exit']['price'], 0.001);
        $this->assertSame('open', $trade->fresh()->status);
    }

    public function test_other_strategies_keep_their_generic_levels(): void
    {
        $stock = $this->seedStock('XTST');
        $trade = Trade::factory()->create(['stock_id' => $stock->id, 'ticker' => 'XTST', 'strategy_label' => 'gabungan',
            'entry_price' => 268, 'stop_loss' => 258, 'target_1' => 0, 'status' => 'open', 'entry_date' => self::DAY]);

        $levels = app(TradeChartService::class)->buildChartPayload($trade, '1d')['levels'];

        $this->assertArrayNotHasKey('rule', $levels);
        $this->assertEqualsWithDelta(281.4, $levels['target_1'], 0.001);
    }

    public function test_pages_show_sell_level_instead_of_target(): void
    {
        $user = $this->user();
        $trade = $this->trade($user->id);

        $this->actingAs($user)->get(route('trades.show', $trade))->assertOk()
            ->assertSee('Tanpa target')->assertSee('Puncak sejak beli')->assertDontSee('Hard Stop Loss');
        $this->actingAs($user)->get(route('trades.index'))->assertOk()->assertSee('Level Jual')->assertSee('tanpa target');

        $position = $this->actingAs($user)->getJson(route('trades.live-data'))->assertOk()->json('positions.0');
        $this->assertEqualsWithDelta(266.0, $position['trailing_sl'], 0.001);
        $this->assertEqualsWithDelta(282.0, $position['peak_since_entry'], 0.001);
        $this->assertSame('Jarak ke Level Jual', $position['stop_label']);
        $this->assertFalse($position['has_time_target']);
    }

    public function test_trailing_endpoint_uses_running_bars_only_for_forward_marks_in_live_mode(): void
    {
        $user = $this->user();
        $this->seedStock('XTST');
        $a = ChartAnnotation::create(['user_id' => $user->id, 'stock_code' => 'XTST', 'kind' => 'buy', 'timeframe' => '5m',
            'bar_date' => self::DAY, 'bar_time' => self::DAY.' 09:00:00', 'price' => 268]);
        DB::table('chart_annotations')->where('id', $a->id)->update(['created_at' => self::DAY.' 10:00:00']);
        $url = route('chart-annotations.trailing', ['code' => 'XTST', 'pct' => 5, 'tight_after' => 10, 'tight_pct' => 2.5]);

        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonPath("results.{$a->id}", null);
        $this->actingAs($user)->getJson($url.'&live=1')->assertOk()->assertJsonPath("results.{$a->id}.stop_now", 266)
            ->assertJsonPath("locked.{$a->id}.peak.price", 282);
    }
}
