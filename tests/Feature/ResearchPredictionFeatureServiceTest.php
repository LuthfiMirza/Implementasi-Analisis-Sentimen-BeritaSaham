<?php

namespace Tests\Feature;

use App\Console\Commands\ExportPredictionResearchDatasetCommand;
use App\Models\Stock;
use App\Services\Prediction\PredictionDailyLoggerService;
use App\Services\Prediction\ResearchPredictionFeatureService;
use App\Services\Prediction\StockPredictionCardsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ResearchPredictionFeatureServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_features_compute_return_5d_cross_section_rank_from_stock_csvs(): void
    {
        $dir = storage_path('framework/testing/stock-csv-'.uniqid());
        File::ensureDirectoryExists($dir);

        $this->writePrices($dir.'/AAA.csv', [100, 100, 100, 100, 100, 110]);
        $this->writePrices($dir.'/BBB.csv', [100, 100, 100, 100, 100, 100]);
        $this->writePrices($dir.'/CCC.csv', [100, 100, 100, 100, 100, 90]);

        $stock = Stock::factory()->create(['code' => 'AAA']);
        $features = (new ResearchPredictionFeatureService($dir, $dir.'/missing-ihsg.csv'))
            ->buildForDate($stock, collect(), '2026-01-06');

        $this->assertSame(1.0, $features['return_5d_cross_section_rank']);
        $this->assertSame(0.10, $features['return_5d']);

        File::deleteDirectory($dir);
    }

    public function test_serving_cross_section_rank_matches_export_for_official_tickers_and_uses_official_plus_self_for_others(): void
    {
        $baseDir = storage_path('framework/testing/p1a-rank-'.uniqid());
        $stocksDir = $baseDir.'/stocks';
        File::ensureDirectoryExists($stocksDir);

        try {
            $dates = $this->tradingDates('2025-01-02', 230);
            $lastDate = end($dates);

            $this->writeSeriesWithFinal5dReturn($baseDir.'/IHSG.csv', $dates, 7000.0, 0.01);

            // 10 official tickers (with intentional tie between GOTO and INDF at +0.02)
            $officialReturns = [
                'BBCA' => -0.05,
                'BBRI' => -0.03,
                'BMRI' => -0.01,
                'TLKM' => 0.00,
                'ASII' => 0.01,
                'GOTO' => 0.02,
                'INDF' => 0.02,
                'ICBP' => 0.04,
                'ADRO' => 0.06,
                'UNVR' => 0.08,
            ];

            foreach ($officialReturns as $code => $ret5d) {
                $this->writeSeriesWithFinal5dReturn($stocksDir."/{$code}.csv", $dates, 1000.0, $ret5d);
            }

            // Extra non-official tickers with extreme & mid-pack returns that MUST NOT shift official ranks or each other
            $this->writeSeriesWithFinal5dReturn($stocksDir.'/BRPT.csv', $dates, 1000.0, 0.25);
            $this->writeSeriesWithFinal5dReturn($stocksDir.'/BUMI.csv', $dates, 1000.0, -0.25);
            $this->writeSeriesWithFinal5dReturn($stocksDir.'/DEWA.csv', $dates, 1000.0, 0.20);
            $this->writeSeriesWithFinal5dReturn($stocksDir.'/ANTM.csv', $dates, 1000.0, 0.03);

            config([
                'prediction.serving_data_dir' => $baseDir,
                'prediction.official_tickers' => array_keys($officialReturns),
            ]);

            $serving = ResearchPredictionFeatureService::forServing();

            // Compute export ranks via the exact ExportPredictionResearchDatasetCommand method on the 10 official rows
            $exportRows = [];
            foreach ($officialReturns as $code => $ret5d) {
                $exportRows[] = [
                    'ticker' => $code,
                    'reference_date' => $lastDate,
                    'return_5d' => $ret5d,
                    'return_5d_cross_section_rank' => null,
                ];
            }
            $command = new ExportPredictionResearchDatasetCommand(new ResearchPredictionFeatureService($stocksDir, $baseDir.'/IHSG.csv'));
            $method = new \ReflectionMethod(ExportPredictionResearchDatasetCommand::class, 'applyCrossSectionalReturnRanks');
            $method->setAccessible(true);
            $rankedExportRows = $method->invoke($command, $exportRows);
            $expectedByTicker = [];
            foreach ($rankedExportRows as $row) {
                $expectedByTicker[$row['ticker']] = $row['return_5d_cross_section_rank'];
            }

            // Every official ticker serving rank MUST equal export rank identically (unaffected by BRPT/BUMI/DEWA)
            foreach ($officialReturns as $code => $_) {
                $stock = Stock::factory()->create(['code' => $code]);
                $features = $serving->buildForDate($stock, collect(), $lastDate);
                $this->assertSame(
                    $expectedByTicker[$code],
                    $features['return_5d_cross_section_rank'],
                    "Serving rank mismatch for official ticker {$code}"
                );
            }

            // Non-official BRPT (+0.25) is highest among 10 official + BRPT (11 tickers) => 10/10 = 1.0
            $brpt = Stock::factory()->create(['code' => 'BRPT']);
            $brptFeatures = $serving->buildForDate($brpt, collect(), $lastDate);
            $this->assertSame(1.0, $brptFeatures['return_5d_cross_section_rank']);

            // Non-official BUMI (-0.25) is lowest among 10 official + BUMI (11 tickers) => 0/10 = 0.0
            $bumi = Stock::factory()->create(['code' => 'BUMI']);
            $bumiFeatures = $serving->buildForDate($bumi, collect(), $lastDate);
            $this->assertSame(0.0, $bumiFeatures['return_5d_cross_section_rank']);

            // Non-official DEWA (+0.20) is highest among 10 official + DEWA (NOT below BRPT!) => 1.0
            $dewa = Stock::factory()->create(['code' => 'DEWA']);
            $dewaFeatures = $serving->buildForDate($dewa, collect(), $lastDate);
            $this->assertSame(1.0, $dewaFeatures['return_5d_cross_section_rank']);

            // Mid-pack non-official ANTM (+0.03) sits at 0-based position 7 among 10 official + ANTM (11 tickers) => 7/10 = 0.7
            $antm = Stock::factory()->create(['code' => 'ANTM']);
            $antmFeatures = $serving->buildForDate($antm, collect(), $lastDate);
            $this->assertSame(0.7, $antmFeatures['return_5d_cross_section_rank']);
        } finally {
            File::deleteDirectory($baseDir);
        }
    }

    public function test_bumi_and_dewa_special_variants_receive_0_5_while_v6a_v6b_receive_official_plus_self(): void
    {
        $baseDir = storage_path('framework/testing/p1a-variants-'.uniqid());
        $stocksDir = $baseDir.'/stocks';
        $logPath = $baseDir.'/prediction_log/log.jsonl';
        File::ensureDirectoryExists($stocksDir);

        try {
            $dates = $this->tradingDates('2025-01-02', 230);
            $lastDate = end($dates);

            $this->writeSeriesWithFinal5dReturn($baseDir.'/IHSG.csv', $dates, 7000.0, 0.01);
            foreach (['BBCA', 'BBRI', 'BMRI', 'TLKM', 'ASII', 'GOTO', 'INDF', 'ICBP', 'ADRO', 'UNVR'] as $idx => $code) {
                $this->writeSeriesWithFinal5dReturn($stocksDir."/{$code}.csv", $dates, 1000.0, -0.02 + ($idx * 0.005));
            }
            $this->writeSeriesWithFinal5dReturn($stocksDir.'/BUMI.csv', $dates, 150.0, -0.25);
            $this->writeSeriesWithFinal5dReturn($stocksDir.'/DEWA.csv', $dates, 120.0, 0.25);
            File::put($baseDir.'/refresh.json', json_encode(['close_date' => $lastDate]));

            config([
                'prediction.serving_data_dir' => $baseDir,
                'prediction.log_path' => $logPath,
                'prediction.python_endpoint' => 'http://prediction-api.test/predict',
                'services.python_prediction.endpoint' => 'http://prediction-api.test/predict',
            ]);

            $bumi = Stock::factory()->create(['code' => 'BUMI', 'is_active' => true]);
            $dewa = Stock::factory()->create(['code' => 'DEWA', 'is_active' => true]);

            $captured = [];
            Http::fake(function ($request) use (&$captured) {
                $variant = $request['model_variant'] ?? 'technical';
                $ticker = $request['features']['stock'] ?? '?';
                $captured["{$ticker}|{$variant}"] = $request['features']['return_5d_cross_section_rank'] ?? null;

                if ($variant === 'dewa_regime') {
                    return Http::response([
                        'predicted_regime' => 'move',
                        'probability' => 0.6,
                        'probabilities' => ['move' => 0.6, 'no_move' => 0.4],
                        'model_variant' => $variant,
                    ]);
                }

                return Http::response([
                    'predicted_direction' => 'up',
                    'probability' => 0.55,
                    'probabilities' => ['down' => 0.2, 'flat' => 0.25, 'up' => 0.55],
                    'model_variant' => $variant,
                ]);
            });

            // 1. Check PredictionDailyLoggerService (sends BOTH V6A/V6B and special variants for BUMI/DEWA)
            app(PredictionDailyLoggerService::class)->logDaily(false, CarbonImmutable::parse($lastDate.' 17:30:00', 'Asia/Jakarta'));

            $this->assertSame(0.0, $captured['BUMI|technical']);
            $this->assertSame(0.0, $captured['BUMI|technical_sentiment']);
            $this->assertSame(0.5, $captured['BUMI|bumi_technical']);
            $this->assertSame(1.0, $captured['DEWA|technical']);
            $this->assertSame(1.0, $captured['DEWA|technical_sentiment']);
            $this->assertSame(0.5, $captured['DEWA|dewa_technical']);
            $this->assertSame(0.5, $captured['DEWA|dewa_regime']);

            // 2. Check StockPredictionCardsService
            $captured = [];
            $serving = ResearchPredictionFeatureService::forServing();
            $cards = app(StockPredictionCardsService::class);
            $cards->buildPredictionsForStock($bumi, array_merge(['stock' => 'BUMI'], $serving->buildForDate($bumi, collect(), $lastDate)));
            $cards->buildPredictionsForStock($dewa, array_merge(['stock' => 'DEWA'], $serving->buildForDate($dewa, collect(), $lastDate)));

            $this->assertSame(0.5, $captured['BUMI|bumi_technical']);
            $this->assertSame(0.5, $captured['DEWA|dewa_technical']);
            $this->assertSame(0.5, $captured['DEWA|dewa_regime']);
        } finally {
            File::deleteDirectory($baseDir);
        }
    }

    /**
     * @return list<string>
     */
    private function tradingDates(string $startDate, int $count): array
    {
        $dates = [];
        $cursor = CarbonImmutable::parse($startDate, 'Asia/Jakarta');
        while (count($dates) < $count) {
            if (! $cursor->isWeekend()) {
                $dates[] = $cursor->toDateString();
            }
            $cursor = $cursor->addDay();
        }

        return $dates;
    }

    /**
     * @param  list<string>  $dates
     */
    private function writeSeriesWithFinal5dReturn(string $path, array $dates, float $basePrice, float $final5dReturn): void
    {
        $count = count($dates);
        $lines = ['date,open,high,low,close,adj_close,volume,dividends,splits,source'];
        for ($i = 0; $i < $count; $i++) {
            $close = $basePrice + ($i * 0.5);
            if ($i === $count - 1) {
                $fiveDaysAgo = $basePrice + (($i - 5) * 0.5);
                $close = $fiveDaysAgo * (1.0 + $final5dReturn);
            }
            $lines[] = sprintf(
                '%s,%.6f,%.6f,%.6f,%.6f,%.6f,1000000,0,0,test',
                $dates[$i],
                $close,
                $close * 1.01,
                $close * 0.99,
                $close,
                $close,
            );
        }
        File::put($path, implode("\n", $lines)."\n");
    }

    private function writePrices(string $path, array $closes): void
    {
        $handle = fopen($path, 'wb');
        fputcsv($handle, ['date', 'open', 'high', 'low', 'close', 'adj_close', 'volume']);
        foreach ($closes as $index => $close) {
            fputcsv($handle, [
                '2026-01-0'.($index + 1),
                $close,
                $close,
                $close,
                $close,
                $close,
                1000,
            ]);
        }
        fclose($handle);
    }
}
