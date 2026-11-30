<?php

namespace Tests\Feature;

use App\Models\NewsArticle;
use App\Models\SkippedSignal;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\Trade;
use App\Models\User;
use Illuminate\Support\Facades\Process;
use PDO;
use Tests\TestCase;

class DetectDrawdownBounceSignalCommandTest extends TestCase
{
    private string $newsCachePath;

    private ?string $originalNewsCacheContent = null;

    protected function setUp(): void
    {
        parent::setUp();

        // user_id=2 dipakai hardcoded di DetectDrawdownBounceSignalCommand (konsisten dengan
        // konvensi baris SIMULASI BACKTEST lama yang juga pakai user_id=2) -- di DB dev/prod
        // nyata itu akun demo user@sentimena.test, di test DB kosong harus di-seed manual.
        User::factory()->create(['id' => 2]);

        $this->newsCachePath = base_path('quant/drawdown_bounce_tracker/news_context_cache.json');
        if (is_file($this->newsCachePath)) {
            $this->originalNewsCacheContent = file_get_contents($this->newsCachePath);
        }
    }

    protected function tearDown(): void
    {
        // Fase DG: pulihkan cache asli jika ada, atau bersihkan jika sebelumnya tidak ada
        if ($this->originalNewsCacheContent !== null) {
            file_put_contents($this->newsCachePath, $this->originalNewsCacheContent);
        } elseif (is_file($this->newsCachePath)) {
            unlink($this->newsCachePath);
        }

        parent::tearDown();
    }

