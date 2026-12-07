<?php

namespace App\Services\Prediction;

use App\Models\Stock;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class ResearchPredictionFeatureService
{
    public const FEATURE_COLUMNS = [
        'return_1d',
        'return_3d',
        'return_5d',
        'return_20d',
        'atr_ratio',
        'atr14_pct',
        'volume_ratio_5d',
        'volume_ratio_20d',
        'price_vs_ema20_pct',
        'price_vs_ema50',
        'rsi_slope_5d',
        'return_5d_cross_section_rank',
        'volume_spike_flag',
        'market_regime_bullish',
        'regime_duration',
        'has_sentiment_data',
        'sentiment_average_5d',
        'weighted_sentiment_5d',
        'news_volume_5d',
        'sentiment_average_5d_x_regime',
        'weighted_sentiment_5d_x_regime',
    ];

    /** Fitur teknikal yang wajib ada sebelum model boleh dipanggil (sama dengan yang diwajibkan saat latih). */
    public const TECHNICAL_COLUMNS = [
        'return_1d',
        'return_3d',
        'return_5d',
        'return_20d',
        'atr_ratio',
        'atr14_pct',
        'volume_ratio_5d',
        'volume_ratio_20d',
        'price_vs_ema20_pct',
        'price_vs_ema50',
        'rsi_slope_5d',
        'return_5d_cross_section_rank',
        'volume_spike_flag',
        'market_regime_bullish',
        'regime_duration',
    ];

    public const INCOMPLETE_MESSAGE = 'Tidak diprediksi: data harga untuk model belum tersedia atau sudah usang untuk saham/tanggal ini.';

    /** Varian model satu-saham (dataset latih selalu bernilai 0,5 untuk peringkat lintas saham). */
    public const SINGLE_TICKER_VARIANTS = ['bumi_technical', 'dewa_technical', 'dewa_regime'];

    /** Hasil mahal yang dipakai bersama semua instance dalam satu proses, kunci "nama:sumber". */
    private static array $shared = [];

    protected array $stockSeriesCache = [];

    protected ?array $crossSectionRankCache = null;

    protected ?array $officialCrossSectionReturnsCache = null;

    protected ?Collection $ihsgRegimeCache = null;

    protected ?Collection $ihsgRegimeStateCache = null;

    /** @var list<string>|null */
    protected ?array $crossSectionTickers = null;

    /**
     * @param  list<string>|null  $crossSectionTickers  Bila diisi, peringkat lintas saham dihitung terhadap daftar ini (+ saham itu sendiri bila di luar daftar).
     */
    public function __construct(
        protected ?string $stockDataDir = null,
        protected ?string $ihsgCsvPath = null,
        protected int $maxStaleDays = 0,
        ?array $crossSectionTickers = null,
    ) {
        $this->stockDataDir ??= base_path('data/stocks');
        $this->ihsgCsvPath ??= base_path('data/IHSG.csv');
        if ($crossSectionTickers !== null) {
            $normalized = array_values(array_unique(array_filter(array_map(
                static fn (string $code): string => strtoupper(trim($code)),
                $crossSectionTickers,
            ))));
            $this->crossSectionTickers = $normalized !== [] ? $normalized : null;
        }
    }

    /**
     * Instance untuk melayani prediksi: memakai salinan harga yang disegarkan harian bila ada, dan boleh memakai
     * baris terakhir sebelum tanggal acuan selama umurnya masih dalam batas (hari ini yang belum tutup, akhir pekan).
     * Peringkat lintas saham dihitung di antara 10 saham resmi (sesuai saat latih V6A/V6B; saham di luar daftar
     * dibandingkan terhadap 10 saham resmi + dirinya sendiri).
     * Ekspor data latih TIDAK memakai ini: ia tetap membaca data/stocks dan menuntut tanggal yang persis.
     */
    public static function forServing(): self
    {
        if (! app()->bound('config')) {
            return new self;
        }
        $maxStaleDays = (int) config('prediction.serving_max_stale_days', 5);
        $officialTickers = (array) config('prediction.official_tickers', []);
        $crossSectionTickers = $officialTickers !== [] ? $officialTickers : null;
        $dir = rtrim((string) config('prediction.serving_data_dir'), DIRECTORY_SEPARATOR);
        if ($dir !== '' && is_file($dir.DIRECTORY_SEPARATOR.'IHSG.csv')) {
            return new self($dir.DIRECTORY_SEPARATOR.'stocks', $dir.DIRECTORY_SEPARATOR.'IHSG.csv', $maxStaleDays, $crossSectionTickers);
        }

        return new self(maxStaleDays: $maxStaleDays, crossSectionTickers: $crossSectionTickers);
    }

    /**
     * Sesuaikan payload fitur untuk varian tertentu sebelum dikirim ke API prediksi.
     * Model khusus BUMI/DEWA dilatih pada dataset satu saham sehingga return_5d_cross_section_rank selalu 0,5.
     *
     * @param  array<string, mixed>  $features
     * @return array<string, mixed>
     */
    public static function featuresForVariant(array $features, string $variant): array
    {
        if (in_array($variant, self::SINGLE_TICKER_VARIANTS, true)) {
            $features['return_5d_cross_section_rank'] = 0.5;
        }

        return $features;
    }

    /** Fitur dari builder ini yang tidak lengkap tidak boleh dikirim ke model: model akan tetap menjawab. */
    public static function isIncomplete(array $features): bool
    {
        if (! isset($features['prediction_feature_version'])) {
            return false;
        }
        foreach (self::TECHNICAL_COLUMNS as $column) {
            if (($features[$column] ?? null) === null) {
                return true;
            }
        }

        return false;
    }

    public function buildForDate(
        Stock $stock,
        Collection $articles,
        CarbonInterface|string|null $referenceDate,
        int $sentimentLookbackDays = 5,
    ): array {
        $referencePoint = $this->resolveReferenceDate($referenceDate);
        [$featureDate, $row] = $this->onOrShortlyBefore($this->seriesForStock($stock), $referencePoint);
        $featurePoint = $featureDate === null ? $referencePoint : Carbon::parse($featureDate);

        [, $regimeState] = $this->onOrShortlyBefore($this->ihsgRegimeStateMap(), $featurePoint);
        $regimeBullish = $regimeState['bullish'] ?? null;
        $regimeSign = $regimeBullish === null ? 0 : ($regimeBullish ? 1 : -1);
        $sentimentStats = $this->sentimentWindowStats($stock, $articles, $referencePoint, $sentimentLookbackDays);

        return [
            'prediction_feature_version' => 'technical_prediction_research_v2',
            'prediction_target_horizon_days' => 5,
            'prediction_label_threshold' => 0.015,
            'return_1d' => $row['return_1d'] ?? null,
            'return_3d' => $row['return_3d'] ?? null,
            'return_5d' => $row['return_5d'] ?? null,
            'return_20d' => $row['return_20d'] ?? null,
            'atr_ratio' => $row['atr_ratio'] ?? null,
            'atr14_pct' => $row['atr14_pct'] ?? null,
            'volume_ratio_5d' => $row['volume_ratio_5d'] ?? null,
            'volume_ratio_20d' => $row['volume_ratio_20d'] ?? null,
            'price_vs_ema20_pct' => $row['price_vs_ema20_pct'] ?? null,
            'price_vs_ema50' => $row['price_vs_ema50'] ?? null,
            'rsi_slope_5d' => $row['rsi_slope_5d'] ?? null,
            'return_5d_cross_section_rank' => $this->return5dCrossSectionRank($stock->code, $featurePoint->toDateString(), $row['return_5d'] ?? null),
            'volume_spike_flag' => $row['volume_spike_flag'] ?? null,
            'market_regime_bullish' => $regimeBullish === null ? null : (int) $regimeBullish,
            'regime_duration' => $regimeState['duration'] ?? null,
            'has_sentiment_data' => $sentimentStats['has_sentiment_data'],
            'sentiment_average_5d' => $sentimentStats['sentiment_average_5d'],
            'weighted_sentiment_5d' => $sentimentStats['weighted_sentiment_5d'],
            'news_volume_5d' => $sentimentStats['news_volume_5d'],
            'sentiment_available_count_5d' => $sentimentStats['sentiment_available_count_5d'],
            'sentiment_unavailable_count_5d' => $sentimentStats['sentiment_unavailable_count_5d'],
            'sentiment_average_5d_x_regime' => $regimeSign === 0 ? 0.0 : round($sentimentStats['sentiment_average_5d'] * $regimeSign, 6),
            'weighted_sentiment_5d_x_regime' => $regimeSign === 0 ? 0.0 : round($sentimentStats['weighted_sentiment_5d'] * $regimeSign, 6),
            'adjusted_price_basis' => 'back_adjusted_ohlc_via_adj_close_factor',
            'reference_date' => $referencePoint->toDateString(),
            'prediction_feature_date' => $featureDate,
        ];
    }

    /**
     * Baris pada tanggal itu, atau (hanya saat melayani) yang terdekat SEBELUMNYA dalam batas umur.
     *
     * @return array{0: ?string, 1: ?array} [tanggal baris, baris]
     */
    private function onOrShortlyBefore(Collection $byDate, CarbonInterface $point): array
    {
        for ($back = 0; $back <= $this->maxStaleDays; $back++) {
            $date = Carbon::parse($point->toDateString())->subDays($back)->toDateString();
            $found = $byDate->get($date);
            if ($found !== null) {
                return [$date, $found];
            }
        }

        return [null, null];
    }

    public function seriesForStock(Stock $stock): Collection
    {
        return $this->seriesForCode($stock->code);
    }

    protected function seriesForCode(string $code): Collection
    {
        if (isset($this->stockSeriesCache[$code])) {
            return $this->stockSeriesCache[$code];
        }

        $path = rtrim($this->stockDataDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$code.'.csv';
        if (! is_file($path)) {
            return $this->stockSeriesCache[$code] = collect();
        }

        $rows = $this->readCsv($path)
            ->map(function (array $row): array {
                $close = $this->floatOrNull($row['close'] ?? null);
                $adjClose = $this->floatOrNull($row['adj_close'] ?? null);
                $factor = ($close && $adjClose) ? ($adjClose / $close) : 1.0;

                return [
                    'date' => (string) ($row['date'] ?? ''),
                    'open_adj' => $this->scaledValue($row['open'] ?? null, $factor),
                    'high_adj' => $this->scaledValue($row['high'] ?? null, $factor),
                    'low_adj' => $this->scaledValue($row['low'] ?? null, $factor),
                    'close_adj' => $adjClose ?? $close,
                    'volume' => (int) round((float) ($row['volume'] ?? 0)),
                ];
            })
            ->filter(fn (array $row): bool => ($row['date'] ?? '') !== '' && $row['close_adj'] !== null)
            ->values();

        $ema20 = null;
        $ema50 = null;
        $ema20Alpha = 2 / (20 + 1);
        $ema50Alpha = 2 / (50 + 1);
        $trWindow = [];
        $volumeWindow5 = [];
        $volumeWindow = [];
        $closeWindow3 = [];
        $closeWindow5 = [];
        $closeWindow20 = [];
        $rsiCloseWindow = [];
        $rsiHistory = [];
        $previousClose = null;
        $result = collect();

        foreach ($rows as $index => $row) {
            $close = (float) $row['close_adj'];
            $high = (float) ($row['high_adj'] ?? $close);
            $low = (float) ($row['low_adj'] ?? $close);
            $volume = (int) $row['volume'];

            $ema20 = $ema20 === null ? $close : (($close - $ema20) * $ema20Alpha) + $ema20;
            $ema50 = $ema50 === null ? $close : (($close - $ema50) * $ema50Alpha) + $ema50;

            $tr = null;
            if ($previousClose !== null) {
                $tr = max(
                    $high - $low,
                    abs($high - $previousClose),
                    abs($low - $previousClose),
                );
                $trWindow[] = $tr;
                if (count($trWindow) > 14) {
                    array_shift($trWindow);
                }
            }

            $volumeWindow5[] = $volume;
            if (count($volumeWindow5) > 5) {
                array_shift($volumeWindow5);
            }

            $volumeWindow[] = $volume;
            if (count($volumeWindow) > 20) {
                array_shift($volumeWindow);
            }

            $closeWindow3[] = $close;
            if (count($closeWindow3) > 4) {
                array_shift($closeWindow3);
            }

            $closeWindow5[] = $close;
            if (count($closeWindow5) > 6) {
                array_shift($closeWindow5);
            }

            $closeWindow20[] = $close;
            if (count($closeWindow20) > 21) {
                array_shift($closeWindow20);
            }

            $rsiCloseWindow[] = $close;
            if (count($rsiCloseWindow) > 20) {
                array_shift($rsiCloseWindow);
            }

            $currentRsi = $this->calculateRsi($rsiCloseWindow, 14);
            if ($currentRsi !== null) {
                $rsiHistory[] = $currentRsi;
                if (count($rsiHistory) > 6) {
                    array_shift($rsiHistory);
                }
            }

            $return1 = ($previousClose !== null && $previousClose != 0.0)
                ? round(($close / $previousClose) - 1, 6)
                : null;
            $return3 = count($closeWindow3) >= 4 && $closeWindow3[0] != 0.0
                ? round(($close / $closeWindow3[0]) - 1, 6)
                : null;
            $return5 = count($closeWindow5) >= 6 && $closeWindow5[0] != 0.0
                ? round(($close / $closeWindow5[0]) - 1, 6)
                : null;
            $return20 = count($closeWindow20) >= 21 && $closeWindow20[0] != 0.0
                ? round(($close / $closeWindow20[0]) - 1, 6)
                : null;
            $atr14 = count($trWindow) === 14 ? array_sum($trWindow) / 14 : null;
            $volumeMa5 = count($volumeWindow5) === 5 ? array_sum($volumeWindow5) / 5 : null;
            $volumeMa20 = count($volumeWindow) === 20 ? array_sum($volumeWindow) / 20 : null;
            $rsiSlope5d = count($rsiHistory) === 6
                ? round($currentRsi - $rsiHistory[0], 6)
                : null;
            $atrRatio = ($atr14 !== null && $close != 0.0) ? round($atr14 / $close, 6) : null;
            $volumeRatio20d = ($volumeMa20 !== null && $volumeMa20 != 0.0) ? round($volume / $volumeMa20, 6) : null;

            $result->put($row['date'], [
                'date' => $row['date'],
                'close_adj' => $close,
                'return_1d' => $return1,
                'return_3d' => $return3,
                'return_5d' => $return5,
                'return_20d' => $return20,
                'atr_ratio' => $atrRatio,
                'atr14_pct' => $atrRatio,
                'volume_ratio_5d' => ($volumeMa5 !== null && $volumeMa20 !== null && $volumeMa20 != 0.0) ? round($volumeMa5 / $volumeMa20, 6) : null,
                'volume_ratio_20d' => $volumeRatio20d,
                'price_vs_ema20_pct' => ($index >= 19 && $ema20 != 0.0) ? round(($close / $ema20) - 1, 6) : null,
                'price_vs_ema50' => ($index >= 49 && $ema50 != 0.0) ? round(($close / $ema50) - 1, 6) : null,
                'rsi_slope_5d' => $rsiSlope5d,
                'return_5d_cross_section_rank' => null,
                'volume_spike_flag' => ($volumeMa20 !== null && $volume > ($volumeMa20 * 2)) ? 1 : 0,
            ]);

            $previousClose = $close;
        }

        return $this->stockSeriesCache[$code] = $result;
    }

    protected function return5dCrossSectionRank(string $stockCode, string $date, ?float $stockReturn5d = null): ?float
    {
        if ($this->crossSectionTickers !== null) {
            return $this->return5dOfficialCrossSectionRank($stockCode, $date, $stockReturn5d);
        }

        if ($this->crossSectionRankCache === null) {
            $dir = rtrim($this->stockDataDir, DIRECTORY_SEPARATOR);
            $this->crossSectionRankCache = $this->remember('cross-section:'.$dir,
                glob($dir.DIRECTORY_SEPARATOR.'*.csv') ?: [], fn (): array => $this->buildReturn5dCrossSectionRanks());
        }

        return $this->crossSectionRankCache[$date][$stockCode] ?? null;
    }

    protected function return5dOfficialCrossSectionRank(string $stockCode, string $date, ?float $stockReturn5d): ?float
    {
        if ($this->officialCrossSectionReturnsCache === null) {
            $dir = rtrim($this->stockDataDir, DIRECTORY_SEPARATOR);
            $tickers = $this->crossSectionTickers ?? [];
            sort($tickers);
            $sources = [];
            foreach ($tickers as $ticker) {
                $path = $dir.DIRECTORY_SEPARATOR.$ticker.'.csv';
                if (is_file($path)) {
                    $sources[] = $path;
                }
            }

            $cacheName = 'cross-section-official-returns:'.$dir.':'.implode(',', $tickers);
            $this->officialCrossSectionReturnsCache = $this->remember(
                $cacheName,
                $sources,
                fn (): array => $this->buildOfficialReturn5dByDate($sources),
            );
        }

        $upperCode = strtoupper(trim($stockCode));
        $returnsOnDate = $this->officialCrossSectionReturnsCache[$date] ?? [];
        $isOfficial = in_array($upperCode, $this->crossSectionTickers ?? [], true);

        if ($isOfficial) {
            if (! array_key_exists($upperCode, $returnsOnDate)) {
                return null;
            }
            $pool = $returnsOnDate;
        } else {
            if ($stockReturn5d === null) {
                return null;
            }
            $pool = $returnsOnDate;
            $pool[$upperCode] = $stockReturn5d;
        }

        return $this->rankWithinReturnMap($pool, $upperCode);
    }

    /**
     * @param  list<string>  $sources
     * @return array<string, array<string, float>>
     */
    protected function buildOfficialReturn5dByDate(array $sources): array
    {
        $byDate = [];
        foreach ($sources as $path) {
            $code = strtoupper(pathinfo($path, PATHINFO_FILENAME));
            foreach ($this->return5dRowsFromCsv($path) as $date => $return5d) {
                $byDate[$date][$code] = $return5d;
            }
        }

        return $byDate;
    }

    /**
     * Formula persis sama dengan ExportPredictionResearchDatasetCommand::applyCrossSectionalReturnRanks.
     *
     * @param  array<string, float>  $returnsByTicker
     */
    protected function rankWithinReturnMap(array $returnsByTicker, string $targetCode): ?float
    {
        if (! array_key_exists($targetCode, $returnsByTicker)) {
            return null;
        }

        $buckets = [];
        foreach ($returnsByTicker as $code => $return5d) {
            $buckets[] = ['code' => $code, 'return_5d' => (float) $return5d];
        }

        usort($buckets, fn (array $left, array $right): int => $left['return_5d'] <=> $right['return_5d']);
        $count = count($buckets);
        if ($count === 1) {
            return 0.5;
        }

        $position = 0;
        while ($position < $count) {
            $tieEnd = $position;
            while (
                $tieEnd + 1 < $count
                && abs($buckets[$tieEnd + 1]['return_5d'] - $buckets[$position]['return_5d']) < 0.0000001
            ) {
                $tieEnd++;
            }

            $normalizedRank = round((($position + $tieEnd) / 2) / ($count - 1), 6);
            for ($cursor = $position; $cursor <= $tieEnd; $cursor++) {
                if ($buckets[$cursor]['code'] === $targetCode) {
                    return $normalizedRank;
                }
            }

            $position = $tieEnd + 1;
        }

        return null;
    }

    protected function buildReturn5dCrossSectionRanks(): array
    {
        $bucketsByDate = [];
        foreach (glob(rtrim($this->stockDataDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'*.csv') ?: [] as $path) {
            $code = pathinfo($path, PATHINFO_FILENAME);
            foreach ($this->return5dRowsFromCsv($path) as $date => $return5d) {
                $bucketsByDate[$date][] = ['code' => $code, 'return_5d' => $return5d];
            }
        }

        $allRanks = [];
        foreach ($bucketsByDate as $date => $buckets) {
            usort($buckets, fn (array $left, array $right): int => $left['return_5d'] <=> $right['return_5d']);
            $count = count($buckets);
            if ($count === 1) {
                $allRanks[$date][$buckets[0]['code']] = 0.5;

                continue;
            }

            $position = 0;
            while ($position < $count) {
                $tieEnd = $position;
                while (
                    $tieEnd + 1 < $count
                    && abs($buckets[$tieEnd + 1]['return_5d'] - $buckets[$position]['return_5d']) < 0.0000001
                ) {
                    $tieEnd++;
                }

                $normalizedRank = round((($position + $tieEnd) / 2) / ($count - 1), 6);
                for ($cursor = $position; $cursor <= $tieEnd; $cursor++) {
                    $allRanks[$date][$buckets[$cursor]['code']] = $normalizedRank;
                }

                $position = $tieEnd + 1;
            }
        }

        return $allRanks;
    }

    protected function return5dRowsFromCsv(string $path): array
    {
        $returns = [];
        $closeWindow = [];
        foreach ($this->readCsv($path) as $row) {
            $close = $this->floatOrNull($row['close'] ?? null);
            $adjClose = $this->floatOrNull($row['adj_close'] ?? null);
            $adjustedClose = $adjClose ?? $close;
            if (($row['date'] ?? '') === '' || $adjustedClose === null) {
                continue;
            }

            $closeWindow[] = $adjustedClose;
            if (count($closeWindow) > 6) {
                array_shift($closeWindow);
            }

            if (count($closeWindow) >= 6 && $closeWindow[0] != 0.0) {
                $returns[(string) $row['date']] = round(($adjustedClose / $closeWindow[0]) - 1, 6);
            }
        }

        return $returns;
    }

    protected function ihsgRegimeMap(): Collection
    {
        if ($this->ihsgRegimeCache !== null) {
            return $this->ihsgRegimeCache;
        }

        return $this->ihsgRegimeCache = $this->ihsgRegimeStateMap()
            ->mapWithKeys(fn (array $state, string $date): array => [$date => $state['bullish']]);
    }

    protected function ihsgRegimeStateMap(): Collection
    {
        if ($this->ihsgRegimeStateCache !== null) {
            return $this->ihsgRegimeStateCache;
        }

        if (! is_file($this->ihsgCsvPath)) {
            return $this->ihsgRegimeStateCache = collect();
        }

        return $this->ihsgRegimeStateCache = collect($this->remember('ihsg-regime:'.$this->ihsgCsvPath,
            [$this->ihsgCsvPath], fn (): array => $this->buildIhsgRegimeStates()));
    }

    /** @return array<string, array{bullish: ?bool, duration: ?int}> */
    private function buildIhsgRegimeStates(): array
    {
        $rows = $this->readCsv($this->ihsgCsvPath)
            ->map(fn (array $row): array => [
                'date' => (string) ($row['date'] ?? ''),
                'adj_close' => $this->floatOrNull($row['adj_close'] ?? $row['close'] ?? null),
            ])
            ->filter(fn (array $row): bool => $row['date'] !== '' && $row['adj_close'] !== null)
            ->values();

        $ema50 = null;
        $ema200 = null;
        $alpha50 = 2 / (50 + 1);
        $alpha200 = 2 / (200 + 1);
        $map = collect();
        $lastBullish = null;
        $currentDuration = 0;

        foreach ($rows as $index => $row) {
            $close = (float) $row['adj_close'];
            $ema50 = $ema50 === null ? $close : (($close - $ema50) * $alpha50) + $ema50;
            $ema200 = $ema200 === null ? $close : (($close - $ema200) * $alpha200) + $ema200;

            $bullish = $index >= 199 ? ($ema50 > $ema200) : null;
            if ($bullish === null) {
                $currentDuration = 0;
            } elseif ($lastBullish === null || $bullish !== $lastBullish) {
                $currentDuration = 1;
            } else {
                $currentDuration++;
            }

            $map->put(
                $row['date'],
                [
                    'bullish' => $bullish,
                    'duration' => $bullish === null ? null : $currentDuration,
                ],
            );

            if ($bullish !== null) {
                $lastBullish = $bullish;
            }
        }

        return $map->all();
    }

    /**
     * Peringkat lintas saham membaca SEMUA CSV (beberapa detik). Hasilnya disimpan di proses dan di cache file,
     * dan dihitung ulang begitu ada CSV sumber yang berubah (waktu ubah atau ukuran).
     *
     * @param  list<string>  $sources
     * @param  callable(): array  $build
     */
    private function remember(string $name, array $sources, callable $build): array
    {
        $signature = md5(implode('|', array_map(function (string $path): string {
            clearstatcache(true, $path);

            return $path.':'.filemtime($path).':'.filesize($path);
        }, $sources)));
        if (isset(self::$shared[$name]) && self::$shared[$name]['signature'] === $signature) {
            return self::$shared[$name]['data'];
        }

        $key = 'research-features:'.md5($name);
        $store = Cache::store(app()->environment('testing') ? 'array' : 'file');
        $stored = $store->get($key);
        if (! is_array($stored) || ($stored['signature'] ?? null) !== $signature) {
            $stored = ['signature' => $signature, 'data' => $build()];
            $store->forever($key, $stored);
        }
        self::$shared[$name] = $stored;

        return $stored['data'];
    }

    protected function sentimentWindowStats(
        Stock $stock,
        Collection $articles,
        CarbonInterface $referencePoint,
        int $lookbackDays,
    ): array {
        $periodStart = $referencePoint->copy()->subDays(max(1, $lookbackDays));
        $periodEnd = $referencePoint->copy()->endOfDay();
        $qualityThreshold = (float) config('news.final_quality_threshold', 0.4);
        $available = [];
        $unavailable = 0;

        foreach ($articles as $article) {
            if (! $article->published_at) {
                continue;
            }

            $published = $article->published_at instanceof CarbonInterface
                ? $article->published_at->copy()
                : Carbon::parse($article->published_at);

            if ($published->lt($periodStart) || $published->gt($periodEnd)) {
                continue;
            }

            if ($article->final_quality_score !== null && (float) $article->final_quality_score < $qualityThreshold) {
                continue;
            }

            if (($article->sentiment_method ?? null) === 'python_unavailable') {
                $unavailable++;

                continue;
            }

            $available[] = [
                'score' => (float) ($article->sentiment_score ?? 0.0),
                'weight' => $this->articleWeight($article, $stock, $lookbackDays, $referencePoint),
            ];
        }

        if ($available === []) {
            return [
                'has_sentiment_data' => 0,
                'sentiment_average_5d' => 0.0,
                'weighted_sentiment_5d' => 0.0,
                'news_volume_5d' => 0,
                'sentiment_available_count_5d' => 0,
                'sentiment_unavailable_count_5d' => $unavailable,
            ];
        }

        $scores = array_column($available, 'score');
        $weights = array_column($available, 'weight');
        $weightedSum = 0.0;
        $weightTotal = 0.0;
        foreach ($available as $row) {
            $weightedSum += $row['score'] * $row['weight'];
            $weightTotal += $row['weight'];
        }

        return [
            'has_sentiment_data' => 1,
            'sentiment_average_5d' => round(array_sum($scores) / count($scores), 6),
            'weighted_sentiment_5d' => $weightTotal > 0 ? round($weightedSum / $weightTotal, 6) : 0.0,
            'news_volume_5d' => count($available),
            'sentiment_available_count_5d' => count($available),
            'sentiment_unavailable_count_5d' => $unavailable,
        ];
    }

    protected function articleWeight($article, Stock $stock, int $periodDays, CarbonInterface $referencePoint): float
    {
        $headlineBonus = 0.2;
        $decay = 0.4;

        $weight = 1.0;
        $weight *= max(0.5, (float) ($article->source_weight ?? 1.0));
        $weight *= max(0.1, (float) ($article->relevance_score ?? 1.0));

        if ($this->mentionsStock((string) ($article->title ?? ''), $stock)) {
            $weight += $headlineBonus;
        }

        $daysAgo = $article->published_at
            ? (int) Carbon::parse($article->published_at)->diffInDays($referencePoint)
            : 0;
        $recencyFactor = 1 - (min($daysAgo, $periodDays) / max($periodDays, 1)) * $decay;

        return round($weight * max(0.6, $recencyFactor), 6);
    }

    protected function mentionsStock(string $text, Stock $stock): bool
    {
        $haystack = mb_strtolower($text);
        $code = mb_strtolower($stock->code);
        $name = mb_strtolower((string) $stock->company_name);

        return str_contains($haystack, $code) || ($name !== '' && str_contains($haystack, $name));
    }

    protected function readCsv(string $path): Collection
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return collect();
        }

        $header = fgetcsv($handle, null, ',', '"', '\\');
        if (! is_array($header)) {
            fclose($handle);

            return collect();
        }

        $rows = [];
        while (($data = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
            if ($data === [null] || $data === false) {
                continue;
            }

            $row = [];
            foreach ($header as $index => $column) {
                $row[$column] = $data[$index] ?? null;
            }
            $rows[] = $row;
        }

        fclose($handle);

        return collect($rows);
    }

    protected function scaledValue(mixed $value, float $factor): ?float
    {
        $numeric = $this->floatOrNull($value);
        if ($numeric === null) {
            return null;
        }

        return round($numeric * $factor, 6);
    }

    protected function floatOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (float) $value;
    }

    protected function resolveReferenceDate(CarbonInterface|string|null $referenceDate): CarbonInterface
    {
        if ($referenceDate instanceof CarbonInterface) {
            return $referenceDate;
        }

        if (is_string($referenceDate) && trim($referenceDate) !== '') {
            return Carbon::parse($referenceDate);
        }

        return now();
    }

    protected function calculateRsi(array $closes, int $period = 14): ?float
    {
        if (count($closes) < ($period + 1)) {
            return null;
        }

        $slice = array_slice($closes, -1 * ($period + 1));
        $gains = [];
        $losses = [];

        for ($index = 1; $index < count($slice); $index++) {
            $change = $slice[$index] - $slice[$index - 1];
            if ($change > 0) {
                $gains[] = $change;

                continue;
            }

            $losses[] = abs($change);
        }

        $avgGain = array_sum($gains) / max(count($gains), 1);
        $avgLoss = array_sum($losses) / max(count($losses), 1);

        if ($avgLoss == 0.0) {
            return 70.0;
        }

        $rs = $avgGain / $avgLoss;

        return round(100 - (100 / (1 + $rs)), 6);
    }
}
