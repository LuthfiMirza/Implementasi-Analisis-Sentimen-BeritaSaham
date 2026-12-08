<?php

namespace App\Services\Rapor;

use App\Models\RaporPickLog;
use App\Services\Radar\AraRadarService;
use App\Services\Stocks\StockScoreService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SC2: Pengumpul pick dari sumber-sumber yang sudah ada (HANYA MEMBACA sumbernya).
 *
 * Sumber yang dibaca:
 * 1. storage/app/forward_basket/log.jsonl (`forward_basket`)
 * 2. storage/app/forward_patterns/log.jsonl (`forward_patterns`)
 * 3. tabel self_radar_signal_logs (`self_radar`)
 * 4. tabel bsjp_trade_logs (`bsjp`)
 * 6. Skor saham SC6, sekali per minggu (`skor_top10`, `smart_pick`)
 * 5. Radar ARA SC4 atas idx_daily_summaries, hanya hari data terbaru (`radar_ara`, `radar_dekat_ara`, `radar_volume`)
 *
 * Aturan verifikasi forward:
 * - Hari masuk (`entry_date`) adalah hari bursa pertama SETELAH `signal_date`.
 * - Pick diberi label `forward` HANYA BILA `recorded_at < entry_date 09:00:00 WIB`
 *   (atau, bila `entry_date` belum ada di IDX karena sinyal baru muncul sore/malam ini,
 *   `recorded_at < hari kerja berikutnya 09:00:00 WIB`).
 * - Selain itu diberi label `tidak_terverifikasi` beserta alasan spesifiknya, ditampilkan terpisah,
 *   dan TIDAK ikut perhitungan angka utama rapor.
 */
class RaporCollectorService
{
    public const SOURCE_FORWARD_BASKET = 'forward_basket';

    public const SOURCE_FORWARD_PATTERNS = 'forward_patterns';

    public const SOURCE_SELF_RADAR = 'self_radar';

    public const SOURCE_BSJP = 'bsjp';

    public const SOURCE_SCORE_TOP = 'skor_top10';

    public const SOURCE_SMART_PICK = 'smart_pick';

    /** Kategori radar SC4 => sumber rapor. */
    public const RADAR_SOURCES = ['ara' => 'radar_ara', 'dekat_ara' => 'radar_dekat_ara', 'volume' => 'radar_volume'];

