<?php

namespace App\Services\Rapor;

use App\Models\RaporPickEvaluation;
use App\Models\RaporPickLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SC2: Evaluator Rapor Akurasi 1/3/5/10 hari bursa.
 *
 * Aturan evaluasi (dikunci):
 * - Hari masuk (`entry_date`, d_1) = hari bursa resmi pertama SETELAH `signal_date` di `idx_daily_summaries`
 *   (mengabaikan `source = 'yahoo_live_sync'`).
 * - Masuk di harga `open` pada d_1. Bila `open <= 0` atau kosong -> status `tidak_terisi`.
 * - Hari keluar untuk horizon H in {1, 3, 5, 10} = hari bursa resmi ke-H sejak masuk (`d_H`,
 *   sehingga H=1 masuk open d_1 & keluar close d_1; H=3 keluar close d_3; dst.).
 * - Bila kalender bursa resmi belum mencapai `d_H` -> status `menunggu`.
 * - Bila kalender bursa resmi sudah mencapai `d_H` tetapi baris saham hilang/suspensi atau
 *   `close <= 0` / `previous <= 0` pada salah satu hari d_1..d_H -> status `data_hilang` (dilaporkan, tidak dibuang).
 * - Return kotor dihitung berantai agar tahan stock split / reverse split pada harga IDX mentah:
 *   `gross_factor = (close_1 / open_1) * prod_{k=2..H} (close_k / previous_k)`.
 * - Biaya pulang-pergi = 0,8% (`net_return_pct = (gross_factor - 1 - 0.008) * 100`).
 * - Pembanding acak: rata-rata dari hingga 20 saham yang diambil deterministik (seed tetap `crc32`)
 *   dari kelompok saham likuid (rata-rata nilai transaksi 20 hari bursa <= `signal_date` >= Rp5 miliar
 *   dan `open_{d_1} > 0`) pada tanggal sinyal & horizon yang sama, juga dipotong biaya 0,8%.
 * - Pembanding IHSG: dari berkas lokal IHSG yang tersedia di proyek (`open` d_1 ke `close` d_H);
 *   bila tanggal `d_1` atau `d_H` tidak tersedia di berkas lokal -> `NULL` (tidak pernah dikarang).
 */
class RaporEvaluatorService
{
    public const HORIZONS = [1, 3, 5, 10];

    public const ROUND_TRIP_FEE = 0.008; // 0,8%

    public const LIQUID_MIN_AVG_VALUE_20D = 5_000_000_000.0; // Rp5 miliar

    public const RANDOM_SAMPLE_SIZE = 20;

    public const RANDOM_SEED_SALT = 'SC2_RAPOR_BENCHMARK_V1';

