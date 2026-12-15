<?php

namespace Tests\Feature;

use App\Models\IdxDailySummary;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ImportIdxDownloadsCommandTest extends TestCase
{
    private string $inbox;

    private string $downloads;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00', 'Asia/Jakarta'));
        $base = sys_get_temp_dir().'/idx_dl_test_'.uniqid();
        $this->inbox = $base.'/inbox';
        $this->downloads = $base.'/dl';
        mkdir($this->inbox, 0775, true);
        mkdir($this->downloads, 0775, true);
        config(['market_alerts.inbox_dir' => $this->inbox]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        exec('rm -rf '.escapeshellarg(dirname($this->inbox)));
        parent::tearDown();
    }

    /** Ringkasan IDX palsu: $n saham, satu tanggal, cukup besar untuk lolos batas ukuran. */
    private function summary(string $date, int $n = 520): array
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = ['StockCode' => 'T'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'StockName' => str_repeat('Nama ', 60), 'Date' => $date.'T00:00:00',
                'Previous' => 100, 'OpenPrice' => 100, 'High' => 105, 'Low' => 99, 'Close' => 102, 'Change' => 2, 'Volume' => 1000, 'Value' => 100000,
                'Frequency' => 10, 'ForeignBuy' => 100, 'ForeignSell' => 50, 'ListedShares' => 1000000];
        }

        return ['draw' => 0, 'recordsTotal' => $n, 'data' => $rows];
    }

    private function save(string $name, string $content): string
    {
        file_put_contents($this->downloads.'/'.$name, $content);

        return $this->downloads.'/'.$name;
    }

    private function run_(array $opts = [])
    {
        return $this->artisan('idx:import-downloads', ['--dir' => $this->downloads] + $opts);
    }

    public function test_json_with_any_name_is_renamed_by_its_date_loaded_and_removed_from_downloads(): void
    {
        $path = $this->save('GetStockSummary (3).json', json_encode($this->summary('2026-12-15')));

        $this->run_()->assertExitCode(0);

        $this->assertFileDoesNotExist($path);
        $this->assertFileExists($this->inbox.'/processed/20261215.json');
        $this->assertSame(520, IdxDailySummary::whereDate('trade_date', '2026-12-15')->count());
    }

    public function test_json_wrapped_in_html_is_extracted(): void
    {
        $this->save('halaman.html', '<html><body><pre>'.htmlspecialchars(json_encode($this->summary('2026-12-14'))).'</pre></body></html>');

        $this->run_()->assertExitCode(0);

        $this->assertSame(520, IdxDailySummary::whereDate('trade_date', '2026-12-14')->count());
    }

    public function test_unrelated_and_incomplete_files_are_left_alone(): void
    {
        $other = $this->save('catatan.json', json_encode(['a' => str_repeat('x', 150_000)]));
        $challenge = $this->save('tantangan.html', '<html>Just a moment... StockCode</html>'.str_repeat(' ', 120_000));
        $short = $this->save('pendek.json', json_encode($this->summary('2026-12-15', 40) + ['pad' => str_repeat('x', 120_000)]));

        $this->run_()->assertExitCode(0);

        foreach ([$other, $challenge, $short] as $p) {
            $this->assertFileExists($p);
        }
        $this->assertSame(0, IdxDailySummary::count());
    }

    public function test_weekend_future_and_existing_official_dates_are_skipped_unless_forced(): void
    {
        $weekend = $this->save('a.json', json_encode($this->summary('2026-12-12')));   // Sabtu
        $future = $this->save('b.json', json_encode($this->summary('2026-12-17')));    // besok
        $have = $this->save('c.json', json_encode($this->summary('2026-12-15')));
        $rows = $this->summary('2026-12-15')['data'];
        IdxDailySummary::insert(array_map(fn ($r) => ['trade_date' => '2026-12-15', 'stock_code' => $r['StockCode'], 'close' => 100, 'source' => 'idx_manual',
            'created_at' => now(), 'updated_at' => now()], $rows));

        $this->run_()->assertExitCode(0);
        foreach ([$weekend, $future, $have] as $p) {
            $this->assertFileExists($p);
        }

        $this->run_(['--force' => true])->assertExitCode(0);
        $this->assertFileDoesNotExist($have);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $path = $this->save('x.json', json_encode($this->summary('2026-12-15')));

        $this->run_(['--dry-run' => true])->assertExitCode(0);

        $this->assertFileExists($path);
        $this->assertSame([], glob($this->inbox.'/*.json'));
        $this->assertSame(0, IdxDailySummary::count());
    }

    public function test_reports_failure_when_no_idx_file_is_found(): void
    {
        $this->run_()->assertExitCode(1);
    }
}
