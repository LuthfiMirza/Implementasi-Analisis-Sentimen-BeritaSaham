<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Services\RencanaTrade\PlanSizingService;
use Tests\TestCase;

// Fase DD: Position Sizing Calculator -- modal trading + risk% (system_settings) dipakai
// kalkulator "lot disarankan" di modal Catat Trade Baru (/trades). Formula: risk_amount =
// capital * risk_pct/100; lot dihitung sama seperti Rencana Trade (termasuk biaya 0,8%).
// (dibulatkan KE BAWAH ke kelipatan 100 lembar -- 1 lot IDX -- supaya risk aktual tidak pernah
// melebihi target). Kalkulator sendiri jalan client-side (JS di index.blade.php) -- test di sini
// fokus ke server-side: settings tersimpan benar & halaman render angka yg konsisten dgn formula.
class PositionSizingTest extends TestCase
{
    public function test_guest_cannot_update_position_sizing(): void
    {
        $this->post('/trades/position-sizing', ['capital' => 30_000_000, 'risk_pct' => 1])
            ->assertRedirect('/login');
    }

    public function test_user_can_save_capital_and_risk_percent(): void
    {
        $user = $this->user();

        $response = $this->actingAs($user)->post('/trades/position-sizing', [
            'capital' => 30_000_000,
            'risk_pct' => 1.5,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');

        $capital = SystemSetting::where('key', 'position_sizing_capital')->first();
        $risk = SystemSetting::where('key', 'position_sizing_risk_pct')->first();

        $this->assertNotNull($capital);
        $this->assertNotNull($risk);
        $this->assertSame(30_000_000.0, (float) $capital->value['value']);
        $this->assertSame(1.5, (float) $risk->value['value']);
    }

    public function test_saved_settings_persist_and_can_be_updated(): void
    {
        $user = $this->user();

        $this->actingAs($user)->post('/trades/position-sizing', ['capital' => 10_000_000, 'risk_pct' => 1]);
        $this->actingAs($user)->post('/trades/position-sizing', ['capital' => 50_000_000, 'risk_pct' => 2]);

        // updateOrCreate -- harus 1 baris per key, bukan bertumpuk tiap kali disimpan ulang.
        $this->assertDatabaseCount('system_settings', 2);

        $capital = SystemSetting::where('key', 'position_sizing_capital')->first();
        $this->assertSame(50_000_000.0, (float) $capital->value['value']);
    }

    public function test_invalid_input_is_rejected(): void
    {
        $user = $this->user();

        $response = $this->actingAs($user)->post('/trades/position-sizing', [
            'capital' => -5000, // negatif tidak masuk akal
            'risk_pct' => 0,     // di bawah minimum 0.1
        ]);

        $response->assertSessionHasErrors(['capital', 'risk_pct']);
        $this->assertDatabaseCount('system_settings', 0);
    }

    public function test_trades_page_shows_prompt_when_sizing_not_configured(): void
    {
        $user = $this->user();

        $this->actingAs($user)->get('/trades')
            ->assertOk()
            ->assertSee('Belum diatur');
    }

    public function test_trades_page_shows_saved_capital_and_max_loss(): void
    {
        $user = $this->user();
        SystemSetting::updateOrCreate(['key' => 'position_sizing_capital'], ['value' => ['value' => 20_000_000]]);
        SystemSetting::updateOrCreate(['key' => 'position_sizing_risk_pct'], ['value' => ['value' => 1]]);

        // 20jt x 1% = 200rb maks rugi/trade -- angka ini harus muncul di halaman (bukti kalkulasi
        // server-side benar, dipakai jg sbg basis kalkulator JS client-side).
        $this->actingAs($user)->get('/trades')
            ->assertOk()
            ->assertSee('Rp20.000.000', false)
            ->assertSee('1%', false)
            ->assertSee('Rp200.000', false);
    }

    public function test_form_calculator_uses_the_same_rule_as_trade_plan(): void
    {
        // JS tidak dieksekusi PHPUnit: yang dikunci di sini angka acuannya (service Rencana Trade) dan bahwa form
        // memakai biaya yang sama. updateSuggestedLot() di trades/index.blade.php harus memberi hasil ini.
        $plan = (new PlanSizingService)->size(1000, 950, 1100, 10_000_000, 200_000);
        $this->assertSame(34, $plan['lots']);
        $this->assertEqualsWithDelta(197_200, $plan['loss_at_stop'], 0.001);

        SystemSetting::updateOrCreate(['key' => 'position_sizing_capital'], ['value' => ['value' => 10_000_000]]);
        $this->actingAs($this->user())->get('/trades')->assertOk()
            ->assertSee('const SIZING_FEE = '.PlanSizingService::FEE.';', false)
            ->assertSee('rugi kalau kena stop, termasuk biaya', false);
    }
}