    /**
     * Evaluasi daftar pick (dari DB atau dari array kandidat dry-run) tanpa harus menulis ke DB.
     *
     * @param  list<array<string, mixed>>  $picks  Tiap elemen minimal memuat id/temp_key, source, ticker, signal_date, verification_status
     * @param  array<int, int>  $horizons
     * @param  list<string>|null  $ihsgCsvPaths
     * @return array{
     *     evaluations: list<array<string, mixed>>,
     *     trading_dates: list<string>,
     *     ihsg_loaded_dates: int,
     *     status_counts: array<string, int>
     * }
     */
    public function evaluatePicks(array $picks, array $horizons = self::HORIZONS, ?array $ihsgCsvPaths = null): array
    {
        if (! Schema::hasTable('idx_daily_summaries') || $picks === []) {
            return [
                'evaluations' => [],
                'trading_dates' => [],
                'ihsg_loaded_dates' => 0,
                'status_counts' => [],
            ];
        }

        $tradingDates = $this->loadOfficialTradingDates();
        if ($tradingDates === []) {
            return [
                'evaluations' => [],
                'trading_dates' => [],
                'ihsg_loaded_dates' => 0,
                'status_counts' => [],
            ];
        }

        $dateIndexMap = array_flip($tradingDates);
        $minPickSignal = min(array_map(fn ($p) => substr((string) $p['signal_date'], 0, 10), $picks));

        // Ambil mulai 25 hari bursa sebelum signal_date paling awal agar rata-rata nilai 20 hari bisa dihitung.
        $firstNeededIdx = 0;
        foreach ($tradingDates as $idx => $d) {
            if ($d >= $minPickSignal) {
                $firstNeededIdx = max(0, $idx - 25);
                break;
            }
        }
        $minLoadDate = $tradingDates[$firstNeededIdx];

        $marketBars = $this->loadOfficialBarsSince($minLoadDate);
        $ihsgBars = $this->loadLocalIhsgBars($ihsgCsvPaths);

        $liquidPoolsCache = [];
        $randomBenchmarkCache = [];
        $evaluations = [];
        $statusCounts = [
            RaporPickEvaluation::STATUS_COMPLETED => 0,
            RaporPickEvaluation::STATUS_PENDING => 0,
            RaporPickEvaluation::STATUS_UNFILLED => 0,
            RaporPickEvaluation::STATUS_MISSING_DATA => 0,
        ];
        $nowStr = now()->format('Y-m-d H:i:s');

        foreach ($picks as $pick) {
            $ticker = strtoupper(trim((string) $pick['ticker']));
            $signalDate = substr((string) $pick['signal_date'], 0, 10);
            $entryIdx = $this->firstTradingIndexAfter($signalDate, $tradingDates);

            foreach ($horizons as $h) {
                $h = (int) $h;
                $eval = $this->computeSingleHorizon(
                    $ticker,
                    $entryIdx,
                    $h,
                    $tradingDates,
                    $marketBars
                );

                $randomNet = null;
                $poolSize = null;
                $ihsgRet = null;

                if ($eval['status'] === RaporPickEvaluation::STATUS_COMPLETED && $entryIdx !== null) {
                    $benchKey = "{$signalDate}|{$entryIdx}|{$h}";
                    if (! array_key_exists($benchKey, $randomBenchmarkCache)) {
                        if (! array_key_exists($signalDate, $liquidPoolsCache)) {
                            $liquidPoolsCache[$signalDate] = $this->buildLiquidPoolAtSignalDate(
                                $signalDate,
                                $entryIdx,
                                $tradingDates,
                                $dateIndexMap,
                                $marketBars
                            );
                        }
                        $randomBenchmarkCache[$benchKey] = $this->computeRandomBenchmark(
                            $signalDate,
                            $entryIdx,
                            $h,
                            $liquidPoolsCache[$signalDate],
                            $tradingDates,
                            $marketBars
                        );
                    }
                    [$randomNet, $poolSize] = $randomBenchmarkCache[$benchKey];

                    $entryDate = $eval['entry_date'];
                    $exitDate = $eval['exit_date'];
                    if ($entryDate !== null && $exitDate !== null) {
                        $ihsgRet = $this->computeIhsgReturn($entryDate, $exitDate, $ihsgBars);
                    }
                }

                $statusCounts[$eval['status']] = ($statusCounts[$eval['status']] ?? 0) + 1;

                $evaluations[] = [
                    'pick_id' => $pick['id'] ?? null,
                    'source_record_key' => $pick['source_record_key'] ?? null,
                    'source' => $pick['source'] ?? null,
                    'ticker' => $ticker,
                    'signal_date' => $signalDate,
                    'verification_status' => $pick['verification_status'] ?? null,
                    'horizon_days' => $h,
                    'status' => $eval['status'],
                    'entry_date' => $eval['entry_date'],
                    'entry_open' => $eval['entry_open'],
                    'exit_date' => $eval['exit_date'],
                    'exit_close' => $eval['exit_close'],
                    'gross_return_pct' => $eval['gross_return_pct'],
                    'net_return_pct' => $eval['net_return_pct'],
                    'random_net_return_pct' => $randomNet,
                    'random_pool_size' => $poolSize,
                    'ihsg_return_pct' => $ihsgRet,
                    'notes' => $eval['notes'],
                    'chain_steps' => $eval['chain_steps'],
                    'evaluated_at' => $nowStr,
                ];
            }
        }

        return [
            'evaluations' => $evaluations,
            'trading_dates' => $tradingDates,
            'ihsg_loaded_dates' => count($ihsgBars),
            'status_counts' => $statusCounts,
        ];
    }

