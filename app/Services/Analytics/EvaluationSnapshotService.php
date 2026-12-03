<?php

namespace App\Services\Analytics;

use App\Models\NewsArticle;
use App\Models\Stock;
use App\Services\Stocks\PriceSeriesService;
use Illuminate\Support\Facades\File;

/**
 * Hasil laman /evaluasi (DSS untuk semua saham aktif). Dihitung oleh `evaluasi:refresh` lalu disimpan sebagai
 * berkas JSON; laman hanya membacanya. Sengaja bukan cache: cache file ikut terhapus oleh `cache:clear` dan oleh
 * beberapa tes, sehingga laman harus menghitung ulang di depan user.
 */
class EvaluationSnapshotService
{
    public static function path(): string
    {
        // tes tidak boleh menimpa hasil asli
        return storage_path(app()->environment('testing') ? 'framework/testing/evaluasi_snapshot.json' : 'app/evaluasi_snapshot.json');
    }

    /** @return array{results: list<array<string, mixed>>, summary: array<string, mixed>, computed_at: string}|null */
    public function get(): ?array
    {
        if (! is_file(self::path())) {
            return null;
        }
        $snapshot = json_decode((string) file_get_contents(self::path()), true);

        return is_array($snapshot) && isset($snapshot['results'], $snapshot['summary'], $snapshot['computed_at']) ? $snapshot : null;
    }

    /** @return array{results: list<array<string, mixed>>, summary: array<string, mixed>, computed_at: string} */
    public function refresh(): array
    {
        [$results, $summary] = $this->compute();
        $snapshot = ['results' => $results, 'summary' => $summary, 'computed_at' => now()->toDateTimeString()];

        File::ensureDirectoryExists(dirname(self::path()));
        // tulis lalu ganti nama supaya laman tidak pernah membaca berkas setengah jadi
        $temp = self::path().'.'.getmypid().'.tmp';
        File::put($temp, json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE));
        File::move($temp, self::path());

        return $this->get();
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} */
    private function compute(): array
    {
        $stocks = Stock::where('is_active', 1)->get();
        $priceSeriesService = app(PriceSeriesService::class);
        $results = [];

        foreach ($stocks as $stock) {
            $prices = $priceSeriesService->getSeries($stock, '1d', 60);

            $articles = NewsArticle::where('stock_id', $stock->id)
                ->latest()->limit(50)->get();

            $svc = app(DecisionSupportService::class);
            $result = $svc->analyze($stock, $prices, $articles, []);

            $results[] = [
                'code' => $stock->code,
                'name' => $stock->company_name,
                'sector' => $stock->sector,
                'score' => round($result['final_score'] ?? 0, 2),
                'status' => $result['status'] ?? 'N/A',
                'prediction' => $result['prediction'] ?? 'N/A',
                'data_date' => $result['prediction_features']['prediction_feature_date'] ?? null,
                'confidence' => $result['prediction_confidence'] ?? 0,
                'sentiment_avg' => $result['prediction_features']['sentiment_average'] ?? 0,
                'news_count' => $articles->count(),
                'candle_count' => count($prices),
                'pbv' => $stock->pbv,
                'per' => $stock->per,
                'roe' => $stock->roe,
                // String polos, BUKAN objek Carbon -- objek Carbon yang di-file-cache lalu
                // di-unserialize balik jadi __PHP_Incomplete_Class (ditemukan live saat verifikasi
                // fix timeout di atas), bikin Carbon::parse() di view meledak. String selalu aman
                // di-serialize/unserialize apa pun cache driver-nya.
                'fundamentals_updated_at' => $stock->fundamentals_updated_at?->toDateString(),
                'macd_trend' => $result['indicators']['macd']['trend'] ?? null,
                'bb_position' => $result['indicators']['bollinger']['position'] ?? null,
                'stoch_signal' => $result['indicators']['stochastic']['signal'] ?? null,
                'obv_trend' => $result['indicators']['obv']['trend'] ?? null,
                'adx_strength' => $result['indicators']['adx']['strength'] ?? null,
                'rsi' => $result['indicators']['rsi'] ?? null,
                'scenario_bull' => $result['scenario_bullish'] ?? null,
                'scenario_flat' => $result['scenario_neutral'] ?? null,
                'scenario_bear' => $result['scenario_bearish'] ?? null,
            ];
        }

        // Summary stats
        $predicted = array_values(array_filter($results, fn ($r) => in_array($r['prediction'], ['up', 'flat', 'down'], true)));
        $summary = [
            'total_stocks' => count($results),
            'pred_up' => count(array_filter($results, fn ($r) => $r['prediction'] === 'up')),
            'pred_flat' => count(array_filter($results, fn ($r) => $r['prediction'] === 'flat')),
            'pred_down' => count(array_filter($results, fn ($r) => $r['prediction'] === 'down')),
            'avg_score' => count($results) ? round(array_sum(array_column($results, 'score')) / count($results), 2) : 0,
            'pred_na' => count($results) - count($predicted),
            'avg_confidence' => count($predicted) ? round(array_sum(array_column($predicted, 'confidence')) / count($predicted), 2) : 0,
            'avg_news' => count($results) ? round(array_sum(array_column($results, 'news_count')) / count($results), 1) : 0,
            'high_coverage' => count(array_filter($results, fn ($r) => $r['news_count'] >= 10)),
            'low_coverage' => count(array_filter($results, fn ($r) => $r['news_count'] < 5)),
        ];

        $mlStats = NewsArticle::whereNotNull('ml_sentiment_label')
            ->selectRaw('count(*) as total, sum(case when ml_rule_agree = 1 then 1 else 0 end) as agree, sum(case when ml_rule_agree = 0 then 1 else 0 end) as disagree')
            ->first();
        $summary['ml_total'] = $mlStats->total ?? 0;
        $summary['ml_agree_rate'] = ($mlStats->total ?? 0) > 0
            ? round(($mlStats->agree ?? 0) / $mlStats->total * 100, 1)
            : 0;

        return [$results, $summary];
    }
}
