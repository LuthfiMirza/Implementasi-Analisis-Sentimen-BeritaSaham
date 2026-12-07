<?php

namespace Tests\Unit;

use App\Models\NewsArticle;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Services\Analytics\BacktestService;
use App\Services\Analytics\DecisionSupportService;
use App\Services\Prediction\FeatureBuilderService;
use App\Services\Prediction\ResearchPredictionFeatureService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BacktestServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_backtest_can_include_or_exclude_macro_news(): void
    {
        $stock = Stock::factory()->create(['code' => 'BBCA', 'company_name' => 'Bank Central Asia']);
        $startDate = Carbon::parse('2026-03-01', 'Asia/Jakarta');

        for ($i = 0; $i < 40; $i++) {
            $close = 1000 + ($i * 5);
            StockPrice::factory()->create([
                'stock_id' => $stock->id,
                'price_date' => $startDate->copy()->addDays($i),
                'open' => $close - 2,
                'high' => $close + 5,
                'low' => $close - 5,
                'close' => $close,
                'volume' => 1_000_000 + ($i * 1000),
                'interval_type' => '1d',
            ]);
        }

        NewsArticle::factory()->create([
            'stock_id' => null,
            'source_provider' => 'ojk_rss',
            'title' => 'OJK perkuat pasar modal dan perlindungan investor',
            'summary' => 'Pasar modal, emiten, dan investor tetap menjadi fokus penguatan regulasi.',
            'content_snippet' => 'Pasar modal, emiten, dan investor tetap menjadi fokus penguatan regulasi.',
            'full_text' => 'Pasar modal, emiten, dan investor tetap menjadi fokus penguatan regulasi.',
            'published_at' => Carbon::parse('2026-03-20', 'Asia/Jakarta'),
            'sentiment_label' => 'neutral',
            'sentiment_score' => 0.0,
            'relevance_score' => 0.62,
            'final_quality_score' => 0.68,
            'source_weight' => 1.1,
        ]);

        $dss = new class extends DecisionSupportService
        {
            public function __construct() {}

            public function analyze(Stock $stock, Collection $prices, Collection $articles, ?array $analytics = null): array
            {
                $hasMacro = $articles->contains(fn ($article) => $article->source_provider === 'ojk_rss');

                return [
                    'prediction' => $hasMacro ? 'down' : 'flat',
                    'prediction_confidence' => 0.6,
                    'final_score' => $hasMacro ? 0.75 : 0.1,
                    'sentiment_average' => 0.0,
                ];
            }
        };

        $service = new BacktestService($dss);

        $withMacro = $service->runForStock($stock, 30, 5, 5, 1.0, true);
        $withoutMacro = $service->runForStock($stock, 30, 5, 5, 1.0, false);

        $this->assertSame('down', $withMacro['results'][0]['prediction']);
        $this->assertSame('flat', $withoutMacro['results'][0]['prediction']);
        $this->assertTrue($withMacro['params']['includeMacroNews']);
        $this->assertFalse($withoutMacro['params']['includeMacroNews']);
    }

    public function test_backtest_uses_canonical_prices_when_duplicate_trade_dates_exist(): void
    {
        $stock = Stock::factory()->create(['code' => 'DEWA', 'company_name' => 'Darma Henwa']);
        $startDate = Carbon::parse('2026-03-01', 'Asia/Jakarta');

        for ($i = 0; $i < 40; $i++) {
            $date = $startDate->copy()->addDays($i);
            $close = 400 + $i;
            StockPrice::factory()->create([
                'stock_id' => $stock->id,
                'price_date' => $date,
                'open' => $close - 2,
                'high' => $close + 5,
                'low' => $close - 5,
                'close' => $close,
                'volume' => 900_000_000,
                'interval_type' => '1d',
                'source' => null,
            ]);

            if ($i >= 30 && $i <= 35) {
                StockPrice::factory()->create([
                    'stock_id' => $stock->id,
                    'price_date' => $date->copy()->setTime(15, 0),
                    'open' => 45,
                    'high' => 50,
                    'low' => 40,
                    'close' => 47.21,
                    'volume' => 2_000_000,
                    'interval_type' => '1d',
                    'source' => 'seed',
                ]);
            }
        }

        $dss = new class extends DecisionSupportService
        {
            public function __construct() {}

            public function analyze(Stock $stock, Collection $prices, Collection $articles, ?array $analytics = null): array
            {
                return [
                    'prediction' => 'up',
                    'prediction_confidence' => 0.6,
                    'final_score' => 0.7,
                    'sentiment_average' => 0.0,
                ];
            }
        };

        $service = new BacktestService($dss);
        $result = $service->runForStock($stock, 30, 5, 1, 1.0, false, null, 4);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertCount(4, $result['results']);
        foreach ($result['results'] as $row) {
            $this->assertLessThan(5.0, abs($row['actual_return']));
        }
    }

    public function test_backtest_bumi_and_dewa_payload_has_no_null_features_and_skips_incomplete_windows(): void
    {
        $tempDir = storage_path('framework/testing/p1b-backtest-'.uniqid());
        $stocksDir = $tempDir.'/stocks';
        File::ensureDirectoryExists($stocksDir);

        try {
            $dates = [];
            $cursor = CarbonImmutable::parse('2025-01-02', 'Asia/Jakarta');
            while (count($dates) < 250) {
                if (! $cursor->isWeekend()) {
                    $dates[] = $cursor->toDateString();
                }
                $cursor = $cursor->addDay();
            }

            $writeCsv = static function (string $path, array $dateList, float $start): void {
                $lines = ['date,open,high,low,close,adj_close,volume,dividends,splits,source'];
                foreach ($dateList as $idx => $d) {
                    $close = $start + ($idx * 1.2) + (($idx % 4) * 0.3);
                    $lines[] = sprintf('%s,%.4f,%.4f,%.4f,%.4f,%.4f,%d,0,0,test', $d, $close, $close * 1.02, $close * 0.98, $close, $close, 1_000_000 + ($idx * 1000));
                }
                File::put($path, implode("\n", $lines)."\n");
            };

            $writeCsv($tempDir.'/IHSG.csv', $dates, 7000.0);
            $writeCsv($stocksDir.'/BUMI.csv', $dates, 150.0);
            $writeCsv($stocksDir.'/DEWA.csv', $dates, 120.0);
            foreach (config('prediction.official_tickers', ['BBCA']) as $code) {
                $writeCsv($stocksDir."/{$code}.csv", $dates, 1000.0);
            }

            config([
                'prediction.serving_data_dir' => $tempDir,
                'services.python_prediction.endpoint' => 'http://prediction-api.test/predict',
            ]);

            $bumi = Stock::factory()->create(['code' => 'BUMI', 'company_name' => 'Bumi Resources']);
            $dewa = Stock::factory()->create(['code' => 'DEWA', 'company_name' => 'Darma Henwa']);

            // Insert last 65 trading dates into DB stock_prices for BUMI and DEWA
            $recentDates = array_slice($dates, -65);
            foreach ([$bumi, $dewa] as $stock) {
                foreach ($recentDates as $idx => $d) {
                    $close = 150.0 + ($idx * 1.5);
                    StockPrice::factory()->create([
                        'stock_id' => $stock->id,
                        'price_date' => Carbon::parse($d, 'Asia/Jakarta'),
                        'open' => $close - 1,
                        'high' => $close + 3,
                        'low' => $close - 3,
                        'close' => $close,
                        'volume' => 2_000_000,
                        'interval_type' => '1d',
                    ]);
                }
            }

            $capturedPayloads = [];
            Http::fake(function ($request) use (&$capturedPayloads) {
                $variant = $request['model_variant'] ?? '';
                $capturedPayloads[] = [
                    'variant' => $variant,
                    'features' => $request['features'] ?? [],
                ];

                if ($variant === 'dewa_regime') {
                    return Http::response([
                        'predicted_regime' => 'move',
                        'probability' => 0.61,
                        'model_variant' => 'dewa_regime',
                    ]);
                }

                return Http::response([
                    'predicted_direction' => 'up',
                    'probability' => 0.54,
                    'model_variant' => $variant,
                ]);
            });

            $dss = new class extends DecisionSupportService
            {
                public function __construct() {}

                public function analyze(Stock $stock, Collection $prices, Collection $articles, ?array $analytics = null): array
                {
                    return [
                        'prediction' => 'flat',
                        'prediction_confidence' => 0.5,
                        'final_score' => 50,
                        'sentiment_average' => 0.0,
                    ];
                }
            };

            $service = new BacktestService($dss, null, new FeatureBuilderService(ResearchPredictionFeatureService::forServing()));
            $bumiResult = $service->runForStock($bumi, 30, 5, 5, 1.0, false, null, 3);
            $dewaResult = $service->runForStock($dewa, 30, 5, 5, 1.0, false, null, 3);

            $this->assertNotEmpty($bumiResult['results']);
            $this->assertNotEmpty($dewaResult['results']);
            $this->assertNotEmpty($capturedPayloads);

            $variantsSeen = [];
            foreach ($capturedPayloads as $item) {
                $variantsSeen[$item['variant']] = true;
                $features = $item['features'];
                foreach (ResearchPredictionFeatureService::TECHNICAL_COLUMNS as $col) {
                    $this->assertNotNull(
                        $features[$col] ?? null,
                        "Feature {$col} must not be null for variant {$item['variant']}"
                    );
                }
                $this->assertContains($features['market_regime_bullish'], [0, 1]);
                $this->assertGreaterThanOrEqual(1, $features['regime_duration']);
                $this->assertSame(0.5, $features['return_5d_cross_section_rank']);
            }
            $this->assertArrayHasKey('bumi_technical', $variantsSeen);
            $this->assertArrayHasKey('dewa_technical', $variantsSeen);
            $this->assertArrayHasKey('dewa_regime', $variantsSeen);

            // Part 2: Incomplete features (short IHSG.csv -> regime is null) MUST skip windows and send NO requests
            $incompleteDir = $tempDir.'_incomplete';
            File::ensureDirectoryExists($incompleteDir.'/stocks');
            $writeCsv($incompleteDir.'/IHSG.csv', array_slice($dates, -10), 7000.0);
            $writeCsv($incompleteDir.'/stocks/BUMI.csv', $dates, 150.0);
            config(['prediction.serving_data_dir' => $incompleteDir]);

            $capturedPayloads = [];
            $serviceIncomplete = new BacktestService($dss, null, new FeatureBuilderService(ResearchPredictionFeatureService::forServing()));
            $incompleteResult = $serviceIncomplete->runForStock($bumi, 30, 5, 5, 1.0, false, null, 3);

            $this->assertSame([], $capturedPayloads);
            $this->assertArrayHasKey('error', $incompleteResult);
            $this->assertArrayNotHasKey('results', $incompleteResult);
        } finally {
            File::deleteDirectory($tempDir);
            File::deleteDirectory($tempDir.'_incomplete');
        }
    }
}