    /**
     * Simpan hasil evaluasi ke tabel `rapor_pick_evaluations` (upsert per pick_id + horizon_days).
     * Tabel `rapor_pick_logs` sama sekali tidak diubah.
     *
     * @param  list<array<string, mixed>>  $evaluations
     */
    public function persistEvaluations(array $evaluations): int
    {
        $written = 0;
        $now = now();

        foreach ($evaluations as $ev) {
            if (empty($ev['pick_id'])) {
                continue;
            }

            RaporPickEvaluation::query()->updateOrCreate(
                [
                    'pick_id' => (int) $ev['pick_id'],
                    'horizon_days' => (int) $ev['horizon_days'],
                ],
                [
                    'status' => (string) $ev['status'],
                    'entry_date' => $ev['entry_date'],
                    'entry_open' => $ev['entry_open'],
                    'exit_date' => $ev['exit_date'],
                    'exit_close' => $ev['exit_close'],
                    'gross_return_pct' => $ev['gross_return_pct'],
                    'net_return_pct' => $ev['net_return_pct'],
                    'random_net_return_pct' => $ev['random_net_return_pct'],
                    'random_pool_size' => $ev['random_pool_size'],
                    'ihsg_return_pct' => $ev['ihsg_return_pct'],
                    'notes' => $ev['notes'],
                    'evaluated_at' => $ev['evaluated_at'] ?? $now,
                ]
            );
            $written++;
        }

        return $written;
    }