    /**
     * Metadata tampilan per sumber.
     *
     * @return array<string, array{label: string, origin: string, verify_note: string}>
     */
    public static function sourceCatalog(): array
    {
        return [
            self::SOURCE_FORWARD_BASKET => [
                'label' => 'Keranjang Momentum (FWD-R6 / R6A)',
                'origin' => 'storage/app/forward_basket/log.jsonl',
                'verify_note' => 'Log harian portofolio paper R6 & R6A (18:30 WIB). Hanya mencatat saham ketika rencana rebalance sesi berikutnya menargetkan bobot > 0 atau posisi baru muncul di holdings; baris "tetap kas" tidak menghasilkan pick saham.',
            ],
            self::SOURCE_FORWARD_PATTERNS => [
                'label' => 'Pola Harian (Pola A & Pola B)',
                'origin' => 'storage/app/forward_patterns/log.jsonl',
                'verify_note' => 'Log sinyal harian Pola A (jenuh jual) & Pola B (hijau kuat) yang dicatat sore/malam setelah penutupan (status=signal, logged_at UTC dikonversi ke WIB) sebelum pembukaan hari bursa berikutnya pukul 09:00 WIB.',
            ],
            self::SOURCE_SELF_RADAR => [
                'label' => 'Signal Radar (Self-Radar Log)',
                'origin' => 'tabel self_radar_signal_logs',
                'verify_note' => 'Sinyal radar intraday/harian yang memakai waktu simpan baris DB (max dari first_seen_at & created_at WIB) pada signal_date sebelum hari bursa berikutnya pukul 09:00 WIB.',
            ],
            self::SOURCE_BSJP => [
                'label' => 'BSJP Tracker (Beli Sore Jual Pagi)',
                'origin' => 'tabel bsjp_trade_logs',
                'verify_note' => 'Memakai created_at baris DB (bukan entry_at yang bisa diisi surut). Sebagian besar baris lama diimpor/diisi massal beberapa hari/minggu setelah signal_date sehingga otomatis ditandai "tidak terverifikasi" dan dipisahkan dari angka utama.',
            ],
            'radar_ara' => [
                'label' => 'Radar ARA: tutup di ARA',
                'origin' => 'Radar ARA (idx_daily_summaries)',
                'verify_note' => 'Dihitung dari data harian IDX terbaru saat rapor:collect berjalan; riwayat tidak diisi surut. Data IDX yang terlambat dimasukkan membuat baris ditandai tidak terverifikasi.',
            ],
            'radar_dekat_ara' => [
                'label' => 'Radar ARA: dekat ARA',
                'origin' => 'Radar ARA (idx_daily_summaries)',
                'verify_note' => 'Dihitung dari data harian IDX terbaru saat rapor:collect berjalan; riwayat tidak diisi surut. Data IDX yang terlambat dimasukkan membuat baris ditandai tidak terverifikasi.',
            ],
            'radar_volume' => [
                'label' => 'Radar ARA: lonjakan volume',
                'origin' => 'Radar ARA (idx_daily_summaries)',
                'verify_note' => 'Dihitung dari data harian IDX terbaru saat rapor:collect berjalan; riwayat tidak diisi surut. Data IDX yang terlambat dimasukkan membuat baris ditandai tidak terverifikasi.',
            ],
            self::SOURCE_SCORE_TOP => [
                'label' => 'Skor Saham: 10 teratas',
                'origin' => 'Skor Saham SC6 (rumus tetap)',
                'verify_note' => 'Sekali per minggu, hari data resmi pertama yang tercatat sebelum 09:00 hari bursa berikutnya. Yang terlambat tidak dicatat; tidak ada pengisian surut.',
            ],
            self::SOURCE_SMART_PICK => [
                'label' => 'Smart Pick (10 teratas + rem IHSG)',
                'origin' => 'Skor Saham SC6 (rumus tetap)',
                'verify_note' => 'Sama dengan 10 teratas, tetapi hanya dicatat bila IHSG SMA50 > SMA200 pada hari itu.',
            ],
        ];
    }

