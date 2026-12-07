<?php

namespace App\Services\Prediction;

use App\Models\NewsArticle;
use App\Models\Stock;
use App\Services\Stocks\PriceSeriesService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

class PredictionDailyLoggerService
{
    /** Bar harian hari ini baru dianggap final setelah jam ini (WIB). */
    private const FINAL_AT = [16, 30];

    private const VARIANT_METADATA_FILES = [
        'technical' => 'model_technical_v6a_metadata.json',
        'technical_sentiment' => 'model_technical_sentiment_v6b_metadata.json',
        'bumi_technical' => 'model_bumi_technical_metadata.json',
        'dewa_technical' => 'model_dewa_technical_metadata.json',
        'dewa_regime' => 'model_dewa_regime_metadata.json',
    ];

    /** @var array<string, array{model_version: ?string, trained_at: ?string}> */
    private array $metadataCache = [];

    public function __construct(
        protected PriceSeriesService $priceSeriesService,
    ) {}

    /**
     * Catat tebakan harian seluruh saham aktif ke log append-only.
     *
     * @return array<string, mixed>
     */
    public function logDaily(bool $ifStale = false, ?CarbonImmutable $now = null): array
    {
        $nowWib = ($now ?? CarbonImmutable::now('Asia/Jakarta'))->setTimezone('Asia/Jakarta');
        $servingDir = rtrim((string) config('prediction.serving_data_dir'), DIRECTORY_SEPARATOR);
        $logPath = (string) config('prediction.log_path');
        $refreshMetaPath = $servingDir.DIRECTORY_SEPARATOR.'refresh.json';

        $expectedCloseDate = $this->expectedCloseDate($nowWib);
        $refreshMeta = is_file($refreshMetaPath)
            ? json_decode((string) file_get_contents($refreshMetaPath), true)
            : null;

        if ($ifStale) {
            if (! is_array($refreshMeta) || (string) ($refreshMeta['close_date'] ?? '') < $expectedCloseDate) {
                return [
                    'skipped' => true,
                    'reason' => 'serving_prices_not_ready',
                    'message' => "Salinan harga untuk penutupan {$expectedCloseDate} belum tersedia di refresh.json.",
                    'written' => 0,
                    'skipped_existing' => 0,
                    'feature_date' => null,
                ];
            }
        }

        $latestMarketCloseDate = $this->latestDateFromCsv($servingDir.DIRECTORY_SEPARATOR.'IHSG.csv');
        if ($latestMarketCloseDate === null) {
            return [
                'skipped' => true,
                'reason' => 'ihsg_missing',
                'message' => 'Salinan harga IHSG tidak tersedia atau kosong.',
                'written' => 0,
                'skipped_existing' => 0,
                'feature_date' => null,
            ];
        }

        $stocks = Stock::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get();

        if ($stocks->isEmpty()) {
            return [
                'skipped' => true,
                'reason' => 'no_active_stocks',
                'message' => 'Tidak ada saham aktif untuk dicatat.',
                'written' => 0,
                'skipped_existing' => 0,
                'feature_date' => $latestMarketCloseDate,
            ];
        }

        $existingKeys = $this->loadExistingKeys($logPath);

        if ($ifStale && $this->allExpectedKeysPresent($stocks, $servingDir, $latestMarketCloseDate, $existingKeys)) {
            return [
                'skipped' => true,
                'reason' => 'already_logged',
                'message' => "Semua saham aktif sudah tercatat untuk penutupan {$latestMarketCloseDate}.",
                'written' => 0,
                'skipped_existing' => 0,
                'feature_date' => $latestMarketCloseDate,
            ];
        }

        if ($ifStale && ! $this->isPredictionApiHealthy()) {
            return [
                'skipped' => true,
                'reason' => 'prediction_api_unavailable',
                'message' => 'API prediksi tidak dapat dijangkau; lewati pencatatan --if-stale agar dicoba lagi pada jadwal berikutnya.',
                'written' => 0,
                'skipped_existing' => 0,
                'feature_date' => $latestMarketCloseDate,
            ];
        }

        $officialTickers = array_flip(array_map('strtoupper', (array) config('prediction.official_tickers', [])));
        $featureBuilder = new FeatureBuilderService(ResearchPredictionFeatureService::forServing());
        $referenceCarbon = CarbonImmutable::parse($latestMarketCloseDate, 'Asia/Jakarta');

        $newLines = [];
        $written = 0;
        $skippedExisting = 0;
        $okCount = 0;
        $unavailableCount = 0;
        $lateCount = 0;

        foreach ($stocks as $stock) {
            $ticker = strtoupper((string) $stock->code);
            $variants = $this->variantsForTicker($ticker);
            $official10 = isset($officialTickers[$ticker]);

            $prices = $this->priceSeriesService->getSeries($stock, '1d', 60)->values();
            $articles = NewsArticle::with('stock')
                ->forStockContext($stock, true)
                ->whereNotNull('published_at')
                ->where('published_at', '>=', $referenceCarbon->subDays(30))
                ->where('published_at', '<=', $referenceCarbon->endOfDay())
                ->latest('published_at')
                ->get();

            $features = $featureBuilder->build($stock, $prices, $articles, [], 30, $latestMarketCloseDate);
            $featureDate = is_string($features['prediction_feature_date'] ?? null) && $features['prediction_feature_date'] !== ''
                ? $features['prediction_feature_date']
                : $latestMarketCloseDate;
            $atr14Pct = is_numeric($features['atr14_pct'] ?? null) ? round((float) $features['atr14_pct'], 6) : null;
            $isIncomplete = ResearchPredictionFeatureService::isIncomplete($features);
            $isLate = $this->isLate($featureDate, $latestMarketCloseDate, $nowWib);

            foreach ($variants as $variant) {
                $key = $this->entryKey($featureDate, $ticker, $variant);
                if (isset($existingKeys[$key])) {
                    $skippedExisting++;

                    continue;
                }

                $entry = $this->buildEntry(
                    featureDate: $featureDate,
                    loggedAt: $nowWib,
                    ticker: $ticker,
                    variant: $variant,
                    features: $features,
                    atr14Pct: $atr14Pct,
                    official10: $official10,
                    isIncomplete: $isIncomplete,
                    isLate: $isLate,
                );

                $existingKeys[$key] = true;
                $newLines[] = json_encode($entry, JSON_UNESCAPED_SLASHES);
                $written++;

                if ($entry['status'] === 'ok') {
                    $okCount++;
                } else {
                    $unavailableCount++;
                }

                if ($entry['late']) {
                    $lateCount++;
                }
            }
        }

        if ($newLines !== []) {
            File::ensureDirectoryExists(dirname($logPath));
            file_put_contents($logPath, implode("\n", $newLines)."\n", FILE_APPEND | LOCK_EX);
        }

        return [
            'skipped' => false,
            'reason' => null,
            'message' => "Tercatat {$written} baris baru ({$okCount} ok, {$unavailableCount} data_unavailable, {$lateCount} late; {$skippedExisting} sudah ada) untuk {$latestMarketCloseDate}.",
            'written' => $written,
            'skipped_existing' => $skippedExisting,
            'ok' => $okCount,
            'data_unavailable' => $unavailableCount,
            'late' => $lateCount,
            'feature_date' => $latestMarketCloseDate,
            'log_path' => $logPath,
        ];
    }

