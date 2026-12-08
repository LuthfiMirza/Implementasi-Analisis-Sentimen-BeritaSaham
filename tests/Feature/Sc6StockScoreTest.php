<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Services\Rapor\RaporCollectorService;
use App\Services\Stocks\StockScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Sc6StockScoreTest extends TestCase
{
    use RefreshDatabase;

    private array $days = [];

    private string $ihsgFile;

    protected function setUp(): void
    {
        parent::setUp();
        $d = Carbon::parse('2026-05-01');
        while (count($this->days) < 127) {
            if (! $d->isWeekend()) {
                $this->days[] = $d->toDateString();
            }
            $d->addDay();
        }
        $this->ihsgFile = tempnam(sys_get_temp_dir(), 'ihsg');
        $this->writeIhsg(true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        @unlink($this->ihsgFile);
        parent::tearDown();
    }

    private function writeIhsg(bool $rising, int $dropLast = 0): void
    {
        $rows = ['Date,Open,High,Low,Close'];
        $all = array_slice(array_merge(array_map(fn ($i) => "2025-01-{$i}", range(10, 99)), $this->days), 0, 217 - $dropLast);
        foreach (array_values($all) as $i => $date) {
            $close = $rising ? 5000 + $i : 9000 - $i;
            $rows[] = "{$date},{$close},{$close},{$close},{$close}";
        }
        file_put_contents($this->ihsgFile, implode("\n", $rows));
        $this->app->instance(StockScoreService::class, new StockScoreService([$this->ihsgFile]));
    }

    /** Harga naik `step` per hari dari 1000, nilai transaksi `value`. */
    private function stock(string $code, int $step, array $fund, int $value = 20_000_000_000, int $days = 127): void
    {
        Stock::factory()->create(['code' => $code] + $fund);
        $rows = [];
        $price = 1000;
        foreach (array_slice($this->days, 127 - $days) as $date) {
            $rows[] = [
                'stock_code' => $code, 'trade_date' => $date, 'remarks' => '--MO1-----', 'source' => 'idx_scrape',
                'previous' => $price, 'open' => $price, 'high' => $price + $step, 'low' => $price, 'close' => $price + $step,
                'volume' => 1000, 'value' => $value, 'frequency' => 10,
            ];
            $price += $step;
        }
        DB::table('idx_daily_summaries')->insert($rows);
    }

    public function test_percentiles_handle_ties(): void
    {
        $this->assertEquals(['a' => 0.0, 'b' => 75.0, 'c' => 75.0], StockScoreService::percentiles(['a' => 1, 'b' => 5, 'c' => 5]));
    }

    public function test_rank_applies_universe_weights_and_filter(): void
    {
        $this->stock('FAST', 5, ['roe' => 20, 'per' => 5, 'pbv' => 1]);
        $this->stock('SLOW', 1, ['roe' => 5, 'per' => 30, 'pbv' => 4]);
        $this->stock('NOFU', 9, ['roe' => 20, 'per' => null, 'pbv' => null]);
        $this->stock('THIN', 9, ['roe' => 20, 'per' => 5, 'pbv' => 1], 1_000_000_000);
        $this->stock('NEWW', 9, ['roe' => 20, 'per' => 5, 'pbv' => 1], days: 60);

        $r = app(StockScoreService::class)->rank();

        $this->assertSame(['FAST', 'SLOW'], array_column($r['items'], 'code'));
        $this->assertSame(1, $r['skipped_no_fundamental']);
        $this->assertSame(['momentum' => 100, 'fundamental' => 100, 'likuiditas' => 50, 'sentimen' => 50], $r['items'][0]['scores']);
        $this->assertSame(87.5, $r['items'][0]['score']);
        $this->assertTrue($r['ihsg']['on']);
    }

    public function test_sentiment_ignores_news_after_close_and_duplicates(): void
    {
        $this->stock('FAST', 5, ['roe' => 20, 'per' => 5, 'pbv' => 1]);
        $this->stock('SLOW', 1, ['roe' => 5, 'per' => 30, 'pbv' => 4]);
        $id = Stock::where('code', 'SLOW')->value('id');
        $last = end($this->days);
        $news = fn ($title, $at) => DB::table('news_articles')->insert([
            'stock_id' => $id, 'title' => $title, 'slug' => uniqid(), 'source_url' => 'https://x/'.uniqid(),
            'published_at' => $at, 'created_at' => $at, 'updated_at' => $at, 'sentiment_label' => 'positive', 'source_provider' => 'detik',
        ]);
        $news('A', "{$last} 10:00:00");
        $news('A', "{$last} 11:00:00");
        $news('B', "{$last} 12:00:00");
        $news('C', "{$last} 17:00:00");

        $slow = collect(app(StockScoreService::class)->rank()['items'])->firstWhere('code', 'SLOW');
        $this->assertSame(2, $slow['news_count']);
        $this->assertSame(50, $slow['scores']['sentimen']);
    }

    public function test_filter_unknown_when_ihsg_stale_and_off_when_falling(): void
    {
        $this->stock('FAST', 5, ['roe' => 20, 'per' => 5, 'pbv' => 1]);
        $this->writeIhsg(true, 1);
        $this->assertNull(app(StockScoreService::class)->rank()['ihsg']['on']);
        $this->writeIhsg(false);
        $this->assertFalse(app(StockScoreService::class)->rank()['ihsg']['on']);
    }

    public function test_rapor_records_once_per_week_and_only_on_time(): void
    {
        $this->stock('FAST', 5, ['roe' => 20, 'per' => 5, 'pbv' => 1]);
        $this->stock('SLOW', 1, ['roe' => 5, 'per' => 30, 'pbv' => 4]);
        $last = end($this->days);
        $collect = function (string $at) {
            Carbon::setTestNow(Carbon::parse($at, 'Asia/Jakarta'));
            $c = app(RaporCollectorService::class);
            $res = $c->collect(['forward_basket_path' => '/none', 'forward_patterns_path' => '/none']);
            $c->persistNewCandidates($res['new_candidates']);

            return $res['summary_by_source'];
        };

        $late = $collect(Carbon::parse($last)->addDays(3)->toDateString().' 19:00:00');
        $this->assertSame(0, $late['skor_top10']['total']);

        $first = $collect("{$last} 19:00:00");
        $this->assertSame(2, $first['skor_top10']['new']);
        $this->assertSame(2, $first['smart_pick']['new']);

        $this->assertSame(0, $collect("{$last} 20:00:00")['skor_top10']['new']);
    }

    public function test_page_renders_with_and_without_data(): void
    {
        $this->actingAsUser();
        $this->get('/skor-saham')->assertOk()->assertSee('Apa artinya halaman ini?')->assertSee('Belum terbukti');

        $this->stock('FAST', 5, ['roe' => 20, 'per' => 5, 'pbv' => 1]);
        $this->get('/skor-saham')->assertOk()->assertSee('FAST');
    }
}