    /**
     * Kumpulkan semua kandidat pick dari semua sumber (tanpa menulis ke DB).
     *
     * @param  array{
     *     forward_basket_path?: string,
     *     forward_patterns_path?: string
     * }  $paths
     * @return array{
     *     candidates: list<array<string, mixed>>,
     *     new_candidates: list<array<string, mixed>>,
     *     duplicates_skipped: int,
     *     summary_by_source: array<string, array{total: int, new: int, forward: int, unverified: int, basket_cash_rows?: int}>
     * }
     */
    public function collect(array $paths = []): array
    {
        $tradingDates = $this->officialTradingDates();

        $basketPath = $paths['forward_basket_path'] ?? storage_path('app/forward_basket/log.jsonl');
        $patternsPath = $paths['forward_patterns_path'] ?? storage_path('app/forward_patterns/log.jsonl');

        [$basketRows, $basketCashCount] = $this->readForwardBasket($basketPath, $tradingDates);
        $patternRows = $this->readForwardPatterns($patternsPath, $tradingDates);
        $radarRows = $this->readSelfRadar($tradingDates);
        $bsjpRows = $this->readBsjp($tradingDates);

        $araRows = $this->readAraRadar($tradingDates);
        $scoreRows = $this->readWeeklyScore($tradingDates);

        $allRaw = array_merge($basketRows, $patternRows, $radarRows, $bsjpRows, $araRows, $scoreRows);

        // Urutkan deterministik berdasarkan recorded_at lalu source, signal_date, ticker.
        usort($allRaw, function (array $a, array $b): int {
            return [$a['recorded_at'], $a['source'], $a['signal_date'], $a['ticker'], $a['rule_version']]
                <=> [$b['recorded_at'], $b['source'], $b['signal_date'], $b['ticker'], $b['rule_version']];
        });

        // Deduplikasi dalam batch & terhadap baris yang sudah ada di rapor_pick_logs (bila tabel sudah ada).
        $existingKeys = [];
        $existingTuples = [];
        if (Schema::hasTable('rapor_pick_logs')) {
            foreach (DB::table('rapor_pick_logs')->get(['source', 'ticker', 'signal_date', 'rule_version', 'source_record_key']) as $ex) {
                $existingKeys[(string) $ex->source_record_key] = true;
                $tuple = implode('|', [
                    (string) $ex->source,
                    strtoupper((string) $ex->ticker),
                    substr((string) $ex->signal_date, 0, 10),
                    (string) $ex->rule_version,
                ]);
                $existingTuples[$tuple] = true;
            }
        }

        $seenKeys = [];
        $seenTuples = [];
        $candidates = [];
        $newCandidates = [];
        $duplicatesSkipped = 0;

        $summary = [];
        foreach (array_keys(self::sourceCatalog()) as $src) {
            $summary[$src] = [
                'total' => 0,
                'new' => 0,
                'forward' => 0,
                'unverified' => 0,
            ];
        }
        $summary[self::SOURCE_FORWARD_BASKET]['basket_cash_rows'] = $basketCashCount;

        foreach ($allRaw as $item) {
            $tuple = implode('|', [$item['source'], $item['ticker'], $item['signal_date'], $item['rule_version']]);
            if (isset($seenKeys[$item['source_record_key']]) || isset($seenTuples[$tuple])) {
                $duplicatesSkipped++;

                continue;
            }
            $seenKeys[$item['source_record_key']] = true;
            $seenTuples[$tuple] = true;

            $candidates[] = $item;
            $src = $item['source'];
            $summary[$src]['total']++;
            if ($item['verification_status'] === RaporPickLog::STATUS_FORWARD) {
                $summary[$src]['forward']++;
            } else {
                $summary[$src]['unverified']++;
            }

            if (isset($existingKeys[$item['source_record_key']]) || isset($existingTuples[$tuple])) {
                $duplicatesSkipped++;

                continue;
            }
            $newCandidates[] = $item;
            $summary[$src]['new']++;
        }

        return [
            'candidates' => $candidates,
            'new_candidates' => $newCandidates,
            'duplicates_skipped' => $duplicatesSkipped,
            'summary_by_source' => $summary,
        ];
    }

    /**
     * Tulis kandidat baru ke tabel append-only `rapor_pick_logs`.
     *
     * @param  list<array<string, mixed>>  $newCandidates
     */
    public function persistNewCandidates(array $newCandidates): int
    {
        $written = 0;
        foreach ($newCandidates as $item) {
            RaporPickLog::appendPick($item);
            $written++;
        }

        return $written;
    }

    /**
     * Radar ARA SC4 pada hari data resmi terbaru (waktu catat = saat dikumpulkan).
     *
     * @param  list<string>  $tradingDates
     * @return list<array<string, mixed>>
     */
    private function readAraRadar(array $tradingDates): array
    {
        if ($tradingDates === []) {
            return [];
        }

        $radar = app(AraRadarService::class)->radarFor();
        $recordedWib = Carbon::now('Asia/Jakarta');
        $picks = [];
        foreach ($radar['items'] as $item) {
            $ver = $this->classifyTimestamp($radar['date'], $recordedWib, $tradingDates, 'waktu rapor:collect');
            foreach (array_intersect_key(self::RADAR_SOURCES, array_flip($item['categories'])) as $cat => $source) {
                $picks[] = [
                    'source' => $source,
                    'ticker' => $item['code'],
                    'signal_date' => $radar['date'],
                    'recorded_at' => $recordedWib->format('Y-m-d H:i:s'),
                    'rule_version' => "sc4_v1:{$cat}",
                    'reference_price' => (float) $item['close'],
                    'verification_status' => $ver['status'],
                    'verification_reason' => $ver['reason'],
                    'intended_entry_date' => $ver['intended_entry_date'],
                    'source_record_key' => "{$source}:{$radar['date']}:{$item['code']}",
                ];
            }
        }

        return $picks;
    }