    /**
     * @return list<string>
     */
    public function variantsForTicker(string $ticker): array
    {
        $code = strtoupper($ticker);
        $variants = ['technical', 'technical_sentiment'];

        if ($code === 'BUMI') {
            $variants[] = 'bumi_technical';
        } elseif ($code === 'DEWA') {
            $variants[] = 'dewa_technical';
            $variants[] = 'dewa_regime';
        }

        return $variants;
    }

    public function isLate(?string $featureDate, ?string $latestMarketCloseDate, CarbonImmutable $loggedAtWib): bool
    {
        if ($featureDate === null || $latestMarketCloseDate === null || $featureDate !== $latestMarketCloseDate) {
            return true;
        }

        $nextTradingDay = CarbonImmutable::parse($featureDate, 'Asia/Jakarta')->addDay();
        while ($nextTradingDay->isWeekend()) {
            $nextTradingDay = $nextTradingDay->addDay();
        }

        $deadline = $nextTradingDay->setTime(9, 0, 0);

        return $loggedAtWib->greaterThanOrEqualTo($deadline);
    }

    public function expectedCloseDate(CarbonImmutable $nowWib): string
    {
        $close = $nowWib->setTime(...self::FINAL_AT);
        if ($nowWib->lt($close)) {
            $close = $close->subDay();
        }

        return $close->toDateString();
    }

