<?php

namespace App\Console\Commands;

use App\Services\Sc0\Sc0Support;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * SC0 langkah 3: verifikasi hasil backfill terhadap close idx_daily_summaries.
 *
 * Konvensi DB: harga DISESUAIKAN SPLIT (sama dengan yahoo_history_incremental). Close IDX mentah,
 * jadi sebelum dibandingkan close IDX dibagi faktor split yang terjadi setelah tanggal itu.
 * Kode dengan selisih > --quarantine-pct (setelah penyesuaian) masuk karantina dan tidak ditulis backfill.
 * Command ini tidak menulis database; hanya menulis file (karantina + --json).
 */
class Sc0VerifyPricesCommand extends Command
{
    protected $signature = 'prices:sc0-verify
        {--write : Diterima demi keseragaman; command ini tidak pernah menulis database}
        {--dry-run : Eksplisit dry-run (default, selalu berlaku)}
        {--from-cache= : Verifikasi cache JSONL hasil backfill dry-run, bukan baris di database}
        {--splits= : File split JSON (default: <from-cache>.splits.json)}
        {--quarantine-file= : Path file karantina (default storage/app/sc0/quarantine.json)}
        {--quarantine-pct=2 : Selisih (%) setelah penyesuaian split yang memicu karantina}
        {--min-bars=250 : Minimum bar per kode}
        {--tolerance=0.5 : Batas selisih close gerbang 2 dalam persen}
        {--active-days=60 : Jendela hari untuk "masih bertransaksi" (gerbang 1 versi baru)}
        {--min-listing-days=365 : Minimum umur tercatat (hari) untuk gerbang 1 versi baru}
        {--json= : Tulis ringkasan JSON ke file ini}';

    protected $description = 'SC0: bandingkan close backfill (setelah penyesuaian split IDX) dan hitung gerbang; tulis karantina';

