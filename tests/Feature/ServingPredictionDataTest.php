<?php

namespace Tests\Feature;

use App\Services\Analytics\DecisionSupportService;
use App\Services\Prediction\FeatureBuilderService;
use App\Services\Prediction\ResearchPredictionFeatureService;
use App\Services\Prediction\StockPredictionCardsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class ServingPredictionDataTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        // folder baru tiap tes: peringkat lintas saham di-cache per folder menurut waktu ubah dan ukuran berkas
        $this->dir = config('prediction.serving_data_dir').'/'.uniqid('', true);
        config(['prediction.serving_data_dir' => $this->dir,
            'prediction.engine' => 'python', 'prediction.python_endpoint' => 'http://model.test/predict',
            'services.python_prediction.endpoint' => 'http://model.test/predict']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** 260 hari kerja yang berakhir pada $end, harga naik turun. */
    private function writeCsv(string $path, string $end): void
    {
        $dates = [];
        for ($day = Carbon::parse($end); count($dates) < 260; $day->subDay()) {
            if (! $day->isWeekend()) {
                array_unshift($dates, $day->toDateString());
            }
        }
        $lines = ['date,open,high,low,close,adj_close,volume,dividends,splits,source'];
        foreach ($dates as $i => $date) {
            $c = 1000 + ($i % 7) * 10 + $i;
            $lines[] = implode(',', [$date, $c, $c + 15, $c - 15, $c, $c, 1000000 + ($i % 5) * 1000, 0, 0, 'test']);
        }
        File::ensureDirectoryExists(dirname($path));
        File::put($path, implode("\n", $lines)."\n");
    }

    private function servingData(string $end = '2026-12-02'): void
    {
        $this->writeCsv($this->dir.'/IHSG.csv', $end);
        $this->writeCsv($this->dir.'/stocks/XTST.csv', $end);
    }

    public function test_serving_uses_the_last_finished_day_but_not_an_old_one(): void
    {
        $this->servingData('2026-12-02');
        $stock = $this->seedStock('XTST');
        $features = ResearchPredictionFeatureService::forServing()->buildForDate($stock, collect(), '2026-12-03');

        $this->assertSame('2026-12-02', $features['prediction_feature_date']);
        $this->assertFalse(ResearchPredictionFeatureService::isIncomplete($features));

        $stale = ResearchPredictionFeatureService::forServing()->buildForDate($stock, collect(), '2026-12-20');
        $this->assertNull($stale['prediction_feature_date']);
        $this->assertTrue(ResearchPredictionFeatureService::isIncomplete($stale));

        // ekspor data latih tetap menuntut tanggal yang persis
        $training = (new ResearchPredictionFeatureService($this->dir.'/stocks', $this->dir.'/IHSG.csv'))->buildForDate($stock, collect(), '2026-12-03');
        $this->assertNull($training['return_1d']);
    }

    public function test_model_is_not_asked_when_price_data_is_missing(): void
    {
        Http::fake(['model.test/*' => Http::response(['predicted_direction' => 'up', 'probability' => 0.34])]);
        $stock = $this->seedStock('XTST');
        $this->seedPriceSeries($stock, 45);

        $result = app(DecisionSupportService::class)->analyze($stock, $stock->prices, collect());

        $this->assertSame('Data Tidak Cukup', $result['status']);
        $this->assertNull($result['prediction']);
        $this->assertSame('unavailable', $result['prediction_method']);

        $features = app(FeatureBuilderService::class)->build($stock, $stock->prices, collect(), []);
        $cards = app(StockPredictionCardsService::class)->buildPredictionsForStock($stock, $features);
        $this->assertSame('data_unavailable', $cards['technical']['model_source']);
        $this->assertNull($cards['technical']['predicted_direction']);
        Http::assertNothingSent();

        $this->actingAsUser()->get(route('analytics.index', ['code' => 'XTST']))->assertOk()->assertSee('Tidak ada prediksi');
        $this->actingAsUser()->get(route('evaluasi.show', 'XTST'))->assertOk()->assertSee('Tanpa data');
    }

    public function test_model_is_asked_with_complete_features_from_the_serving_copy(): void
    {
        Http::fake(['model.test/*' => Http::response(['predicted_direction' => 'down', 'probability' => 0.5])]);
        $this->servingData('2026-05-15'); // harga uji berakhir 15 Mei 2026
        $stock = $this->seedStock('XTST');
        $this->seedPriceSeries($stock, 45);

        $result = app(DecisionSupportService::class)->analyze($stock, $stock->prices, collect());

        $this->assertSame('Warning', $result['status']);
        Http::assertSent(fn ($request) => $request['features']['return_20d'] !== null && $request['features']['regime_duration'] !== null);
    }

    public function test_refresh_command_fetches_once_per_close_and_leaves_training_data_alone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'Asia/Jakarta'));
        $this->seedStock('XTST');
        $commands = [];
        Process::fake(function ($process) use (&$commands) {
            $commands[] = $command = $process->command;
            $names = [];
            foreach ($command as $i => $part) {
                if ($part === '--series') {
                    $names[] = ['name' => strtok($command[$i + 1], '='), 'status' => 'rebuilt'];
                }
            }

            return Process::result(json_encode(['series' => $names]));
        });

        $this->artisan('prediction:refresh-serving-prices --if-stale')->assertSuccessful();

        $this->assertCount(2, $commands); // IHSG, lalu saham
        foreach ($commands as $command) {
            // sebelum 16:30: bar hari ini belum final
            $this->assertSame('2026-12-03', $command[array_search('--before', $command, true) + 1]);
            $this->assertStringStartsWith($this->dir, $command[array_search('--output-dir', $command, true) + 1]);
        }
        $this->artisan('prediction:refresh-serving-prices --if-stale')->assertSuccessful();
        $this->assertCount(2, $commands);

        Carbon::setTestNow(Carbon::parse('2026-12-03 17:00:00', 'Asia/Jakarta'));
        $this->artisan('prediction:refresh-serving-prices --if-stale')->assertSuccessful();
        $this->assertCount(4, $commands);
        $this->assertSame('2026-12-04', $commands[3][array_search('--before', $commands[3], true) + 1]);
    }

    public function test_failed_index_fetch_is_not_marked_as_done(): void
    {
        $this->seedStock('XTST');
        Process::fake(fn () => Process::result('', 'offline', 1));

        $this->artisan('prediction:refresh-serving-prices --if-stale')->assertFailed();
        $this->assertFileDoesNotExist($this->dir.'/refresh.json');
    }
}