    /**
     * Hitung statistik ringkasan per sumber untuk satu horizon.
     * Hanya pick `forward` yang masuk ke statistik utama! Pick `tidak_terverifikasi` dihitung terpisah.
     *
     * @param  list<array<string, mixed>>  $picks
     * @param  list<array<string, mixed>>  $evaluations
     * @return array<string, array<string, mixed>>
     */
    public static function summarizeBySource(array $picks, array $evaluations, int $horizon = 5, int $minSample = 30): array
    {
        $catalog = RaporCollectorService::sourceCatalog();
        $evalByKey = [];
        foreach ($evaluations as $ev) {
            if ((int) $ev['horizon_days'] !== $horizon) {
                continue;
            }
            $k = $ev['pick_id'] !== null ? 'id:'.$ev['pick_id'] : 'key:'.$ev['source_record_key'];
            $evalByKey[$k] = $ev;
        }

        $out = [];
        foreach ($catalog as $src => $meta) {
            $out[$src] = [
                'source' => $src,
                'label' => $meta['label'],
                'origin' => $meta['origin'],
                'verify_note' => $meta['verify_note'],
                'forward_total' => 0,
                'forward_completed' => 0,
                'forward_pending' => 0,
                'forward_unfilled' => 0,
                'forward_missing_data' => 0,
                'unverified_total' => 0,
                'unverified_completed' => 0,
                'sample_sufficient' => false,
                'min_sample' => $minSample,
                'win_rate_pct' => null,
                'mean_net_pct' => null,
                'median_net_pct' => null,
                'mean_vs_random_pct' => null,
                'mean_vs_ihsg_pct' => null,
                'ihsg_paired_count' => 0,
                'ci95_low_pct' => null,
                'ci95_high_pct' => null,
            ];
        }

        $netValuesBySource = [];
        $excessRandomBySource = [];
        $excessIhsgBySource = [];

        foreach ($picks as $p) {
            $src = (string) $p['source'];
            if (! isset($out[$src])) {
                continue;
            }

            $k = isset($p['id']) && $p['id'] !== null ? 'id:'.$p['id'] : 'key:'.$p['source_record_key'];
            $ev = $evalByKey[$k] ?? null;
            $isForward = ($p['verification_status'] ?? '') === RaporPickLog::STATUS_FORWARD;

            if (! $isForward) {
                $out[$src]['unverified_total']++;
                if ($ev && $ev['status'] === RaporPickEvaluation::STATUS_COMPLETED) {
                    $out[$src]['unverified_completed']++;
                }

                continue;
            }

            $out[$src]['forward_total']++;
            if (! $ev) {
                $out[$src]['forward_pending']++;

                continue;
            }

            match ($ev['status']) {
                RaporPickEvaluation::STATUS_COMPLETED => $out[$src]['forward_completed']++,
                RaporPickEvaluation::STATUS_UNFILLED => $out[$src]['forward_unfilled']++,
                RaporPickEvaluation::STATUS_MISSING_DATA => $out[$src]['forward_missing_data']++,
                default => $out[$src]['forward_pending']++,
            };

            if ($ev['status'] === RaporPickEvaluation::STATUS_COMPLETED && $ev['net_return_pct'] !== null) {
                $net = (float) $ev['net_return_pct'];
                $netValuesBySource[$src][] = $net;
                if ($ev['random_net_return_pct'] !== null) {
                    $excessRandomBySource[$src][] = $net - (float) $ev['random_net_return_pct'];
                }
                if ($ev['ihsg_return_pct'] !== null) {
                    $excessIhsgBySource[$src][] = $net - (float) $ev['ihsg_return_pct'];
                }
            }
        }

        foreach ($out as $src => &$row) {
            $vals = $netValuesBySource[$src] ?? [];
            $n = count($vals);
            if ($n === 0) {
                continue;
            }

            $mean = array_sum($vals) / $n;
            $row['mean_net_pct'] = round($mean, 2);
            $row['median_net_pct'] = round(self::median($vals), 2);

            $exRand = $excessRandomBySource[$src] ?? [];
            if ($exRand !== []) {
                $row['mean_vs_random_pct'] = round(array_sum($exRand) / count($exRand), 2);
            }

            $exIhsg = $excessIhsgBySource[$src] ?? [];
            $row['ihsg_paired_count'] = count($exIhsg);
            if ($exIhsg !== []) {
                $row['mean_vs_ihsg_pct'] = round(array_sum($exIhsg) / count($exIhsg), 2);
            }

            if ($n >= 2) {
                $variance = 0.0;
                foreach ($vals as $v) {
                    $variance += ($v - $mean) ** 2;
                }
                $sd = sqrt($variance / ($n - 1));
                $se = $sd / sqrt($n);
                $tCrit = self::tCritical95($n - 1);
                $row['ci95_low_pct'] = round($mean - $tCrit * $se, 2);
                $row['ci95_high_pct'] = round($mean + $tCrit * $se, 2);
            }

            if ($n >= $minSample) {
                $row['sample_sufficient'] = true;
                $wins = count(array_filter($vals, fn (float $v) => $v > 0.0));
                $row['win_rate_pct'] = round(($wins / $n) * 100, 1);
            }
        }
        unset($row);

        return $out;
    }

