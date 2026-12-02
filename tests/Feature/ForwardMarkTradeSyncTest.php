<?php

namespace Tests\Feature;

use App\Models\ChartAnnotation;
use App\Models\Trade;
use App\Services\Trading\ForwardMarkTradeSyncService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ForwardMarkTradeSyncTest extends TestCase
{
    private const DAY = '2026-12-03';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param list<array{0: string, 1: float, 2: float, 3: float, 4: float}> $bars [time, o, h, l, c] */
    private function intraday(array $bars, string $code = 'XTST'): void
    {
        foreach ($bars as [$t, $o, $h, $l, $c]) {
            DB::table('intraday_prices')->insert(['stock_code' => $code, 'interval' => '5m', 'bar_time' => $t,
                'open' => $o, 'high' => $h, 'low' => $l, 'close' => $c, 'volume' => 1000, 'source' => 'test',
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Tanda Beli yang dipasang pada hari candle-nya (lolos syarat uji maju). */
    private function mark(int $userId, float $price = 100, string $date = self::DAY, ?string $placedAt = null, string $note = 'pantul-support'): ChartAnnotation
    {
        $a = ChartAnnotation::create(['user_id' => $userId, 'stock_code' => 'XTST', 'kind' => 'buy', 'timeframe' => '15m',
            'bar_date' => $date, 'price' => $price, 'note' => $note]);
        DB::table('chart_annotations')->where('id', $a->id)->update(['created_at' => $placedAt ?? $date.' 11:00:00']);

        return $a->fresh();
    }

    /** Instance baru: ChartTrailingStopService menyimpan cache bar per instance. */
    private function svc(): ForwardMarkTradeSyncService
    {
        return app()->make(ForwardMarkTradeSyncService::class);
    }

    private function seedFill(): void
    {
        $this->intraday([
            [self::DAY.' 09:00:00', 100, 101, 99, 100],     // terisi di 100
            [self::DAY.' 09:05:00', 100, 104, 100, 103],
        ]);
    }

    public function test_filled_forward_mark_becomes_one_paper_trade(): void
    {
        $user = $this->user();
        $this->seedStock('XTST');
        $this->seedFill();
        $a = $this->mark($user->id);

        $this->assertSame(1, $this->svc()->syncMark($a)['opened']);
        $this->assertSame(0, $this->svc()->syncMark($a)['opened']);   // idempoten

        $t = Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->sole();
        $this->assertFalse($t->is_real);
        $this->assertSame('open', $t->status);
        $this->assertSame($user->id, $t->user_id);
        $this->assertEqualsWithDelta(100.0, (float) $t->entry_price, 0.001);
        $this->assertEqualsWithDelta(95.0, (float) $t->stop_loss, 0.001);   // stop awal terkunci 5%
        $this->assertSame($a->id, $t->indicators_snapshot['annotation_id']);
        $this->assertSame('pantul-support', $t->indicators_snapshot['pola']);
        $this->assertStringContainsString("[tanda#{$a->id}]", $t->notes);
        $this->assertStringContainsString('Bukan transaksi riil', $t->notes);
    }

    public function test_trade_is_closed_by_the_locked_trailing_rule(): void
    {
        $user = $this->user();
        $this->seedStock('XTST');
        $this->seedFill();
        $a = $this->mark($user->id);
        $this->svc()->syncMark($a);

        // puncak 112 (>= +10%) -> trailing merapat 2,5%: stop = floor(109,2) = 109; bar berikut low 106 menyentuh -> jual 109
        $this->intraday([
            [self::DAY.' 09:10:00', 103, 112, 103, 111],
            [self::DAY.' 09:15:00', 111, 111, 106, 107],
        ]);
        $r = $this->svc()->syncMark($a);

        $this->assertSame(1, $r['closed']);
        $t = Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->sole();
        $this->assertSame('closed', $t->status);
        $this->assertSame('trailing_stop', $t->result);
        $this->assertEqualsWithDelta(109.0, (float) $t->exit_price, 0.001);
        $this->assertEqualsWithDelta(9.0, (float) $t->pnl_percent, 0.001);

        $this->assertSame(0, $this->svc()->syncMark($a)['closed']);   // trade closed tidak disentuh lagi
    }

    public function test_marks_without_intraday_data_wait_and_untouched_price_follows_the_journal(): void
    {
        $user = $this->user();
        $this->seedStock('XTST');
        $a = $this->mark($user->id);

        // belum ada data intraday hari itu: tidak ada trade, nanti disapu lagi
        $this->assertSame(0, $this->svc()->syncMark($a)['opened']);

        // harga tanda tak tersentuh bar mana pun: jurnal /pola menganggap terisi di bar terakhir hari itu, trade ikut konsisten
        $this->seedFill();
        $untouched = $this->mark($user->id, 150, self::DAY, null, 'lainnya');
        $this->assertSame(1, $this->svc()->syncMark($untouched)['opened']);
    }

    public function test_non_forward_marks_do_not_create_trades(): void
    {
        $user = $this->user();
        $this->seedStock('XTST');
        $this->seedFill();

        $old = $this->mark($user->id, 100, '2026-12-01');                                         // sebelum/pada tanggal kunci
        $late = $this->mark($user->id, 100, self::DAY, '2026-12-08 10:00:00');                   // dipasang 5 hari setelah candle

        foreach ([$old, $late] as $a) {
            $this->assertSame(0, $this->svc()->syncMark($a)['opened']);
        }
        $this->assertSame(0, Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->count());
    }

    public function test_sweep_removes_open_trade_of_deleted_mark_but_keeps_closed_ones(): void
    {
        $user = $this->user();
        $this->seedStock('XTST');
        $this->seedFill();
        $open = $this->mark($user->id);
        $this->svc()->syncMark($open);
        $this->assertSame(1, Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->count());

        $open->delete();
        $r = $this->svc()->syncAll();
        $this->assertSame(1, $r['removed']);
        $this->assertSame(0, Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->count());

        // trade yang sudah closed tetap sebagai catatan walau tandanya dihapus
        $done = $this->mark($user->id, 100, self::DAY, null, 'tembus-atas');
        $this->svc()->syncMark($done);
        $this->intraday([[self::DAY.' 09:10:00', 103, 112, 103, 111], [self::DAY.' 09:15:00', 111, 111, 106, 107]]);
        $this->svc()->syncMark($done);
        $done->delete();
        $this->svc()->syncAll();
        $this->assertSame('closed', Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->sole()->status);
    }

    public function test_placing_moving_and_deleting_a_mark_in_the_chart_updates_trades(): void
    {
        $user = $this->user();
        $this->seedStock('XTST');
        $this->seedFill();
        Carbon::setTestNow(Carbon::parse(self::DAY.' 11:00:00', 'Asia/Jakarta'));

        $id = $this->actingAs($user)->postJson('/chart-annotations', [
            'stock_code' => 'XTST', 'kind' => 'buy', 'timeframe' => '15m', 'bar_date' => self::DAY,
            'bar_time' => self::DAY.' 09:00:00', 'price' => 100, 'note' => 'pantul-support',
        ])->assertCreated()->json('id');

        $t = Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->sole();
        $this->assertSame('open', $t->status);

        $this->actingAs($user)->patchJson("/chart-annotations/{$id}", ['note' => 'tembus-atas'])->assertOk();
        $this->assertSame('tembus-atas', Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->sole()->indicators_snapshot['pola']);

        // tanda jual / catatan tidak membuat trade
        $this->actingAs($user)->postJson('/chart-annotations', [
            'stock_code' => 'XTST', 'kind' => 'sell', 'timeframe' => '15m', 'bar_date' => self::DAY, 'price' => 100,
        ])->assertCreated();
        $this->assertSame(1, Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->count());

        $this->actingAs($user)->deleteJson("/chart-annotations/{$id}")->assertOk();
        $this->assertSame(0, Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)->count());
    }

    public function test_command_runs_and_is_scheduled_twice_on_weekdays(): void
    {
        $this->artisan('trades:sync-forward-marks')->expectsOutputToContain('Sinkron tanda uji maju')->assertSuccessful();

        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'trades:sync-forward-marks'));
        $this->assertEqualsCanonicalizing(['40 16 * * 1-5', '45 18 * * 1-5'], $events->map->expression->all());
    }
}
