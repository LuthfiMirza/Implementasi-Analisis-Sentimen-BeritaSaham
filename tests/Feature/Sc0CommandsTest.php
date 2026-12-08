<?php

namespace Tests\Feature;

use App\Models\IdxDailySummary;
use App\Models\Stock;
use App\Services\Sc0\Sc0Support;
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

    private function emptyQuarantine(array $codes = []): string
    {
        $path = $this->tmp.'/quarantine.json';
        file_put_contents($path, json_encode(['codes' => (object) $codes]));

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
        $this->assertDatabaseHas('stocks', ['code' => 'NEWA', 'is_active' => false]);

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
        $q = $this->emptyQuarantine();
        $opts = "--python=php --script=$script --cache=$cache --quarantine-file=$q";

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

    public function test_backfill_write_skips_unfinished_bar_of_today(): void
    {
        Stock::factory()->create(['code' => 'AAAA']);
        $this->idx('AAAA', '2026-12-07', 100);
        $today = now('Asia/Jakarta')->toDateString();
        $script = $this->fakeFetcher([['code' => 'AAAA', 'date' => $today, 'close' => 100, 'volume' => 1]]);

        $this->artisan("prices:sc0-backfill --python=php --script=$script --cache={$this->tmp}/c.jsonl --quarantine-file={$this->emptyQuarantine()} --write")
            ->assertSuccessful();
        $this->assertDatabaseCount('stock_prices', 0);
    }

    public function test_backfill_write_skips_codes_not_in_stocks(): void
    {
        $this->idx('NOPE', '2026-12-07', 50);
        $script = $this->fakeFetcher([['code' => 'NOPE', 'date' => '2026-12-01', 'close' => 50, 'volume' => 1]]);

        $this->artisan("prices:sc0-backfill --python=php --script=$script --cache={$this->tmp}/c.jsonl --quarantine-file={$this->emptyQuarantine()} --write")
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

        $qf = $this->tmp.'/q.json';
        $this->artisan("prices:sc0-verify --from-cache=$cache --min-bars=1 --quarantine-file=$qf --quarantine-pct=50 --json=$json")->assertSuccessful();

        $s = json_decode(file_get_contents($json), true);
        $this->assertSame(3, $s['gate2']['rows_compared']);
        $this->assertSame(2, $s['gate2']['rows_within_tolerance']);
        $this->assertSame(66.67, $s['gate2']['pct']);
        $this->assertSame(100.0, (float) $s['gate1_old']['pct']);
        $this->assertSame('GAGAL', $s['verdict_old_denominator']);
        $this->assertArrayHasKey('AAAA', $s['problem_codes']);
        $this->assertSame(0, $s['gate2']['quarantined_codes']);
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

        $this->artisan("prices:sc0-verify --min-bars=1 --quarantine-file={$this->tmp}/q.json --json=$json")->assertSuccessful();

        $s = json_decode(file_get_contents($json), true);
        $this->assertSame(1, $s['gate2']['rows_compared']);
        $this->assertSame(1, $s['bars_max']);   // seed/command tidak dihitung sebagai bar
        $this->assertSame('LULUS', $s['verdict_old_denominator']);
    }

    public function test_split_factor_uses_only_later_splits_and_compounds(): void
    {
        $sp = [['date' => '2026-07-16', 'ratio' => 5.0], ['date' => '2026-09-01', 'ratio' => 2.0]];

        $this->assertSame(10.0, Sc0Support::splitFactor($sp, '2026-07-15'));
        $this->assertSame(2.0, Sc0Support::splitFactor($sp, '2026-07-16'));   // hari split memakai harga baru
        $this->assertSame(1.0, Sc0Support::splitFactor($sp, '2026-09-01'));
        $this->assertSame(1.0, Sc0Support::splitFactor([], '2026-01-01'));
    }

    private function writeCache(array $rows, array $splits = []): string
    {
        $cache = $this->tmp.'/c.jsonl';
        file_put_contents($cache, implode("\n", array_map('json_encode', $rows))."\n");
        file_put_contents($cache.'.splits.json', json_encode($splits ?: new \stdClass));

        return $cache;
    }

    public function test_verify_adjusts_idx_close_for_split_so_raja_style_split_matches(): void
    {
        // IDX mentah 3740 sebelum split 1:5 pada 07-16; Yahoo sudah disesuaikan = 748.
        $this->idx('RAJA', '2026-07-15', 3740);
        $this->idx('RAJA', '2026-07-16', 875);
        $cache = $this->writeCache([
            ['code' => 'RAJA', 'date' => '2026-07-15', 'close' => 748],
            ['code' => 'RAJA', 'date' => '2026-07-16', 'close' => 875],
        ], ['RAJA' => [['date' => '2026-07-16', 'ratio' => 5.0]]]);
        $json = $this->tmp.'/s.json';
        $qf = $this->tmp.'/q.json';

        $this->artisan("prices:sc0-verify --from-cache=$cache --min-bars=1 --quarantine-file=$qf --json=$json")->assertSuccessful();

        $s = json_decode(file_get_contents($json), true);
        $this->assertSame(100.0, (float) $s['gate2']['pct']);
        $this->assertSame(0, $s['gate2']['quarantined_codes']);
        $this->assertSame([], json_decode(file_get_contents($qf), true)['codes']);
    }

    public function test_verify_without_split_data_flags_split_as_mismatch_and_quarantines(): void
    {
        $this->idx('RAJA', '2026-07-15', 3740);
        $cache = $this->writeCache([['code' => 'RAJA', 'date' => '2026-07-15', 'close' => 748]]);
        $qf = $this->tmp.'/q.json';

        $this->artisan("prices:sc0-verify --from-cache=$cache --min-bars=1 --quarantine-file=$qf")->assertSuccessful();

        $this->assertArrayHasKey('RAJA', json_decode(file_get_contents($qf), true)['codes']);
    }

    public function test_verify_quarantines_unexplained_diff_over_threshold_and_excludes_from_denominator(): void
    {
        $this->idx('GOOD', '2026-12-01', 100);
        $this->idx('BADD', '2026-12-01', 100);
        $this->idx('MIDD', '2026-12-01', 100);
        $cache = $this->writeCache([
            ['code' => 'GOOD', 'date' => '2026-12-01', 'close' => 100],
            ['code' => 'BADD', 'date' => '2026-12-01', 'close' => 80],    // 20% tak terjelaskan
            ['code' => 'MIDD', 'date' => '2026-12-01', 'close' => 101],   // 1%: gagal 0,5% tapi tak dikarantina
        ]);
        $json = $this->tmp.'/s.json';
        $qf = $this->tmp.'/q.json';

        $this->artisan("prices:sc0-verify --from-cache=$cache --min-bars=1 --quarantine-file=$qf --json=$json")->assertSuccessful();

        $s = json_decode(file_get_contents($json), true);
        $q = json_decode(file_get_contents($qf), true)['codes'];
        $this->assertSame(['BADD'], array_keys($q));
        $this->assertSame(20.0, (float) $q['BADD']['max_diff_pct']);
        $this->assertSame(2, $s['gate2']['rows_compared']);          // BADD tak ikut penyebut
        $this->assertSame(1, $s['gate2']['rows_within_tolerance']);
        $this->assertSame(1, $s['gate2']['quarantined_codes']);
        $this->assertSame(33.33, (float) $s['gate2']['pct_including_quarantined']);
    }

    public function test_verify_gate1_new_denominator_uses_recent_volume_and_listing_age(): void
    {
        $this->idx('OLDX', '2026-12-07', 100);          // aktif, tercatat lama, bar cukup
        $this->idx('NEWI', '2026-12-07', 100);          // aktif tapi IPO baru
        $this->idx('DEAD', '2026-01-02', 100);          // tak ada volume 60 hari terakhir
        DB::table('idx_daily_summaries')->update(['volume' => 1000]);
        $rows = [['code' => 'OLDX', 'date' => '2025-01-02', 'close' => 100], ['code' => 'OLDX', 'date' => '2026-12-07', 'close' => 100],
            ['code' => 'NEWI', 'date' => '2026-12-07', 'close' => 100], ['code' => 'DEAD', 'date' => '2026-01-02', 'close' => 100]];
        $cache = $this->writeCache($rows);
        $json = $this->tmp.'/s.json';

        $this->artisan("prices:sc0-verify --from-cache=$cache --min-bars=2 --quarantine-file={$this->tmp}/q.json --json=$json")->assertSuccessful();

        $s = json_decode(file_get_contents($json), true);
        $this->assertSame(3, $s['gate1_old']['denominator']);
        $this->assertSame(1, $s['gate1_old']['codes_with_min_bars']);
        $this->assertSame(1, $s['gate1_new']['denominator']);   // hanya OLDX
        $this->assertSame(100.0, (float) $s['gate1_new']['pct']);
    }

    public function test_backfill_write_skips_quarantined_codes_and_refuses_without_quarantine_file(): void
    {
        $a = Stock::factory()->create(['code' => 'AAAA']);
        Stock::factory()->create(['code' => 'QQQQ']);
        $this->idx('AAAA', '2026-12-07', 100);
        $this->idx('QQQQ', '2026-12-07', 100);
        $script = $this->fakeFetcher([
            ['code' => 'AAAA', 'date' => '2026-12-01', 'close' => 100, 'volume' => 1],
            ['code' => 'QQQQ', 'date' => '2026-12-01', 'close' => 100, 'volume' => 1],
        ]);
        $base = "prices:sc0-backfill --python=php --script=$script --cache={$this->tmp}/c.jsonl";

        $this->artisan("$base --quarantine-file={$this->tmp}/tidak_ada.json --write")->assertFailed();
        $this->assertSame(0, DB::table('stock_prices')->count());

        $q = $this->emptyQuarantine(['QQQQ' => ['max_diff_pct' => 20]]);
        $this->artisan("$base --quarantine-file=$q --write")->assertSuccessful();

        $this->assertSame(1, DB::table('stock_prices')->count());
        $this->assertSame($a->id, (int) DB::table('stock_prices')->value('stock_id'));
    }
}
