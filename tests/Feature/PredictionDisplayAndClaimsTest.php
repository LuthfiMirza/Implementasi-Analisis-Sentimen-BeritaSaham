<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\User;
use App\Services\Prediction\ResearchRankingService;
use App\Services\WatchlistService;
use App\Support\PredictionDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PredictionDisplayAndClaimsTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = storage_path('framework/testing/pred1_t3_'.uniqid());
        File::ensureDirectoryExists($this->tempDir.'/serving/stocks');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_prediction_display_helper_maps_internal_statuses_to_neutral_labels(): void
    {
        $this->assertSame('Model: naik', PredictionDisplay::statusLabel('Bullish Support'));
        $this->assertSame('Model: turun', PredictionDisplay::statusLabel('Warning'));
        $this->assertSame('Model: datar', PredictionDisplay::statusLabel('Wait and See'));
        $this->assertSame('Model: datar', PredictionDisplay::statusLabel('Hold'));
        $this->assertSame('Model: tanpa data', PredictionDisplay::statusLabel('Data Tidak Cukup'));
        $this->assertSame('Model: tanpa data', PredictionDisplay::statusLabel(null));

        $dewaRegimeInfo = PredictionDisplay::retrainCardStatus('dewa_regime', [
            'decision' => 'candidate_only',
            'new_macro_f1' => 0.511171,
            'new_metrics' => ['directional_accuracy' => 0.852183],
        ]);
        $this->assertTrue($dewaRegimeInfo['is_rejected']);
        $this->assertStringContainsString('akurasi rezim 85.2%', (string) $dewaRegimeInfo['summary']);
        $this->assertStringNotContainsString('akurasi arah', (string) $dewaRegimeInfo['summary']);
    }

    public function test_analytics_removes_stale_hardcoded_claims_shows_retrain_history_and_hides_confidence_percentages(): void
    {
        $servingDir = $this->tempDir.'/serving';
        $dates = $this->tradingDatesUntil(CarbonImmutable::now('Asia/Jakarta')->toDateString(), 230);
        $this->writePriceCsv($servingDir.'/IHSG.csv', $dates, 7200.0);
        foreach (array_merge(config('prediction.official_tickers', ['BBCA']), ['BUMI', 'DEWA']) as $code) {
            $this->writePriceCsv($servingDir."/stocks/{$code}.csv", $dates, 1000.0);
        }

        $historyPath = $this->tempDir.'/retrain_history.jsonl';
        File::put($historyPath, implode("\n", [
            json_encode([
                'timestamp' => '2026-12-07T04:59:07+00:00',
                'model' => 'technical',
                'decision' => 'promoted',
                'new_macro_f1' => 0.370912,
                'new_metrics' => ['macro_f1' => 0.370912, 'directional_accuracy' => 0.402343],
            ]),
            json_encode([
                'timestamp' => '2026-12-07T04:59:07+00:00',
                'model' => 'technical_sentiment',
                'decision' => 'promoted',
                'new_macro_f1' => 0.349499,
                'new_metrics' => ['macro_f1' => 0.349499, 'directional_accuracy' => 0.398188],
            ]),
            json_encode([
                'timestamp' => '2026-12-07T05:20:43+00:00',
                'model' => 'bumi_technical',
                'decision' => 'candidate_only',
                'new_macro_f1' => 0.331266,
                'new_metrics' => ['macro_f1' => 0.331266, 'random_macro_f1' => 0.337589],
                'reason' => 'new model does not beat the random baseline',
            ]),
            json_encode([
                'timestamp' => '2026-12-07T05:20:47+00:00',
                'model' => 'dewa_regime',
                'decision' => 'candidate_only',
                'new_macro_f1' => 0.511171,
                'new_metrics' => ['macro_f1' => 0.511171, 'directional_accuracy' => 0.852183, 'random_macro_f1' => 0.362616],
                'reason' => 'new model is worse',
            ]),
            json_encode([
                'timestamp' => '2026-12-07T05:20:56+00:00',
                'model' => 'dewa_technical',
                'decision' => 'candidate_only',
                'new_macro_f1' => null,
                'new_metrics' => ['macro_f1' => null, 'random_macro_f1' => 0.268817],
                'reason' => 'no fresh walk-forward score for the production algorithm',
            ]),
        ])."\n");

        config([
            'prediction.serving_data_dir' => $servingDir,
            'prediction.retrain_history_path' => $historyPath,
            'prediction.engine' => 'python',
            'prediction.python_endpoint' => 'http://prediction-api.test/predict',
            'services.python_prediction.endpoint' => 'http://prediction-api.test/predict',
        ]);

        Http::fake(function ($request) {
            $variant = $request['model_variant'] ?? 'technical';
            if ($variant === 'dewa_regime') {
                return Http::response([
                    'predicted_regime' => 'move',
                    'probability' => 0.823,
                    'confidence' => 0.823,
                    'model_variant' => 'dewa_regime',
                    'model_name' => 'dewa_logreg',
                    'basis' => 'Basis uji DEWA regime.',
                ]);
            }

            return Http::response([
                'predicted_direction' => 'up',
                'probability' => 0.614,
                'confidence' => 0.614,
                'model_variant' => $variant,
                'model_name' => 'stub_model',
                'basis' => 'Basis uji model.',
            ]);
        });

        $user = User::factory()->create();
        $bbca = Stock::factory()->create(['code' => 'BBCA', 'company_name' => 'Bank Central Asia']);
        $bumi = Stock::factory()->create(['code' => 'BUMI', 'company_name' => 'Bumi Resources']);
        $dewa = Stock::factory()->create(['code' => 'DEWA', 'company_name' => 'Darma Henwa']);

        $recentDates = array_slice($dates, -10);
        foreach ([$bbca, $bumi, $dewa] as $stock) {
            foreach ($recentDates as $i => $d) {
                StockPrice::factory()->create([
                    'stock_id' => $stock->id,
                    'price_date' => $d,
                    'open' => 100 + $i,
                    'high' => 105 + $i,
                    'low' => 98 + $i,
                    'close' => 102 + $i,
                    'volume' => 1_000_000,
                    'interval_type' => '1d',
                ]);
            }
        }

        // DEWA: no stale claims, shows rejected warning + retrain_history status, no 61.4% / 82.3% probability
        $dewaResp = $this->actingAs($user)->get('/analytics?code=DEWA');
        $dewaResp->assertOk()
            ->assertDontSee('macro F1 0.41', false)
            ->assertDontSee('directional accuracy 0.51', false)
            ->assertDontSee('sudah dipromosikan', false)
            ->assertDontSee('menang vs model lama', false)
            ->assertDontSee('61.4%', false)
            ->assertDontSee('82.3%', false)
            ->assertDontSee('Regime Probability', false)
            ->assertDontSee('>Probability<', false)
            ->assertDontSee('(0.614)', false)
            ->assertSee('Tidak lolos evaluasi ulang, jangan dipakai.', false)
            ->assertSee('no fresh walk-forward score for the production algorithm', false)
            ->assertSee('akurasi rezim 85.2%', false)
            ->assertSee('Basis uji model.', false)
            ->assertSee('Model:', false);

        // BUMI: shows rejected warning + 0.331 vs 0.338 from retrain_history.jsonl, no probability %
        $bumiResp = $this->actingAs($user)->get('/analytics?code=BUMI');
        $bumiResp->assertOk()
            ->assertDontSee('61.4%', false)
            ->assertSee('Tidak lolos evaluasi ulang, jangan dipakai.', false)
            ->assertSee('0.331', false)
            ->assertSee('0.338', false);

        // BBCA: no stale July 2026 metrics, shows promoted retrain status, no probability % or DSS "Bullish Support" / "confidence"
        $bbcaResp = $this->actingAs($user)->get('/analytics?code=BBCA');
        $bbcaResp->assertOk()
            ->assertDontSee('44.0%', false)
            ->assertDontSee('42.6%', false)
            ->assertDontSee('40.6%', false)
            ->assertDontSee('diukur 2026-07-20', false)
            ->assertDontSee('61.4%', false)
            ->assertDontSee('Bullish Support', false)
            ->assertDontSee('confidence', false)
            ->assertSee('keputusan: Model: naik', false)
            ->assertSee('0.371', false)
            ->assertSee('decision support', false);

        Http::assertSentCount(11);
    }

    public function test_dashboard_sidebar_and_watchlist_use_neutral_model_labels_without_buy_sell_or_confidence(): void
    {
        $user = User::factory()->create();
        $s1 = Stock::factory()->create(['code' => 'BBCA', 'company_name' => 'Bank Central Asia']);
        $s2 = Stock::factory()->create(['code' => 'BBRI', 'company_name' => 'Bank Rakyat Indonesia']);
        $s3 = Stock::factory()->create(['code' => 'BMRI', 'company_name' => 'Bank Mandiri']);
        $s4 = Stock::factory()->create(['code' => 'TLKM', 'company_name' => 'Telkom Indonesia']);

        // Render dashboard sidebar directly with all 4 internal statuses
        $html = view('dashboard.partials.sidebar', [
            'stocks' => collect([$s1, $s2, $s3, $s4]),
            'watchlistInsights' => collect([
                ['stock' => $s1, 'latest' => null, 'decision' => ['status' => 'Bullish Support', 'confidence' => 'Tinggi'], 'sparkline' => collect()],
                ['stock' => $s2, 'latest' => null, 'decision' => ['status' => 'Warning', 'confidence' => 'Tinggi'], 'sparkline' => collect()],
                ['stock' => $s3, 'latest' => null, 'decision' => ['status' => 'Wait and See', 'confidence' => 'Sedang'], 'sparkline' => collect()],
                ['stock' => $s4, 'latest' => null, 'decision' => ['status' => 'Data Tidak Cukup', 'confidence' => 'Rendah'], 'sparkline' => collect()],
            ]),
        ])->render();

        $this->assertStringContainsString('Model: naik', $html);
        $this->assertStringContainsString('Model: turun', $html);
        $this->assertStringContainsString('Model: datar', $html);
        $this->assertStringContainsString('Model: tanpa data', $html);
        $this->assertStringContainsString('watchlist-status-model', $html);
        $this->assertStringNotContainsString('>BUY<', $html);
        $this->assertStringNotContainsString('>SELL<', $html);
        $this->assertStringNotContainsString('watchlist-status-buy', $html);
        $this->assertStringNotContainsString('watchlist-status-sell', $html);

        // Dashboard sidebar WITHOUT computed insights MUST NOT show any "Model:" badge
        $htmlNoInsights = view('dashboard.partials.sidebar', [
            'stocks' => collect([$s1, $s2, $s3, $s4]),
            'watchlist' => collect([$s1, $s2]),
            'watchlistInsights' => collect(),
        ])->render();

        $this->assertStringNotContainsString('Model:', $htmlNoInsights);
        $this->assertStringNotContainsString('watchlist-status-model', $htmlNoInsights);

        // Watchlist page: neutral model label and no Conf: confidence badge
        app(WatchlistService::class)->add($user, $s1);

        // Real /dashboard route (where StockDashboardService sends empty watchlist_insights) MUST NOT show "Model:"
        $dashResp = $this->actingAs($user)->get('/dashboard');
        $dashResp->assertOk()
            ->assertSee('BBCA', false)
            ->assertDontSee('Model:', false)
            ->assertDontSee('watchlist-status-model', false);

        $this->app->instance(ResearchRankingService::class, new class extends ResearchRankingService
        {
            public function __construct() {}

            public function getRanking(array $stockCodes): array
            {
                return ['available' => false, 'ranked' => [], 'message' => 'test'];
            }
        });
        $watchResp = $this->actingAs($user)->get('/watchlist');
        $watchResp->assertOk()
            ->assertSee('Model:', false)
            ->assertDontSee('Bullish Support', false)
            ->assertDontSee('Conf:', false)
            ->assertDontSee('>BUY<', false)
            ->assertDontSee('>SELL<', false);
    }

    public function test_evaluasi_index_and_show_hide_model_confidence_percentages_and_use_neutral_status(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $servingDir = $this->tempDir.'/serving';
        $dates = $this->tradingDatesUntil(CarbonImmutable::now('Asia/Jakarta')->toDateString(), 230);
        $this->writePriceCsv($servingDir.'/IHSG.csv', $dates, 7200.0);
        foreach (config('prediction.official_tickers', ['BBCA']) as $code) {
            $this->writePriceCsv($servingDir."/stocks/{$code}.csv", $dates, 9000.0);
        }

        config([
            'prediction.serving_data_dir' => $servingDir,
            'prediction.engine' => 'python',
            'prediction.python_endpoint' => 'http://prediction-api.test/predict',
            'services.python_prediction.endpoint' => 'http://prediction-api.test/predict',
        ]);

        Http::fake([
            'http://prediction-api.test/predict' => Http::response([
                'predicted_direction' => 'up',
                'probability' => 0.674,
                'confidence' => 0.674,
                'model_variant' => 'technical',
            ]),
        ]);

        $stock = Stock::factory()->create(['code' => 'BBCA', 'company_name' => 'Bank Central Asia', 'is_active' => true]);
        foreach (array_slice($dates, -10) as $i => $d) {
            StockPrice::factory()->create([
                'stock_id' => $stock->id,
                'price_date' => $d,
                'open' => 9000 + ($i * 20),
                'high' => 9050 + ($i * 20),
                'low' => 8950 + ($i * 20),
                'close' => 9020 + ($i * 20),
                'volume' => 1_000_000,
                'interval_type' => '1d',
            ]);
        }

        // Render evaluasi/index with synthetic results carrying 0.674 confidence
        $indexHtml = view('evaluasi.index', [
            'results' => [[
                'code' => 'BBCA',
                'name' => 'Bank Central Asia',
                'sector' => 'Finance',
                'score' => 55,
                'status' => 'Bullish Support',
                'prediction' => 'up',
                'confidence' => 0.674,
                'data_date' => end($dates),
                'sentiment_avg' => 0.1,
                'news_count' => 3,
                'candle_count' => 10,
                'macd_trend' => null,
                'bb_position' => null,
                'stoch_signal' => null,
                'obv_trend' => null,
                'adx_strength' => null,
                'rsi' => 50,
                'fundamentals_updated_at' => null,
                'pbv' => null,
                'roe' => null,
                'scenario_bull' => 'Bull',
                'scenario_flat' => 'Neutral',
                'scenario_bear' => 'Bear',
            ]],
            'summary' => [
                'total' => 1,
                'bullish' => 1,
                'wait' => 0,
                'warning' => 0,
                'pred_up' => 1,
                'pred_flat' => 0,
                'pred_down' => 0,
                'pred_na' => 0,
                'avg_score' => 55,
                'avg_confidence' => 0.674,
                'high_coverage' => 0,
                'low_coverage' => 1,
                'avg_news' => 3,
                'ml_total' => 0,
                'ml_agree_rate' => 0,
            ],
            'computedAt' => now(),
            'sector' => null,
            'sectors' => collect(['Finance']),
            'sort' => 'score',
        ])->render();

        $this->assertStringContainsString('Model: naik', $indexHtml);
        $this->assertStringNotContainsString('Avg Confidence', $indexHtml);
        $this->assertStringNotContainsString('>Confidence<', $indexHtml);
        $this->assertStringNotContainsString('67.4%', $indexHtml);
        $this->assertStringNotContainsString('>Bullish Support<', $indexHtml);

        // Evaluasi show page with real Python prediction 0.674 -> hides 67.4% & Confidence:
        $showResp = $this->actingAs($user)->get('/evaluasi/BBCA');
        $showResp->assertOk()
            ->assertSee('Model: naik', false)
            ->assertSee('▲ UP', false)
            ->assertDontSee('Confidence:', false)
            ->assertDontSee('67.4%', false);
    }

    /**
     * @return list<string>
     */
    private function tradingDatesUntil(string $endDate, int $count): array
    {
        $dates = [];
        $cursor = CarbonImmutable::parse($endDate, 'Asia/Jakarta');
        while (count($dates) < $count) {
            if (! $cursor->isWeekend()) {
                $dates[] = $cursor->toDateString();
            }
            $cursor = $cursor->subDay();
        }

        return array_reverse($dates);
    }

    /**
     * @param  list<string>  $dates
     */
    private function writePriceCsv(string $path, array $dates, float $startPrice): void
    {
        $lines = ['date,open,high,low,close,adj_close,volume,dividends,splits,source'];
        foreach ($dates as $idx => $date) {
            $close = $startPrice + ($idx * 1.1) + (($idx % 5) * 0.4);
            $lines[] = sprintf('%s,%.4f,%.4f,%.4f,%.4f,%.4f,%d,0,0,test', $date, $close, $close * 1.01, $close * 0.99, $close, $close, 1_000_000 + ($idx * 1000));
        }
        File::put($path, implode("\n", $lines)."\n");
    }
}
