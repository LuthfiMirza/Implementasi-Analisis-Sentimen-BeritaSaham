<?php

namespace App\Console\Commands;

use App\Services\Sc0\Sc0Support;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * SC0 langkah 3: verifikasi hasil backfill terhadap close idx_daily_summaries (hanya membaca).
 * Gerbang: >=95% kode punya >=250 bar; selisih close <0,5% di >=99% baris.
 * Baris source='seed' dan 'command' tidak pernah ikut dihitung.
 */
class Sc0VerifyPricesCommand extends Command
{
    protected $signature = 'prices:sc0-verify
        {--write : Diterima demi keseragaman; command ini selalu read-only}
        {--dry-run : Eksplisit dry-run (default, selalu berlaku)}
        {--from-cache= : Verifikasi cache JSONL hasil backfill dry-run, bukan baris di database}
        {--min-bars=250 : Minimum bar per kode}
        {--tolerance=0.5 : Batas selisih close dalam persen}
        {--json= : Tulis ringkasan JSON ke file ini (file, bukan database)}';

    protected $description = 'SC0: bandingkan close backfill dengan IDX dan hitung gerbang (read-only)';

    public function handle(): int
    {
        if ($this->option('write')) {
            $this->warn('prices:sc0-verify selalu read-only; --write diabaikan.');
        }

        $minBars = (int) $this->option('min-bars');
        $tol = (float) $this->option('tolerance');
        $fromCache = $this->option('from-cache');

        $idx = Sc0Support::idxCodes();
        $codes = array_keys($idx);

        // IDX close per kode/tanggal.
        $idxClose = [];
        foreach (DB::table('idx_daily_summaries')->where('close', '>', 0)->get(['stock_code', 'trade_date', 'close']) as $r) {
            $idxClose[strtoupper($r->stock_code)][substr((string) $r->trade_date, 0, 10)] = (float) $r->close;
        }

        // Baris backfill yang dibandingkan + tanggal bar per kode.
        $real = Sc0Support::realBarDates();
        $compare = [];
        $barDates = $real;
        if ($fromCache) {
            $cache = Sc0Support::readCache($fromCache);
            foreach ($cache as $code => $rows) {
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

        $compared = 0;
        $good = 0;
        $diffs = [];
        foreach ($compare as $code => $rows) {
            foreach ($rows as $date => $close) {
                $ref = $idxClose[$code][$date] ?? null;
                if ($ref === null) {
                    continue;
                }
                $compared++;
                $pct = abs($close - $ref) / $ref * 100;
                if ($pct < $tol) {
                    $good++;
                } else {
                    $problems[$code]['bad_rows'] = ($problems[$code]['bad_rows'] ?? 0) + 1;
                    $problems[$code]['max_diff_pct'] = round(max($problems[$code]['max_diff_pct'] ?? 0, $pct), 2);
                }
                $diffs[] = $pct;
            }
        }
        foreach ($problems as $code => $_) {
            $problems[$code]['compared'] = count(array_intersect_key($compare[$code] ?? [], $idxClose[$code] ?? []));
        }

        $pctCodes = $codes ? $codesOk / count($codes) * 100 : 0.0;
        $pctRows = $compared ? $good / $compared * 100 : 0.0;
        $gate1 = $pctCodes >= 95.0;
        $gate2 = $compared > 0 && $pctRows >= 99.0;

        ksort($problems);
        $summary = [
            'mode' => $mode,
            'total_codes' => count($codes),
            'codes_with_min_bars' => $codesOk,
            'pct_codes_min_bars' => round($pctCodes, 2),
            'bars_min' => $barCounts ? min($barCounts) : 0,
            'bars_median' => Sc0Support::median(array_values($barCounts)),
            'bars_max' => $barCounts ? max($barCounts) : 0,
            'rows_compared' => $compared,
            'rows_within_tolerance' => $good,
            'pct_rows_within_tolerance' => round($pctRows, 2),
            'tolerance_pct' => $tol,
            'gate_bars_pass' => $gate1,
            'gate_close_pass' => $gate2,
            'verdict' => ($gate1 && $gate2) ? 'LULUS' : 'GAGAL',
            'problem_codes' => $problems,
        ];

        $this->info('Verifikasi ['.$mode.']');
        $this->line(sprintf('Kode dengan >=%d bar: %d/%d = %.2f%% (gerbang >=95%%) -> %s', $minBars, $codesOk, count($codes), $pctCodes, $gate1 ? 'lulus' : 'GAGAL'));
        $this->line(sprintf('Baris selisih <%.2f%%: %d/%d = %.2f%% (gerbang >=99%%) -> %s', $tol, $good, $compared, $pctRows, $gate2 ? 'lulus' : 'GAGAL'));
        $this->line('Kode bermasalah: '.count($problems));
        foreach (array_slice($problems, 0, 30, true) as $code => $p) {
            $this->line('  '.$code.' '.json_encode($p));
        }
        $this->line('Hasil: '.$summary['verdict']);

        if ($this->option('json')) {
            file_put_contents((string) $this->option('json'), json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }
}