    public function test_successful_run_surfaces_script_output(): void
    {
        Process::fake([
            '*' => Process::result(output: "SIGNAL BARU: BUMI (tracked) trigger 2026-08-03 -> entry 2026-08-04 @ 160\n"
                ."1 sinyal baru dicatat. Total tercatat: 1.\n"),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')
            ->expectsOutputToContain('SIGNAL BARU')
            ->expectsOutputToContain('sinyal baru dicatat')
            ->assertExitCode(0);

        Process::assertRan(function ($process) {
            return str_contains(implode(' ', $process->command), 'detect_signal.py');
        });
    }

    public function test_sync_open_line_creates_live_trade_journal_entry(): void
    {
        Stock::factory()->create(['code' => 'BUMI']);

        Process::fake([
            '*' => Process::result(output: "SIGNAL BARU: BUMI (tracked) trigger 2026-08-11 -> entry 2026-08-12 @ 178\n"
                ."SYNC_OPEN|BUMI|178|2026-08-12|GABUNGAN|ret2d\n"
                .'1 sinyal drawdown-bounce baru dicatat. Total tercatat: 1.'),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        $trade = Trade::where('ticker', 'BUMI')->where('status', 'open')->first();
        $this->assertNotNull($trade);
        $this->assertEquals(178, $trade->entry_price);
        $this->assertSame('2026-08-12', $trade->entry_date->toDateString());
        $this->assertStringContainsString('LIVE', $trade->notes);
        $this->assertStringContainsString('GABUNGAN', $trade->notes);
    }

    public function test_sync_open_is_idempotent_on_rerun(): void
    {
        Stock::factory()->create(['code' => 'DEWA']);

        Process::fake([
            '*' => Process::result(output: 'SYNC_OPEN|DEWA|442|2026-08-12|MOMENTUM|rsi64'),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);
        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        $this->assertSame(1, Trade::where('ticker', 'DEWA')->where('status', 'open')->count());
    }

    // Fase DK: bug ditemukan 28 Agu 2026 -- idempotency check lama cuma ticker+tanggal (tanpa
    // strategi), jadi BUMI MOMENTUM dan BUMI BOTTOM-REBOUND di tanggal SAMA saling menganggap
    // "sudah ada" padahal dua sinyal independen. Test ini reproduksi persis kasus nyatanya.
    public function test_sync_open_records_both_strategies_same_ticker_same_date(): void
    {
        Stock::factory()->create(['code' => 'BUMI']);

        Process::fake([
            '*' => Process::result(output: "SYNC_OPEN|BUMI|191|2026-08-28|MOMENTUM|rsi61\n"
                .'SYNC_OPEN|BUMI|191|2026-08-28|BOTTOM_REBOUND|rebound5pct'),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        $this->assertSame(2, Trade::where('ticker', 'BUMI')->where('status', 'open')->count());
        $this->assertDatabaseHas('trades', ['ticker' => 'BUMI', 'strategy_label' => 'momentum', 'entry_price' => 191]);
        $this->assertDatabaseHas('trades', ['ticker' => 'BUMI', 'strategy_label' => 'bottom_rebound', 'entry_price' => 191]);
    }

    // Idempotency ASLI (per strategi, bukan lagi per ticker+tanggal saja) harus tetap jalan --
    // rerun command yang sama tidak boleh membuat duplikat.
    public function test_sync_open_idempotent_per_strategy_on_rerun(): void
    {
        Stock::factory()->create(['code' => 'BUMI']);

        Process::fake([
            '*' => Process::result(output: "SYNC_OPEN|BUMI|191|2026-08-28|MOMENTUM|rsi61\n"
                .'SYNC_OPEN|BUMI|191|2026-08-28|BOTTOM_REBOUND|rebound5pct'),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);
        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        $this->assertSame(2, Trade::where('ticker', 'BUMI')->where('status', 'open')->count());
    }

    public function test_sync_open_skipped_gracefully_when_stock_unknown(): void
    {
        Process::fake([
            '*' => Process::result(output: 'SYNC_OPEN|ZZZZ|100|2026-08-12|GABUNGAN|ret2d'),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')
            ->expectsOutputToContain('tidak ditemukan di tabel stocks')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('trades', ['ticker' => 'ZZZZ']);
    }

    // Fase DJ: batas pyramiding -- DSSA MOMENTUM sempat menumpuk 5 posisi beruntun (21-28 Agu
    // 2026, root cause Total Exposure DANGER 430%) karena command ini tidak pernah cek berapa
    // posisi sudah terbuka sebelum buka yang baru. Lihat docblock
    // MAX_CONCURRENT_POSITIONS_PER_TICKER_STRATEGY di command-nya sendiri.
    public function test_sync_open_is_skipped_when_max_concurrent_positions_reached(): void
    {
        $stock = Stock::factory()->create(['code' => 'DSSA']);
        Trade::factory()->count(3)->create([
            'ticker' => 'DSSA',
            'stock_id' => $stock->id,
            'strategy_label' => 'momentum',
            'status' => 'open',
        ]);

        Process::fake([
            '*' => Process::result(output: 'SYNC_OPEN|DSSA|1200|2026-08-29|MOMENTUM|rsi70'),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')
            ->expectsOutputToContain('sudah 3 posisi momentum terbuka')
            ->assertExitCode(0);

        // Tetap 3 -- sinyal ke-4 dilewati, bukan ditambahkan.
        $this->assertSame(3, Trade::where('ticker', 'DSSA')->where('status', 'open')->count());
        $this->assertDatabaseMissing('trades', ['ticker' => 'DSSA', 'entry_price' => 1200]);
    }

    public function test_sync_open_allowed_when_under_max_concurrent_positions(): void
    {
        $stock = Stock::factory()->create(['code' => 'DSSA']);
        Trade::factory()->count(2)->create([
            'ticker' => 'DSSA',
            'stock_id' => $stock->id,
            'strategy_label' => 'momentum',
            'status' => 'open',
        ]);

        Process::fake([
            '*' => Process::result(output: 'SYNC_OPEN|DSSA|1200|2026-08-29|MOMENTUM|rsi70'),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        // 2 lama + 1 baru = 3, masih dalam batas.
        $this->assertSame(3, Trade::where('ticker', 'DSSA')->where('status', 'open')->count());
        $this->assertDatabaseHas('trades', ['ticker' => 'DSSA', 'entry_price' => 1200]);
    }

    public function test_max_concurrent_positions_cap_is_per_strategy_not_per_ticker(): void
    {
        $stock = Stock::factory()->create(['code' => 'BUMI']);
        Trade::factory()->count(3)->create([
            'ticker' => 'BUMI',
            'stock_id' => $stock->id,
            'strategy_label' => 'momentum',
            'status' => 'open',
        ]);

        // BUMI sudah 3 posisi MOMENTUM (kena batas), tapi sinyal baru ini BOTTOM_REBOUND --
        // strategi beda, harus tetap dianggap slot terpisah dan lolos.
        Process::fake([
            '*' => Process::result(output: 'SYNC_OPEN|BUMI|195|2026-08-29|BOTTOM_REBOUND|rebound5pct'),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        $this->assertDatabaseHas('trades', [
            'ticker' => 'BUMI',
            'entry_price' => 195,
            'strategy_label' => 'bottom_rebound',
        ]);
    }

    public function test_no_new_signal_still_exits_successfully(): void
    {
        Process::fake([
            '*' => Process::result(output: "Tidak ada sinyal baru. Tidak ada trigger sejak 2026-07-31. Total tercatat: 0.\n"),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')
            ->expectsOutputToContain('Tidak ada sinyal baru')
            ->assertExitCode(0);
    }

    // Fase DG: News-in-Signal -- cache berita+sentimen per ticker ditulis SEBELUM python script
    // jalan, dibaca detect_signal.py buat lampirkan konteks berita ke alert.
    public function test_news_context_cache_is_written_before_script_runs(): void
    {
        Process::fake(['*' => Process::result(output: 'Tidak ada sinyal baru.')]);

        $stock = Stock::factory()->create(['code' => 'BUMI']);
        NewsArticle::factory()->create([
            'stock_id' => $stock->id,
            'title' => 'BUMI raih kontrak baru',
            'sentiment_label' => 'positive',
            'published_at' => now()->subHours(2),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        $this->assertFileExists($this->newsCachePath);
        $cache = json_decode(file_get_contents($this->newsCachePath), true);
        $this->assertArrayHasKey('BUMI', $cache);
        $this->assertCount(1, $cache['BUMI']);
        $this->assertSame('BUMI raih kontrak baru', $cache['BUMI'][0]['title']);
        $this->assertSame('positive', $cache['BUMI'][0]['sentiment']);
    }

    public function test_news_context_cache_limits_to_3_most_recent_articles_per_ticker(): void
    {
        Process::fake(['*' => Process::result(output: 'Tidak ada sinyal baru.')]);

        $stock = Stock::factory()->create(['code' => 'DEWA']);
        foreach (range(1, 5) as $i) {
            NewsArticle::factory()->create([
                'stock_id' => $stock->id,
                'title' => "Berita DEWA ke-{$i}",
                'sentiment_label' => 'neutral',
                'published_at' => now()->subDays($i),
            ]);
        }

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        $cache = json_decode(file_get_contents($this->newsCachePath), true);
        $this->assertCount(3, $cache['DEWA']);
        // Paling baru (subDays(1)) harus di urutan PERTAMA.
        $this->assertSame('Berita DEWA ke-1', $cache['DEWA'][0]['title']);
    }

    public function test_news_context_cache_is_empty_array_for_ticker_with_no_articles(): void
    {
        Process::fake(['*' => Process::result(output: 'Tidak ada sinyal baru.')]);

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        $cache = json_decode(file_get_contents($this->newsCachePath), true);
        $this->assertArrayHasKey('BUMI', $cache);
        $this->assertSame([], $cache['BUMI']);
    }

    public function test_sync_open_skips_grade_c_signal_per_ff1_auto_skip_rule(): void
    {
        $stock = Stock::factory()->create(['code' => 'BRPT']);

        // Dead Low bar (close === low -> lower_wick_pct = 0.0) triggers hard Grade C cap (sizing 0%)
        StockPrice::create([
            'stock_id' => $stock->id,
            'price_date' => '2026-11-25',
            'interval_type' => '1d',
            'open' => 680,
            'high' => 685,
            'low' => 635,
            'close' => 635,
            'volume' => 10_000_000,
        ]);

        Process::fake([
            '*' => Process::result(output: 'SYNC_OPEN|BRPT|635|2026-11-25|GABUNGAN|drawdown'),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')
            ->expectsOutputToContain('Grade C (skor 49, sizing 0% — aturan FF-1 Auto-Skip)')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('trades', [
            'ticker' => 'BRPT',
            'entry_price' => 635,
        ]);

        $this->assertDatabaseHas('skipped_signals', [
            'ticker' => 'BRPT',
            'strategy_label' => 'gabungan',
            'reason' => SkippedSignal::REASON_GRADE_C,
        ]);
    }

    public function test_skipped_signals_recorded_for_max_concurrent_blacklist_and_stock_missing(): void
    {
        $dssa = Stock::factory()->create(['code' => 'DSSA']);
        Stock::factory()->create(['code' => 'PSAB']);

        Trade::factory()->count(3)->create([
            'ticker' => 'DSSA',
            'stock_id' => $dssa->id,
            'strategy_label' => 'momentum',
            'status' => 'open',
        ]);

        Process::fake([
            '*' => Process::result(output: implode("\n", [
                'SYNC_OPEN|DSSA|1200|2026-08-29|MOMENTUM|rsi70',
                'SYNC_OPEN|PSAB|250|2026-11-20|GABUNGAN|drawdown',
                'SYNC_OPEN|ZZZZ|100|2026-08-12|GABUNGAN|ret2d',
            ])),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')->assertExitCode(0);

        $this->assertSame(3, Trade::count());
        $this->assertDatabaseHas('skipped_signals', [
            'ticker' => 'DSSA',
            'strategy_label' => 'momentum',
            'reason' => SkippedSignal::REASON_MAX_CONCURRENT,
        ]);
        $this->assertDatabaseHas('skipped_signals', [
            'ticker' => 'PSAB',
            'strategy_label' => 'gabungan',
            'reason' => SkippedSignal::REASON_BLACKLIST,
        ]);
        $this->assertDatabaseHas('skipped_signals', [
            'ticker' => 'ZZZZ',
            'strategy_label' => 'gabungan',
            'reason' => SkippedSignal::REASON_STOCK_MISSING,
        ]);
    }

    public function test_backfill_skipped_signals_command_imports_missing_sqlite_signals(): void
    {
        $tmpSqlite = tempnam(sys_get_temp_dir(), 'tracker_test_').'.sqlite3';
        try {
            $pdo = new PDO('sqlite:'.$tmpSqlite);
            $pdo->exec('CREATE TABLE signals (ticker TEXT, trigger_date TEXT, entry_date TEXT, entry_price REAL, signal_type TEXT)');
            $pdo->exec("INSERT INTO signals VALUES ('BUMI', '2026-10-13', '2026-10-14', 125, 'drawdown')");
            $pdo->exec("INSERT INTO signals VALUES ('DEWA', '2026-10-13', '2026-10-14', 240, 'ret2d')");

            $bumi = Stock::factory()->create(['code' => 'BUMI']);
            Trade::factory()->create([
                'ticker' => 'BUMI',
                'stock_id' => $bumi->id,
                'strategy_label' => 'gabungan',
                'entry_date' => '2026-10-14',
                'notes' => 'LIVE — sinyal otomatis GABUNGAN',
            ]);

            $this->artisan('signals:backfill-skipped', [
                '--from' => '2026-08-12',
                '--sqlite' => $tmpSqlite,
            ])->assertExitCode(0);

            $this->assertSame(1, SkippedSignal::count());
            $this->assertDatabaseHas('skipped_signals', [
                'ticker' => 'DEWA',
                'strategy_label' => 'gabungan',
                'reason' => SkippedSignal::REASON_OTHER,
                'detail' => 'backfill: alasan pasti tidak tercatat',
            ]);
            $this->assertDatabaseMissing('skipped_signals', [
                'ticker' => 'BUMI',
            ]);
        } finally {
            @unlink($tmpSqlite);
        }
    }

    public function test_failed_fetch_reports_error_and_nonzero_exit(): void
    {
        Process::fake([
            '*' => Process::result(output: '', errorOutput: 'yfinance timeout', exitCode: 1),
        ]);

        $this->artisan('research:detect-drawdown-bounce-signal')
            ->expectsOutputToContain('Gagal mendeteksi sinyal')
            ->assertExitCode(1);
    }
}