    public function handle(): int
    {
        if ($this->option('write')) {
            $this->warn('prices:sc0-verify tidak menulis database; --write diabaikan.');
        }

        $minBars = (int) $this->option('min-bars');
        $tol = (float) $this->option('tolerance');
        $qPct = (float) $this->option('quarantine-pct');
        $fromCache = $this->option('from-cache');

        $idx = Sc0Support::idxCodes();
        $codes = array_keys($idx);

        $idxClose = [];
        $lastTrade = [];   // kode => tanggal terakhir dengan volume>0
        $latestDate = '';
        foreach (DB::table('idx_daily_summaries')->get(['stock_code', 'trade_date', 'close', 'volume']) as $r) {
            $c = strtoupper($r->stock_code);
            $d = substr((string) $r->trade_date, 0, 10);
            $latestDate = max($latestDate, $d);
            if ((float) $r->close > 0) {
                $idxClose[$c][$d] = (float) $r->close;
            }
            if ((int) $r->volume > 0 && $d > ($lastTrade[$c] ?? '')) {
                $lastTrade[$c] = $d;
            }
        }

        $splitsFile = $this->option('splits') ?: ($fromCache ? $fromCache.'.splits.json' : null);
        $splits = $splitsFile ? Sc0Support::readSplits($splitsFile) : [];
        if (! $splits) {
            $this->warn('Tidak ada data split ('.($splitsFile ?: 'tidak ditentukan').'); close IDX tidak disesuaikan.');
        }

        $real = Sc0Support::realBarDates();
        $compare = [];
        $barDates = $real;
        if ($fromCache) {
            foreach (Sc0Support::readCache($fromCache) as $code => $rows) {
                foreach ($rows as $date => $r) {
                    $compare[$code][$date] = (float) $r['close'];
                    $barDates[$code][$date] = true;
                }
            }
            $mode = 'cache '.$fromCache;
        } else {
            $q = DB::table('stock_prices as p')->join('stocks as s', 's.id', '=', 'p.stock_id')
                ->where('p.source', Sc0Support::SOURCE)
                ->whereNotIn('p.source', Sc0Support::EXCLUDED_SOURCES)
                ->get(['s.code', 'p.price_date', 'p.close']);
            foreach ($q as $r) {
                $compare[strtoupper($r->code)][substr((string) $r->price_date, 0, 10)] = (float) $r->close;
            }
            $mode = 'database (source='.Sc0Support::SOURCE.')';
        }

        // ---- Gerbang 1 ----
        $barCounts = [];
        $codesOk = 0;
        $problems = [];
        foreach ($codes as $code) {
            $n = count($barDates[$code] ?? []);
            $barCounts[$code] = $n;
            if ($n >= $minBars) {
                $codesOk++;
            } else {
                $problems[$code]['bars'] = $n;
            }
        }
        $pctCodes = $codes ? $codesOk / count($codes) * 100 : 0.0;

        $activeFrom = $latestDate ? Carbon::parse($latestDate)->subDays((int) $this->option('active-days'))->toDateString() : '';
        $listedBefore = $latestDate ? Carbon::parse($latestDate)->subDays((int) $this->option('min-listing-days'))->toDateString() : '';
        $eligible = [];
        $unknownAge = 0;
        foreach ($codes as $code) {
            if (($lastTrade[$code] ?? '') < $activeFrom) {
                continue;   // tidak ada volume>0 dalam jendela
            }
            $dates = array_keys($barDates[$code] ?? []);
            if ($dates === []) {
                $unknownAge++;   // umur tercatat tak diketahui -> dihitung (konservatif)
                $eligible[] = $code;
            } elseif (min($dates) <= $listedBefore) {
                $eligible[] = $code;
            }
        }
        $eligOk = count(array_filter($eligible, fn ($c) => $barCounts[$c] >= $minBars));
        $pctElig = $eligible ? $eligOk / count($eligible) * 100 : 0.0;

        // ---- Gerbang 2 (setelah penyesuaian split) ----
        $perCode = [];   // kode => [compared, good, bad, max]
        foreach ($compare as $code => $rows) {
            $sp = $splits[$code] ?? [];
            foreach ($rows as $date => $close) {
                $ref = $idxClose[$code][$date] ?? null;
                if ($ref === null) {
                    continue;
                }
                $ref /= Sc0Support::splitFactor($sp, $date);
                $pct = abs($close - $ref) / $ref * 100;
                $s = $perCode[$code] ?? ['compared' => 0, 'good' => 0, 'over_q' => 0, 'max' => 0.0];
                $s['compared']++;
                if ($pct < $tol) {
                    $s['good']++;
                }
                if ($pct > $qPct) {
                    $s['over_q']++;
                }
                $s['max'] = max($s['max'], $pct);
                $perCode[$code] = $s;
            }
        }

        $quarantine = [];
        $compared = $good = 0;           // tanpa karantina (gerbang resmi)
        $comparedAll = $goodAll = 0;     // termasuk karantina (transparansi)
        $quarRows = 0;
        foreach ($perCode as $code => $s) {
            $comparedAll += $s['compared'];
            $goodAll += $s['good'];
            if ($s['over_q'] > 0) {
                $quarantine[$code] = [
                    'rows_over_threshold' => $s['over_q'],
                    'rows_compared' => $s['compared'],
                    'max_diff_pct' => round($s['max'], 2),
                    'has_split_data' => isset($splits[$code]),
                ];
                $quarRows += $s['compared'];

                continue;
            }
            $compared += $s['compared'];
            $good += $s['good'];
            if ($s['good'] < $s['compared']) {
                $problems[$code]['bad_rows'] = $s['compared'] - $s['good'];
                $problems[$code]['max_diff_pct'] = round($s['max'], 2);
            }
        }
        ksort($quarantine);
        ksort($problems);

        $pctRows = $compared ? $good / $compared * 100 : 0.0;
        $pctRowsAll = $comparedAll ? $goodAll / $comparedAll * 100 : 0.0;
        $gate1Old = $pctCodes >= 95.0;
        $gate1New = $pctElig >= 95.0;
        $gate2 = $compared > 0 && $pctRows >= 99.0;

        $qFile = $this->option('quarantine-file') ?: Sc0Support::quarantinePath();
        if (! is_dir(dirname($qFile))) {
            mkdir(dirname($qFile), 0775, true);
        }
        file_put_contents($qFile, json_encode([
            'generated_at' => now()->toIso8601String(),
            'source' => $mode,
            'threshold_pct' => $qPct,
            'codes' => $quarantine,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $summary = [
            'mode' => $mode,
            'splits_file' => $splitsFile,
            'codes_with_splits' => count($splits),
            'latest_idx_date' => $latestDate,
            'gate1_old' => [
                'denominator' => count($codes),
                'codes_with_min_bars' => $codesOk,
                'pct' => round($pctCodes, 2),
                'pass' => $gate1Old,
            ],
            'gate1_new' => [
                'denominator' => count($eligible),
                'codes_with_min_bars' => $eligOk,
                'pct' => round($pctElig, 2),
                'pass' => $gate1New,
                'unknown_listing_age_counted' => $unknownAge,
                'active_days' => (int) $this->option('active-days'),
                'min_listing_days' => (int) $this->option('min-listing-days'),
            ],
            'bars_min' => $barCounts ? min($barCounts) : 0,
            'bars_median' => Sc0Support::median(array_values($barCounts)),
            'bars_max' => $barCounts ? max($barCounts) : 0,
            'gate2' => [
                'rows_compared' => $compared,
                'rows_within_tolerance' => $good,
                'pct' => round($pctRows, 2),
                'tolerance_pct' => $tol,
                'pass' => $gate2,
                'quarantined_codes' => count($quarantine),
                'quarantined_rows_excluded' => $quarRows,
                'pct_including_quarantined' => round($pctRowsAll, 2),
            ],
            'verdict_old_denominator' => ($gate1Old && $gate2) ? 'LULUS' : 'GAGAL',
            'verdict_new_denominator' => ($gate1New && $gate2) ? 'LULUS' : 'GAGAL',
            'quarantine' => $quarantine,
            'problem_codes' => $problems,
        ];

        $this->info('Verifikasi ['.$mode.']');
        $this->line(sprintf('Gerbang 1a (semua %d kode, >=%d bar): %d = %.2f%% (>=95%%) -> %s', count($codes), $minBars, $codesOk, $pctCodes, $gate1Old ? 'lulus' : 'GAGAL'));
        $this->line(sprintf('Gerbang 1b (bertransaksi %dh & tercatat >=%dh; penyebut %d, umur tak diketahui %d): %d = %.2f%% -> %s', (int) $this->option('active-days'), (int) $this->option('min-listing-days'), count($eligible), $unknownAge, $eligOk, $pctElig, $gate1New ? 'lulus' : 'GAGAL'));
        $this->line(sprintf('Gerbang 2 (setelah split, <%.2f%%): %d/%d = %.2f%% (>=99%%) -> %s | karantina: %d kode (%d baris tak ikut penyebut); termasuk karantina: %.2f%%', $tol, $good, $compared, $pctRows, $gate2 ? 'lulus' : 'GAGAL', count($quarantine), $quarRows, $pctRowsAll));
        $this->line('Karantina ditulis ke '.$qFile.': '.implode(', ', array_keys($quarantine)));
        $this->line('Hasil (penyebut lama): '.$summary['verdict_old_denominator'].' | (penyebut baru, perlu persetujuan): '.$summary['verdict_new_denominator']);

        if ($this->option('json')) {
            file_put_contents((string) $this->option('json'), json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }
}