    /**
     * @param  array<string, mixed>  $features
     * @return array<string, mixed>
     */
    protected function buildEntry(
        string $featureDate,
        CarbonImmutable $loggedAt,
        string $ticker,
        string $variant,
        array $features,
        ?float $atr14Pct,
        bool $official10,
        bool $isIncomplete,
        bool $isLate,
    ): array {
        $isRegimeVariant = $variant === 'dewa_regime';
        $fallbackMeta = $this->localMetadataForVariant($variant);

        $base = [
            'feature_date' => $featureDate,
            'logged_at' => $loggedAt->toIso8601String(),
            'ticker' => $ticker,
            'variant' => $variant,
            'model_version' => $fallbackMeta['model_version'],
            'trained_at' => $fallbackMeta['trained_at'],
        ];

        $predictionField = $isRegimeVariant ? 'regime' : 'direction';

        if ($isIncomplete) {
            return array_merge($base, [
                $predictionField => null,
                'probabilities' => null,
                'atr14_pct' => $atr14Pct,
                'official10' => $official10,
                'status' => 'data_unavailable',
                'late' => $isLate,
            ]);
        }

        $payload = $this->callPredictionApi($features, $variant);
        if (! is_array($payload)) {
            return array_merge($base, [
                $predictionField => null,
                'probabilities' => null,
                'atr14_pct' => $atr14Pct,
                'official10' => $official10,
                'status' => 'data_unavailable',
                'late' => $isLate,
            ]);
        }

        $modelVersion = is_string($payload['model_version'] ?? null) ? $payload['model_version'] : $fallbackMeta['model_version'];
        $trainedAt = is_string($payload['trained_at'] ?? null) ? $payload['trained_at'] : $fallbackMeta['trained_at'];

        if ($variant === 'technical_sentiment' && ($payload['has_sufficient_sentiment_data'] ?? null) === false) {
            return array_merge($base, [
                'model_version' => $modelVersion,
                'trained_at' => $trainedAt,
                $predictionField => null,
                'probabilities' => null,
                'atr14_pct' => $atr14Pct,
                'official10' => $official10,
                'status' => 'data_unavailable',
                'late' => $isLate,
            ]);
        }

        $rawPrediction = $isRegimeVariant
            ? ($payload['predicted_regime'] ?? null)
            : ($payload['predicted_direction'] ?? null);

        $normalizedPrediction = is_string($rawPrediction) && trim($rawPrediction) !== ''
            ? strtolower(trim($rawPrediction))
            : null;

        $probabilities = $this->normalizeProbabilities($payload['probabilities'] ?? null);

        if ($normalizedPrediction === null || $probabilities === null) {
            return array_merge($base, [
                'model_version' => $modelVersion,
                'trained_at' => $trainedAt,
                $predictionField => null,
                'probabilities' => $probabilities,
                'atr14_pct' => $atr14Pct,
                'official10' => $official10,
                'status' => 'data_unavailable',
                'late' => $isLate,
            ]);
        }

        return array_merge($base, [
            'model_version' => $modelVersion,
            'trained_at' => $trainedAt,
            $predictionField => $normalizedPrediction,
            'probabilities' => $probabilities,
            'atr14_pct' => $atr14Pct,
            'official10' => $official10,
            'status' => 'ok',
            'late' => $isLate,
        ]);
    }