    /**
     * Hitung satu horizon untuk satu saham.
     *
     * @param  list<string>  $tradingDates
     * @param  array<string, array<string, array{open: float, close: float, previous: float, value: float, volume: int}>>  $marketBars
     * @return array{
     *     status: string,
     *     entry_date: ?string,
     *     entry_open: ?float,
     *     exit_date: ?string,
     *     exit_close: ?float,
     *     gross_return_pct: ?float,
     *     net_return_pct: ?float,
     *     notes: ?string,
     *     chain_steps: list<string>
     * }
     */
    private function computeSingleHorizon(
        string $ticker,
        ?int $entryIdx,
        int $horizon,
        array $tradingDates,
        array $marketBars
    ): array {
        if ($entryIdx === null || ! isset($tradingDates[$entryIdx])) {
            return [
                'status' => RaporPickEvaluation::STATUS_PENDING,
                'entry_date' => null,
                'entry_open' => null,
                'exit_date' => null,
                'exit_close' => null,
                'gross_return_pct' => null,
                'net_return_pct' => null,
                'notes' => 'Menunggu hari bursa pertama setelah signal_date.',
                'chain_steps' => [],
            ];
        }

        $entryDate = $tradingDates[$entryIdx];
        $entryBar = $marketBars[$ticker][$entryDate] ?? null;

        if ($entryBar === null) {
            return [
                'status' => RaporPickEvaluation::STATUS_MISSING_DATA,
                'entry_date' => $entryDate,
                'entry_open' => null,
                'exit_date' => null,
                'exit_close' => null,
                'gross_return_pct' => null,
                'net_return_pct' => null,
                'notes' => "Data IDX {$ticker} hilang/suspensi pada hari masuk {$entryDate}.",
                'chain_steps' => [],
            ];
        }

        if ($entryBar['open'] <= 0 || $entryBar['volume'] <= 0) {
            return [
                'status' => RaporPickEvaluation::STATUS_UNFILLED,
                'entry_date' => $entryDate,
                'entry_open' => $entryBar['open'],
                'exit_date' => null,
                'exit_close' => null,
                'gross_return_pct' => null,
                'net_return_pct' => null,
                'notes' => "Open 0/kosong atau tidak ada transaksi pada hari masuk {$entryDate} (tidak terisi).",
                'chain_steps' => [],
            ];
        }

        $exitIdx = $entryIdx + $horizon - 1;
        if (! isset($tradingDates[$exitIdx])) {
            $availDays = count($tradingDates) - $entryIdx;

            return [
                'status' => RaporPickEvaluation::STATUS_PENDING,
                'entry_date' => $entryDate,
                'entry_open' => $entryBar['open'],
                'exit_date' => null,
                'exit_close' => null,
                'gross_return_pct' => null,
                'net_return_pct' => null,
                'notes' => "Baru berjalan {$availDays}/{$horizon} hari bursa.",
                'chain_steps' => [],
            ];
        }

        if ($entryBar['close'] <= 0) {
            return [
                'status' => RaporPickEvaluation::STATUS_MISSING_DATA,
                'entry_date' => $entryDate,
                'entry_open' => $entryBar['open'],
                'exit_date' => $tradingDates[$exitIdx],
                'exit_close' => null,
                'gross_return_pct' => null,
                'net_return_pct' => null,
                'notes' => "Close IDX tidak valid pada {$entryDate}.",
                'chain_steps' => [],
            ];
        }

        $factor = $entryBar['close'] / $entryBar['open'];
        $steps = [sprintf('%s:%g/%g', $entryDate, $entryBar['close'], $entryBar['open'])];
        $splitNotes = [];

        $prevDayClose = $entryBar['close'];
        for ($k = $entryIdx + 1; $k <= $exitIdx; $k++) {
            $d = $tradingDates[$k];
            $bar = $marketBars[$ticker][$d] ?? null;
            if ($bar === null || $bar['close'] <= 0 || $bar['previous'] <= 0) {
                return [
                    'status' => RaporPickEvaluation::STATUS_MISSING_DATA,
                    'entry_date' => $entryDate,
                    'entry_open' => $entryBar['open'],
                    'exit_date' => $tradingDates[$exitIdx],
                    'exit_close' => null,
                    'gross_return_pct' => null,
                    'net_return_pct' => null,
                    'notes' => "Data IDX {$ticker} hilang/suspensi pada {$d} sebelum hari ke-{$horizon}.",
                    'chain_steps' => $steps,
                ];
            }

            if (abs($bar['previous'] - $prevDayClose) / max($prevDayClose, 1e-9) > 0.005) {
                $splitNotes[] = sprintf('penyesuaian harga acuan IDX %s (prev %g vs close kemarin %g)', $d, $bar['previous'], $prevDayClose);
            }

            $factor *= ($bar['close'] / $bar['previous']);
            $steps[] = sprintf('%s:%g/%g', $d, $bar['close'], $bar['previous']);
            $prevDayClose = $bar['close'];
        }

        $exitDate = $tradingDates[$exitIdx];
        $exitClose = $marketBars[$ticker][$exitDate]['close'];
        $grossPct = ($factor - 1.0) * 100.0;
        $netPct = ($factor - 1.0 - self::ROUND_TRIP_FEE) * 100.0;

        return [
            'status' => RaporPickEvaluation::STATUS_COMPLETED,
            'entry_date' => $entryDate,
            'entry_open' => round($entryBar['open'], 4),
            'exit_date' => $exitDate,
            'exit_close' => round($exitClose, 4),
            'gross_return_pct' => round($grossPct, 4),
            'net_return_pct' => round($netPct, 4),
            'notes' => implode('; ', array_merge(
                empty($entryBar['open_filled']) ? [] : ['open IDX kosong, memakai rasio open/close Yahoo'],
                $splitNotes
            )) ?: null,
            'chain_steps' => $steps,
        ];
    }

