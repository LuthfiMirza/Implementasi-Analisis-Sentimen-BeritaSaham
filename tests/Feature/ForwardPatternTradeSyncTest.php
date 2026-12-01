<?php

namespace Tests\Feature;

use App\Models\Trade;
use App\Services\Trading\ForwardPatternTradeSyncService;
use Tests\TestCase;

class ForwardPatternTradeSyncTest extends TestCase
{
    private function trade(string $status, array $extra = []): array
    {
        return array_merge([
            'pattern' => 'B', 'strategy_label' => 'pola_hijau_kuat', 'ticker' => 'RAJA',
            'signal_date' => '2026-12-01', 'rsi' => 57.1, 'ret_pct' => 17.1, 'vol_x' => 2.0, 'ihsg_trend_on' => false,
            'status' => $status, 'entry_date' => $status === 'signal' ? null : '2026-12-02',
            'entry_price' => $status === 'signal' ? null : 500.0, 'shares' => 20000,
        ], $extra);
    }

    public function test_signal_is_not_recorded_open_is_recorded_once_and_closed_later(): void
    {
        $this->user(['id' => 2]);
        $this->seedStock('RAJA');
        $svc = app(ForwardPatternTradeSyncService::class);

        $this->assertSame(0, $svc->sync(['trades' => [$this->trade('signal')]])['opened']);
        $this->assertSame(1, $svc->sync(['trades' => [$this->trade('open')]])['opened']);
        $this->assertSame(0, $svc->sync(['trades' => [$this->trade('open')]])['opened']);

        $t = Trade::where('strategy_label', 'pola_hijau_kuat')->sole();
        $this->assertFalse($t->is_real);
        $this->assertSame('open', $t->status);
        $this->assertSame('2026-12-01', $t->indicators_snapshot['signal_date']);

        $r = $svc->sync(['trades' => [$this->trade('closed', ['exit_date' => '2027-01-04', 'exit_price' => 560.0])]]);
        $this->assertSame(1, $r['closed']);
        $t->refresh();
        $this->assertSame('closed', $t->status);
        $this->assertSame('time_target', $t->result);
        $this->assertEqualsWithDelta(560.0, (float) $t->exit_price, 0.01);
    }

    public function test_ignores_unknown_labels(): void
    {
        $this->user(['id' => 2]);
        $this->seedStock('RAJA');
        $r = app(ForwardPatternTradeSyncService::class)->sync(['trades' => [$this->trade('open', ['strategy_label' => 'gabungan'])]]);
        $this->assertSame(0, $r['opened']);
        $this->assertSame(0, Trade::count());
    }
}