    /**
     * @param  array<string, mixed>  $features
     * @return array<string, mixed>|null
     */
    protected function callPredictionApi(array $features, string $variant): ?array
    {
        $endpoint = config('prediction.python_endpoint') ?: config('services.python_prediction.endpoint');
        if (! is_string($endpoint) || trim($endpoint) === '') {
            return null;
        }

        $timeout = (int) config('prediction.timeout', config('services.python_prediction.timeout', 6));

        try {
            $payloadFeatures = ResearchPredictionFeatureService::featuresForVariant($features, $variant);
            $response = Http::timeout($timeout)->post($endpoint, [
                'features' => $payloadFeatures,
                'model_variant' => $variant,
            ]);

            if (! $response->successful()) {
                return null;
            }

            $json = $response->json();

            return is_array($json) ? $json : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, float>|null
     */
    protected function normalizeProbabilities(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $normalized = [];
        foreach ($raw as $label => $prob) {
            if (! is_numeric($prob)) {
                return null;
            }
            $normalized[strtolower((string) $label)] = round((float) $prob, 6);
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @return array{model_version: ?string, trained_at: ?string}
     */
    protected function localMetadataForVariant(string $variant): array
    {
        if (isset($this->metadataCache[$variant])) {
            return $this->metadataCache[$variant];
        }

        $filename = self::VARIANT_METADATA_FILES[$variant] ?? null;
        if ($filename === null) {
            return $this->metadataCache[$variant] = ['model_version' => null, 'trained_at' => null];
        }

        $path = storage_path('app/prediction/'.$filename);
        if (! is_file($path)) {
            return $this->metadataCache[$variant] = ['model_version' => null, 'trained_at' => null];
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data)) {
            return $this->metadataCache[$variant] = ['model_version' => null, 'trained_at' => null];
        }

        return $this->metadataCache[$variant] = [
            'model_version' => is_string($data['model_version'] ?? null) ? $data['model_version'] : null,
            'trained_at' => is_string($data['trained_at'] ?? null) ? $data['trained_at'] : null,
        ];
    }

    /**
     * @return array<string, true>
     */
    protected function loadExistingKeys(string $logPath): array
    {
        if (! is_file($logPath)) {
            return [];
        }

        $keys = [];
        $handle = fopen($logPath, 'r');
        if ($handle === false) {
            return [];
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                $row = json_decode($trimmed, true);
                if (! is_array($row)) {
                    continue;
                }
                $date = $row['feature_date'] ?? null;
                $ticker = $row['ticker'] ?? null;
                $variant = $row['variant'] ?? null;
                if (is_string($date) && is_string($ticker) && is_string($variant)) {
                    $keys[$this->entryKey($date, strtoupper($ticker), $variant)] = true;
                }
            }
        } finally {
            fclose($handle);
        }

        return $keys;
    }

    /**
     * @param  Collection<int, Stock>  $stocks
     * @param  array<string, true>  $existingKeys
     */
    protected function allExpectedKeysPresent(Collection $stocks, string $servingDir, string $latestMarketCloseDate, array $existingKeys): bool
    {
        $stocksDir = $servingDir.DIRECTORY_SEPARATOR.'stocks';
        foreach ($stocks as $stock) {
            $ticker = strtoupper((string) $stock->code);
            $stockCsvDate = $this->latestDateFromCsv($stocksDir.DIRECTORY_SEPARATOR.$ticker.'.csv');
            $expectedDate = ($stockCsvDate !== null && $stockCsvDate <= $latestMarketCloseDate)
                ? $stockCsvDate
                : $latestMarketCloseDate;

            foreach ($this->variantsForTicker($ticker) as $variant) {
                $exactKey = $this->entryKey($latestMarketCloseDate, $ticker, $variant);
                $stockKey = $this->entryKey($expectedDate, $ticker, $variant);
                if (! isset($existingKeys[$exactKey]) && ! isset($existingKeys[$stockKey])) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function isPredictionApiHealthy(): bool
    {
        $endpoint = config('prediction.python_endpoint') ?: config('services.python_prediction.endpoint');
        if (! is_string($endpoint) || trim($endpoint) === '') {
            return false;
        }

        $healthUrl = preg_replace('#/predict$#', '/health', trim($endpoint));
        $timeout = (int) config('prediction.timeout', config('services.python_prediction.timeout', 6));

        try {
            $response = Http::timeout($timeout)->get($healthUrl);

            return $response->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    protected function entryKey(string $featureDate, string $ticker, string $variant): string
    {
        return "{$featureDate}|{$ticker}|{$variant}";
    }

    protected function latestDateFromCsv(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $handle = fopen($path, 'r');
        if ($handle === false) {
            return null;
        }

        $latest = null;
        try {
            $header = fgetcsv($handle, null, ',', '"', '\\');
            if (! is_array($header)) {
                return null;
            }
            $dateIdx = array_search('date', array_map('strtolower', $header), true);
            if ($dateIdx === false) {
                return null;
            }

            while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
                $val = trim((string) ($row[$dateIdx] ?? ''));
                if ($val !== '' && ($latest === null || $val > $latest)) {
                    $latest = $val;
                }
            }
        } finally {
            fclose($handle);
        }

        return $latest;
    }
}
