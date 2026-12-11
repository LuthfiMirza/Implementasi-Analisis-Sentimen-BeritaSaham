<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\UserWatchlist;
use App\Services\Prediction\ResearchRankingService;
use Tests\TestCase;

class WatchlistPageTest extends TestCase
{
    public function test_watchlist_page_returns_200_for_authenticated_user(): void
    {
        $this->seedStock('BBCA');
        $this->app->instance(ResearchRankingService::class, new class extends ResearchRankingService
        {
            public function __construct() {}

            public function getRanking(array $stockCodes): array
            {
                return ['available' => false, 'ranked' => [], 'message' => 'test'];
            }
        });

        // Watchlist is a protected user workflow, not an admin-only page.
        $this->actingAsUser()->get('/watchlist')->assertOk();
    }

    public function test_table_shows_market_numbers_news_and_a_stable_default_order(): void
    {
        $user = $this->user();
        foreach (['TLKM' => 3000, 'ADRO' => 2000] as $code => $base) {
            $stock = $this->seedStock($code);
            UserWatchlist::create(['user_id' => $user->id, 'stock_id' => $stock->id]);
            for ($i = 24; $i >= 0; $i--) {
                StockPrice::factory()->create([
                    'stock_id' => $stock->id, 'interval_type' => '1d', 'price_date' => now()->subDays($i)->toDateString(),
                    'open' => $base, 'high' => $base + 20, 'low' => $base - 20,
                    'close' => $i === 0 ? $base * 1.05 : $base, 'volume' => $i === 0 ? 3_000_000 : 1_000_000,
                ]);
            }
        }
        $this->seedArticle(Stock::where('code', 'ADRO')->first(), ['sentiment_label' => 'positive', 'published_at' => now()]);

        $this->actingAs($user)->get('/watchlist')->assertOk()
            ->assertSeeInOrder(['data-code="ADRO"', 'data-code="TLKM"'], false)
            ->assertSeeText('2.100')
            ->assertSeeText('+5,00%')
            ->assertSeeText('3,00×')
            ->assertSeeText('Rp6,3 M')
            ->assertSeeText('1 positif')
            ->assertSee('<polyline', false)
            ->assertSee('keysignal_watchlist_sort', false)
            ->assertDontSee('>BUY<', false);
    }
}