    /**
     * Skor SC6: 10 teratas pada hari data terbaru, hanya bila minggu itu belum tercatat dan masih tepat waktu.
     *
     * @param  list<string>  $tradingDates
     * @return list<array<string, mixed>>
     */
    private function readWeeklyScore(array $tradingDates): array
    {
        if ($tradingDates === []) {
            return [];
        }

        $ranking = app(StockScoreService::class)->rank();
        $date = $ranking['date'];
        if ($date === null || $ranking['items'] === []) {
            return [];
        }

        $recordedWib = Carbon::now('Asia/Jakarta');
        $ver = $this->classifyTimestamp($date, $recordedWib, $tradingDates, 'waktu rapor:collect');
        if ($ver['status'] !== RaporPickLog::STATUS_FORWARD) {
            return [];
        }

        $week = Carbon::parse($date)->format('o-W');
        $sources = [self::SOURCE_SCORE_TOP => true, self::SOURCE_SMART_PICK => $ranking['ihsg']['on'] === true];
        $picks = [];
        foreach ($sources as $source => $enabled) {
            $already = Schema::hasTable('rapor_pick_logs') && DB::table('rapor_pick_logs')
                ->where('source', $source)
                ->pluck('signal_date')
                ->contains(fn ($d) => Carbon::parse((string) $d)->format('o-W') === $week);
            if (! $enabled || $already) {
                continue;
            }
            foreach (array_slice($ranking['items'], 0, StockScoreService::TOP) as $rank => $item) {
                $picks[] = [
                    'source' => $source,
                    'ticker' => $item['code'],
                    'signal_date' => $date,
                    'recorded_at' => $recordedWib->format('Y-m-d H:i:s'),
                    'rule_version' => 'sc6_v1:rank_'.($rank + 1),
                    'reference_price' => (float) $item['close'],
                    'verification_status' => $ver['status'],
                    'verification_reason' => $ver['reason'],
                    'intended_entry_date' => $ver['intended_entry_date'],
                    'source_record_key' => "{$source}:{$date}:{$item['code']}",
                ];
            }
        }

        return $picks;
    }