    /**
     * Bangun daftar kode saham likuid tanpa lookahead:
     * hanya memakai rata-rata `value` 20 hari bursa <= `signal_date` (>= Rp5 miliar)
     * dan bisa dimasuki pada hari masuk (`open_{d_1} > 0` & `volume_{d_1} > 0`).
     *
     * @param  list<string>  $tradingDates
     * @param  array<string, int>  $dateIndexMap
     * @param  array<string, array<string, array{open: float, close: float, previous: float, value: float, volume: int}>>  $marketBars
     * @return list<string>
     */
    private function buildLiquidPoolAtSignalDate(
        string $signalDate,
        int $entryIdx,
        array $tradingDates,
        array $dateIndexMap,
        array $marketBars
    ): array {
        // Cari hingga 20 hari bursa resmi yang <= signalDate
        $endIdx = $entryIdx - 1;
        while ($endIdx >= 0 && $tradingDates[$endIdx] > $signalDate) {
            $endIdx--;
        }
        if ($endIdx < 0) {
            return [];
        }

        $startIdx = max(0, $endIdx - 19);
        $windowDates = array_slice($tradingDates, $startIdx, $endIdx - $startIdx + 1);
        $windowCount = count($windowDates);
        if ($windowCount === 0) {
            return [];
        }

        $entryDate = $tradingDates[$entryIdx];
        $liquid = [];

        foreach ($marketBars as $code => $barsByDate) {
            $entryBar = $barsByDate[$entryDate] ?? null;
            if ($entryBar === null || $entryBar['open'] <= 0 || $entryBar['volume'] <= 0) {
                continue;
            }

            $sumVal = 0.0;
            foreach ($windowDates as $wd) {
                $sumVal += $barsByDate[$wd]['value'] ?? 0.0;
            }
            $avgVal = $sumVal / $windowCount;
            if ($avgVal >= self::LIQUID_MIN_AVG_VALUE_20D) {
                $liquid[] = $code;
            }
        }

        sort($liquid);

        return $liquid;
    }

