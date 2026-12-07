<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Services\Prediction\PredictionDailyLoggerService;
use App\Services\Prediction\PredictionLogScorerService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PredictionDailyLogAndScoreTest extends TestCase
{
    use RefreshDatabase;

    private string $tempBase;

    private string $servingDir;

    private string $logPath;

    private string $scorecardPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempBase = storage_path('framework/testing/pred1_p0_'.uniqid());
        $this->servingDir = $this->tempBase.'/serving_prices';
        $this->logPath = $this->tempBase.'/prediction_log/log.jsonl';
        $this->scorecardPath = $this->tempBase.'/output/scorecard.json';

        File::ensureDirectoryExists($this->servingDir.'/stocks');

        config([
            'prediction.serving_data_dir' => $this->servingDir,
            'prediction.log_path' => $this->logPath,
            'prediction.scorecard_path' => $this->scorecardPath,
            'prediction.python_endpoint' => 'http://prediction-api.test/predict',
            'services.python_prediction.endpoint' => 'http://prediction-api.test/predict',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempBase);
        parent::tearDown();
    }

    public function test_daily_logger_is_idempotent_and_logs_all_required_variants_and_fields(): void
    {
        Stock::factory()->create(['code' => 'BBCA', 'is_active' => true]);
        Stock::factory()->create(['code' => 'BUMI', 'is_active' => true]);
        Stock::factory()->create(['code' => 'DEWA', 'is_active' => true]);
        Stock::factory()->create(['code' => 'BRPT', 'is_active' => true]);
        Stock::factory()->create(['code' => 'MISSING', 'is_active' => true]);
        Stock::factory()->create(['code' => 'INACTIVE', 'is_active' => false]);

        $dates = $this->tradingDates('2025-11-03', 260);
        $lastDate = end($dates);

        $this->writePriceCsv($this->servingDir.'/IHSG.csv', $dates, 7200.0, 0.0005);
        $this->writePriceCsv($this->servingDir.'/stocks/BBCA.csv', $dates, 9000.0, 0.001);
        $this->writePriceCsv($this->servingDir.'/stocks/BUMI.csv', $dates, 150.0, 0.002);
        $this->writePriceCsv($this->servingDir.'/stocks/DEWA.csv', $dates, 120.0, 0.0015);
        $this->writePriceCsv($this->servingDir.'/stocks/BRPT.csv', $dates, 1000.0, -0.0005);
        File::put($this->servingDir.'/refresh.json', json_encode([
            'close_date' => $lastDate,
            'refreshed_at' => $lastDate.' 17:00:00',
            'rebuilt' => 4,
            'failed' => ['MISSING'],
        ]));

        Http::fake(function ($request) {
            $variant = $request['model_variant'] ?? 'technical';

            if ($variant === 'dewa_regime') {
                return Http::response([
                    'predicted_regime' => 'move',
                    'probability' => 0.64,
                    'confidence' => 0.64,
                    'probabilities' => ['move' => 0.64, 'no_move' => 0.36],
                    'model_variant' => 'dewa_regime',
                    'model_version' => 'dewa_regime_v1',
                    'trained_at' => '2026-07-21T17:36:23+07:00',
                ]);
            }

            if ($variant === 'technical_sentiment' && ($request['features']['stock'] ?? null) === 'BRPT') {
                return Http::response([
                    'predicted_direction' => null,
                    'probability' => null,
                    'confidence' => null,
                    'probabilities' => null,
                    'model_variant' => 'technical_sentiment',
                    'model_version' => 'v6b_test',
                    'trained_at' => '2026-12-07T11:59:06+07:00',
                    'has_sufficient_sentiment_data' => false,
                ]);
            }

            return Http::response([
                'predicted_direction' => 'up',
                'probability' => 0.52,
                'confidence' => 0.52,
                'probabilities' => ['down' => 0.21, 'flat' => 0.27, 'up' => 0.52],
                'model_variant' => $variant,
                'model_version' => "{$variant}_v1",
                'trained_at' => '2026-12-07T11:58:56+07:00',
            ]);
        });

        $logger = app(PredictionDailyLoggerService::class);
        $now = CarbonImmutable::parse($lastDate.' 17:30:00', 'Asia/Jakarta');

        $firstRun = $logger->logDaily(false, $now);
        // 5 active stocks * 2 base variants (10) + BUMI (1) + DEWA (2) = 13 rows
        $this->assertFalse($firstRun['skipped']);
        $this->assertSame(13, $firstRun['written']);
        $this->assertSame(0, $firstRun['skipped_existing']);

        $rawAfterFirst = File::get($this->logPath);
        $lines = array_values(array_filter(explode("\n", trim($rawAfterFirst))));
        $this->assertCount(13, $lines);

        $rows = array_map(fn (string $l) => json_decode($l, true), $lines);
        $byKey = [];
        foreach ($rows as $r) {
            $byKey["{$r['ticker']}|{$r['variant']}"] = $r;
        }

        // Inactive stock excluded
        $this->assertArrayNotHasKey('INACTIVE|technical', $byKey);

        // Required variants exist
        $this->assertArrayHasKey('BBCA|technical', $byKey);
        $this->assertArrayHasKey('BBCA|technical_sentiment', $byKey);
        $this->assertArrayHasKey('BUMI|technical', $byKey);
        $this->assertArrayHasKey('BUMI|technical_sentiment', $byKey);
        $this->assertArrayHasKey('BUMI|bumi_technical', $byKey);
        $this->assertArrayHasKey('DEWA|technical', $byKey);
        $this->assertArrayHasKey('DEWA|technical_sentiment', $byKey);
        $this->assertArrayHasKey('DEWA|dewa_technical', $byKey);
        $this->assertArrayHasKey('DEWA|dewa_regime', $byKey);

        // Verify exact schema on directional & regime entries
        $bbca = $byKey['BBCA|technical'];
        $this->assertSame($lastDate, $bbca['feature_date']);
        $this->assertSame('ok', $bbca['status']);
        $this->assertFalse($bbca['late']);
        $this->assertTrue($bbca['official10']);
        $this->assertSame('up', $bbca['direction']);
        $this->assertSame(['down' => 0.21, 'flat' => 0.27, 'up' => 0.52], $bbca['probabilities']);
        $this->assertIsFloat($bbca['atr14_pct']);
        $this->assertSame('technical_v1', $bbca['model_version']);
        $this->assertSame('2026-12-07T11:58:56+07:00', $bbca['trained_at']);

        $dewaRegime = $byKey['DEWA|dewa_regime'];
        $this->assertSame('move', $dewaRegime['regime']);
        $this->assertArrayNotHasKey('direction', $dewaRegime);
        $this->assertSame(['move' => 0.64, 'no_move' => 0.36], $dewaRegime['probabilities']);
        $this->assertFalse($dewaRegime['official10']);

        // Insufficient sentiment & missing CSV are logged as data_unavailable
        $this->assertSame('data_unavailable', $byKey['BRPT|technical_sentiment']['status']);
        $this->assertNull($byKey['BRPT|technical_sentiment']['direction']);
        $this->assertSame('data_unavailable', $byKey['MISSING|technical']['status']);
        $this->assertNull($byKey['MISSING|technical']['probabilities']);

        // Idempotency: second run writes 0 lines and file bytes remain identical
        $secondRun = $logger->logDaily(false, $now->addMinutes(10));
        $this->assertSame(0, $secondRun['written']);
        $this->assertSame(13, $secondRun['skipped_existing']);
        $this->assertSame($rawAfterFirst, File::get($this->logPath));

        // --if-stale skips immediately once all keys for latestMarketCloseDate are present
        $staleRun = $logger->logDaily(true, $now->addMinutes(20));
        $this->assertTrue($staleRun['skipped']);
        $this->assertSame('already_logged', $staleRun['reason']);
    }

    public function test_if_stale_waits_for_serving_prices_refresh_json(): void
    {
        Stock::factory()->create(['code' => 'BBCA', 'is_active' => true]);
        $dates = $this->tradingDates('2025-11-03', 260);
        $this->writePriceCsv($this->servingDir.'/IHSG.csv', $dates, 7200.0, 0.0005);
        $this->writePriceCsv($this->servingDir.'/stocks/BBCA.csv', $dates, 9000.0, 0.001);

        $logger = app(PredictionDailyLoggerService::class);
        $now = CarbonImmutable::parse('2026-12-07 17:00:00', 'Asia/Jakarta');

        // Without refresh.json -> skipped
        $resMissing = $logger->logDaily(true, $now);
        $this->assertTrue($resMissing['skipped']);
        $this->assertSame('serving_prices_not_ready', $resMissing['reason']);

        // With outdated refresh.json -> skipped
        File::put($this->servingDir.'/refresh.json', json_encode([
            'close_date' => '2026-12-06',
            'refreshed_at' => '2026-12-06 19:00:00',
        ]));
        $resOutdated = $logger->logDaily(true, $now);
        $this->assertTrue($resOutdated['skipped']);
        $this->assertSame('serving_prices_not_ready', $resOutdated['reason']);
        $this->assertFileDoesNotExist($this->logPath);
    }

    public function test_api_error_logs_data_unavailable_never_heuristic_and_if_stale_skips_when_api_down(): void
    {
        Stock::factory()->create(['code' => 'BBCA', 'is_active' => true]);
        $dates = $this->tradingDates('2025-11-03', 260);
        $lastDate = end($dates);
        $this->writePriceCsv($this->servingDir.'/IHSG.csv', $dates, 7200.0, 0.0005);
        $this->writePriceCsv($this->servingDir.'/stocks/BBCA.csv', $dates, 9000.0, 0.001);
        File::put($this->servingDir.'/refresh.json', json_encode([
            'close_date' => $lastDate,
            'refreshed_at' => $lastDate.' 17:00:00',
        ]));

        Http::fake([
            'http://prediction-api.test/health' => Http::response(['status' => 'error'], 503),
            'http://prediction-api.test/predict' => Http::response(['detail' => 'server error'], 500),
        ]);

        $logger = app(PredictionDailyLoggerService::class);
        $now = CarbonImmutable::parse($lastDate.' 17:30:00', 'Asia/Jakarta');

        // --if-stale skips without writing if API is unreachable
        $staleResult = $logger->logDaily(true, $now);
        $this->assertTrue($staleResult['skipped']);
        $this->assertSame('prediction_api_unavailable', $staleResult['reason']);
        $this->assertFileDoesNotExist($this->logPath);

        // Explicit run logs data_unavailable (never heuristic fallback as ok)
        $explicitResult = $logger->logDaily(false, $now);
        $this->assertSame(2, $explicitResult['written']);
        $this->assertSame(0, $explicitResult['ok']);
        $this->assertSame(2, $explicitResult['data_unavailable']);

        $rows = array_map(
            fn (string $l) => json_decode($l, true),
            array_values(array_filter(explode("\n", trim(File::get($this->logPath)))))
        );
        foreach ($rows as $row) {
            $this->assertSame('data_unavailable', $row['status']);
            $this->assertNull($row['direction']);
            $this->assertNull($row['probabilities']);
        }
    }

    public function test_late_entry_detection_and_exclusion_from_scoring(): void
    {
        $logger = app(PredictionDailyLoggerService::class);

        // Friday close -> deadline is Monday 09:00 WIB
        $this->assertFalse($logger->isLate('2026-12-04', '2026-12-04', CarbonImmutable::parse('2026-12-04 17:00:00', 'Asia/Jakarta')));
        $this->assertFalse($logger->isLate('2026-12-04', '2026-12-04', CarbonImmutable::parse('2026-12-07 08:59:59', 'Asia/Jakarta')));
        $this->assertTrue($logger->isLate('2026-12-04', '2026-12-04', CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta')));

        // Older feature_date than latestMarketCloseDate -> always late
        $this->assertTrue($logger->isLate('2026-12-03', '2026-12-04', CarbonImmutable::parse('2026-12-04 17:00:00', 'Asia/Jakarta')));

        // Verify scorer excludes late=true entries
        $dates = $this->tradingDates('2026-01-05', 10);
        $this->writeCustomPriceCsv($this->servingDir.'/stocks/BBCA.csv', [
            [$dates[0], 100.0, 100.0],
            [$dates[1], 101.0, 101.0],
            [$dates[2], 102.0, 102.0],
            [$dates[3], 103.0, 103.0],
            [$dates[4], 104.0, 104.0],
            [$dates[5], 110.0, 110.0],
        ]);

        File::ensureDirectoryExists(dirname($this->logPath));
        File::put($this->logPath, implode("\n", [
            json_encode([
                'feature_date' => $dates[0],
                'logged_at' => $dates[0].'T18:00:00+07:00',
                'ticker' => 'BBCA',
                'variant' => 'technical',
                'direction' => 'up',
                'probabilities' => ['up' => 0.6, 'flat' => 0.2, 'down' => 0.2],
                'atr14_pct' => 0.02,
                'official10' => true,
                'status' => 'ok',
                'late' => true,
            ]),
        ])."\n");

        $scorecard = app(PredictionLogScorerService::class)->score();
        $this->assertSame(0, $scorecard['counts']['scored_entries']);
        $this->assertSame(1, $scorecard['counts']['excluded_late_entries']);
        $this->assertSame(0, $scorecard['groups']['official10']['technical']['entry_count']);
    }

    public function test_scorer_hides_summary_numbers_before_60_dates_and_reveals_at_60_dates_with_exact_metrics(): void
    {
        $scorer = app(PredictionLogScorerService::class);

        // Exact boundary checks on all 4 variant label rules
        $this->assertSame('up', $scorer->actualLabel('technical', 0.015, 0.02));
        $this->assertSame('down', $scorer->actualLabel('technical', -0.015, 0.02));
        $this->assertSame('flat', $scorer->actualLabel('technical', 0.01499, 0.02));
        $this->assertSame('up', $scorer->actualLabel('bumi_technical', 0.027, 0.04));
        $this->assertSame('down', $scorer->actualLabel('bumi_technical', -0.027, 0.04));
        $this->assertSame('flat', $scorer->actualLabel('bumi_technical', 0.0269, 0.04));
        // DEWA directional: strict > / < 0.5 * atr14_pct
        $this->assertSame('flat', $scorer->actualLabel('dewa_technical', 0.025, 0.05));
        $this->assertSame('up', $scorer->actualLabel('dewa_technical', 0.0251, 0.05));
        $this->assertSame('down', $scorer->actualLabel('dewa_technical', -0.0251, 0.05));
        // DEWA regime: strict |r| > 0.005
        $this->assertSame('no_move', $scorer->actualLabel('dewa_regime', 0.005, 0.05));
        $this->assertSame('move', $scorer->actualLabel('dewa_regime', -0.0051, 0.05));

        // Build 66 trading dates (60 entry dates + 5 forward bars + 1 extra)
        $dates = $this->tradingDates('2026-01-05', 66);

        // Synthetic prices where every 5-bar return is known exactly:
        // BBCA: close_adj grows by +5% over 5 bars for dates 0..39, -5% over 5 bars for dates 40..59
        // Use adj_close consistently even when raw close splits 2:1 on bar 30!
        $bbcaRows = [];
        $bmriRows = [];
        $bumiRows = [];
        $dewaRows = [];
        foreach ($dates as $i => $d) {
            // Simple periodic pattern: every step has deterministic adj_close
            // Let's make BBCA adj_close = 100 * (1.01)^i => exact 5-bar return = (1.01)^5 - 1 = +0.05101005 (always 'up')
            // Raw close halves after index 30 to test split consistency via adj_close
            $bbcaAdj = 100.0 * pow(1.01, $i);
            $bbcaClose = $i >= 30 ? $bbcaAdj / 2.0 : $bbcaAdj;
            $bbcaRows[] = [$d, $bbcaClose, $bbcaAdj];

            // BMRI adj_close constant = 100.0 => exact 5-bar return = 0.0 (always 'flat')
            $bmriRows[] = [$d, 100.0, 100.0];

            // BUMI adj_close = 100 * (1.006)^i => exact 5-bar return = +0.030362 (> 0.027, always 'up')
            $bumiRows[] = [$d, 100.0 * pow(1.006, $i), 100.0 * pow(1.006, $i)];

            // DEWA adj_close = 100 * (1.004)^i => exact 5-bar return = +0.020161 (> 0.005 move, and < 0.025 when atr14_pct=0.05 => 'flat')
            $dewaRows[] = [$d, 100.0 * pow(1.004, $i), 100.0 * pow(1.004, $i)];
        }
        $this->writeCustomPriceCsv($this->servingDir.'/stocks/BBCA.csv', $bbcaRows);
        $this->writeCustomPriceCsv($this->servingDir.'/stocks/BMRI.csv', $bmriRows);
        $this->writeCustomPriceCsv($this->servingDir.'/stocks/BUMI.csv', $bumiRows);
        $this->writeCustomPriceCsv($this->servingDir.'/stocks/DEWA.csv', $dewaRows);

        // First write 59 dates -> MUST hide all summary metrics!
        File::ensureDirectoryExists(dirname($this->logPath));
        $entries59 = [];
        for ($i = 0; $i < 59; $i++) {
            $entries59[] = $this->makeValidLogEntry($dates[$i], 'BBCA', 'technical', 'up', true, 0.02);
            $entries59[] = $this->makeValidLogEntry($dates[$i], 'BMRI', 'technical', 'flat', true, 0.02);
        }
        File::put($this->logPath, implode("\n", array_map('json_encode', $entries59))."\n");

        $card59 = $scorer->score();
        $bucket59 = $card59['groups']['official10']['technical'];
        $this->assertFalse($bucket59['ready']);
        $this->assertSame('mengumpulkan data (59/60)', $bucket59['status']);
        $this->assertSame(118, $bucket59['entry_count']);
        $this->assertSame(59, $bucket59['date_count']);
        $this->assertArrayNotHasKey('accuracy', $bucket59);
        $this->assertArrayNotHasKey('actual_class_shares', $bucket59);
        $this->assertArrayNotHasKey('up_excess_return_5d_net', $bucket59);

        // Now append the 60th date (plus BUMI/DEWA 60 dates) -> MUST reveal exact metrics!
        $entriesMore = [
            $this->makeValidLogEntry($dates[59], 'BBCA', 'technical', 'up', true, 0.02),
            $this->makeValidLogEntry($dates[59], 'BMRI', 'technical', 'flat', true, 0.02),
        ];
        // Also add 1 immature entry on date 62 (only 3 bars after -> pending)
        $entriesMore[] = $this->makeValidLogEntry($dates[62], 'BBCA', 'technical', 'up', true, 0.02);
        for ($i = 0; $i < 60; $i++) {
            $entriesMore[] = $this->makeValidLogEntry($dates[$i], 'BUMI', 'bumi_technical', 'up', false, 0.04);
            $entriesMore[] = $this->makeValidLogEntry($dates[$i], 'DEWA', 'dewa_technical', 'flat', false, 0.05);
            $entriesMore[] = $this->makeValidLogEntry($dates[$i], 'DEWA', 'dewa_regime', 'move', false, 0.05);
        }
        file_put_contents($this->logPath, implode("\n", array_map('json_encode', $entriesMore))."\n", FILE_APPEND);

        $card60 = $scorer->score();
        $this->assertSame(1, $card60['counts']['pending_maturity_entries']);

        $official = $card60['groups']['official10']['technical'];
        $this->assertTrue($official['ready']);
        $this->assertSame(120, $official['entry_count']);
        $this->assertSame(60, $official['date_count']);
        $this->assertEqualsWithDelta(1.0, $official['accuracy'], 1e-6);
        $this->assertEqualsWithDelta(0.5, $official['actual_class_shares']['up'], 1e-6);
        $this->assertEqualsWithDelta(0.5, $official['actual_class_shares']['flat'], 1e-6);
        $this->assertEqualsWithDelta(0.0, $official['actual_class_shares']['down'], 1e-6);
        $this->assertEqualsWithDelta(0.5, $official['majority_baseline_accuracy'], 1e-6);
        $this->assertEqualsWithDelta(0.5, $official['mean_daily_accuracy_diff'], 1e-6);

        // Expected up_excess_return_5d_net for BBCA predicted 'up':
        // r_bbca = 1.01^5 - 1 = 0.05101005
        // mean_r_all = (r_bbca + 0 + (1.006^5 - 1) + (1.004^5 - 1)) / 4
        $rBbca = pow(1.01, 5) - 1.0;
        $rBumi = pow(1.006, 5) - 1.0;
        $rDewa = pow(1.004, 5) - 1.0;
        $meanAll = ($rBbca + 0.0 + $rBumi + $rDewa) / 4.0;
        $expectedExcessNet = $rBbca - $meanAll - 0.008;
        $this->assertEqualsWithDelta($expectedExcessNet, $official['up_excess_return_5d_net'], 1e-5);

        // Verify BUMI and DEWA groups scored accurately
        $this->assertTrue($card60['groups']['BUMI']['bumi_technical']['ready']);
        $this->assertEqualsWithDelta(1.0, $card60['groups']['BUMI']['bumi_technical']['accuracy'], 1e-6);

        $this->assertTrue($card60['groups']['DEWA']['dewa_technical']['ready']);
        $this->assertEqualsWithDelta(1.0, $card60['groups']['DEWA']['dewa_technical']['accuracy'], 1e-6);

        $this->assertTrue($card60['groups']['DEWA']['dewa_regime']['ready']);
        $this->assertEqualsWithDelta(1.0, $card60['groups']['DEWA']['dewa_regime']['accuracy'], 1e-6);
        $this->assertNull($card60['groups']['DEWA']['dewa_regime']['up_excess_return_5d_net']);

        // Verify scorecard.json written to disk
        $this->assertFileExists($this->scorecardPath);
    }

    /**
     * @return array<string, mixed>
     */
    private function makeValidLogEntry(
        string $date,
        string $ticker,
        string $variant,
        string $prediction,
        bool $official10,
        float $atr14Pct,
    ): array {
        $field = $variant === 'dewa_regime' ? 'regime' : 'direction';
        $probs = $variant === 'dewa_regime'
            ? ['move' => 0.6, 'no_move' => 0.4]
            : ['down' => 0.2, 'flat' => 0.3, 'up' => 0.5];

        return [
            'feature_date' => $date,
            'logged_at' => $date.'T17:30:00+07:00',
            'ticker' => $ticker,
            'variant' => $variant,
            'model_version' => $variant.'_v1',
            'trained_at' => '2026-12-07T11:58:56+07:00',
            $field => $prediction,
            'probabilities' => $probs,
            'atr14_pct' => $atr14Pct,
            'official10' => $official10,
            'status' => 'ok',
            'late' => false,
        ];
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
    private function writePriceCsv(string $path, array $dates, float $startPrice, float $dailyDrift): void
    {
        $lines = ['date,open,high,low,close,adj_close,volume,dividends,splits,source'];
        $price = $startPrice;
        foreach ($dates as $idx => $date) {
            $wave = (($idx % 5) - 2) * 0.002;
            $price = max(10.0, $price * (1.0 + $dailyDrift + $wave));
            $high = $price * 1.015;
            $low = $price * 0.985;
            $volume = 1000000 + ($idx * 1000);
            $lines[] = sprintf(
                '%s,%.4f,%.4f,%.4f,%.4f,%.4f,%d,0,0,test',
                $date,
                $price,
                $high,
                $low,
                $price,
                $price,
                $volume,
            );
        }
        File::put($path, implode("\n", $lines)."\n");
    }

    /**
     * @param  list<array{0: string, 1: float, 2: float}>  $rows
     */
    private function writeCustomPriceCsv(string $path, array $rows): void
    {
        $lines = ['date,open,high,low,close,adj_close,volume,dividends,splits,source'];
        foreach ($rows as [$date, $close, $adjClose]) {
            $lines[] = sprintf('%s,%.6f,%.6f,%.6f,%.6f,%.6f,1000000,0,0,test', $date, $close, $close * 1.01, $close * 0.99, $close, $adjClose);
        }
        File::put($path, implode("\n", $lines)."\n");
    }
}