    /**
     * Daftar tanggal bursa resmi di idx_daily_summaries (mengabaikan yahoo_live_sync), terurut naik.
     *
     * @return list<string>
     */
    public function officialTradingDates(): array
    {
        if (! Schema::hasTable('idx_daily_summaries')) {
            return [];
        }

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
     * Klasifikasikan status verifikasi berdasarkan batas jam 09:00 WIB pada hari bursa pertama setelah signal_date.
     *
     * @param  list<string>  $tradingDates
     * @return array{status: string, reason: string, intended_entry_date: ?string}
     */
    public function classifyTimestamp(string $signalDate, Carbon $recordedWib, array $tradingDates, string $timestampOrigin): array
    {
        $nextTradingDate = null;
        foreach ($tradingDates as $td) {
            if ($td > $signalDate) {
                $nextTradingDate = $td;
                break;
            }
        }

        if ($nextTradingDate !== null) {
            // Diambil yang lebih awal: bila satu hari bursa belum diimpor, batas tidak ikut longgar.
            $weekday = Carbon::parse($signalDate, 'Asia/Jakarta')->addDay();
            while ($weekday->isWeekend()) {
                $weekday->addDay();
            }
            $cutoff = Carbon::parse(min($nextTradingDate, $weekday->toDateString()).' 09:00:00', 'Asia/Jakarta');
            if ($recordedWib->lt($cutoff)) {
                return [
                    'status' => RaporPickLog::STATUS_FORWARD,
                    'reason' => sprintf(
                        'Tercatat %s WIB (%s) sebelum pembukaan hari masuk %s 09:00 WIB.',
                        $recordedWib->format('Y-m-d H:i:s'),
                        $timestampOrigin,
                        $nextTradingDate
                    ),
                    'intended_entry_date' => $nextTradingDate,
                ];
            }

            return [
                'status' => RaporPickLog::STATUS_UNVERIFIED,
                'reason' => sprintf(
                    'Tercatat %s WIB (%s), melewati batas %s 09:00 WIB.',
                    $recordedWib->format('Y-m-d H:i:s'),
                    $timestampOrigin,
                    $nextTradingDate
                ),
                'intended_entry_date' => $nextTradingDate,
            ];
        }

        // Bila hari bursa berikutnya belum masuk ke idx_daily_summaries (sinyal baru sore/malam terakhir):
        $nextWeekday = Carbon::parse($signalDate, 'Asia/Jakarta')->addDay();
        while ($nextWeekday->isWeekend()) {
            $nextWeekday->addDay();
        }
        $provisionalCutoff = Carbon::parse($nextWeekday->toDateString().' 09:00:00', 'Asia/Jakarta');

        if ($recordedWib->lt($provisionalCutoff)) {
            return [
                'status' => RaporPickLog::STATUS_FORWARD,
                'reason' => sprintf(
                    'Tercatat %s WIB (%s) sebelum hari kerja berikutnya %s 09:00 WIB (menunggu data EOD hari masuk).',
                    $recordedWib->format('Y-m-d H:i:s'),
                    $timestampOrigin,
                    $nextWeekday->toDateString()
                ),
                'intended_entry_date' => null,
            ];
        }

        return [
            'status' => RaporPickLog::STATUS_UNVERIFIED,
            'reason' => sprintf(
                'Tercatat %s WIB (%s), melewati hari kerja berikutnya %s 09:00 WIB.',
                $recordedWib->format('Y-m-d H:i:s'),
                $timestampOrigin,
                $nextWeekday->toDateString()
            ),
            'intended_entry_date' => null,
        ];
    }

    /**
     * Baca storage/app/forward_basket/log.jsonl.
     *
     * Format nyata:
     * {"portfolio":"FWD-R6","data_date":"2026-11-30","holdings":{...},"plan_next_session":{"aksi":...,"saham_target":{...}},"logged_at":"..."}
     * Pick saham diambil dari `plan_next_session.saham_target` (bobot > 0) pada tanggal keputusan `data_date`,
     * atau posisi baru yang muncul di `holdings` bila sebelumnya belum dipegang.
     *
     * @param  list<string>  $tradingDates
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function readForwardBasket(string $path, array $tradingDates): array
    {
        if (! is_file($path)) {
            return [[], 0];
        }

        $picks = [];
        $cashRows = 0;
        $prevHoldingsByPortfolio = [];

        $fh = @fopen($path, 'r');
        if (! $fh) {
            return [[], 0];
        }

        while (($line = fgets($fh)) !== false) {
            $row = json_decode(trim($line), true);
            if (! is_array($row) || empty($row['portfolio']) || empty($row['data_date']) || empty($row['logged_at'])) {
                continue;
            }

            $portfolio = trim((string) $row['portfolio']);
            $signalDate = substr((string) $row['data_date'], 0, 10);
            $recordedWib = Carbon::parse((string) $row['logged_at'])->setTimezone('Asia/Jakarta');

            $targets = [];
            if (isset($row['plan_next_session']['saham_target']) && is_array($row['plan_next_session']['saham_target'])) {
                foreach ($row['plan_next_session']['saham_target'] as $ticker => $weight) {
                    if ((float) $weight > 0) {
                        $targets[strtoupper(trim((string) $ticker))] = [
                            'price' => null,
                            'rule' => $portfolio.':rebalance_target',
                        ];
                    }
                }
            }

            $currentHoldings = [];
            if (isset($row['holdings']) && is_array($row['holdings'])) {
                foreach ($row['holdings'] as $ticker => $h) {
                    $code = strtoupper(trim((string) $ticker));
                    $currentHoldings[$code] = true;
                    $prevSet = $prevHoldingsByPortfolio[$portfolio] ?? [];
                    if (! isset($prevSet[$code]) && ! isset($targets[$code])) {
                        $price = is_array($h) && isset($h['price']) && is_numeric($h['price']) ? (float) $h['price'] : null;
                        $targets[$code] = [
                            'price' => $price,
                            'rule' => $portfolio.':holding_entry',
                        ];
                    }
                }
            }
            $prevHoldingsByPortfolio[$portfolio] = $currentHoldings;

            if ($targets === []) {
                $cashRows++;

                continue;
            }

            $ver = $this->classifyTimestamp($signalDate, $recordedWib, $tradingDates, 'logged_at JSONL');
            foreach ($targets as $ticker => $meta) {
                $picks[] = [
                    'source' => self::SOURCE_FORWARD_BASKET,
                    'ticker' => $ticker,
                    'signal_date' => $signalDate,
                    'recorded_at' => $recordedWib->format('Y-m-d H:i:s'),
                    'rule_version' => $meta['rule'],
                    'reference_price' => $meta['price'],
                    'verification_status' => $ver['status'],
                    'verification_reason' => $ver['reason'],
                    'intended_entry_date' => $ver['intended_entry_date'],
                    'source_record_key' => "forward_basket:{$portfolio}:{$signalDate}:{$ticker}",
                ];
            }
        }
        fclose($fh);

        return [$picks, $cashRows];
    }

    /**
     * Baca storage/app/forward_patterns/log.jsonl.
     *
     * Format nyata:
     * {"pattern":"B","strategy_label":"pola_hijau_kuat","ticker":"ADRO","signal_date":"2026-12-01","signal_close":2600.0,"status":"signal","logged_at":"2026-12-01T11:32:02...+00:00"}
     * Baris status="open" dan status="closed" adalah pembaruan posisi untuk sinyal yang sama,
     * sehingga hanya kemunculan paling awal per (pattern, ticker, signal_date) yang diambil.
     *
     * @param  list<string>  $tradingDates
     * @return list<array<string, mixed>>
     */
    private function readForwardPatterns(string $path, array $tradingDates): array
    {
        if (! is_file($path)) {
            return [];
        }

        $earliest = [];
        $fh = @fopen($path, 'r');
        if (! $fh) {
            return [];
        }

        while (($line = fgets($fh)) !== false) {
            $row = json_decode(trim($line), true);
            if (! is_array($row) || empty($row['ticker']) || empty($row['signal_date']) || empty($row['logged_at'])) {
                continue;
            }

            $pattern = trim((string) ($row['pattern'] ?? 'X'));
            $label = trim((string) ($row['strategy_label'] ?? "pola_{$pattern}"));
            $ticker = strtoupper(trim((string) $row['ticker']));
            $signalDate = substr((string) $row['signal_date'], 0, 10);
            $recordedWib = Carbon::parse((string) $row['logged_at'])->setTimezone('Asia/Jakarta');
            $status = (string) ($row['status'] ?? '');

            $key = "{$pattern}:{$signalDate}:{$ticker}";
            // Prioritaskan baris status="signal" atau cap waktu paling awal di log append-only.
            if (! isset($earliest[$key]) || ($status === 'signal' && $earliest[$key]['raw_status'] !== 'signal') || $recordedWib->lt($earliest[$key]['recorded_wib'])) {
                $earliest[$key] = [
                    'pattern' => $pattern,
                    'label' => $label,
                    'ticker' => $ticker,
                    'signal_date' => $signalDate,
                    'signal_close' => isset($row['signal_close']) && is_numeric($row['signal_close']) ? (float) $row['signal_close'] : null,
                    'recorded_wib' => $recordedWib,
                    'raw_status' => $status,
                ];
            }
        }
        fclose($fh);

        $picks = [];
        foreach ($earliest as $key => $e) {
            $originNote = $e['raw_status'] === 'signal' ? 'logged_at status=signal' : "logged_at status={$e['raw_status']} (tanpa baris signal)";
            $ver = $this->classifyTimestamp($e['signal_date'], $e['recorded_wib'], $tradingDates, $originNote);
            $picks[] = [
                'source' => self::SOURCE_FORWARD_PATTERNS,
                'ticker' => $e['ticker'],
                'signal_date' => $e['signal_date'],
                'recorded_at' => $e['recorded_wib']->format('Y-m-d H:i:s'),
                'rule_version' => "pattern_{$e['pattern']}:{$e['label']}",
                'reference_price' => $e['signal_close'],
                'verification_status' => $ver['status'],
                'verification_reason' => $ver['reason'],
                'intended_entry_date' => $ver['intended_entry_date'],
                'source_record_key' => "forward_patterns:{$key}",
            ];
        }

        return $picks;
    }

    /**
     * Baca tabel self_radar_signal_logs (read-only).
     *
     * Memakai waktu maksimum antara first_seen_at dan created_at (WIB) agar baris yang di-insert
     * belakangan tidak bisa mengaku sudah terlihat lebih awal.
     *
     * @param  list<string>  $tradingDates
     * @return list<array<string, mixed>>
     */
    private function readSelfRadar(array $tradingDates): array
    {
        if (! Schema::hasTable('self_radar_signal_logs')) {
            return [];
        }

        $rows = DB::table('self_radar_signal_logs')
            ->orderBy('id')
            ->get(['id', 'ticker', 'signal_date', 'rank', 'price_at_first_seen', 'first_seen_at', 'created_at']);

        $picks = [];
        foreach ($rows as $r) {
            $ticker = strtoupper(trim((string) $r->ticker));
            $signalDate = substr((string) $r->signal_date, 0, 10);

            $firstSeen = $r->first_seen_at ? Carbon::parse((string) $r->first_seen_at, 'Asia/Jakarta') : null;
            $createdAt = $r->created_at ? Carbon::parse((string) $r->created_at, 'Asia/Jakarta') : null;
            if ($firstSeen && $createdAt) {
                $recordedWib = $createdAt->gt($firstSeen) ? $createdAt : $firstSeen;
            } else {
                $recordedWib = $createdAt ?? $firstSeen ?? Carbon::now('Asia/Jakarta');
            }

            $ver = $this->classifyTimestamp($signalDate, $recordedWib, $tradingDates, 'created_at/first_seen_at DB');
            $rankTag = $r->rank !== null ? 'rank_'.$r->rank : 'unranked';

            $picks[] = [
                'source' => self::SOURCE_SELF_RADAR,
                'ticker' => $ticker,
                'signal_date' => $signalDate,
                'recorded_at' => $recordedWib->format('Y-m-d H:i:s'),
                'rule_version' => "self_radar_v1:{$rankTag}",
                'reference_price' => $r->price_at_first_seen !== null ? (float) $r->price_at_first_seen : null,
                'verification_status' => $ver['status'],
                'verification_reason' => $ver['reason'],
                'intended_entry_date' => $ver['intended_entry_date'],
                'source_record_key' => "self_radar:{$r->id}",
            ];
        }

        return $picks;
    }

    /**
     * Baca tabel bsjp_trade_logs (read-only).
     *
     * Memakai `created_at` baris DB (bukan `entry_at`, karena pada 58 baris backfill historis
     * `entry_at` diisi tanggal masa lalu sedangkan `created_at` mencatat waktu baris benar-benar
     * dimasukkan ke database). Bila `created_at` kosong, otomatis tidak terverifikasi.
     *
     * @param  list<string>  $tradingDates
     * @return list<array<string, mixed>>
     */
    private function readBsjp(array $tradingDates): array
    {
        if (! Schema::hasTable('bsjp_trade_logs')) {
            return [];
        }

        $rows = DB::table('bsjp_trade_logs')
            ->orderBy('id')
            ->get(['id', 'ticker', 'signal_date', 'category', 'signal_price', 'entry_at', 'created_at']);

        $picks = [];
        foreach ($rows as $r) {
            $ticker = strtoupper(trim((string) $r->ticker));
            $signalDate = substr((string) $r->signal_date, 0, 10);
            $category = trim((string) ($r->category ?: 'default'));

            if (! $r->created_at) {
                $recordedWib = $r->entry_at ? Carbon::parse((string) $r->entry_at, 'Asia/Jakarta') : Carbon::now('Asia/Jakarta');
                $ver = [
                    'status' => RaporPickLog::STATUS_UNVERIFIED,
                    'reason' => 'Kolom created_at kosong sehingga waktu pencatatan asli tidak dapat dibuktikan.',
                    'intended_entry_date' => null,
                ];
            } else {
                $recordedWib = Carbon::parse((string) $r->created_at, 'Asia/Jakarta');
                $ver = $this->classifyTimestamp($signalDate, $recordedWib, $tradingDates, 'created_at DB');
            }

            $picks[] = [
                'source' => self::SOURCE_BSJP,
                'ticker' => $ticker,
                'signal_date' => $signalDate,
                'recorded_at' => $recordedWib->format('Y-m-d H:i:s'),
                'rule_version' => "bsjp_v1:{$category}",
                'reference_price' => $r->signal_price !== null ? (float) $r->signal_price : null,
                'verification_status' => $ver['status'],
                'verification_reason' => $ver['reason'],
                'intended_entry_date' => $ver['intended_entry_date'],
                'source_record_key' => "bsjp:{$r->id}",
            ];
        }

        return $picks;
    }
}