    /**
     * Hitung rata-rata return bersih pembanding acak deterministik (seed tetap).
     *
     * @param  list<string>  $liquidPool
     * @param  list<string>  $tradingDates
     * @param  array<string, array<string, array{open: float, close: float, previous: float, value: float, volume: int}>>  $marketBars
     * @return array{0: ?float, 1: int}
     */
    private function computeRandomBenchmark(
        string $signalDate,
        int $entryIdx,
        int $horizon,
        array $liquidPool,
        array $tradingDates,
        array $marketBars
    ): array {
        $poolCount = count($liquidPool);
        if ($poolCount === 0) {
            return [null, 0];
        }

        // Urutkan deterministik menggunakan hash SHA-256(seed_salt | signalDate | horizon | code)
        $scored = [];
        foreach ($liquidPool as $code) {
            $scored[] = [
                'hash' => hash('sha256', self::RANDOM_SEED_SALT."|{$signalDate}|{$horizon}|{$code}"),
                'code' => $code,
            ];
        }
        usort($scored, fn ($a, $b) => $a['hash'] <=> $b['hash']);

        $pickedReturns = [];
        foreach ($scored as $item) {
            $res = $this->computeSingleHorizon($item['code'], $entryIdx, $horizon, $tradingDates, $marketBars);
            if ($res['status'] === RaporPickEvaluation::STATUS_COMPLETED && $res['net_return_pct'] !== null) {
                $pickedReturns[] = (float) $res['net_return_pct'];
                if (count($pickedReturns) >= self::RANDOM_SAMPLE_SIZE) {
                    break;
                }
            }
        }

        if ($pickedReturns === []) {
            return [null, $poolCount];
        }

        $meanRandomNet = round(array_sum($pickedReturns) / count($pickedReturns), 4);

        return [$meanRandomNet, $poolCount];
    }

    /**
     * Return IHSG pada jendela yang sama (open entry_date ke close exit_date).
     * Bila salah satu tanggal tidak tersedia di berkas lokal -> NULL (tidak pernah dikarang).
     *
     * @param  array<string, array{open: float, close: float}>  $ihsgBars
     */
    private function computeIhsgReturn(string $entryDate, string $exitDate, array $ihsgBars): ?float
    {
        if (! isset($ihsgBars[$entryDate], $ihsgBars[$exitDate])) {
            return null;
        }
        $open = $ihsgBars[$entryDate]['open'];
        $close = $ihsgBars[$exitDate]['close'];
        if ($open <= 0 || $close <= 0) {
            return null;
        }

        return round((($close / $open) - 1.0) * 100.0, 4);
    }

