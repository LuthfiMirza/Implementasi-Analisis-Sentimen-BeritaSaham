<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Services\RencanaTrade\PlanSizingService;
use App\Services\RencanaTrade\PlanWarningService;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RencanaTradePageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = storage_path('framework/testing/rencana-'.uniqid());
        File::ensureDirectoryExists($this->dir);
        // Python palsu: membaca JSON dari stdin seperti plan_data.py.
        File::put($this->dir.'/fake.php', <<<'PHP'
<?php
$req = json_decode(stream_get_contents(STDIN), true);
if ($req['action'] === 'evaluate') {
    $out = [];
    foreach ($req['plans'] as $p) { $out[$p['id']] = ['status' => 'target', 'net' => 0.05, 'hari' => 3]; }
    echo json_encode(['hasil' => $out]);
    exit;
}
echo json_encode(['data_date' => '2026-12-02', 'close' => 150, 'close_prev' => 148, 'hari_data' => 1200,
    'likuiditas_20h' => 5.0e9, 'hari_tanpa_transaksi_20h' => 0, 'gap_buka_terburuk_250h' => -0.15,
    'ihsg' => ['date' => '2026-12-02', 'on' => false],
    'riwayat' => [['jendela' => 120, 'n' => 111, 'target' => 52, 'stop' => 55, 'waktu' => 4, 'untung' => 55,
        'rata_net' => 0.0015, 'rata_net_saat_stop' => -0.0856, 'p5_net' => -0.0856], ['jendela' => 750, 'n' => 0]]]);
PHP);
        config([
            'rencana_trade.python_binary' => PHP_BINARY,
            'rencana_trade.script' => $this->dir.'/fake.php',
            'rencana_trade.log_path' => $this->dir.'/log.jsonl',
        ]);
        Stock::factory()->create(['code' => 'BUMI']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function plan(array $override = []): array
    {
        return $override + ['ticker' => 'bumi', 'entry' => 150, 'stop' => 140, 'target' => 165, 'days' => 10,
            'capital' => 18_000_000, 'max_loss' => 360_000, 'strategy' => 'S6'];
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/rencana-trade')->assertRedirect('/login');
    }

    public function test_page_renders_with_disclaimer(): void
    {
        $this->actingAsUser()->get('/rencana-trade')
            ->assertOk()
            ->assertSee('Rencana Trade')
            ->assertSee('bukan ramalan atau saran beli', false)
            ->assertSee('Belum ada rencana');
    }

    public function test_plan_shows_size_warnings_history_and_profile_without_verdict(): void
    {
        $this->actingAsUser()->post('/rencana-trade', $this->plan())
            ->assertOk()
            ->assertSee('321 lot')
            ->assertSee('Likuiditas rendah')
            ->assertSee('Tren IHSG sedang lemah')
            ->assertSee('pernah buka turun 15,0%')
            ->assertSee('52 kali')
            ->assertSee('data tidak cukup')
            ->assertSee('-Rp')
            ->assertSee('POLA_B')
            ->assertSee('ditentukan uji maju')
            ->assertSee('Kena target')
            ->assertDontSee('Condong untung')
            ->assertDontSee('Peluang menang');
    }

    public function test_log_is_append_only_and_counts_distinct_variations(): void
    {
        $user = $this->actingAsUser();
        $user->post('/rencana-trade', $this->plan())->assertOk();
        $first = File::get($this->dir.'/log.jsonl');
        $user->post('/rencana-trade', $this->plan())->assertOk();
        $this->assertSame($first, File::get($this->dir.'/log.jsonl'));

        $user->post('/rencana-trade', $this->plan(['target' => 180]))->assertOk();
        $all = File::get($this->dir.'/log.jsonl');
        $this->assertStringStartsWith($first, $all);
        $this->assertCount(2, array_filter(explode("\n", $all)));
    }

    public function test_invalid_plans_are_rejected_and_not_logged(): void
    {
        $this->actingAsUser()->post('/rencana-trade', $this->plan(['stop' => 155]))->assertSessionHasErrors('stop');
        $this->actingAsUser()->post('/rencana-trade', $this->plan(['target' => 149]))->assertSessionHasErrors('target');
        $this->actingAsUser()->post('/rencana-trade', $this->plan(['ticker' => 'ZZZZ']))->assertSessionHasErrors('ticker');
        $this->actingAsUser()->post('/rencana-trade', $this->plan(['strategy' => 'S99']))->assertSessionHasErrors('strategy');
        $this->assertFileDoesNotExist($this->dir.'/log.jsonl');
    }

    public function test_python_failure_shows_message_and_logs_nothing(): void
    {
        File::put($this->dir.'/fake.php', '<?php fwrite(STDERR, "boom"); exit(1);');

        $this->actingAsUser()->post('/rencana-trade', $this->plan())
            ->assertOk()
            ->assertSee('Data harga tidak bisa dibaca');
        $this->assertFileDoesNotExist($this->dir.'/log.jsonl');
    }

    public function test_sizing_uses_idx_ticks_fee_and_both_limits(): void
    {
        $s = new PlanSizingService;
        $this->assertSame([1, 2, 5, 10, 25], array_map($s->tick(...), [199, 200, 500, 2000, 5000]));

        $r = $s->size(150, 140.6, 164.2, 18_000_000, 360_000);
        $this->assertSame([140, 165], [$r['stop'], $r['target']]);
        $this->assertSame(321, $r['lots']);                       // 360000 / ((10 + 1,2) * 100)
        $this->assertEqualsWithDelta(359_520, $r['loss_at_stop'], 0.01);
        $this->assertEqualsWithDelta(11.2 / (11.2 + 13.8), $r['breakeven'], 1e-9);

        $this->assertSame(9, $s->size(1000, 990, 1100, 1_000_000, 900_000)['lots']); // dibatasi modal
        $this->assertSame(0, $s->size(5000, 4000, 6000, 18_000_000, 5_000)['lots']);
        $this->assertNull($s->size(1000, 950, 1005, 18_000_000, 360_000)['breakeven']);
    }

    public function test_warnings_flag_todays_bar_and_many_variations(): void
    {
        $data = ['data_date' => '2026-12-03', 'close' => 150, 'hari_data' => 100, 'likuiditas_20h' => 5.0e10,
            'hari_tanpa_transaksi_20h' => 2, 'gap_buka_terburuk_250h' => -0.01, 'ihsg' => null];
        $size = (new PlanSizingService)->size(171, 160, 190, 1_000_000, 900_000);

        $text = implode(' ', (new PlanWarningService)->warnings($data, $size, 6, Carbon::parse('2026-12-03 15:00')));

        foreach (['belum final', 'lebih dari 5%', 'hanya 100 hari', 'tanpa transaksi', 'di atas 25%', '6 variasi'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        $this->assertStringNotContainsString('Likuiditas rendah', $text);
    }

    public function test_plan_result_links_to_prefilled_trade_form(): void
    {
        $user = $this->user();
        $stockId = Stock::where('code', 'BUMI')->value('id');

        $html = $this->actingAs($user)->post('/rencana-trade', $this->plan())
            ->assertOk()->assertSee('Catat sebagai trade')->getContent();

        preg_match('/href="([^"]*dari=rencana[^"]*)"/', $html, $m);
        $url = html_entity_decode($m[1] ?? '');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertEquals(
            ['stock_id' => $stockId, 'entry_price' => 150, 'stop_loss' => 140, 'target_1' => 165, 'lot' => 321],
            array_intersect_key($query, array_flip(['stock_id', 'entry_price', 'stop_loss', 'target_1', 'lot']))
        );

        $this->actingAs($user)->get($url)->assertOk()
            ->assertSee('Diisi dari Rencana Trade')
            ->assertSee('value="321"', false)
            ->assertDontSee('(zone:');
        $this->assertDatabaseCount('trades', 0);
    }
}
