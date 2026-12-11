<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\Trade;
use App\Models\UserWatchlist;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** UI1 F3: halaman satu saham tiga kolom. */
class StockTerminalPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        File::delete((string) config('prediction.log_path'));
    }

    protected function tearDown(): void
    {
        File::delete((string) config('prediction.log_path'));
        parent::tearDown();
    }

    private function prices(Stock $stock, int $days = 30, float $start = 9000): void
    {
        for ($i = $days - 1; $i >= 0; $i--) {
            $close = $start + ($days - $i) * 10;
            StockPrice::factory()->create([
                'stock_id' => $stock->id, 'interval_type' => '1d', 'price_date' => now()->subDays($i)->toDateString(),
                'open' => $close - 5, 'high' => $close + 20, 'low' => $close - 20, 'close' => $close, 'volume' => 1_000_000,
            ]);
        }
    }

    private function logPrediction(string $ticker): void
    {
        $path = (string) config('prediction.log_path');
        File::ensureDirectoryExists(dirname($path));
        File::append($path, json_encode(['feature_date' => '2026-12-04', 'ticker' => $ticker, 'variant' => 'technical',
            'direction' => 'up', 'status' => 'ok'])."\n");
    }

    public function test_page_shows_price_news_history_and_links_plan_without_buy_advice(): void
    {
        $user = $this->user();
        $stock = $this->seedStock('BBCA', ['company_name' => 'Bank Central Asia Tbk']);
        $this->prices($stock);
        $this->seedArticle($stock, ['title' => 'Laba BBCA naik', 'sentiment_label' => 'positive']);
        Trade::factory()->create(['user_id' => $user->id, 'stock_id' => $stock->id, 'ticker' => 'BBCA', 'entry_price' => 9100, 'status' => 'open']);
        $this->logPrediction('BBCA');

        $response = $this->actingAs($user)->get('/stocks/bbca')->assertOk();

        $response->assertSeeText('Bank Central Asia Tbk')
            ->assertSeeText('Laba BBCA naik')
            ->assertSeeText('Model: naik')
            ->assertSeeText('bukan saran beli')
            ->assertSeeText('Riwayat trade saya')
            ->assertSeeText('9.100')
            ->assertSee('/rencana-trade?ticker=BBCA&amp;entry=9300', false)
            ->assertDontSee('peluang menang')
            ->assertDontSee('Beli Penuh')
            ->assertDontSee('BELI SEKARANG')
            ->assertDontSee('rekomendasi beli');
    }

    public function test_volatile_stock_prediction_is_marked_unusable(): void
    {
        $stock = $this->seedStock('BUMI');
        $this->prices($stock, 5, 100);
        $this->logPrediction('BUMI');

        $this->actingAs($this->user())->get('/stocks/BUMI')->assertOk()
            ->assertSeeText('Jangan dipakai untuk BUMI')
            ->assertDontSeeText('Model: naik');
    }

    public function test_works_without_any_data_and_unknown_code_is_404(): void
    {
        $this->seedStock('XTST');
        $user = $this->user();

        $this->actingAs($user)->get('/stocks/XTST')->assertOk()
            ->assertSeeText('Belum ada data harga harian.')
            ->assertSeeText('Model: tanpa data');
        $this->actingAs($user)->get('/stocks/NOPE')->assertNotFound();
    }

    public function test_watchlist_star_adds_and_removes(): void
    {
        $user = $this->user();
        $stock = $this->seedStock('BBCA');

        $this->actingAs($user)->get('/stocks/BBCA')->assertSeeText('Tambah ke watchlist');
        $this->actingAs($user)->from('/stocks/BBCA')->post('/watchlist', ['stock_id' => $stock->id])->assertRedirect('/stocks/BBCA');
        $this->actingAs($user)->get('/stocks/BBCA')->assertSeeText('Hapus dari watchlist');
        $this->actingAs($user)->from('/stocks/BBCA')->delete('/watchlist/'.$stock->id)->assertRedirect('/stocks/BBCA');
        $this->actingAs($user)->get('/stocks/BBCA')->assertSeeText('Tambah ke watchlist');
    }

    public function test_query_count_does_not_grow_with_watchlist_size(): void
    {
        $user = $this->user();
        $this->prices($this->seedStock('BBCA'));
        $this->watch($user->id, 'TLKM');

        $this->actingAs($user)->get('/stocks/BBCA')->assertOk(); // kunjungan pertama punya query pemanasan
        $one = $this->countQueries(fn () => $this->actingAs($user)->get('/stocks/BBCA')->assertOk());
        foreach (['BBRI', 'BMRI', 'ASII', 'ADRO'] as $code) {
            $this->watch($user->id, $code);
        }
        $five = $this->countQueries(fn () => $this->actingAs($user)->get('/stocks/BBCA')->assertOk()->assertSeeText('ADRO'));

        $this->assertSame($one, $five);
    }

    private function watch(int $userId, string $code): void
    {
        $stock = $this->seedStock($code);
        $this->prices($stock, 3, 1000);
        UserWatchlist::create(['user_id' => $userId, 'stock_id' => $stock->id]);
    }

    private function countQueries(callable $run): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
