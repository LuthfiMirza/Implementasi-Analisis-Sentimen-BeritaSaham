<?php

namespace Tests\Feature;

use App\Models\ChartAnnotation;
use App\Models\StockPrice;
use App\Services\Trading\ChartTrailingStopService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChartTrailingStopTest extends TestCase
{
    /** @param list<array{0: string, 1: float, 2: float, 3: float, 4: float}> $bars [time, o, h, l, c] */
    private function intraday(string $code, array $bars, string $interval = '5m'): void
    {
        foreach ($bars as [$t, $o, $h, $l, $c]) {
            DB::table('intraday_prices')->insert(['stock_code' => $code, 'interval' => $interval, 'bar_time' => $t,
                'open' => $o, 'high' => $h, 'low' => $l, 'close' => $c, 'volume' => 1000, 'source' => 'test',
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_tick_floor_follows_idx_price_bands(): void
    {
        $this->assertSame(103.0, ChartTrailingStopService::tickFloor(103.88));
        $this->assertSame(498.0, ChartTrailingStopService::tickFloor(499.5));
        $this->assertSame(1995.0, ChartTrailingStopService::tickFloor(1999));
        $this->assertSame(4990.0, ChartTrailingStopService::tickFloor(4999));
        $this->assertSame(9975.0, ChartTrailingStopService::tickFloor(9999));
    }

    public function test_trails_from_peak_and_sells_when_low_touches_stop(): void
    {
        $this->intraday('XTST', [
            ['2026-11-04 09:00:00', 100, 101, 99, 100],   // terisi di 100
            ['2026-11-04 09:05:00', 100, 106, 100, 105],  // puncak 106 -> stop 2% = floor(103,88) = 103
            ['2026-11-04 09:10:00', 105, 110, 103, 104],  // low sentuh 103 -> jual 103 (high 110 di bar ini tidak dihitung)
            ['2026-11-04 09:15:00', 104, 120, 104, 119],
        ]);

        $r = app(ChartTrailingStopService::class)->simulate('XTST', '2026-11-04', null, 100, 2);

        $this->assertSame('5m', $r['source']);
        $this->assertSame('2026-11-04 09:00:00', $r['fill_time']);
        $this->assertEqualsWithDelta(106, $r['peak']['price'], 0.001);
        $this->assertEqualsWithDelta(103, $r['exit']['price'], 0.001);
        $this->assertSame('2026-11-04 09:10:00', $r['exit']['time']);
        $this->assertEqualsWithDelta(3.0, $r['exit']['pct'], 0.001);
        $this->assertFalse($r['open']);
        $this->assertSame([98.0, 103.0], array_column($r['path'], 'stop'));
    }

    public function test_gap_down_sells_at_open_and_entry_time_is_respected(): void
    {
        $this->intraday('XTST', [
            ['2026-11-04 09:00:00', 100, 100, 95, 96],    // sebelum jam tanda: diabaikan walau mencakup harga
            ['2026-11-04 10:00:00', 96, 100, 96, 100],    // terisi di sini (tanda jam 10:00)
            ['2026-11-04 10:05:00', 100, 110, 100, 110],  // puncak 110 -> stop 5% = 104
            ['2026-11-05 09:00:00', 101, 102, 99, 100],   // buka gap di bawah stop -> jual di open 101
        ]);

        $r = app(ChartTrailingStopService::class)->simulate('XTST', '2026-11-04', '2026-11-04 10:00:00', 100, 5);

        $this->assertSame('2026-11-04 10:00:00', $r['fill_time']);
        $this->assertEqualsWithDelta(101, $r['exit']['price'], 0.001);
        $this->assertTrue($r['exit']['gap']);
    }

    public function test_close_trigger_and_open_position(): void
    {
        $this->intraday('XTST', [
            ['2026-11-04 09:00:00', 100, 100, 100, 100],
            ['2026-11-04 09:05:00', 100, 110, 100, 109],  // stop 2% = 107
            ['2026-11-04 09:10:00', 109, 109, 106, 108],  // low di bawah stop, tapi close 108 > 107: tetap pegang
        ]);

        $r = app(ChartTrailingStopService::class)->simulate('XTST', '2026-11-04', null, 100, 2, 'close');

        $this->assertTrue($r['open']);
        $this->assertNull($r['exit']);
        $this->assertEqualsWithDelta(107, $r['stop_now'], 0.001);
    }

    public function test_tiered_trailing_tightens_after_profit_threshold(): void
    {
        $this->intraday('XTST', [
            ['2026-11-04 09:00:00', 100, 100, 100, 100],
            ['2026-11-04 09:05:00', 100, 105, 100, 104],  // puncak 105 < +10%: tetap 5% -> stop 99
            ['2026-11-04 09:10:00', 104, 112, 104, 111],  // puncak 112 >= +10%: rapat 2% -> stop floor(109,76) = 109
            ['2026-11-04 09:15:00', 111, 111, 109, 110],  // low sentuh 109 -> jual
        ]);
        $svc = app(ChartTrailingStopService::class);

        $plain = $svc->simulate('XTST', '2026-11-04', null, 100, 5);
        $this->assertTrue($plain['open']);                 // 5% biasa: stop 106, belum kena
        $this->assertEqualsWithDelta(106, $plain['stop_now'], 0.001);
        $this->assertNull($plain['tiered']);

        $tiered = $svc->simulate('XTST', '2026-11-04', null, 100, 5, 'low', 10, 2);
        $this->assertEqualsWithDelta(109, $tiered['exit']['price'], 0.001);
        $this->assertSame('2026-11-04 09:15:00', $tiered['exit']['time']);
        $this->assertSame('2026-11-04 09:10:00', $tiered['tiered']['since']);
        $this->assertSame([95.0, 99.0, 109.0], array_column($tiered['path'], 'stop'));
    }

    public function test_activated_trailing_waits_for_profit_and_uses_initial_stop(): void
    {
        $this->intraday('XTST', [
            ['2026-11-04 09:00:00', 200, 200, 200, 200],  // beli 200 (fraksi Rp2)
            ['2026-11-04 09:05:00', 200, 201, 197, 199],  // puncak 201 < +1% (202): belum aktif; stop awal 2% = 196, low 197 aman
            ['2026-11-04 09:10:00', 199, 210, 199, 209],  // puncak 210 >= 202: aktif, trailing 2% -> floor(205,8) = 204
            ['2026-11-04 09:15:00', 209, 209, 204, 205],  // low sentuh 204 -> jual
        ]);
        $svc = app(ChartTrailingStopService::class);

        $r = $svc->simulate('XTST', '2026-11-04', null, 200, 2, 'low', null, null, 1, 2);
        $this->assertSame([196.0, 204.0], array_column($r['path'], 'stop'));
        $this->assertSame('2026-11-04 09:10:00', $r['activation']['since']);
        $this->assertEqualsWithDelta(204, $r['exit']['price'], 0.001);

        // tanpa aktivasi, trailing 2% langsung: stop 196 lalu naik 196 (puncak 201 -> 196,98) -> sama, lalu 204
        $plain = $svc->simulate('XTST', '2026-11-04', null, 200, 2);
        $this->assertNull($plain['activation']);

        // aktivasi tanpa stop awal: tidak ada stop sampai aktif
        $none = $svc->simulate('XTST', '2026-11-04', null, 200, 2, 'low', null, null, 1, null);
        $this->assertSame([204.0], array_column($none['path'], 'stop'));
    }

    public function test_activated_trailing_initial_stop_hit_before_activation(): void
    {
        $this->intraday('XTST', [
            ['2026-11-04 09:00:00', 100, 100, 100, 100],
            ['2026-11-04 09:05:00', 100, 100, 97, 97],    // stop awal 2% = 98 kena sebelum sempat +1%
        ]);
        $r = app(ChartTrailingStopService::class)->simulate('XTST', '2026-11-04', null, 100, 2, 'low', null, null, 1, 2);
        $this->assertEqualsWithDelta(98, $r['exit']['price'], 0.001);
        $this->assertNull($r['activation']['since']);
    }

    public function test_breakeven_floor_after_activation(): void
    {
        $this->intraday('XTST', [
            ['2026-11-04 09:00:00', 100, 100, 100, 100],
            ['2026-11-04 09:05:00', 100, 101, 100, 101],  // puncak 101 = +1%: aktif; trailing 2% = 98, impas -> stop 100
            ['2026-11-04 09:10:00', 101, 101, 99, 99],    // low 99 sentuh stop 100 -> jual impas 100
        ]);
        $svc = app(ChartTrailingStopService::class);

        $be = $svc->simulate('XTST', '2026-11-04', null, 100, 2, 'low', null, null, 1, 2, true);
        $this->assertEqualsWithDelta(100, $be['exit']['price'], 0.001);
        $this->assertEqualsWithDelta(0.0, $be['exit']['pct'], 0.001);
        $this->assertTrue($be['activation']['breakeven']);

        // tanpa impas: stop 98 (dari puncak 101), low 99 tidak kena
        $plain = $svc->simulate('XTST', '2026-11-04', null, 100, 2, 'low', null, null, 1, 2);
        $this->assertTrue($plain['open']);
        $this->assertEqualsWithDelta(98, $plain['stop_now'], 0.001);
    }

    public function test_position_box_exits_on_trailing_before_target(): void
    {
        $this->intraday('XTST', [
            ['2026-11-30 15:00:00', 100, 100, 100, 100],
            ['2026-11-30 15:05:00', 100, 105, 100, 104],  // puncak 105 -> trailing 2% = 102
            ['2026-12-01 09:00:00', 104, 104, 101, 103],  // low 101 sentuh 102 -> keluar trailing
            ['2026-12-01 09:05:00', 103, 112, 103, 111],  // (target 110 baru kena di sini)
        ]);
        $svc = app(ChartTrailingStopService::class);

        $r = $svc->simulatePosition('XTST', '2026-11-30', null, 100, 110, 95, 2, '2026-12-01 10:00:00');
        $this->assertSame('trail', $r['exit']['reason']);
        $this->assertEqualsWithDelta(102, $r['exit']['price'], 0.001);
        $this->assertSame('2026-12-01 09:00:00', $r['exit']['time']);

        $noTrail = $svc->simulatePosition('XTST', '2026-11-30', null, 100, 110, 95, 0, '2026-12-01 10:00:00');
        $this->assertSame('tp', $noTrail['exit']['reason']);
        $this->assertEqualsWithDelta(110, $noTrail['exit']['price'], 0.001);

        $short = $svc->simulatePosition('XTST', '2026-11-30', null, 100, 110, 95, 0, '2026-11-30');
        $this->assertSame('end', $short['exit']['reason']);
        $this->assertEqualsWithDelta(104, $short['exit']['price'], 0.001);
    }

    public function test_position_box_stop_checked_before_target_in_same_bar(): void
    {
        $this->intraday('XTST', [
            ['2026-11-04 09:00:00', 100, 100, 100, 100],
            ['2026-11-04 09:05:00', 100, 111, 94, 105],   // kena target 110 dan stop 95 di bar yang sama -> stop
        ]);
        $r = app(ChartTrailingStopService::class)->simulatePosition('XTST', '2026-11-04', null, 100, 110, 95, null, null);
        $this->assertSame('sl', $r['exit']['reason']);
        $this->assertEqualsWithDelta(95, $r['exit']['price'], 0.001);
    }

    public function test_positions_endpoint_returns_own_boxes(): void
    {
        $user = $this->user();
        $this->intraday('XTST', [['2026-11-04 09:00:00', 100, 100, 100, 100], ['2026-11-04 09:05:00', 100, 111, 100, 110]]);
        $box = ChartAnnotation::create(['user_id' => $user->id, 'stock_code' => 'XTST', 'kind' => 'position', 'timeframe' => '15m',
            'bar_date' => '2026-11-04', 'price' => 100, 'meta' => ['tp' => 105, 'sl' => 97, 'trail_pct' => 2, 'end_date' => '2026-11-10']]);
        ChartAnnotation::create(['user_id' => $this->user()->id, 'stock_code' => 'XTST', 'kind' => 'position', 'timeframe' => '15m',
            'bar_date' => '2026-11-04', 'price' => 100, 'meta' => ['tp' => 105, 'sl' => 97]]);

        $json = $this->actingAs($user)->getJson('/chart-annotations/positions?code=xtst')->assertOk()->json();
        $this->assertSame([(string) $box->id], array_map('strval', array_keys($json['results'])));
        $this->assertSame('tp', $json['results'][$box->id]['exit']['reason']);
    }

    public function test_preload_gives_the_same_results_without_requerying_per_mark(): void
    {
        $stock = $this->seedStock('XPRE');
        foreach ([['2026-11-02', 100, 102, 98, 100, 'test'], ['2026-11-03', 100, 120, 100, 118, 'test'], ['2026-11-04', 118, 118, 100, 101, 'test'],
            ['2026-11-09', 101, 103, 90, 92, 'seed']] as [$d, $o, $h, $l, $c, $src]) {
            StockPrice::create(['stock_id' => $stock->id, 'price_date' => $d, 'open' => $o, 'high' => $h, 'low' => $l, 'close' => $c, 'volume' => 1, 'source' => $src]);
        }
        $this->intraday('XPRE', [['2026-11-04 09:00:00', 100, 101, 99, 100], ['2026-11-04 09:05:00', 100, 110, 100, 109],
            ['2026-11-05 09:00:00', 109, 109, 100, 101]]);
        $this->intraday('XPRE', [['2026-11-03 09:00:00', 100, 112, 100, 111], ['2026-11-03 09:15:00', 111, 111, 104, 105]], '15m');
        $live = ['5m' => ['2026-11-05 09:05:00' => ['open' => 101, 'high' => 115, 'low' => 101, 'close' => 114]]];
        // 5m, 15m, harian, dan tanggal yang hanya punya baris seed
        $marks = ['2026-11-04', '2026-11-03', '2026-11-02', '2026-11-05', '2026-11-09', '2026-11-20'];

        $preloaded = new ChartTrailingStopService;
        $preloaded->preload('xpre', '2026-11-02');
        foreach ($marks as $date) {
            $fresh = new ChartTrailingStopService;
            $this->assertSame($fresh->simulate('XPRE', $date, null, 100, 5), $preloaded->simulate('XPRE', $date, null, 100, 5), $date);
            $this->assertSame($fresh->withLiveBars('XPRE', $live)->simulate('XPRE', $date, null, 100, 5),
                $preloaded->withLiveBars('XPRE', $live)->simulate('XPRE', $date, null, 100, 5), "$date live");
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        foreach (['2026-11-04', '2026-11-03', '2026-11-02'] as $date) {
            $preloaded->simulate('XPRE', $date, null, 100, 2);
        }
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_falls_back_to_daily_when_no_intraday(): void
    {
        $stock = $this->seedStock('XDLY');
        foreach ([['2026-11-04', 100, 102, 98, 100], ['2026-11-05', 101, 120, 101, 118], ['2026-11-06', 118, 118, 100, 101]] as [$d, $o, $h, $l, $c]) {
            StockPrice::create(['stock_id' => $stock->id, 'price_date' => $d, 'open' => $o, 'high' => $h, 'low' => $l, 'close' => $c, 'volume' => 1, 'source' => 'test']);
        }

        $r = app(ChartTrailingStopService::class)->simulate('XDLY', '2026-11-04', null, 100, 5);

        $this->assertSame('1d', $r['source']);
        $this->assertEqualsWithDelta(120, $r['peak']['price'], 0.001);
        $this->assertEqualsWithDelta(114, $r['exit']['price'], 0.001);  // floor(120 * 0,95) = 114
        $this->assertSame('2026-11-06', $r['exit']['time']);
    }

    public function test_endpoint_returns_result_per_buy_mark_of_own_user(): void
    {
        $user = $this->user();
        $other = $this->user();
        $this->intraday('XTST', [['2026-11-04 09:00:00', 100, 100, 100, 100], ['2026-11-04 09:05:00', 100, 100, 90, 92]]);
        $buy = ChartAnnotation::create(['user_id' => $user->id, 'stock_code' => 'XTST', 'kind' => 'buy', 'timeframe' => '1d', 'bar_date' => '2026-11-04', 'price' => 100]);
        ChartAnnotation::create(['user_id' => $user->id, 'stock_code' => 'XTST', 'kind' => 'sell', 'timeframe' => '1d', 'bar_date' => '2026-11-04', 'price' => 95]);
        ChartAnnotation::create(['user_id' => $other->id, 'stock_code' => 'XTST', 'kind' => 'buy', 'timeframe' => '1d', 'bar_date' => '2026-11-04', 'price' => 100]);

        $json = $this->actingAs($user)->getJson('/chart-annotations/trailing?code=xtst&pct=2')->assertOk()->json();

        $this->assertSame([(string) $buy->id], array_map('strval', array_keys($json['results'])));
        $this->assertEqualsWithDelta(98, $json['results'][$buy->id]['exit']['price'], 0.001);
        // aturan terkunci selalu ikut dihitung: 5% -> stop 95, low 90 -> jual 95
        $this->assertSame(['pct' => 5, 'trigger' => 'low', 'tight_after' => 10, 'tight_pct' => 2.5, 'lock_date' => '2026-12-01'], $json['locked_rule']);
        $this->assertEqualsWithDelta(95, $json['locked'][$buy->id]['exit']['price'], 0.001);

        $this->actingAs($user)->getJson('/chart-annotations/trailing?code=XTST&pct=0')->assertUnprocessable();
        $t = $this->actingAs($user)->getJson('/chart-annotations/trailing?code=XTST&pct=5&tight_after=10&tight_pct=2')->assertOk()->json();
        $this->assertEquals(['after' => 10, 'pct' => 2, 'since' => null], $t['results'][$buy->id]['tiered']);
    }
}
