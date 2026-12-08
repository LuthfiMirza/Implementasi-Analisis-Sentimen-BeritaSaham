<?php

namespace Tests\Feature;

use App\Models\IdxDailySummary;
use App\Models\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Sc0CommandsTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/sc0_test_'.uniqid();
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
        parent::tearDown();
    }

    private function idx(string $code, string $date, float $close, ?string $name = null, ?int $shares = 1000): void
    {
        IdxDailySummary::create([
            'trade_date' => $date, 'stock_code' => $code, 'stock_name' => $name ?? "$code Tbk.",
            'close' => $close, 'listed_shares' => $shares,
        ]);
    }

    /** Skrip pengambil palsu (PHP) yang meniru kontrak argv skrip Python. */
    private function fakeFetcher(array $bars, array $failed = []): string
    {
        $path = $this->tmp.'/fake.php';
        file_put_contents($path, '<?php
$o = getopt("", ["codes-file:", "out:", "years:"]);
$bars = '.var_export($bars, true).';
$fh = fopen($o["out"], "w");
foreach ($bars as $b) { fwrite($fh, json_encode($b)."\n"); }
fclose($fh);
file_put_contents($o["out"].".failed", json_encode('.var_export($failed ?: new \stdClass, true).'));
echo "ok";');

        return $path;
    }

    public function test_sync_master_dry_run_writes_nothing_and_lists_only_new(): void
    {
        Stock::factory()->create(['code' => 'BBCA', 'company_name' => 'Lama']);
        $this->idx('BBCA', '2026-12-07', 9000, 'Baru Nama');
        $this->idx('NEWA', '2026-12-07', 100, 'New A Tbk.', 5000);
        $this->idx('NEWB', '2026-12-07', 200);

        $this->artisan('stocks:sc0-sync-master')
            ->expectsOutputToContain('baru: 2')
            ->assertSuccessful();

        $this->assertSame(1, Stock::count());
    }

    public function test_sync_master_write_adds_only_missing_and_keeps_existing(): void
    {
        Stock::factory()->create(['code' => 'BBCA', 'company_name' => 'Lama']);
        $this->idx('BBCA', '2026-12-07', 9000, 'Baru Nama');
        $this->idx('NEWA', '2026-12-07', 100, 'New A Tbk.', 5000);

        $this->artisan('stocks:sc0-sync-master --write')->assertSuccessful();

        $this->assertSame(2, Stock::count());
        $this->assertSame('Lama', Stock::where('code', 'BBCA')->value('company_name'));
        $new = Stock::where('code', 'NEWA')->first();
        $this->assertSame('New A Tbk.', $new->company_name);
        $this->assertSame('NEWA.JK', $new->yahoo_symbol);
        $this->assertSame(5000, (int) DB::table('stocks')->where('code', 'NEWA')->value('listed_shares'));
    }

    public function test_backfill_dry_run_writes_no_prices_and_write_skips_existing_dates(): void
    {
        $stock = Stock::factory()->create(['code' => 'AAAA']);
        $this->idx('AAAA', '2026-12-07', 100);
        $this->idx('ZZZZ', '2026-12-07', 50);
        DB::table('stock_prices')->insert([
            'stock_id' => $stock->id, 'price_date' => '2026-12-02 00:00:00', 'close' => 99,
            'source' => 'yahoo_history_incremental', 'interval_type' => '1d',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $script = $this->fakeFetcher([
            ['code' => 'AAAA', 'date' => '2026-12-01', 'open' => 1, 'high' => 2, 'low' => 1, 'close' => 100, 'volume' => 10],
            ['code' => 'AAAA', 'date' => '2026-12-02', 'open' => 1, 'high' => 2, 'low' => 1, 'close' => 101, 'volume' => 10],
        ], ['ZZZZ' => 'kosong']);
        $cache = $this->tmp.'/cache.jsonl';
        $opts = "--python=php --script=$script --cache=$cache";

        $this->artisan("prices:sc0-backfill $opts")
            ->expectsOutputToContain('Bar baru yang akan ditulis: 1')
            ->assertSuccessful();
        $this->assertSame(1, DB::table('stock_prices')->count());

        $this->artisan("prices:sc0-backfill $opts --write")->assertSuccessful();
        $this->assertSame(2, DB::table('stock_prices')->count());
        $row = DB::table('stock_prices')->where('source', 'sc0_backfill')->first();
        $this->assertSame('2026-12-01', substr($row->price_date, 0, 10));
        $this->assertSame('1d', $row->interval_type);
        // Baris lama tidak berubah.
        $this->assertEquals(99, DB::table('stock_prices')->where('source', 'yahoo_history_incremental')->value('close'));
    }

    public function test_backfill_write_skips_codes_not_in_stocks(): void
    {
        $this->idx('NOPE', '2026-12-07', 50);
        $script = $this->fakeFetcher([['code' => 'NOPE', 'date' => '2026-12-01', 'close' => 50, 'volume' => 1]]);

        $this->artisan("prices:sc0-backfill --python=php --script=$script --cache={$this->tmp}/c.jsonl --write")
            ->assertSuccessful();

        $this->assertSame(0, DB::table('stock_prices')->count());
    }

    public function test_verify_cache_mode_gate_math(): void
    {
        $this->idx('AAAA', '2026-12-01', 100);
        $this->idx('AAAA', '2026-12-02', 100);
        $this->idx('BBBB', '2026-12-01', 100);
        $cache = $this->tmp.'/c.jsonl';
        file_put_contents($cache, implode("\n", array_map('json_encode', [
            ['code' => 'AAAA', 'date' => '2026-12-01', 'close' => 100.2],  // 0,2% ok
            ['code' => 'AAAA', 'date' => '2026-12-02', 'close' => 110],    // 10% jelek
            ['code' => 'BBBB', 'date' => '2026-12-01', 'close' => 100],
        ]))."\n");
        $json = $this->tmp.'/s.json';

        $this->artisan("prices:sc0-verify --from-cache=$cache --min-bars=1 --json=$json")->assertSuccessful();

        $s = json_decode(file_get_contents($json), true);
        $this->assertSame(3, $s['rows_compared']);
        $this->assertSame(2, $s['rows_within_tolerance']);
        $this->assertSame(66.67, $s['pct_rows_within_tolerance']);
        $this->assertSame(100.0, (float) $s['pct_codes_min_bars']);
        $this->assertSame('GAGAL', $s['verdict']);
        $this->assertArrayHasKey('AAAA', $s['problem_codes']);
    }

    public function test_verify_db_mode_ignores_seed_command_and_other_sources(): void
    {
        $stock = Stock::factory()->create(['code' => 'AAAA']);
        $this->idx('AAAA', '2026-12-01', 100);
        foreach ([['sc0_backfill', 100], ['seed', 1], ['command', 1]] as $i => [$src, $close]) {
            DB::table('stock_prices')->insert([
                'stock_id' => $stock->id, 'price_date' => '2026-12-0'.(1 + $i).' 00:00:00', 'close' => $close,
                'source' => $src, 'interval_type' => '1d', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $json = $this->tmp.'/s.json';

        $this->artisan("prices:sc0-verify --min-bars=1 --json=$json")->assertSuccessful();

        $s = json_decode(file_get_contents($json), true);
        $this->assertSame(1, $s['rows_compared']);
        $this->assertSame(1, $s['bars_max']);   // seed/command tidak dihitung sebagai bar
        $this->assertSame('LULUS', $s['verdict']);
    }
}