    /**
     * @return list<string>
     */
    private function loadOfficialTradingDates(): array
    {
        return DB::table('idx_daily_summaries')
            ->where(function ($q) {
                $q->whereNull('source')->orWhere('source', '<>', 'yahoo_live_sync');
            })
            ->selectRaw('DATE(trade_date) as d')
            ->distinct()
            ->orderBy('d')
            ->pluck('d')
            ->map(fn ($d) => substr((string) $d, 0, 10))
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $tradingDates
     */
    private function firstTradingIndexAfter(string $signalDate, array $tradingDates): ?int
    {
        foreach ($tradingDates as $idx => $d) {
            if ($d > $signalDate) {
                return $idx;
            }
        }

        return null;
    }

    /**
     * @return array<string, array<string, array{open: float, close: float, previous: float, value: float, volume: int}>>
     */
    private function loadOfficialBarsSince(string $minDate): array
    {
        $rows = DB::table('idx_daily_summaries')
            ->where(function ($q) {
                $q->whereNull('source')->orWhere('source', '<>', 'yahoo_live_sync');
            })
            ->whereRaw('DATE(trade_date) >= ?', [$minDate])
            ->orderBy('trade_date')
            ->get(['stock_code', 'trade_date', 'previous', 'open', 'close', 'value', 'volume']);

        $out = [];
        foreach ($rows as $r) {
            $code = strtoupper(trim((string) $r->stock_code));
            $date = substr((string) $r->trade_date, 0, 10);
            $out[$code][$date] = [
                'open' => (float) ($r->open ?? 0),
                'close' => (float) ($r->close ?? 0),
                'previous' => (float) ($r->previous ?? 0),
                'value' => (float) ($r->value ?? 0),
                'volume' => (int) ($r->volume ?? 0),
            ];
        }

        $this->fillMissingOpens($out, $minDate);

        return $out;
    }

    /**
     * IDX menulis open = 0 bila tidak ada transaksi pre-opening, walau saham diperdagangkan.
     * Open diisi dari rasio open/close Yahoo (tahan split); tanpa data Yahoo tetap 0 (tidak terisi).
     *
     * @param  array<string, array<string, array<string, mixed>>>  $bars
     */
    private function fillMissingOpens(array &$bars, string $minDate): void
    {
        if (! Schema::hasTable('stock_prices') || ! Schema::hasTable('stocks')) {
            return;
        }

        $rows = DB::table('stock_prices as p')
            ->join('stocks as s', 's.id', '=', 'p.stock_id')
            ->where('p.price_date', '>=', $minDate)
            ->where('p.open', '>', 0)
            ->where('p.close', '>', 0)
            ->where(fn ($q) => $q->whereNull('p.source')->orWhereNotIn('p.source', ['seed', 'command']))
            ->get(['s.code', 'p.price_date', 'p.open', 'p.close']);

        foreach ($rows as $r) {
            $code = strtoupper((string) $r->code);
            $date = substr((string) $r->price_date, 0, 10);
            $bar = $bars[$code][$date] ?? null;
            if ($bar === null || $bar['open'] > 0 || $bar['volume'] <= 0 || $bar['close'] <= 0) {
                continue;
            }
            $bars[$code][$date]['open'] = $bar['close'] * ((float) $r->open / (float) $r->close);
            $bars[$code][$date]['open_filled'] = true;
        }
    }

    /**
     * Baca data harian IHSG dari berkas CSV lokal proyek (read-only).
     *
     * @param  list<string>|null  $paths
     * @return array<string, array{open: float, close: float}>
     */
    public function loadLocalIhsgBars(?array $paths = null): array
    {
        $paths ??= [
            base_path('data/stocks/IHSG.csv'),
            base_path('data/IHSG.csv'),
            storage_path('app/serving_prices/IHSG.csv'),
            base_path('quant/forward_basket/cache/ihsg.csv'),
        ];

        $bars = [];
        foreach ($paths as $path) {
            if (! is_string($path) || ! is_file($path)) {
                continue;
            }
            $fh = @fopen($path, 'r');
            if (! $fh) {
                continue;
            }
            $header = fgetcsv($fh, escape: '\\');
            if (! is_array($header)) {
                fclose($fh);

                continue;
            }
            $colMap = [];
            foreach ($header as $i => $colName) {
                $colMap[strtolower(trim((string) $colName))] = $i;
            }
            if (! isset($colMap['date'], $colMap['open'], $colMap['close'])) {
                fclose($fh);

                continue;
            }

            while (($row = fgetcsv($fh, escape: '\\')) !== false) {
                $d = substr(trim((string) ($row[$colMap['date']] ?? '')), 0, 10);
                $o = $row[$colMap['open']] ?? null;
                $c = $row[$colMap['close']] ?? null;
                if ($d === '' || ! is_numeric($o) || ! is_numeric($c)) {
                    continue;
                }
                $openF = (float) $o;
                $closeF = (float) $c;
                if ($openF > 0 && $closeF > 0) {
                    $bars[$d] = ['open' => $openF, 'close' => $closeF];
                }
            }
            fclose($fh);
        }

        return $bars;
    }

    /**
     * @param  list<float>  $values
     */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return ($n % 2 === 1) ? $values[$mid] : (($values[$mid - 1] + $values[$mid]) / 2.0);
    }

    /**
     * Nilai kritis distribusi t dua sisi untuk selang kepercayaan 95%.
     */
    private static function tCritical95(int $df): float
    {
        $table = [
            1 => 12.706, 2 => 4.303, 3 => 3.182, 4 => 2.776, 5 => 2.571,
            6 => 2.447, 7 => 2.365, 8 => 2.306, 9 => 2.262, 10 => 2.228,
            12 => 2.179, 15 => 2.131, 20 => 2.086, 25 => 2.060, 29 => 2.045,
            30 => 2.042, 40 => 2.021, 60 => 2.000, 120 => 1.980,
        ];
        if (isset($table[$df])) {
            return $table[$df];
        }
        if ($df > 120) {
            return 1.960;
        }
        foreach ($table as $k => $v) {
            if ($df < $k) {
                return $v;
            }
        }

        return 1.960;
    }
}
