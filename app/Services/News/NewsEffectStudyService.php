<?php

namespace App\Services\News;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * SC3: Layanan studi efek berita terhadap harga (event study), mood pasar harian, dan korelasi komoditas.
 *
 * Seluruh aturan mengikuti `docs/research/SC3_PROTOCOL.md` yang telah dikunci sebelum melihat hasil:
 * - HANYA MEMBACA database (tidak pernah menulis ke DB).
 * - Unit kejadian = (saham, hari bursa t_0), artikel ganda/mirip dideduplikasi.
 * - Artikel terbit > 16:00 WIB, jam tidak diketahui (00:00:00 atau Google News 07:00/08:00 UTC),
 *   atau hari libur bursa masuk ke hari bursa berikutnya.
 * - Artikel dengan published_at (WIB) > created_at + 15 menit dibuang (anti-lookahead tanggal rusak).
 * - Return pasca-kejadian dimulai dari OPEN hari bursa pertama SETELAH t_0 (horizon +1, +3, +5),
 *   return berantai close/previous, open=0 diisi dari rasio open/close Yahoo seperti RaporEvaluatorService.
 * - Abnormal return = return saham - median seluruh saham likuid pada jendela yang sama.
 * - Disertai return pra-kejadian (-3H) dan hari kejadian (0H) untuk melihat apakah berita mengekor harga.
 * - Pembanding placebo tanggal acak tanpa berita dari saham yang sama (seed tetap).
 * - Interval keyakinan 95% & nilai-p via cluster bootstrap per tanggal kejadian + koreksi Holm-Bonferroni
 *   + pembagian separuh awal vs separuh akhir + syarat > biaya 0,8%.
 */
class NewsEffectStudyService
{
    public const UTC_PROVIDERS = ['google_news_rss', 'currents', 'gnews', 'newsapi'];

    public const POST_HORIZONS = [1, 3, 5];

    public const ALL_WINDOWS = ['-3', '0', '+1', '+3', '+5'];

    public const LIQUID_MIN_AVG_VALUE_20D = 5_000_000_000.0; // Rp5 miliar

    public const ROUND_TRIP_FEE_PCT = 0.80; // 0,8%

    public const MIN_SAMPLE_SIZE = 30;

    public const MIN_DATE_CLUSTERS = 10;

    public const BOOTSTRAP_ITERATIONS = 1000;

    public const BOOTSTRAP_SEED = 20261208;

    public const PLACEBO_SALT = 'SC3_PLACEBO_V1';

    /**
     * Kelompok komoditas -> daftar saham sektor terkait (sesuai protokol §4).
     *
     * @return array<string, array{group_label: string, tickers: list<string>}>
     */
    public static function commodityStockGroups(): array
    {
        return [
            'GC=F' => [
                'group_label' => 'Emiten Emas & Tambang Logam Mulia',
                'tickers' => ['ANTM', 'MDKA', 'BRMS', 'ARCI', 'PSAB', 'EMAS', 'HRTA'],
            ],
            'BZ=F' => [
                'group_label' => 'Emiten Migas & Distribusi Energi',
                'tickers' => ['MEDC', 'ELSA', 'ENRG', 'AKRA', 'RAJA', 'PGAS'],
            ],
            'CL=F' => [
                'group_label' => 'Emiten Migas & Distribusi Energi',
                'tickers' => ['MEDC', 'ELSA', 'ENRG', 'AKRA', 'RAJA', 'PGAS'],
            ],
            'HG=F' => [
                'group_label' => 'Emiten Tembaga & Mineral Logam',
                'tickers' => ['AMMN', 'MDKA', 'ANTM', 'TINS', 'INCO'],
            ],
        ];
    }

    /**
     * Jalankan seluruh studi SC3 secara read-only dan kembalikan payload terstruktur.
     *
     * @param  array<string, mixed>|null  $commodityData  Isi JSON dari sc3_fetch_commodities.py
     * @return array<string, mixed>
     */
    public function runStudy(?array $commodityData = null): array
    {
        if (! Schema::hasTable('idx_daily_summaries') || ! Schema::hasTable('news_articles') || ! Schema::hasTable('stocks')) {
            return $this->emptyPayload('Tabel database belum lengkap.');
        }

        $tradingDates = $this->loadOfficialTradingDates();
        if (count($tradingDates) < 5) {
            return $this->emptyPayload('Data hari bursa resmi di idx_daily_summaries belum cukup.');
        }

        $dateIndexMap = array_flip($tradingDates);
        $minTradingDate = $tradingDates[0];
        $maxTradingDate = $tradingDates[count($tradingDates) - 1];

        $stocksById = $this->loadStocksMap();
        $marketBars = $this->loadOfficialBarsSince($minTradingDate);

        // 1. Pre-compute return semua saham & median saham likuid per tanggal bursa t_0
        [$stockWindowReturns, $marketMedians, $liquidCounts] = $this->precomputeReturnsAndMarketMedians($tradingDates, $marketBars);

        // 2. Baca, normalisasi zona waktu, saring anti-lookahead, dan deduplikasi artikel
        $rawArticles = $this->loadCandidateArticles($minTradingDate);
        [$dedupStockArticles, $dailyMood, $articleStats] = $this->normalizeDeduplicateAndBuildMood(
            $rawArticles,
            $stocksById,
            $tradingDates,
            $dateIndexMap
        );

        // 3. Agregasi ke unit kejadian (saham, t_0)
        [$events, $eventDatesByTicker, $eventStats] = $this->buildStockDayEvents(
            $dedupStockArticles,
            $stocksById,
            $dateIndexMap,
            $stockWindowReturns,
            $marketMedians
        );

        // 4. Titik belah separuh awal vs separuh akhir berdasarkan tanggal kejadian unik
        $uniqueEventDates = array_values(array_unique(array_map(fn ($e) => $e['event_date'], $events)));
        sort($uniqueEventDates);
        $splitDate = $uniqueEventDates !== []
            ? $uniqueEventDates[(int) floor((count($uniqueEventDates) - 1) / 2)]
            : $minTradingDate;

        // 5. Susun kelompok uji: Semua Saham (Positif & Negatif) + Per Sektor (bila N >= 30)
        $groups = $this->buildAndEvaluateGroups(
            $events,
            $eventDatesByTicker,
            $tradingDates,
            $stockWindowReturns,
            $marketMedians,
            $splitDate
        );

        // 6. Pilih hingga 12 contoh kejadian nyata untuk verifikasi tangan (positif & negatif)
        $sampleEvents = $this->pickHandCheckSamples($events);

        // 7. Korelasi komoditas (hanya bila sumber jelas & mutakhir)
        $commodities = $this->computeCommodityCorrelations($commodityData, $tradingDates, $marketBars);

        return [
            'generated_at' => Carbon::now('Asia/Jakarta')->toIso8601String(),
            'protocol_version' => 'SC3_PROTOCOL_2026-12-08',
            'idx_date_range' => [
                'min' => $minTradingDate,
                'max' => $maxTradingDate,
                'trading_days' => count($tradingDates),
            ],
            'split_date' => $splitDate,
            'fee_threshold_pct' => self::ROUND_TRIP_FEE_PCT,
            'min_sample_size' => self::MIN_SAMPLE_SIZE,
            'article_stats' => $articleStats,
            'event_stats' => $eventStats,
            'liquid_pool_median_count' => $liquidCounts !== [] ? (int) round(self::median($liquidCounts)) : 0,
            'daily_mood' => $dailyMood,
            'overall_groups' => $groups['overall'],
            'sector_groups' => $groups['sectors'],
            'skipped_sectors' => $groups['skipped_sectors'],
            'multiple_testing_count' => $groups['multiple_testing_count'],
            'sample_events' => $sampleEvents,
            'commodities' => $commodities,
        ];
    }

