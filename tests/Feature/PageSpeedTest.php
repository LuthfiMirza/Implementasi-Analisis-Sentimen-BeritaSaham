<?php

namespace Tests\Feature;

use App\Models\StockPrice;
use App\Services\Analytics\EvaluationSnapshotService;
use App\Services\Prediction\ResearchPredictionFeatureService;
use App\Services\Stocks\PriceSeriesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Percepatan laman (3 Des 2026): hasilnya harus sama dengan cara lama. */
class PageSpeedTest extends TestCase
{
    public function test_limited_price_series_equals_the_tail_of_the_full_series(): void
    {
        $stock = $this->seedStock('XSER');
        $add = fn (string $date, float $close, string $source, int $volume = 1) => StockPrice::create(['stock_id' => $stock->id,
            'price_date' => $date, 'interval_type' => '1d', 'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close,
            'volume' => $volume, 'source' => $source]);
        $add('2026-11-02', 100, 'yahoo');
        $add('2026-11-03', 101, 'yahoo');
        $add('2026-11-03', 999, 'other', 50);   // tanggal ganda: canonicalize memilih satu
        $add('2026-11-04', 102, 'yahoo');
        $add('2026-11-05', 555, 'seed');        // seed lebih baru tidak boleh dipakai bila ada data asli
        $svc = app(PriceSeriesService::class);
        $full = $svc->getSeries($stock, '1d', 1000)->pluck('id')->all();

        $this->assertCount(3, $full);
        $this->assertSame(array_slice($full, -2), $svc->getSeries($stock, '1d', 2)->pluck('id')->all());
        $this->assertSame(end($full), $svc->latestSnapshot($stock)->id);

        $seedOnly = $this->seedStock('XSED');
        foreach (['2026-11-02', '2026-11-03', '2026-11-04'] as $date) {
            StockPrice::create(['stock_id' => $seedOnly->id, 'price_date' => $date, 'interval_type' => '1d', 'open' => 1, 'high' => 1,
                'low' => 1, 'close' => 1, 'volume' => 1, 'source' => 'seed']);
        }
        $this->assertCount(2, $svc->getSeries($seedOnly, '1d', 2));
    }

    public function test_cross_section_rank_is_rebuilt_when_a_source_csv_changes(): void
    {
        $dir = sys_get_temp_dir().'/xrank-'.uniqid();
        mkdir($dir);
        $csv = fn (string $code, array $closes) => file_put_contents("$dir/$code.csv", "date,close,adj_close\n".implode('', array_map(
            fn (int $i, float $c) => sprintf("2026-11-%02d,%s,%s\n", $i + 2, $c, $c), array_keys($closes), $closes)));
        $csv('AAAA', [100, 100, 100, 100, 100, 110]);
        $csv('BBBB', [100, 100, 100, 100, 100, 105]);
        $stock = $this->seedStock('AAAA');
        $rank = fn () => (new ResearchPredictionFeatureService($dir, "$dir/none.csv"))
            ->buildForDate($stock, collect(), '2026-11-07')['return_5d_cross_section_rank'];

        $this->assertEquals(1.0, $rank());
        $this->assertEquals(1.0, $rank());
        $csv('BBBB', [100, 100, 100, 100, 100, 120.5]);
        $this->assertEquals(0.0, $rank());

        array_map('unlink', glob("$dir/*.csv"));
        rmdir($dir);
    }

    public function test_evaluation_page_reads_the_stored_result(): void
    {
        @unlink(EvaluationSnapshotService::path());
        $this->seedPriceSeries($this->seedStock('BBCA'), 40);
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:30:00'));
        $this->artisan('evaluasi:refresh')->expectsOutputToContain('Evaluasi 1 saham')->assertSuccessful();

        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00'));
        $this->seedStock('BBRI'); // belum dihitung: laman tetap menampilkan hasil tersimpan
        $this->actingAsUser()->get('/evaluasi')->assertOk()->assertSee('Dihitung: 03 Dec 2026 09:30')->assertSee('1 Saham Aktif');
        $this->assertCount(1, app(EvaluationSnapshotService::class)->get()['results']);
        unlink(EvaluationSnapshotService::path());
        Carbon::setTestNow();
    }

    public function test_radar_fetches_each_yahoo_history_only_once(): void
    {
        config(['market.provider' => 'http', 'market.data_source' => 'live', 'market.base_url' => 'https://query2.finance.yahoo.com/v8/finance/chart']);
        $this->seedStock('SMGR');
        $stamps = array_map(fn (int $i) => Carbon::parse('2026-10-01 09:00', 'Asia/Jakarta')->addDays($i)->timestamp, range(0, 29));
        Http::fake(['*' => Http::response(['chart' => ['result' => [[
            'meta' => ['regularMarketPrice' => 200], 'timestamp' => $stamps,
            'indicators' => ['quote' => [['close' => array_fill(0, 30, 200), 'open' => [200], 'high' => [200], 'low' => [200], 'volume' => [1]]]],
        ]]]])]);

        $json = $this->actingAsUser()->getJson('/trades/radar-data')->assertOk()->json();

        $this->assertContains('SMGR', array_column($json['gabungan'], 'ticker'));
        $count = fn (string $range) => Http::recorded(fn ($request) => str_contains($request->url(), '/SMGR.JK') && str_contains($request->url(), "range=$range"))->count();
        $this->assertSame(1, $count('2y'));
        $this->assertSame(1, $count('1d'));
    }
}
