<?php

namespace Tests\Feature;

use App\Models\IdxDailySummary;
use App\Models\NewsArticle;
use App\Models\Stock;
use App\Services\News\NewsEffectStudyService as Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Sc3NewsEffectTest extends TestCase
{
    use RefreshDatabase;

    private const DATES = ['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'];

    private function map(string $published, string $provider = 'rss_local'): ?string
    {
        $t = Study::normalizeArticleTimestamp($published, '2026-12-30 00:00:00', $provider);

        return Study::mapToEventTradingDate($t['pub_wib'], $t['time_unknown'], self::DATES, array_flip(self::DATES));
    }

    public function test_cutoff_16_wib_holidays_unknown_time_and_utc_providers(): void
    {
        $this->assertSame('2026-12-01', $this->map('2026-12-01 16:00:00'));
        $this->assertSame('2026-12-02', $this->map('2026-12-01 16:00:01'));
        $this->assertSame('2026-12-02', $this->map('2026-12-01 00:00:00'), 'jam tidak diketahui');
        $this->assertSame('2026-12-07', $this->map('2026-12-05 10:00:00'), 'Sabtu');
        // 10:00 UTC = 17:00 WIB.
        $this->assertSame('2026-12-02', $this->map('2026-12-01 10:00:00', 'google_news_rss'));
    }

    public function test_article_dated_after_it_was_fetched_is_rejected(): void
    {
        $t = Study::normalizeArticleTimestamp('2026-12-05 10:00:00', '2026-12-01 10:00:00', 'rss_local');
        $this->assertTrue($t['is_future_corrupt']);
    }

    public function test_similar_titles_count_as_duplicates(): void
    {
        $a = Study::titleTokens('Laba BBCA naik 10 persen kuartal tiga - Kontan');
        $b = Study::titleTokens('Laba BBCA Naik 10 Persen Kuartal Tiga | Bisnis.com');
        $this->assertGreaterThanOrEqual(0.65, Study::jaccardSimilarity($a, $b));
        $this->assertLessThan(0.65, Study::jaccardSimilarity($a, Study::titleTokens('BBCA bagi dividen interim bulan depan')));
    }

    public function test_return_starts_at_next_open_survives_split_and_small_sample_is_not_claimed(): void
    {
        $stock = Stock::factory()->create(['code' => 'AAAA']);
        foreach (self::DATES as $i => $d) {
            // Split 1:2 pada 7 Des: previous IDX sudah disesuaikan, close turun separuh.
            $close = $i >= 5 ? 50 : 100;
            $this->idx('AAAA', $d, $d === '2026-12-02' ? 100 : $close, $close, $d === '2026-12-07' ? 50 : null);
        }
        foreach (self::DATES as $d) {
            $this->idx('BBBB', $d, 100, 100);
            $this->idx('CCCC', $d, 100, 100);
        }
        // Hari berita melonjak; lonjakan itu tidak boleh masuk hasil "sesudah".
        IdxDailySummary::where('stock_code', 'AAAA')->where('trade_date', 'like', '2026-12-01%')->update(['close' => 130]);
        NewsArticle::factory()->create([
            'stock_id' => $stock->id, 'title' => 'AAAA raih kontrak besar', 'sentiment_label' => 'positive',
            'source_provider' => 'rss_local', 'published_at' => '2026-12-01 10:00:00', 'created_at' => '2026-12-01 11:00:00',
        ]);

        $r = app(Study::class)->runStudy(null);
        $w = $r['overall_groups'][0]['windows'];

        $this->assertSame(1, $w['+5']['n']);
        $this->assertEqualsWithDelta(0.0, $w['+5']['mean_ar_pct'], 0.001, 'split tidak boleh terbaca sebagai turun 50%');
        $this->assertEqualsWithDelta(30.0, $w['0']['mean_ar_pct'], 0.001);
        $this->assertSame('sampel belum cukup', $w['+5']['verdict']);
    }

    public function test_bootstrap_interval_is_not_degenerate_with_power_of_two_clusters(): void
    {
        $items = [];
        for ($i = 0; $i < 128; $i++) {
            $items[] = ['event_date' => 'd'.$i, 'ar' => (float) ($i % 7) - 3];
        }
        $b = Study::clusterBootstrapStats($items);

        $this->assertGreaterThan(0.05, $b['se']);
        $this->assertLessThan($b['ci_high'], $b['ci_low']);
    }

    public function test_page_requires_login_and_works_without_results(): void
    {
        $this->get('/berita-efek')->assertRedirect('/login');
        $this->actingAsUser();
        $this->get('/berita-efek')->assertOk()->assertSeeText('bukan saran beli atau jual');
    }

    private function idx(string $code, string $date, float $open, float $close, ?float $previous = null): void
    {
        IdxDailySummary::create([
            'trade_date' => $date, 'stock_code' => $code, 'stock_name' => $code, 'open' => $open,
            'close' => $close, 'previous' => $previous ?? $close, 'volume' => 1000, 'value' => 10_000_000_000, 'source' => 'idx_scrape',
        ]);
    }
}
