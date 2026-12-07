<?php

namespace App\Services\Prediction;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

class PredictionLogScorerService
{
    public const MIN_DATES_REQUIRED = 60;

    public const HORIZON_BARS = 5;

    public const ROUNDTRIP_FEE = 0.008;

    private const BUCKETS = [
        'official10' => ['technical', 'technical_sentiment'],
        'other' => ['technical', 'technical_sentiment'],
        'BUMI' => ['bumi_technical'],
        'DEWA' => ['dewa_technical', 'dewa_regime'],
    ];

    /** @var array<string, list<array{date: string, close_adj: float}>> */
    private array $seriesCache = [];

    /** @var array<string, array<string, int>> */
    private array $dateIndexCache = [];

    /**
     * Hitung scorecard dari log tebakan harian dan tulis ke output/prediction_log/scorecard.json.
     *
     * @return array<string, mixed>
     */
    public function score(?string $logPath = null, ?string $scorecardPath = null, ?string $servingDir = null): array
    {
        $this->seriesCache = [];
        $this->dateIndexCache = [];

        $logPath ??= (string) config('prediction.log_path');
        $scorecardPath ??= (string) config('prediction.scorecard_path');
        $servingDir = rtrim($servingDir ?? (string) config('prediction.serving_data_dir'), DIRECTORY_SEPARATOR);
        $stocksDir = $servingDir.DIRECTORY_SEPARATOR.'stocks';

        $rows = $this->readLogRows($logPath);

        $totalLogEntries = count($rows);
        $excludedLate = 0;
        $excludedUnavailable = 0;
        $duplicateIgnored = 0;
        $pendingMaturity = 0;
        $scoredEntries = 0;

        /** @var array<string, true> $seenKeys */
        $seenKeys = [];
        /** @var array<string, array<string, list<array<string, mixed>>>> $grouped */
        $grouped = [];
        foreach (self::BUCKETS as $group => $variants) {
            foreach ($variants as $variant) {
                $grouped[$group][$variant] = [];
            }
        }

        /** @var array<string, true> $scoredDatesSet */
        $scoredDatesSet = [];

        foreach ($rows as $row) {
            $featureDate = $row['feature_date'] ?? null;
            $ticker = isset($row['ticker']) ? strtoupper((string) $row['ticker']) : null;
            $variant = $row['variant'] ?? null;

            if (! is_string($featureDate) || $featureDate === '' || ! is_string($ticker) || $ticker === '' || ! is_string($variant)) {
                $excludedUnavailable++;

                continue;
            }

            $key = "{$featureDate}|{$ticker}|{$variant}";
            if (isset($seenKeys[$key])) {
                $duplicateIgnored++;

                continue;
            }
            $seenKeys[$key] = true;

            if (($row['late'] ?? true) !== false) {
                $excludedLate++;

                continue;
            }

            if (($row['status'] ?? null) !== 'ok') {
                $excludedUnavailable++;

                continue;
            }

            $group = $this->resolveGroup($variant, (bool) ($row['official10'] ?? false));
            if ($group === null) {
                $excludedUnavailable++;

                continue;
            }

            $predicted = $variant === 'dewa_regime'
                ? ($row['regime'] ?? null)
                : ($row['direction'] ?? null);
            if (! is_string($predicted) || $predicted === '') {
                $excludedUnavailable++;

                continue;
            }

            $return5d = $this->forwardReturn5Bars($stocksDir, $ticker, $featureDate);
            if ($return5d === null) {
                $pendingMaturity++;

                continue;
            }

            $atr14Pct = is_numeric($row['atr14_pct'] ?? null) ? (float) $row['atr14_pct'] : null;
            $actual = $this->actualLabel($variant, $return5d, $atr14Pct);
            if ($actual === null) {
                $excludedUnavailable++;

                continue;
            }

            $grouped[$group][$variant][] = [
                'feature_date' => $featureDate,
                'ticker' => $ticker,
                'predicted' => strtolower($predicted),
                'actual' => $actual,
                'return_5d' => $return5d,
            ];
            $scoredDatesSet[$featureDate] = true;
            $scoredEntries++;
        }

        $dateMeanReturns = $this->crossSectionMeanReturns($stocksDir, array_keys($scoredDatesSet));

        $groupsOutput = [];
        foreach (self::BUCKETS as $group => $variants) {
            $groupsOutput[$group] = [];
            foreach ($variants as $variant) {
                $groupsOutput[$group][$variant] = $this->summarizeBucket(
                    items: $grouped[$group][$variant],
                    variant: $variant,
                    dateMeanReturns: $dateMeanReturns,
                );
            }
        }

        $scorecard = [
            'generated_at' => CarbonImmutable::now('Asia/Jakarta')->toIso8601String(),
            'horizon_bars' => self::HORIZON_BARS,
            'fee_roundtrip' => self::ROUNDTRIP_FEE,
            'min_dates_required' => self::MIN_DATES_REQUIRED,
            'counts' => [
                'total_log_entries' => $totalLogEntries,
                'scored_entries' => $scoredEntries,
                'pending_maturity_entries' => $pendingMaturity,
                'excluded_late_entries' => $excludedLate,
                'excluded_unavailable_entries' => $excludedUnavailable,
                'duplicate_entries_ignored' => $duplicateIgnored,
            ],
            'groups' => $groupsOutput,
        ];

        File::ensureDirectoryExists(dirname($scorecardPath));
        File::put($scorecardPath, json_encode($scorecard, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return $scorecard;
    }

    public function actualLabel(string $variant, float $return5d, ?float $atr14Pct): ?string
    {
        return match ($variant) {
            'technical', 'technical_sentiment' => $return5d >= 0.015
                ? 'up'
                : ($return5d <= -0.015 ? 'down' : 'flat'),
            'bumi_technical' => $return5d >= 0.027
                ? 'up'
                : ($return5d <= -0.027 ? 'down' : 'flat'),
            'dewa_technical' => $atr14Pct === null
                ? null
                : ($return5d > 0.5 * $atr14Pct
                    ? 'up'
                    : ($return5d < -0.5 * $atr14Pct ? 'down' : 'flat')),
            'dewa_regime' => abs($return5d) > 0.005 ? 'move' : 'no_move',
            default => null,
        };
    }

    protected function resolveGroup(string $variant, bool $official10): ?string
    {
        return match ($variant) {
            'technical', 'technical_sentiment' => $official10 ? 'official10' : 'other',
            'bumi_technical' => 'BUMI',
            'dewa_technical', 'dewa_regime' => 'DEWA',
            default => null,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, float>  $dateMeanReturns
     * @return array<string, mixed>
     */
    protected function summarizeBucket(array $items, string $variant, array $dateMeanReturns): array
    {
        $entryCount = count($items);
        $byDate = [];
        foreach ($items as $item) {
            $byDate[$item['feature_date']][] = $item;
        }
        $dateCount = count($byDate);

        if ($dateCount < self::MIN_DATES_REQUIRED) {
            return [
                'ready' => false,
                'status' => "mengumpulkan data ({$dateCount}/".self::MIN_DATES_REQUIRED.')',
                'entry_count' => $entryCount,
                'date_count' => $dateCount,
                'min_dates_required' => self::MIN_DATES_REQUIRED,
            ];
        }

        $classes = $variant === 'dewa_regime'
            ? ['move', 'no_move']
            : ['up', 'flat', 'down'];

        $actualCounts = array_fill_keys($classes, 0);
        $correct = 0;

        foreach ($items as $item) {
            if (array_key_exists($item['actual'], $actualCounts)) {
                $actualCounts[$item['actual']]++;
            }
            if ($item['predicted'] === $item['actual']) {
                $correct++;
            }
        }

        $majorityClass = $classes[0];
        $majorityCount = -1;
        foreach ($classes as $cls) {
            if ($actualCounts[$cls] > $majorityCount) {
                $majorityCount = $actualCounts[$cls];
                $majorityClass = $cls;
            }
        }

        $actualShares = [];
        foreach ($classes as $cls) {
            $actualShares[$cls] = round($actualCounts[$cls] / $entryCount, 6);
        }

        $dailyDiffs = [];
        foreach ($byDate as $dateItems) {
            $n = count($dateItems);
            $dayCorrect = 0;
            $dayMajority = 0;
            foreach ($dateItems as $item) {
                if ($item['predicted'] === $item['actual']) {
                    $dayCorrect++;
                }
                if ($item['actual'] === $majorityClass) {
                    $dayMajority++;
                }
            }
            $dailyDiffs[] = ($dayCorrect / $n) - ($dayMajority / $n);
        }
        $meanDailyAccuracyDiff = array_sum($dailyDiffs) / count($dailyDiffs);

        $upPredictedCount = null;
        $upExcessReturnNet = null;
        if ($variant !== 'dewa_regime') {
            $upExcessList = [];
            foreach ($items as $item) {
                if ($item['predicted'] !== 'up') {
                    continue;
                }
                $date = $item['feature_date'];
                if (! array_key_exists($date, $dateMeanReturns)) {
                    continue;
                }
                $upExcessList[] = $item['return_5d'] - $dateMeanReturns[$date] - self::ROUNDTRIP_FEE;
            }
            $upPredictedCount = count($upExcessList);
            $upExcessReturnNet = $upPredictedCount > 0
                ? round(array_sum($upExcessList) / $upPredictedCount, 6)
                : null;
        }

        return [
            'ready' => true,
            'status' => "siap dievaluasi ({$dateCount}/".self::MIN_DATES_REQUIRED.')',
            'entry_count' => $entryCount,
            'date_count' => $dateCount,
            'min_dates_required' => self::MIN_DATES_REQUIRED,
            'accuracy' => round($correct / $entryCount, 6),
            'actual_class_shares' => $actualShares,
            'majority_class' => $majorityClass,
            'majority_baseline_accuracy' => round($majorityCount / $entryCount, 6),
            'mean_daily_accuracy_diff' => round($meanDailyAccuracyDiff, 6),
            'up_predicted_count' => $upPredictedCount,
            'up_excess_return_5d_net' => $upExcessReturnNet,
        ];
    }

    /**
     * @param  list<string>  $dates
     * @return array<string, float>
     */
    protected function crossSectionMeanReturns(string $stocksDir, array $dates): array
    {
        if ($dates === [] || ! is_dir($stocksDir)) {
            return [];
        }

        $dateLookup = array_fill_keys($dates, true);
        $sums = array_fill_keys($dates, 0.0);
        $counts = array_fill_keys($dates, 0);

        $files = glob($stocksDir.DIRECTORY_SEPARATOR.'*.csv') ?: [];
        foreach ($files as $file) {
            $ticker = strtoupper(pathinfo($file, PATHINFO_FILENAME));
            $this->ensureSeriesLoaded($stocksDir, $ticker);
            $series = $this->seriesCache[$ticker];
            $index = $this->dateIndexCache[$ticker];
            $totalBars = count($series);

            foreach ($dateLookup as $date => $_) {
                if (! isset($index[$date])) {
                    continue;
                }
                $i = $index[$date];
                $exitIdx = $i + self::HORIZON_BARS;
                if ($exitIdx >= $totalBars) {
                    continue;
                }
                $entryPrice = $series[$i]['close_adj'];
                $exitPrice = $series[$exitIdx]['close_adj'];
                if ($entryPrice <= 0.0 || $exitPrice <= 0.0) {
                    continue;
                }
                $sums[$date] += ($exitPrice / $entryPrice) - 1.0;
                $counts[$date]++;
            }
        }

        $means = [];
        foreach ($dates as $date) {
            if ($counts[$date] > 0) {
                $means[$date] = $sums[$date] / $counts[$date];
            }
        }

        return $means;
    }

    protected function forwardReturn5Bars(string $stocksDir, string $ticker, string $featureDate): ?float
    {
        $this->ensureSeriesLoaded($stocksDir, $ticker);
        $series = $this->seriesCache[$ticker];
        $index = $this->dateIndexCache[$ticker];

        if (! isset($index[$featureDate])) {
            return null;
        }

        $i = $index[$featureDate];
        $exitIdx = $i + self::HORIZON_BARS;
        if ($exitIdx >= count($series)) {
            return null;
        }

        $entryPrice = $series[$i]['close_adj'];
        $exitPrice = $series[$exitIdx]['close_adj'];
        if ($entryPrice <= 0.0 || $exitPrice <= 0.0) {
            return null;
        }

        return ($exitPrice / $entryPrice) - 1.0;
    }

    protected function ensureSeriesLoaded(string $stocksDir, string $ticker): void
    {
        if (isset($this->seriesCache[$ticker])) {
            return;
        }

        $path = $stocksDir.DIRECTORY_SEPARATOR.$ticker.'.csv';
        $series = [];
        $index = [];

        if (is_file($path) && ($handle = fopen($path, 'r')) !== false) {
            try {
                $header = fgetcsv($handle, null, ',', '"', '\\');
                if (is_array($header)) {
                    $cols = array_flip(array_map('strtolower', $header));
                    $dateCol = $cols['date'] ?? null;
                    $closeCol = $cols['close'] ?? null;
                    $adjCol = $cols['adj_close'] ?? null;

                    if ($dateCol !== null && $closeCol !== null) {
                        $rowsByDate = [];
                        while (($row = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
                            $date = trim((string) ($row[$dateCol] ?? ''));
                            if ($date === '') {
                                continue;
                            }
                            $closeRaw = $row[$closeCol] ?? null;
                            $adjRaw = $adjCol !== null ? ($row[$adjCol] ?? null) : null;
                            $closeAdj = (is_numeric($adjRaw) && (float) $adjRaw > 0.0)
                                ? (float) $adjRaw
                                : (is_numeric($closeRaw) && (float) $closeRaw > 0.0 ? (float) $closeRaw : null);

                            if ($closeAdj === null) {
                                continue;
                            }
                            $rowsByDate[$date] = $closeAdj;
                        }
                        ksort($rowsByDate);
                        $pos = 0;
                        foreach ($rowsByDate as $date => $closeAdj) {
                            $series[] = ['date' => $date, 'close_adj' => $closeAdj];
                            $index[$date] = $pos++;
                        }
                    }
                }
            } finally {
                fclose($handle);
            }
        }

        $this->seriesCache[$ticker] = $series;
        $this->dateIndexCache[$ticker] = $index;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function readLogRows(string $logPath): array
    {
        if (! is_file($logPath)) {
            return [];
        }

        $rows = [];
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
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $rows[] = $decoded;
                }
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }
}
