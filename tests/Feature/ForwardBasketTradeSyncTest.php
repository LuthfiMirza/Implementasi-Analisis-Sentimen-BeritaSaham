<?php

namespace Tests\Feature;

use App\Models\Trade;
use App\Services\Trading\ForwardBasketTradeSyncService;
use Tests\TestCase;

class ForwardBasketTradeSyncTest extends TestCase
{
    private function latest(array $holdings, array $events = []): array
    {
        return ['data_date' => '2027-01-04', 'portfolios' => [
            'FWD-R6' => ['data_date' => '2027-01-04', 'holdings' => $holdings, 'events' => $events],
        ]];
    }

    public function test_opens_paper_trade_for_new_holding_and_is_idempotent(): void
    {
        $this->user(['id' => 2]);
        $this->seedStock('BBCA');
        $latest = $this->latest(['BBCA' => ['shares' => 300.7, 'price' => 6100, 'value' => 1834270,
            'entry_date' => '2027-01-04', 'avg_entry_price' => 6100.0]]);

        $svc = app(ForwardBasketTradeSyncService::class);
        $this->assertSame(1, $svc->sync($latest)['opened']);
        $this->assertSame(0, $svc->sync($latest)['opened']);

        $t = Trade::where('strategy_label', 'basket_r6')->sole();
        $this->assertFalse($t->is_real);
        $this->assertSame('open', $t->status);
        $this->assertSame(300, (int) $t->lot_size);
        $this->assertStringContainsString('PAPER', $t->notes);
    }

    public function test_closes_trade_when_holding_is_gone_using_last_sell_event(): void
    {
        $this->user(['id' => 2]);
        $this->seedStock('BBCA');
        $svc = app(ForwardBasketTradeSyncService::class);
        $svc->sync($this->latest(['BBCA' => ['shares' => 100, 'price' => 6000, 'value' => 600000,
            'entry_date' => '2027-01-04', 'avg_entry_price' => 6000.0]]));

        $r = $svc->sync($this->latest([], [
            ['date' => '2027-02-01', 'ticker' => 'BBCA', 'side' => 'sell', 'shares' => 100, 'price' => 6600.0, 'reason' => 'filter_tren_mati'],
        ]));

        $this->assertSame(1, $r['closed']);
        $t = Trade::where('strategy_label', 'basket_r6')->sole();
        $this->assertSame('closed', $t->status);
        $this->assertSame('filter_tren_mati', $t->result);
        $this->assertEqualsWithDelta(6600.0, (float) $t->exit_price, 0.01);
    }

    public function test_does_not_touch_other_strategies(): void
    {
        $this->user(['id' => 2]);
        $stock = $this->seedStock('BBCA');
        $other = Trade::factory()->create(['user_id' => 2, 'stock_id' => $stock->id, 'ticker' => 'BBCA',
            'status' => 'open', 'strategy_label' => 'gabungan', 'entry_price' => 6000, 'entry_date' => '2027-01-02']);

        app(ForwardBasketTradeSyncService::class)->sync($this->latest([]));

        $this->assertSame('open', $other->fresh()->status);
    }
}