    /**
     * Normalisasi waktu artikel ke WIB + deteksi `time_unknown` sesuai protokol §3.1.
     *
     * @return array{pub_wib: Carbon, time_unknown: bool, is_future_corrupt: bool}
     */
    public static function normalizeArticleTimestamp(
        string $publishedAtRaw,
        ?string $createdAtRaw,
        ?string $provider
    ): array {
        $prov = strtolower(trim((string) $provider));
        $timePart = substr(trim($publishedAtRaw), 11, 8);

        $isUtcProvider = in_array($prov, self::UTC_PROVIDERS, true);
        if ($isUtcProvider) {
            $pubWib = Carbon::createFromFormat('Y-m-d H:i:s', substr(trim($publishedAtRaw), 0, 19), 'UTC')
                ->setTimezone('Asia/Jakarta');
        } else {
            $pubWib = Carbon::createFromFormat('Y-m-d H:i:s', substr(trim($publishedAtRaw), 0, 19), 'Asia/Jakarta');
        }

        // Deteksi jam tidak diketahui: 00:00:00 mentah, atau 07:00:00 / 08:00:00 UTC di google_news_rss
        $timeUnknown = ($timePart === '00:00:00')
            || ($prov === 'google_news_rss' && in_array($timePart, ['07:00:00', '08:00:00'], true));

        $isFutureCorrupt = false;
        if ($createdAtRaw !== null && trim($createdAtRaw) !== '') {
            $createdWib = Carbon::createFromFormat('Y-m-d H:i:s', substr(trim($createdAtRaw), 0, 19), 'Asia/Jakarta');
            if ($pubWib->gt($createdWib->copy()->addMinutes(15))) {
                $isFutureCorrupt = true;
            }
        }

        return [
            'pub_wib' => $pubWib,
            'time_unknown' => $timeUnknown,
            'is_future_corrupt' => $isFutureCorrupt,
        ];
    }

    /**
     * Petakan waktu terbit WIB ke hari bursa kejadian t_0 sesuai protokol §3.3.
     *
     * @param  list<string>  $tradingDates  Terurut naik
     * @param  array<string, int>  $dateIndexMap
     */
    public static function mapToEventTradingDate(
        Carbon $pubWib,
        bool $timeUnknown,
        array $tradingDates,
        array $dateIndexMap
    ): ?string {
        $calDate = $pubWib->toDateString();
        $timeStr = $pubWib->format('H:i:s');

        if (! $timeUnknown && isset($dateIndexMap[$calDate]) && $timeStr <= '16:00:00') {
            return $calDate;
        }

        // Terbit > 16:00:00 WIB, jam tidak diketahui, atau hari libur/akhir pekan -> hari bursa pertama > calDate
        foreach ($tradingDates as $td) {
            if ($td > $calDate) {
                return $td;
            }
        }

        return null;
    }

    /**
     * Ekstrak himpunan token judul bersih untuk deduplikasi artikel mirip.
     *
     * @return list<string>
     */
    public static function titleTokens(string $title): array
    {
        $clean = mb_strtolower(trim($title), 'UTF-8');
        // Buang ekor nama media setelah " - " atau " | " di bagian akhir judul
        $clean = (string) preg_replace('/\s+[-|–—]\s+[^-|–—]{2,45}$/u', '', $clean);
        $clean = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $clean);
        $parts = preg_split('/\s+/u', trim($clean)) ?: [];

        $stop = ['dan' => 1, 'yang' => 1, 'untuk' => 1, 'dari' => 1, 'pada' => 1, 'dengan' => 1, 'dalam' => 1, 'ini' => 1, 'itu' => 1];
        $tokens = [];
        foreach ($parts as $w) {
            if (mb_strlen($w, 'UTF-8') >= 3 && ! isset($stop[$w])) {
                $tokens[$w] = true;
            }
        }

