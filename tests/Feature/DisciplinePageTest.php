<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\Trade;
use App\Services\Trading\DisciplineService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** UI1 R4: trade riil dibandingkan dengan rencana yang dicatat sebelumnya. */
class DisciplinePageTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->log = storage_path('framework/testing/discipline/log.jsonl');
        File::deleteDirectory(dirname($this->log));
        config(['rencana_trade.log_path' => $this->log]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory(dirname($this->log));
        parent::tearDown();
    }

    private function plan(int $userId, string $ticker, string $date, float $entry, float $stop, int $lots): void
    {
        File::ensureDirectoryExists(dirname($this->log));
        File::append($this->log, json_encode(['user_id' => $userId, 'date' => $date, 'ticker' => $ticker,
            'entry' => $entry, 'stop' => $stop, 'target' => $entry * 1.1, 'days' => 10, 'lots' => $lots])."\n");
    }

    private function trade(int $userId, string $code, string $date, float $entry, int $shares, ?float $exit, bool $real = true): void
    {
        $stock = $this->seedStock($code);
        Trade::factory()->create([
            'user_id' => $userId, 'stock_id' => $stock->id, 'ticker' => $code, 'is_real' => $real,
            'entry_date' => $date, 'trade_date' => $date, 'entry_price' => $entry, 'lot_size' => $shares,
            'status' => $exit === null ? 'open' : 'closed', 'exit_price' => $exit, 'exit_date' => $exit === null ? null : $date,
        ]);
    }

    public function test_compares_real_trades_with_plans_recorded_before_entry(): void
    {
        $user = $this->user();
        // Sesuai rencana: keluar di stop, ukuran pas.
        $this->plan($user->id, 'AAAA', '2026-12-08', 1000, 950, 10);
        $this->trade($user->id, 'AAAA', '2026-12-09', 1000, 1000, 950);
        // Lewat stop dan kelebihan ukuran.
        $this->plan($user->id, 'BBBB', '2026-12-09', 1000, 950, 10);
        $this->trade($user->id, 'BBBB', '2026-12-09', 1000, 2000, 900);
        // Rencana dibuat SESUDAH masuk tidak dihitung.
        $this->plan($user->id, 'CCCC', '2026-12-11', 1000, 950, 10);
        $this->trade($user->id, 'CCCC', '2026-12-10', 1000, 1000, 800);
        // Sebelum alat ada, dan trade paper: tidak dihitung.
        $this->trade($user->id, 'DDDD', '2026-11-01', 1000, 1000, 500);
        $this->trade($user->id, 'EEEE', '2026-12-10', 1000, 1000, 500, false);
        // Masih terbuka di bawah stop.
        $this->plan($user->id, 'FFFF', '2026-12-10', 1000, 950, 10);
        $this->trade($user->id, 'FFFF', '2026-12-10', 1000, 1000, null);
        StockPrice::factory()->create(['stock_id' => Stock::where('code', 'FFFF')->value('id'),
            'interval_type' => '1d', 'price_date' => '2026-12-18', 'close' => 920]);

        $r = app(DisciplineService::class)->report($user);

        $this->assertSame(4, $r['total']);
        $this->assertSame(3, $r['with_plan']);
        $this->assertSame(1, $r['older_count']);
        $this->assertSame(2, $r['closed_with_plan']);
        $this->assertSame(1, $r['stop_respected']);
        $this->assertSame(1, $r['loss_exceeded']);
        $this->assertSame(1, $r['oversized']);
        $this->assertSame(1, $r['open_below_stop']);
        $this->assertSame('BBBB', $r['worst']['ticker']);
        // (1000-900 + 0,8% x 1000) x 2000 lembar
        $this->assertEqualsWithDelta(216_000, $r['worst']['net_loss'], 0.1);
        $this->assertEqualsWithDelta(58_000, $r['worst']['plan']['max_loss'], 0.1);

        $this->actingAs($user)->get('/disiplin')->assertOk()
            ->assertSeeText('Evaluasi Disiplin')
            ->assertSeeText('3 dari 4')
            ->assertSeeText('tanpa rencana')
            ->assertSeeText('Rp216.000')
            ->assertSeeText('keluar di bawah stop')
            ->assertSeeText('masih dipegang di bawah stop')
            ->assertDontSeeText('EEEE')
            ->assertDontSeeText('DDDD');
    }

    public function test_empty_state_when_there_are_no_counted_real_trades(): void
    {
        $this->actingAs($this->user())->get('/disiplin')->assertOk()->assertSeeText('Belum ada trade riil');
    }
}
