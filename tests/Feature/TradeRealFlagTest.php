<?php

namespace Tests\Feature;

use App\Models\Trade;
use Tests\TestCase;

class TradeRealFlagTest extends TestCase
{
    public function test_store_marks_trade_real_only_when_checkbox_sent(): void
    {
        $user = $this->user();
        $stock = $this->seedStock('BRPT');
        $payload = [
            'stock_id' => $stock->id,
            'entry_price' => 765,
            'stop_loss' => 740,
            'target_1' => 820,
            'lot' => 10,
            'entry_date' => '2026-11-30',
        ];

        $this->actingAs($user)->post('/trades', $payload + ['is_real' => '1'])->assertRedirect();
        $this->actingAs($user)->post('/trades', $payload)->assertRedirect();

        $this->assertSame([true, false], Trade::orderBy('id')->pluck('is_real')->all());
    }

    public function test_toggle_real_flips_flag_and_is_owner_only(): void
    {
        $owner = $this->user();
        $other = $this->user();
        $stock = $this->seedStock('TINS');
        $trade = Trade::factory()->create([
            'user_id' => $owner->id,
            'stock_id' => $stock->id,
            'ticker' => 'TINS',
            'status' => 'open',
            'entry_price' => 3010,
            'entry_date' => '2026-11-27',
        ]);
        $this->assertFalse($trade->fresh()->is_real);

        $this->actingAs($other)->patch("/trades/{$trade->id}/real")->assertForbidden();

        $this->actingAs($owner)->patch("/trades/{$trade->id}/real")->assertRedirect();
        $this->assertTrue($trade->fresh()->is_real);

        $this->actingAs($owner)->patch("/trades/{$trade->id}/real")->assertRedirect();
        $this->assertFalse($trade->fresh()->is_real);
    }

    public function test_index_shows_real_summary_separate_from_paper(): void
    {
        $user = $this->user();
        $stock = $this->seedStock('DEWA');
        $base = [
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'ticker' => 'DEWA',
            'status' => 'closed',
            'entry_price' => 400,
            'entry_date' => '2026-11-01',
            'exit_date' => '2026-11-05',
        ];
        Trade::factory()->create($base + ['is_real' => true, 'pnl_total' => 1250000, 'strategy_label' => 'manual_discretionary']);
        Trade::factory()->create($base + ['is_real' => false, 'pnl_total' => 9990000, 'strategy_label' => 'gabungan']);

        $this->actingAs($user)->get('/trades')
            ->assertOk()
            ->assertViewHas('realSummary', fn ($s) => $s['pnl'] === 1250000.0 && $s['closed'] === 1 && $s['win'] === 1)
            ->assertSee('Transaksi Riil');
    }
}