        return array_keys($tokens);
    }

    /**
     * Kemiripan Jaccard dua himpunan token.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    public static function jaccardSimilarity(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $setA = array_flip($a);
        $inter = 0;
        foreach ($b as $w) {
            if (isset($setA[$w])) {
                $inter++;
            }
        }
        $union = count($a) + count($b) - $inter;

        return $union > 0 ? ($inter / $union) : 0.0;
    }

    /**
     * Cluster bootstrap per tanggal kejadian (protokol §3.6).
     *
     * @param  list<array{event_date: string, ar: float}>  $items
     * @return array{mean: float, median: float, ci_low: ?float, ci_high: ?float, se: ?float, p_raw: ?float, clusters: int}
     */
    public static function clusterBootstrapStats(array $items, int $iterations = self::BOOTSTRAP_ITERATIONS, int $seed = self::BOOTSTRAP_SEED): array
    {
        $n = count($items);
        if ($n === 0) {
            return [
                'mean' => 0.0,
                'median' => 0.0,
                'ci_low' => null,
                'ci_high' => null,
                'se' => null,
                'p_raw' => null,
                'clusters' => 0,
            ];
        }

        $allVals = array_map(fn ($x) => (float) $x['ar'], $items);
        $mean = array_sum($allVals) / $n;
        $med = self::median($allVals);

        // Kelompokkan berdasarkan event_date: simpan (sum, count) per klaster tanggal agar O(C) per iterasi bootstrap
        $byDate = [];
        foreach ($items as $it) {
            $d = $it['event_date'];
            if (! isset($byDate[$d])) {
                $byDate[$d] = ['sum' => 0.0, 'cnt' => 0];
            }
            $byDate[$d]['sum'] += (float) $it['ar'];
            $byDate[$d]['cnt']++;
        }

        $clusters = array_values($byDate);
        $cCount = count($clusters);
        if ($cCount < 2) {
            return [
                'mean' => round($mean, 4),
                'median' => round($med, 4),
                'ci_low' => null,
                'ci_high' => null,
                'se' => null,
                'p_raw' => null,
                'clusters' => $cCount,
            ];
        }

        // Mt19937 berbenih tetap, tanpa mengubah state acak global.
        $rng = new Randomizer(new Mt19937($seed));
        $nextRand = fn (): int => $rng->getInt(0, $cCount - 1);

        $bootMeans = [];
        for ($b = 0; $b < $iterations; $b++) {
            $bSum = 0.0;
            $bCnt = 0;
            for ($j = 0; $j < $cCount; $j++) {
                $cl = $clusters[$nextRand()];
                $bSum += $cl['sum'];
                $bCnt += $cl['cnt'];
            }
            if ($bCnt > 0) {
                $bootMeans[] = $bSum / $bCnt;
            }
        }

        sort($bootMeans);
        $bn = count($bootMeans);
        $lowIdx = max(0, min($bn - 1, (int) floor(0.025 * ($bn - 1))));
        $highIdx = max(0, min($bn - 1, (int) ceil(0.975 * ($bn - 1))));

        $bMean = array_sum($bootMeans) / $bn;
        $var = 0.0;
        foreach ($bootMeans as $bm) {
            $var += ($bm - $bMean) ** 2;
        }
        $se = sqrt($var / max(1, $bn - 1));
        $pRaw = null;
        if ($se > 1e-9) {
            $z = abs($mean) / $se;
            $pRaw = min(1.0, max(0.0, 2.0 * (1.0 - self::normalCdf($z))));
        }

        return [
            'mean' => round($mean, 4),
            'median' => round($med, 4),
            'ci_low' => round($bootMeans[$lowIdx], 4),
            'ci_high' => round($bootMeans[$highIdx], 4),
            'se' => round($se, 4),
            'p_raw' => $pRaw !== null ? round($pRaw, 6) : null,
            'clusters' => $cCount,
        ];
    }

    /**
     * Koreksi uji berganda Holm-Bonferroni untuk daftar nilai-p mentah.
     *
     * @param  array<string, ?float>  $rawPValues  key => p_raw
     * @return array<string, ?float> key => p_holm
     */
    public static function holmBonferroni(array $rawPValues): array
    {
        $valid = [];
        $out = [];
        foreach ($rawPValues as $k => $p) {
            if ($p === null) {
                $out[$k] = null;
            } else {
                $valid[$k] = $p;
            }
        }

        asort($valid); // urut naik berdasarkan p_raw
        $m = count($valid);
        $rank = 0;
        $runningMax = 0.0;

        foreach ($valid as $k => $p) {
            $adj = min(1.0, $p * ($m - $rank));
            $runningMax = max($runningMax, $adj);
            $out[$k] = round($runningMax, 6);
            $rank++;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function loadOfficialTradingDates(): array
    {
        return DB::table('idx_daily_summaries')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '<>', 'yahoo_live_sync'))
            ->selectRaw('DATE(trade_date) as d')
            ->distinct()
            ->orderBy('d')
            ->pluck('d')
            ->map(fn ($d) => substr((string) $d, 0, 10))
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id: int, code: string, name: string, sector: string}>
     */
    private function loadStocksMap(): array
    {
        $cols = array_flip(Schema::getColumnListing('stocks'));
        $hasScreenerSector = isset($cols['screener_sector']);

        $select = ['id', 'code', 'company_name', 'sector'];
        if ($hasScreenerSector) {
            $select[] = 'screener_sector';
        }

        $out = [];
        foreach (DB::table('stocks')->get($select) as $s) {
            $sec = $hasScreenerSector && ! empty($s->screener_sector)
                ? (string) $s->screener_sector
                : (! empty($s->sector) ? (string) $s->sector : 'Lainnya');
            $out[(int) $s->id] = [
                'id' => (int) $s->id,
                'code' => strtoupper(trim((string) $s->code)),
                'name' => (string) $s->company_name,
                'sector' => $sec,
            ];
        }

        return $out;
    }

    /**
     * Baca bar EOD resmi IDX + tambal open=0 dari rasio open/close Yahoo seperti RaporEvaluatorService.
     *
     * @return array<string, array<string, array{open: float, close: float, previous: float, value: float, volume: int, open_filled: bool}>>
     */
    private function loadOfficialBarsSince(string $minDate): array
    {
        $rows = DB::table('idx_daily_summaries')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '<>', 'yahoo_live_sync'))
            ->whereRaw('DATE(trade_date) >= ?', [$minDate])
            ->orderBy('trade_date')
            ->get(['stock_code', 'trade_date', 'previous', 'open', 'close', 'value', 'volume']);

        $bars = [];
        foreach ($rows as $r) {
            $code = strtoupper(trim((string) $r->stock_code));
            $date = substr((string) $r->trade_date, 0, 10);
            $bars[$code][$date] = [
                'open' => (float) ($r->open ?? 0),
                'close' => (float) ($r->close ?? 0),
                'previous' => (float) ($r->previous ?? 0),
                'value' => (float) ($r->value ?? 0),
                'volume' => (int) ($r->volume ?? 0),
                'open_filled' => false,
            ];
        }

        if (Schema::hasTable('stock_prices') && Schema::hasTable('stocks')) {
            $yRows = DB::table('stock_prices as p')
                ->join('stocks as s', 's.id', '=', 'p.stock_id')
                ->where('p.price_date', '>=', $minDate)
                ->where('p.open', '>', 0)
                ->where('p.close', '>', 0)
                ->where(fn ($q) => $q->whereNull('p.source')->orWhereNotIn('p.source', ['seed', 'command']))
                ->get(['s.code', 'p.price_date', 'p.open', 'p.close']);

            foreach ($yRows as $yr) {
                $code = strtoupper(trim((string) $yr->code));
                $date = substr((string) $yr->price_date, 0, 10);
                $bar = $bars[$code][$date] ?? null;
                if ($bar === null || $bar['open'] > 0 || $bar['volume'] <= 0 || $bar['close'] <= 0) {
                    continue;
                }
                $bars[$code][$date]['open'] = $bar['close'] * ((float) $yr->open / (float) $yr->close);
                $bars[$code][$date]['open_filled'] = true;
            }
        }

        return $bars;
    }

    /**
     * Hitung return semua jendela (-3, 0, +1, +3, +5) untuk setiap saham & tanggal bursa t_0,
     * sekaligus median return seluruh saham likuid (avg value 20H <= t_0 >= Rp5 M) pada t_0 yang sama.
     *
     * @param  list<string>  $tradingDates
     * @param  array<string, array<string, array<string, mixed>>>  $marketBars
     * @return array{
     *     0: array<string, array<string, array<string, mixed>>>,
     *     1: array<string, array<string, ?float>>,
     *     2: list<int>
     * }
     */
    private function precomputeReturnsAndMarketMedians(array $tradingDates, array $marketBars): array
    {
        $nDates = count($tradingDates);
        $stockReturns = [];

        foreach ($marketBars as $code => $byDate) {
            // Simpan rasio harian close/previous dan value untuk akses cepat per indeks
            $dailyFactor = [];
            $dailyValue = [];
            for ($i = 0; $i < $nDates; $i++) {
                $d = $tradingDates[$i];
                $b = $byDate[$d] ?? null;
                $dailyValue[$i] = $b ? (float) $b['value'] : 0.0;
                $dailyFactor[$i] = ($b && $b['close'] > 0 && $b['previous'] > 0)
                    ? ((float) $b['close'] / (float) $b['previous'])
                    : null;
            }

            for ($idx = 0; $idx < $nDates; $idx++) {
                $t0 = $tradingDates[$idx];
                $b0 = $byDate[$t0] ?? null;
                if ($b0 === null) {
                    continue;
                }

                // Rata-rata nilai transaksi 20 hari bursa <= t0 (tanpa lookahead)
                $wStart = max(0, $idx - 19);
                $sumVal = 0.0;
                for ($m = $wStart; $m <= $idx; $m++) {
                    $sumVal += $dailyValue[$m];
                }
                $avgVal20 = $sumVal / ($idx - $wStart + 1);

                // Jendela 0 (hari kejadian t0)
                $ret0 = $dailyFactor[$idx] !== null ? (($dailyFactor[$idx] - 1.0) * 100.0) : null;

                // Jendela -3 (3 hari bursa sebelum t0: idx-3, idx-2, idx-1)
                $retPre3 = null;
                if ($idx >= 3 && $dailyFactor[$idx - 3] !== null && $dailyFactor[$idx - 2] !== null && $dailyFactor[$idx - 1] !== null) {
                    $retPre3 = (($dailyFactor[$idx - 3] * $dailyFactor[$idx - 2] * $dailyFactor[$idx - 1]) - 1.0) * 100.0;
                }

                // Jendela pasca-kejadian (+1, +3, +5): masuk di OPEN hari idx+1
                $post = ['+1' => null, '+3' => null, '+5' => null];
                $unfilled = false;
                $openFilled = false;
                $entryDate = $tradingDates[$idx + 1] ?? null;
                $entryOpen = null;
                $chainSteps = [];

                if ($entryDate !== null) {
                    $b1 = $byDate[$entryDate] ?? null;
                    if ($b1 !== null) {
                        if ($b1['open'] <= 0 || $b1['volume'] <= 0) {
                            $unfilled = true;
                        } elseif ($b1['close'] > 0) {
                            $entryOpen = (float) $b1['open'];
                            $openFilled = (bool) $b1['open_filled'];
                            $running = (float) $b1['close'] / $entryOpen;
                            $chainSteps[1] = sprintf('%s:%g/%g', $entryDate, $b1['close'], round($entryOpen, 2));
                            $post['+1'] = ($running - 1.0) * 100.0;

                            $ok = true;
                            for ($step = 2; $step <= 5; $step++) {
                                $k = $idx + $step;
                                if ($k >= $nDates || $dailyFactor[$k] === null) {
                                    $ok = false;
                                    break;
                                }
                                $dk = $tradingDates[$k];
                                $bk = $byDate[$dk];
                                $running *= $dailyFactor[$k];
                                $chainSteps[$step] = sprintf('%s:%g/%g', $dk, $bk['close'], $bk['previous']);
                                if ($step === 3) {
                                    $post['+3'] = ($running - 1.0) * 100.0;
                                } elseif ($step === 5) {
                                    $post['+5'] = ($running - 1.0) * 100.0;
                                }
                            }
                            unset($ok);
                        }
                    }
                }

                $stockReturns[$code][$t0] = [
                    'avg_val_20d' => $avgVal20,
                    'is_liquid' => $avgVal20 >= self::LIQUID_MIN_AVG_VALUE_20D,
                    'entry_date' => $entryDate,
                    'entry_open' => $entryOpen,
                    'open_filled' => $openFilled,
                    'unfilled' => $unfilled,
                    '-3' => $retPre3,
                    '0' => $ret0,
                    '+1' => $post['+1'],
                    '+3' => $post['+3'],
                    '+5' => $post['+5'],
                    'chain_steps' => $chainSteps,
                ];
            }
        }

        // Hitung median saham likuid per t_0 untuk tiap jendela
        $marketMedians = [];
        $liquidCounts = [];
        foreach ($tradingDates as $t0) {
            $buckets = ['-3' => [], '0' => [], '+1' => [], '+3' => [], '+5' => []];
            $liqCnt = 0;
            foreach ($stockReturns as $code => $byT0) {
                $sr = $byT0[$t0] ?? null;
                if ($sr === null || ! $sr['is_liquid']) {
                    continue;
                }
                $liqCnt++;
                foreach (self::ALL_WINDOWS as $w) {
                    if ($sr[$w] !== null) {
                        $buckets[$w][] = (float) $sr[$w];
                    }
                }
            }
            if ($liqCnt > 0) {
                $liquidCounts[] = $liqCnt;
            }
            foreach (self::ALL_WINDOWS as $w) {
                $marketMedians[$t0][$w] = $buckets[$w] !== [] ? self::median($buckets[$w]) : null;
            }
        }

        return [$stockReturns, $marketMedians, $liquidCounts];
    }

    /**
     * Ambil artikel sejak 4 hari sebelum tanggal bursa pertama (agar berita akhir pekan sebelum 29 Mei ikut).
     *
     * @return list<object>
     */
    private function loadCandidateArticles(string $minTradingDate): array
    {
        $from = Carbon::parse($minTradingDate, 'Asia/Jakarta')->subDays(5)->toDateString();

        return DB::table('news_articles')
            ->whereNotNull('published_at')
            ->whereIn('sentiment_label', ['positive', 'neutral', 'negative'])
            ->where('published_at', '>=', $from.' 00:00:00')
            ->orderBy('published_at')
            ->orderBy('id')
            ->get([
                'id',
                'stock_id',
                'title',
                'source_url',
                'source_provider',
                'published_at',
                'created_at',
                'sentiment_label',
                'sentiment_score',
            ])
            ->all();
    }

    /**
     * Normalisasi waktu, buang tanggal rusak, deduplikasi judul mirip, dan hitung mood pasar harian.
     *
     * @param  list<object>  $rawArticles
     * @param  array<int, array{id: int, code: string, name: string, sector: string}>  $stocksById
     * @param  list<string>  $tradingDates
     * @param  array<string, int>  $dateIndexMap
     * @return array{
     *     0: list<array<string, mixed>>,
     *     1: list<array<string, mixed>>,
     *     2: array<string, int>
     * }
     */
    private function normalizeDeduplicateAndBuildMood(
        array $rawArticles,
        array $stocksById,
        array $tradingDates,
        array $dateIndexMap
    ): array {
        $minTradingDate = $tradingDates[0];

        $stats = [
            'raw_candidates' => count($rawArticles),
            'corrupt_future_dropped' => 0,
            'duplicates_dropped' => 0,
            'time_unknown_shifted' => 0,
            'after_hours_or_holiday_shifted' => 0,
            'kept_stock_articles' => 0,
            'kept_all_mood_articles' => 0,
        ];

        $normalized = [];
        foreach ($rawArticles as $r) {
            $ts = self::normalizeArticleTimestamp(
                (string) $r->published_at,
                $r->created_at !== null ? (string) $r->created_at : null,
                $r->source_provider !== null ? (string) $r->source_provider : null
            );

            if ($ts['is_future_corrupt']) {
                $stats['corrupt_future_dropped']++;

                continue;
            }

            $pubWib = $ts['pub_wib'];
            $calDate = $pubWib->toDateString();
            if ($calDate < $minTradingDate) {
                continue;
            }

            $normalized[] = [
                'id' => (int) $r->id,
                'stock_id' => $r->stock_id !== null ? (int) $r->stock_id : null,
                'title' => trim((string) $r->title),
                'tokens' => self::titleTokens((string) $r->title),
                'source_url' => $r->source_url !== null ? trim((string) $r->source_url) : '',
                'source_provider' => (string) ($r->source_provider ?? ''),
                'published_raw' => (string) $r->published_at,
                'pub_wib' => $pubWib,
                'cal_date' => $calDate,
                'time_unknown' => $ts['time_unknown'],
                'sentiment_label' => (string) $r->sentiment_label,
                'sentiment_score' => $r->sentiment_score !== null ? (float) $r->sentiment_score : 0.0,
            ];
        }

        // Urutkan berdasarkan pub_wib naik agar artikel paling awal yang dipertahankan saat deduplikasi
        usort($normalized, fn ($a, $b) => [$a['pub_wib']->getTimestamp(), $a['id']] <=> [$b['pub_wib']->getTimestamp(), $b['id']]);

        // Deduplikasi per (scope_key, cal_date): scope_key = stock_id atau 'MACRO'
        $keptByBucket = [];
        $dedupAll = [];

        foreach ($normalized as $art) {
            $scope = $art['stock_id'] !== null ? 'S:'.$art['stock_id'] : 'MACRO';
            $bucketKey = $scope.'|'.$art['cal_date'];
            $existingList = $keptByBucket[$bucketKey] ?? [];

            $isDup = false;
            foreach ($existingList as $prev) {
                if ($art['source_url'] !== '' && $art['source_url'] === $prev['source_url']) {
                    $isDup = true;
                    break;
                }
                if ($art['tokens'] !== [] && $art['tokens'] === $prev['tokens']) {
                    $isDup = true;
                    break;
                }
                if (self::jaccardSimilarity($art['tokens'], $prev['tokens']) >= 0.65) {
                    $isDup = true;
                    break;
                }
            }

            if ($isDup) {
                $stats['duplicates_dropped']++;

                continue;
            }

            $keptByBucket[$bucketKey][] = $art;
            $dedupAll[] = $art;
        }

        $stats['kept_all_mood_articles'] = count($dedupAll);

        // Bangun mood pasar harian per tanggal kalender WIB + petakan artikel bersaham ke t_0
        $moodByDate = [];
        $dedupStockArticles = [];

        foreach ($dedupAll as $art) {
            $d = $art['cal_date'];
            if (! isset($moodByDate[$d])) {
                $moodByDate[$d] = ['date' => $d, 'total' => 0, 'positive' => 0, 'neutral' => 0, 'negative' => 0];
            }
            $moodByDate[$d]['total']++;
            $moodByDate[$d][$art['sentiment_label']]++;

            if ($art['stock_id'] === null || ! isset($stocksById[$art['stock_id']])) {
                continue;
            }

            $eventDate = self::mapToEventTradingDate($art['pub_wib'], $art['time_unknown'], $tradingDates, $dateIndexMap);
            if ($eventDate === null || $eventDate < $minTradingDate) {
                continue;
            }

            if ($art['time_unknown']) {
                $stats['time_unknown_shifted']++;
            } elseif ($eventDate > $art['cal_date']) {
                $stats['after_hours_or_holiday_shifted']++;
            }

            $art['event_date'] = $eventDate;
            $dedupStockArticles[] = $art;
        }

        $stats['kept_stock_articles'] = count($dedupStockArticles);

        ksort($moodByDate);
        $dailyMood = [];
        foreach ($moodByDate as $d => $m) {
            $tot = max(1, $m['total']);
            $dailyMood[] = [
                'date' => $d,
                'is_trading_day' => isset($dateIndexMap[$d]),
                'total' => $m['total'],
                'positive' => $m['positive'],
                'neutral' => $m['neutral'],
                'negative' => $m['negative'],
                'positive_pct' => round(($m['positive'] / $tot) * 100, 1),
                'neutral_pct' => round(($m['neutral'] / $tot) * 100, 1),
                'negative_pct' => round(($m['negative'] / $tot) * 100, 1),
                'net_balance_pct' => round((($m['positive'] - $m['negative']) / $tot) * 100, 1),
            ];
        }

        return [$dedupStockArticles, $dailyMood, $stats];
    }

    /**
     * Agregasi artikel saham ke unit kejadian (saham, hari bursa t_0).
     *
     * @param  list<array<string, mixed>>  $articles
     * @param  array<int, array{id: int, code: string, name: string, sector: string}>  $stocksById
     * @param  array<string, int>  $dateIndexMap
     * @param  array<string, array<string, array<string, mixed>>>  $stockWindowReturns
     * @param  array<string, array<string, ?float>>  $marketMedians
     * @return array{
     *     0: list<array<string, mixed>>,
     *     1: array<string, array<string, true>>,
     *     2: array<string, int>
     * }
     */
    private function buildStockDayEvents(
        array $articles,
        array $stocksById,
        array $dateIndexMap,
        array $stockWindowReturns,
        array $marketMedians
    ): array {
        $grouped = [];
        $eventDatesByTicker = [];

        foreach ($articles as $a) {
            $stock = $stocksById[$a['stock_id']];
            $code = $stock['code'];
            $t0 = $a['event_date'];
            if (! isset($dateIndexMap[$t0])) {
                continue;
            }

            $eventDatesByTicker[$code][$t0] = true;
            $key = "{$code}|{$t0}";
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'ticker' => $code,
                    'company_name' => $stock['name'],
                    'sector' => $stock['sector'],
                    'event_date' => $t0,
                    'pos_count' => 0,
                    'neg_count' => 0,
                    'neu_count' => 0,
                    'articles_count' => 0,
                    'lead_title' => $a['title'],
                    'lead_pub_wib' => $a['pub_wib']->format('Y-m-d H:i:s'),
                    'lead_provider' => $a['source_provider'],
                    'lead_time_unknown' => $a['time_unknown'],
                ];
            }
            $grouped[$key]['articles_count']++;
            if ($a['sentiment_label'] === 'positive') {
                $grouped[$key]['pos_count']++;
            } elseif ($a['sentiment_label'] === 'negative') {
                $grouped[$key]['neg_count']++;
            } else {
                $grouped[$key]['neu_count']++;
            }
        }

        $stats = [
            'total_stock_day_events' => count($grouped),
            'positive_events' => 0,
            'negative_events' => 0,
            'neutral_or_tied_events' => 0,
            'unfilled_entry_events' => 0,
        ];

        $events = [];
        foreach ($grouped as $ev) {
            if ($ev['pos_count'] > $ev['neg_count']) {
                $polarity = 'positive';
                $stats['positive_events']++;
            } elseif ($ev['neg_count'] > $ev['pos_count']) {
                $polarity = 'negative';
                $stats['negative_events']++;
            } else {
                $polarity = 'neutral';
                $stats['neutral_or_tied_events']++;
            }

            $sr = $stockWindowReturns[$ev['ticker']][$ev['event_date']] ?? null;
            $med = $marketMedians[$ev['event_date']] ?? [];
            if ($sr !== null && $sr['unfilled']) {
                $stats['unfilled_entry_events']++;
            }

            $rawRet = [];
            $abnRet = [];
            foreach (self::ALL_WINDOWS as $w) {
                $rVal = $sr[$w] ?? null;
                $mVal = $med[$w] ?? null;
                $rawRet[$w] = $rVal !== null ? round((float) $rVal, 4) : null;
                $abnRet[$w] = ($rVal !== null && $mVal !== null) ? round((float) $rVal - (float) $mVal, 4) : null;
            }

            $events[] = [
                ...$ev,
                'polarity' => $polarity,
                'entry_date' => $sr['entry_date'] ?? null,
                'entry_open' => isset($sr['entry_open']) ? round((float) $sr['entry_open'], 2) : null,
                'open_filled' => $sr['open_filled'] ?? false,
                'unfilled' => $sr['unfilled'] ?? false,
                'raw_returns' => $rawRet,
                'market_medians' => array_map(fn ($v) => $v !== null ? round((float) $v, 4) : null, $med),
                'abnormal_returns' => $abnRet,
                'chain_steps' => $sr['chain_steps'] ?? [],
            ];
        }

        usort($events, fn ($a, $b) => [$a['event_date'], $a['ticker']] <=> [$b['event_date'], $b['ticker']]);

        return [$events, $eventDatesByTicker, $stats];
    }

    /**
     * Evaluasi semua kelompok uji, jalankan placebo tanggal acak saham yang sama,
     * terapkan koreksi uji berganda Holm-Bonferroni, dan tentukan vonis jujur.
     *
     * @param  list<array<string, mixed>>  $events
     * @param  array<string, array<string, true>>  $eventDatesByTicker
     * @param  list<string>  $tradingDates
     * @param  array<string, array<string, array<string, mixed>>>  $stockWindowReturns
     * @param  array<string, array<string, ?float>>  $marketMedians
     * @return array{
     *     overall: list<array<string, mixed>>,
     *     sectors: list<array<string, mixed>>,
     *     skipped_sectors: list<array{sector: string, polarity: string, count: int}>,
     *     multiple_testing_count: int
     * }
     */
    private function buildAndEvaluateGroups(
        array $events,
        array $eventDatesByTicker,
        array $tradingDates,
        array $stockWindowReturns,
        array $marketMedians,
        string $splitDate
    ): array {
        // Pre-build daftar tanggal tanpa berita per ticker untuk penarikan placebo cepat
        $nonNewsDatesByTicker = [];
        foreach ($stockWindowReturns as $ticker => $byDate) {
            $newsSet = $eventDatesByTicker[$ticker] ?? [];
            $cleanDates = [];
            foreach ($tradingDates as $td) {
                if (! isset($newsSet[$td]) && isset($byDate[$td])) {
                    $cleanDates[] = $td;
                }
            }
            $nonNewsDatesByTicker[$ticker] = $cleanDates;
        }

        $posEvents = array_values(array_filter($events, fn ($e) => $e['polarity'] === 'positive'));
        $negEvents = array_values(array_filter($events, fn ($e) => $e['polarity'] === 'negative'));

        $groupDefs = [
            ['key' => 'all_positive', 'scope' => 'overall', 'label' => 'Semua Saham — Berita Positif', 'sector' => null, 'polarity' => 'positive', 'events' => $posEvents],
            ['key' => 'all_negative', 'scope' => 'overall', 'label' => 'Semua Saham — Berita Negatif', 'sector' => null, 'polarity' => 'negative', 'events' => $negEvents],
        ];

        $bySectorPol = [];
        foreach (array_merge($posEvents, $negEvents) as $ev) {
            $bySectorPol[$ev['sector']][$ev['polarity']][] = $ev;
        }
        ksort($bySectorPol);

        $skippedSectors = [];
        foreach ($bySectorPol as $sector => $polMap) {
            foreach (['positive', 'negative'] as $pol) {
                $list = $polMap[$pol] ?? [];
                // Hitung berapa yang punya hasil selesai pada +1H
                $completed1H = count(array_filter($list, fn ($e) => $e['abnormal_returns']['+1'] !== null));
                if ($completed1H < self::MIN_SAMPLE_SIZE) {
                    if ($completed1H > 0) {
                        $skippedSectors[] = [
                            'sector' => $sector,
                            'polarity' => $pol,
                            'count' => $completed1H,
                        ];
                    }

                    continue;
                }

                $polLabel = $pol === 'positive' ? 'Berita Positif' : 'Berita Negatif';
                $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $sector)).'_'.$pol;
                $groupDefs[] = [
                    'key' => 'sec_'.$slug,
                    'scope' => 'sector',
                    'label' => "{$sector} — {$polLabel}",
                    'sector' => $sector,
                    'polarity' => $pol,
                    'events' => $list,
                ];
            }
        }

        $evaluatedGroups = [];
        $rawPMap = [];

        foreach ($groupDefs as $g) {
            $windowsOut = [];
            foreach (self::ALL_WINDOWS as $w) {
                $items = [];
                $firstHalf = [];
                $secondHalf = [];
                $placeboVals = [];

                foreach ($g['events'] as $idxEv => $ev) {
                    $ar = $ev['abnormal_returns'][$w] ?? null;
                    if ($ar === null) {
                        continue;
                    }
                    $items[] = ['event_date' => $ev['event_date'], 'ar' => (float) $ar];
                    if ($ev['event_date'] <= $splitDate) {
                        $firstHalf[] = (float) $ar;
                    } else {
                        $secondHalf[] = (float) $ar;
                    }

                    // Tarik 1 tanggal placebo tanpa berita dari saham yang sama
                    if (in_array($w, ['+1', '+3', '+5'], true)) {
                        $pAr = $this->drawPlaceboAbnormalReturn(
                            $g['key'],
                            $ev['ticker'],
                            $ev['event_date'],
                            $idxEv,
                            $w,
                            $nonNewsDatesByTicker[$ev['ticker']] ?? [],
                            $stockWindowReturns,
                            $marketMedians
                        );
                        if ($pAr !== null) {
                            $placeboVals[] = $pAr;
                        }
                    }
                }

                $boot = self::clusterBootstrapStats($items);
                $firstMean = $firstHalf !== [] ? round(array_sum($firstHalf) / count($firstHalf), 4) : null;
                $secondMean = $secondHalf !== [] ? round(array_sum($secondHalf) / count($secondHalf), 4) : null;
                $placeboMean = $placeboVals !== [] ? round(array_sum($placeboVals) / count($placeboVals), 4) : null;

                $sameDirectionHalves = ($firstMean !== null && $secondMean !== null && count($items) > 0)
                    && (($firstMean > 0 && $secondMean > 0 && $boot['mean'] > 0) || ($firstMean < 0 && $secondMean < 0 && $boot['mean'] < 0));

                $windowsOut[$w] = [
                    'window' => $w,
                    'n' => count($items),
                    'date_clusters' => $boot['clusters'],
                    'mean_ar_pct' => count($items) > 0 ? $boot['mean'] : null,
                    'median_ar_pct' => count($items) > 0 ? $boot['median'] : null,
                    'ci95_low_pct' => $boot['ci_low'],
                    'ci95_high_pct' => $boot['ci_high'],
                    'se_cluster' => $boot['se'],
                    'p_raw' => $boot['p_raw'],
                    'p_holm' => null,
                    'first_half_n' => count($firstHalf),
                    'first_half_mean_ar_pct' => $firstMean,
                    'second_half_n' => count($secondHalf),
                    'second_half_mean_ar_pct' => $secondMean,
                    'same_direction_halves' => $sameDirectionHalves,
                    'placebo_n' => count($placeboVals),
                    'placebo_mean_ar_pct' => $placeboMean,
                    'diff_vs_placebo_pct' => ($placeboMean !== null && count($items) > 0)
                        ? round($boot['mean'] - $placeboMean, 4)
                        : null,
                    'verdict' => null,
                ];

                if (in_array($w, ['+1', '+3', '+5'], true)) {
                    $rawPMap[$g['key'].'|'.$w] = $boot['p_raw'];
                }
            }

            $evaluatedGroups[$g['key']] = [
                'key' => $g['key'],
                'scope' => $g['scope'],
                'label' => $g['label'],
                'sector' => $g['sector'],
                'polarity' => $g['polarity'],
                'total_events' => count($g['events']),
                'unfilled_events' => count(array_filter($g['events'], fn ($e) => $e['unfilled'])),
                'windows' => $windowsOut,
            ];
        }

        // Terapkan koreksi uji berganda Holm-Bonferroni serentak ke seluruh uji pasca-kejadian (+1, +3, +5)
        $holmMap = self::holmBonferroni($rawPMap);

        foreach ($evaluatedGroups as $gKey => &$gData) {
            foreach (['+1', '+3', '+5'] as $w) {
                $pHolm = $holmMap[$gKey.'|'.$w] ?? null;
                $gData['windows'][$w]['p_holm'] = $pHolm;
                $wInfo = $gData['windows'][$w];

                if ($wInfo['n'] < self::MIN_SAMPLE_SIZE || $wInfo['date_clusters'] < self::MIN_DATE_CLUSTERS) {
                    $gData['windows'][$w]['verdict'] = 'sampel belum cukup';

                    continue;
                }

                $passHolm = $pHolm !== null && $pHolm < 0.05;
                $passHalves = (bool) $wInfo['same_direction_halves'];
                $passFee = $wInfo['mean_ar_pct'] !== null && abs((float) $wInfo['mean_ar_pct']) > self::ROUND_TRIP_FEE_PCT;

                if ($passHolm && $passHalves && $passFee) {
                    $gData['windows'][$w]['verdict'] = 'terbukti (> biaya 0,8%)';
                } elseif ($passHolm && $passHalves && ! $passFee) {
                    $gData['windows'][$w]['verdict'] = 'tidak terbukti (<= biaya 0,8%)';
                } else {
                    $gData['windows'][$w]['verdict'] = 'tidak terbukti';
                }
            }
        }
        unset($gData);

        $overall = [];
        $sectors = [];
        foreach ($evaluatedGroups as $g) {
            if ($g['scope'] === 'overall') {
                $overall[] = $g;
            } else {
                $sectors[] = $g;
            }
        }

        return [
            'overall' => $overall,
            'sectors' => $sectors,
            'skipped_sectors' => $skippedSectors,
            'multiple_testing_count' => count($rawPMap),
        ];
    }

    /**
     * Tarik 1 abnormal return placebo deterministik dari tanggal tanpa berita pada saham yang sama.
     *
     * @param  list<string>  $candidateDates
     * @param  array<string, array<string, array<string, mixed>>>  $stockWindowReturns
     * @param  array<string, array<string, ?float>>  $marketMedians
     */
    private function drawPlaceboAbnormalReturn(
        string $groupKey,
        string $ticker,
        string $eventDate,
        int $seq,
        string $window,
        array $candidateDates,
        array $stockWindowReturns,
        array $marketMedians
    ): ?float {
        $valid = [];
        foreach ($candidateDates as $cd) {
            $r = $stockWindowReturns[$ticker][$cd][$window] ?? null;
            $m = $marketMedians[$cd][$window] ?? null;
            if ($r !== null && $m !== null) {
                $valid[] = (float) $r - (float) $m;
            }
        }

        if ($valid === []) {
            return null;
        }

        $hashHex = substr(hash('sha256', self::PLACEBO_SALT."|{$groupKey}|{$ticker}|{$eventDate}|{$window}|{$seq}"), 0, 8);
        $pickIdx = ((int) hexdec($hashHex)) % count($valid);

        return $valid[$pickIdx];
    }

    /**
     * Pilih hingga 12 kejadian contoh lengkap (dengan rantai harga harian) untuk cek tangan.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function pickHandCheckSamples(array $events): array
    {
        $complete = array_values(array_filter(
            $events,
            fn ($e) => in_array($e['polarity'], ['positive', 'negative'], true)
                && $e['abnormal_returns']['+5'] !== null
                && $e['abnormal_returns']['-3'] !== null
        ));

        $pos = array_values(array_filter($complete, fn ($e) => $e['polarity'] === 'positive'));
        $neg = array_values(array_filter($complete, fn ($e) => $e['polarity'] === 'negative'));

        $picked = array_merge(array_slice($pos, -6), array_slice($neg, -6));
        usort($picked, fn ($a, $b) => [$b['event_date'], $a['ticker']] <=> [$a['event_date'], $b['ticker']]);

        return array_slice($picked, 0, 12);
    }

    /**
     * Hitung korelasi Pearson return harian hari yang sama (t) dan lag 1 hari komoditas (t-1 -> t).
     *
     * @param  array<string, mixed>|null  $commodityData
     * @param  list<string>  $tradingDates
     * @param  array<string, array<string, array<string, mixed>>>  $marketBars
     * @return array{
     *     available: bool,
     *     fetched_at: ?string,
     *     pairs: list<array<string, mixed>>,
     *     unavailable: list<array<string, string>>
     * }
     */
    public function computeCommodityCorrelations(?array $commodityData, array $tradingDates, array $marketBars): array
    {
        if (! is_array($commodityData) || empty($commodityData['series']) || ! is_array($commodityData['series'])) {
            return [
                'available' => false,
                'fetched_at' => null,
                'pairs' => [],
                'unavailable' => is_array($commodityData['unavailable'] ?? null) ? $commodityData['unavailable'] : [],
            ];
        }

        // Hitung return harian tiap saham pada hari bursa IDX: close / previous - 1
        $stockDailyRet = [];
        foreach ($marketBars as $code => $byDate) {
            foreach ($tradingDates as $td) {
                $b = $byDate[$td] ?? null;
                if ($b && $b['close'] > 0 && $b['previous'] > 0) {
                    $stockDailyRet[$code][$td] = ((float) $b['close'] / (float) $b['previous']) - 1.0;
                }
            }
        }

        $groups = self::commodityStockGroups();
        $pairs = [];

        foreach ($groups as $sym => $gMeta) {
            $cSeries = $commodityData['series'][$sym] ?? null;
            if (! is_array($cSeries) || empty($cSeries['closes']) || ! is_array($cSeries['closes'])) {
                continue;
            }

            $closes = $cSeries['closes'];
            ksort($closes);
            $cDates = array_keys($closes);
            $commRetByDate = [];
            for ($i = 1; $i < count($cDates); $i++) {
                $prevC = (float) $closes[$cDates[$i - 1]];
                $currC = (float) $closes[$cDates[$i]];
                if ($prevC > 0 && $currC > 0) {
                    $commRetByDate[$cDates[$i]] = ($currC / $prevC) - 1.0;
                }
            }

            $commDatesWithRet = array_keys($commRetByDate);
            sort($commDatesWithRet);

            // Return harian keranjang sama-rata emiten terkait pada hari bursa IDX
            $activeTickers = [];
            foreach ($gMeta['tickers'] as $tk) {
                if (! empty($stockDailyRet[$tk])) {
                    $activeTickers[] = $tk;
                }
            }
            if ($activeTickers === []) {
                continue;
            }

            $sameX = [];
            $sameY = [];
            $lagX = [];
            $lagY = [];

            foreach ($tradingDates as $td) {
                $vals = [];
                foreach ($activeTickers as $tk) {
                    if (isset($stockDailyRet[$tk][$td])) {
                        $vals[] = $stockDailyRet[$tk][$td];
                    }
                }
                if ($vals === []) {
                    continue;
                }
                $basketRet = array_sum($vals) / count($vals);

                // Hari yang sama (t)
                if (isset($commRetByDate[$td])) {
                    $sameX[] = $commRetByDate[$td];
                    $sameY[] = $basketRet;
                }

                // Lag 1 hari: hari komoditas terakhir yang < td
                $prevCommDate = null;
                foreach ($commDatesWithRet as $cd) {
                    if ($cd < $td) {
                        $prevCommDate = $cd;
                    } else {
                        break;
                    }
                }
                if ($prevCommDate !== null) {
                    $lagX[] = $commRetByDate[$prevCommDate];
                    $lagY[] = $basketRet;
                }
            }

            if (count($sameX) < self::MIN_SAMPLE_SIZE && count($lagX) < self::MIN_SAMPLE_SIZE) {
                continue;
            }

            $pairs[] = [
                'symbol' => $sym,
                'commodity_name' => (string) ($cSeries['name'] ?? $sym),
                'unit' => (string) ($cSeries['unit'] ?? ''),
                'source' => (string) ($cSeries['source'] ?? "Yahoo Finance ({$sym})"),
                'max_date' => (string) ($cSeries['max_date'] ?? ''),
                'stock_group_label' => $gMeta['group_label'],
                'tickers' => $activeTickers,
                'same_day_n' => count($sameX),
                'same_day_r' => count($sameX) >= self::MIN_SAMPLE_SIZE ? self::pearson($sameX, $sameY) : null,
                'lag1_n' => count($lagX),
                'lag1_r' => count($lagX) >= self::MIN_SAMPLE_SIZE ? self::pearson($lagX, $lagY) : null,
            ];
        }

        return [
            'available' => $pairs !== [],
            'fetched_at' => isset($commodityData['fetched_at']) ? (string) $commodityData['fetched_at'] : null,
            'pairs' => $pairs,
            'unavailable' => is_array($commodityData['unavailable'] ?? null) ? $commodityData['unavailable'] : [],
        ];
    }

    /**
     * @param  list<float>  $x
     * @param  list<float>  $y
     */
    public static function pearson(array $x, array $y): ?float
    {
        $n = min(count($x), count($y));
        if ($n < 3) {
            return null;
        }
        $mx = array_sum(array_slice($x, 0, $n)) / $n;
        $my = array_sum(array_slice($y, 0, $n)) / $n;
        $num = 0.0;
        $dx2 = 0.0;
        $dy2 = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dx = $x[$i] - $mx;
            $dy = $y[$i] - $my;
            $num += $dx * $dy;
            $dx2 += $dx * $dx;
            $dy2 += $dy * $dy;
        }
        $den = sqrt($dx2 * $dy2);

        return $den > 1e-12 ? round($num / $den, 4) : null;
    }

    /**
     * @param  list<float|int>  $values
     */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return ($n % 2 === 1) ? (float) $values[$mid] : (((float) $values[$mid - 1] + (float) $values[$mid]) / 2.0);
    }

    /**
     * Aproksimasi Abramowitz & Stegun 7.1.26 untuk CDF normal baku N(0,1).
     */
    private static function normalCdf(float $x): float
    {
        $sign = $x < 0 ? -1.0 : 1.0;
        $z = abs($x) / sqrt(2.0);
        $t = 1.0 / (1.0 + 0.3275911 * $z);
        $erf = 1.0 - (((((1.061405429 * $t - 1.453152027) * $t) + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$z * $z);

        return 0.5 * (1.0 + $sign * $erf);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPayload(string $reason): array
    {
        return [
            'generated_at' => Carbon::now('Asia/Jakarta')->toIso8601String(),
            'protocol_version' => 'SC3_PROTOCOL_2026-12-08',
            'empty_reason' => $reason,
            'idx_date_range' => ['min' => null, 'max' => null, 'trading_days' => 0],
            'split_date' => null,
            'fee_threshold_pct' => self::ROUND_TRIP_FEE_PCT,
            'min_sample_size' => self::MIN_SAMPLE_SIZE,
            'article_stats' => [],
            'event_stats' => [],
            'liquid_pool_median_count' => 0,
            'daily_mood' => [],
            'overall_groups' => [],
            'sector_groups' => [],
            'skipped_sectors' => [],
            'multiple_testing_count' => 0,
            'sample_events' => [],
            'commodities' => ['available' => false, 'fetched_at' => null, 'pairs' => [], 'unavailable' => []],
        ];
    }
}
