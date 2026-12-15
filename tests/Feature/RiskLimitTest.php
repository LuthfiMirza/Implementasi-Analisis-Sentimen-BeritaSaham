<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\Trade;
use App\Models\User;
use App\Services\RencanaTrade\RiskLimitService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RiskLimitTest extends TestCase
{
    private string $dir;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user();
        // 2026-12-16 = Rabu; pekan dimulai Senin 2026-12-14.
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'Asia/Jakarta'));
        $this->dir = storage_path('framework/testing/limit-'.uniqid());
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/fake.php', '<?php $r=json_decode(stream_get_contents(STDIN),true); if($r["action"]==="evaluate"){echo json_encode(["hasil"=>[]]);exit;} echo json_encode(["data_date"=>"2026-12-15","close"=>1000,"close_prev"=>990,"hari_data"=>1200,"likuiditas_20h"=>5.0e10,"hari_tanpa_transaksi_20h"=>0,"gap_buka_terburuk_250h"=>-0.03,"ihsg"=>["date"=>"2026-12-15","on"=>true],"riwayat"=>[["jendela"=>120,"n"=>0]]]);');
        config(['rencana_trade.python_binary' => PHP_BINARY, 'rencana_trade.script' => $this->dir.'/fake.php', 'rencana_trade.log_path' => $this->dir.'/log.jsonl']);
        Stock::factory()->create(['code' => 'XTST']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function trade(array $o = []): Trade
    {
        return Trade::factory()->create($o + ['user_id' => $this->owner->id, 'ticker' => 'XTST', 'is_real' => true, 'status' => 'open',
            'entry_price' => 1000, 'stop_loss' => 950, 'lot_size' => 3400, 'entry_date' => '2026-12-14']);
    }

    private function riskStatus(): array
    {
        return app(RiskLimitService::class)->status($this->owner);
    }

    public function test_limits_are_saved_per_user_and_can_be_cleared(): void
    {
        $user = $this->owner;
        $this->actingAs($user)->post('/rencana-trade/batas', ['max_positions' => 3, 'weekly_loss' => 500000])
            ->assertRedirect('/rencana-trade');
        $this->assertSame(['max_positions' => 3, 'weekly_loss' => 500000.0], app(RiskLimitService::class)->limits($user));
        $this->actingAs($user)->get('/rencana-trade')->assertOk()->assertSee('Batas risiko gabungan')->assertSee('Rp500.000');

        $this->actingAs($user)->post('/rencana-trade/batas', ['max_positions' => '', 'weekly_loss' => ''])->assertRedirect();
        $this->assertSame(['max_positions' => null, 'weekly_loss' => null], app(RiskLimitService::class)->limits($user));

        $this->actingAs($user)->post('/rencana-trade/batas', ['weekly_loss' => 10])->assertSessionHasErrors('weekly_loss');
    }

    public function test_status_counts_open_risk_and_this_weeks_realized_loss_only(): void
    {
        $this->trade();                                                                   // risiko (50+8) x 3400 = 197.200
        $this->trade(['stop_loss' => 0, 'lot_size' => 100, 'entry_price' => 500]);        // tanpa stop: 500 x 1,008 x 100 = 50.400
        $this->trade(['is_real' => false]);                                               // paper: diabaikan
        $this->trade(['status' => 'closed', 'exit_price' => 900, 'exit_date' => '2026-12-15', 'lot_size' => 1000]);  // (-100-8) x 1000 = -108.000
        $this->trade(['status' => 'closed', 'exit_price' => 800, 'exit_date' => '2026-12-11', 'lot_size' => 1000]);  // pekan lalu: diabaikan

        $s = $this->riskStatus();

        $this->assertSame(2, $s['open_count']);
        $this->assertEqualsWithDelta(247_600, $s['open_risk'], 0.01);
        $this->assertEqualsWithDelta(108_000, $s['realized_loss'], 0.01);
        $this->assertSame('2026-12-14', $s['week_start']);
    }

    public function test_gains_offset_losses_within_the_week(): void
    {
        $this->trade(['status' => 'closed', 'exit_price' => 900, 'exit_date' => '2026-12-15', 'lot_size' => 1000]);
        $this->trade(['status' => 'closed', 'exit_price' => 1200, 'exit_date' => '2026-12-16', 'lot_size' => 1000]);

        $this->assertSame(0.0, $this->riskStatus()['realized_loss']);
        $this->assertGreaterThan(0, $this->riskStatus()['realized_net']);
    }

    public function test_plan_warns_when_week_limit_would_be_exceeded_or_position_cap_reached(): void
    {
        $user = $this->owner;
        $this->trade();
        app(RiskLimitService::class)->save($user, 1, 300_000);
        $plan = ['ticker' => 'XTST', 'entry' => 1000, 'stop' => 950, 'target' => 1100, 'days' => 10, 'capital' => 10_000_000, 'max_loss' => 200_000];

        $this->actingAs($user)->post('/rencana-trade', $plan)->assertOk()
            ->assertSee('rugi pekan ini bisa Rp394.400')     // 197.200 terbuka + 197.200 rencana
            ->assertSee('melewati batas 1 posisi');

        app(RiskLimitService::class)->save($user, null, null);
        $this->actingAs($user)->post('/rencana-trade', $plan)->assertOk()
            ->assertDontSee('rugi pekan ini bisa')->assertDontSee('melewati batas');
    }

    public function test_halted_week_shows_stop_message(): void
    {
        $user = $this->owner;
        $this->trade(['status' => 'closed', 'exit_price' => 800, 'exit_date' => '2026-12-15', 'lot_size' => 3000]);   // -(200+8) x 3000 = 624.000
        app(RiskLimitService::class)->save($user, null, 500_000);

        $this->assertTrue($this->riskStatus()['halted']);
        $this->actingAs($user)->get('/rencana-trade')->assertOk()->assertSee('berhenti dulu sampai pekan depan');
        $this->actingAs($user)->post('/rencana-trade', ['ticker' => 'XTST', 'entry' => 1000, 'stop' => 950, 'target' => 1100, 'days' => 10,
            'capital' => 10_000_000, 'max_loss' => 200_000])->assertOk()->assertSee('sudah tercapai');
    }

    public function test_other_users_trades_do_not_count(): void
    {
        $other = User::factory()->create();
        $this->trade(['user_id' => $other->id]);

        $this->assertSame(0, $this->riskStatus()['open_count']);
    }
}
