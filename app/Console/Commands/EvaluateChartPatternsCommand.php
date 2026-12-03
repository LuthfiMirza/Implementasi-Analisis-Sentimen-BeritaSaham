<?php

namespace App\Console\Commands;

use App\Services\Trading\ChartPatternDetector;
use App\Services\Trading\ChartShapeDetector;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Apakah label "Pola" dan "Bentuk" di chart lebih baik daripada beli acak? Detektor yang SAMA dengan chart dijalankan
 * point-in-time pada arsip intraday. Beli di open candle berikutnya (hari yang sama), dilihat 4 candle
 * kemudian dan di penutupan hari itu, lalu dibandingkan dengan SEMUA saham layak yang "dibeli" pada tanggal
 * dan jam yang sama. t dihitung per tanggal (sinyal sehari saling berkorelasi).
 */
class EvaluateChartPatternsCommand extends Command
{
    private const RULES_LOCKED = '2026-12-03';

    protected const COST_PCT = 0.4;

    private const MIN_VALUE = 20e9; // rata-rata nilai transaksi hari-hari SEBELUMNYA

    protected $signature = 'patterns:evaluate {--interval=15m : 5m atau 15m} {--from= : hanya sinyal sejak tanggal ini} {--out= : file JSON hasil}';

    protected $description = 'Bandingkan hasil setelah tiap label pola otomatis dengan beli acak pada tanggal & jam yang sama';

    public function handle(ChartPatternDetector $detector, ChartShapeDetector $shapes): int
    {
        $interval = $this->option('interval') === '5m' ? '5m' : '15m';
        $from = $this->option('from') ?: '0000-00-00';
        $now = Carbon::now('Asia/Jakarta');

        $signals = [];                  // [code => list<[date, hm, h4, eod]>]
        $base = [];                     // [date hm => [sum4, sumEod, n]]
        $stocks = 0;
        $dates = [];

        $codes = DB::table('intraday_prices')->where('interval', $interval)->distinct()->orderBy('stock_code')->pluck('stock_code')
            ->reject(fn ($c) => in_array($c, ['IHSG', 'JKSE', '^JKSE'], true));

        foreach ($codes as $code) {
            $rows = DB::table('intraday_prices')->where('stock_code', $code)->where('interval', $interval)
                ->where('close', '>', 0)->where('open', '>', 0)->orderBy('bar_time')->get(['bar_time', 'open', 'high', 'low', 'close', 'volume']);
            $bars = $detector->closedBars($rows->map(fn ($r) => [
                'raw_time' => (string) $r->bar_time, 'raw_date' => substr((string) $r->bar_time, 0, 10),
                'open' => (float) $r->open, 'high' => max((float) $r->high, (float) $r->open, (float) $r->close),
                'low' => min((float) ($r->low ?: $r->close), (float) $r->open, (float) $r->close),
                'close' => (float) $r->close, 'volume' => (float) $r->volume,
            ])->all(), $interval, $now);

            $forward = $this->forwardReturns($bars);
            if ($forward === []) {
                continue;
            }
            $stocks++;
            foreach ($forward as $i => $f) {
                $key = $bars[$i]['raw_time'];
                $base[$key] ??= [0.0, 0.0, 0];
                $base[$key][0] += $f['h4'];
                $base[$key][1] += $f['eod'];
                $base[$key][2]++;
                $dates[$bars[$i]['raw_date']] = true;
            }
            foreach ([...$detector->events($bars), ...$shapes->events($bars)] as $e) {
                if (isset($forward[$e['i']]) && $bars[$e['i']]['raw_date'] >= $from) {
                    $signals[$e['code']][] = ['key' => $bars[$e['i']]['raw_time'], 'date' => $bars[$e['i']]['raw_date']] + $forward[$e['i']];
                }
            }
        }

        if ($signals === []) {
            $this->warn('Tidak ada sinyal yang bisa dinilai pada data ini.');

            return self::SUCCESS;
        }

        ksort($dates);
        $result = [
            'interval' => $interval, 'dijalankan' => $now->toDateTimeString(), 'aturan_dikunci' => self::RULES_LOCKED,
            'sejak' => $this->option('from'), 'periode' => [array_key_first($dates), array_key_last($dates)],
            'hari' => count($dates), 'saham' => $stocks, 'biaya_pct' => self::COST_PCT, 'pola' => [],
        ];
        $table = [];
        foreach (ChartPatternDetector::PATTERNS + ChartShapeDetector::NAMES as $code => [, $name, $side]) {
            if (empty($signals[$code])) {
                continue;
            }
            $row = ['nama' => $name, 'arah_buku' => $side, 'n' => count($signals[$code])];
            foreach (['h4' => 0, 'eod' => 1] as $horizon => $col) {
                $returns = array_column($signals[$code], $horizon);
                $byDate = [];
                foreach ($signals[$code] as $s) {
                    $byDate[$s['date']][] = $s[$horizon] - $base[$s['key']][$col] / $base[$s['key']][2];
                }
                $daily = array_map(fn ($x) => array_sum($x) / count($x), array_values($byDate));
                $all = array_merge(...array_values($byDate));
                $row[$horizon] = [
                    'hari' => count($daily),
                    'rata2_pct' => round(array_sum($returns) / count($returns), 3),
                    'bersih_pct' => round(array_sum($returns) / count($returns) - self::COST_PCT, 3),
                    'naik_pct' => round(100 * count(array_filter($returns, fn ($r) => $r > 0)) / count($returns), 1),
                    'selisih_vs_acak_pct' => round(array_sum($all) / count($all), 3),
                    't_per_hari' => $this->tStat($daily),
                ];
            }
            $result['pola'][$code] = $row;
            $table[] = [$name, $side, $row['n'], $row['h4']['rata2_pct'], $row['h4']['selisih_vs_acak_pct'], $row['h4']['t_per_hari'],
                $row['eod']['rata2_pct'], $row['eod']['selisih_vs_acak_pct'], $row['eod']['t_per_hari']];
        }

        $out = $this->option('out') ?: base_path("output/research/pa1/result_{$interval}.json");
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0775, true);
        }
        file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT));

        $this->line("Periode {$result['periode'][0]} s/d {$result['periode'][1]} | {$result['hari']} hari | {$stocks} saham | bar {$interval}");
        $this->table(['Pola', 'Arah buku', 'n', '4 bar %', 'vs acak', 't', 'Tutup hari %', 'vs acak', 't'], $table);
        $this->line('Biaya beli-jual sekitar '.self::COST_PCT.'% belum dipotong dari kolom %. Hasil: '.$out);

        return self::SUCCESS;
    }

    /**
     * Return (%) bila beli di open candle berikutnya pada hari yang sama. Hanya candle dari saham yang likuid
     * menurut hari-hari sebelumnya.
     *
     * @param  list<array<string, mixed>>  $bars
     * @return array<int, array{h4: float, eod: float}>
     */
    protected function forwardReturns(array $bars): array
    {
        $days = [];
        foreach ($bars as $i => $b) {
            $days[$b['raw_date']][] = $i;
        }

        $out = [];
        $values = [];
        foreach ($days as $index) {
            $recent = array_slice($values, -20);
            if (count($recent) >= 5 && array_sum($recent) / count($recent) >= self::MIN_VALUE) {
                $last = count($index) - 1;
                for ($k = 0; $k < $last; $k++) {
                    $entry = $bars[$index[$k + 1]]['open'];
                    $out[$index[$k]] = [
                        'h4' => ($bars[$index[min($k + 4, $last)]]['close'] / $entry - 1) * 100,
                        'eod' => ($bars[$index[$last]]['close'] / $entry - 1) * 100,
                    ];
                }
            }
            $values[] = array_sum(array_map(fn ($i) => $bars[$i]['close'] * $bars[$i]['volume'], $index));
        }

        return $out;
    }

    /** @param list<float> $daily */
    protected function tStat(array $daily): ?float
    {
        $n = count($daily);
        if ($n < 3) {
            return null;
        }
        $mean = array_sum($daily) / $n;
        $variance = array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $daily)) / ($n - 1);

        return $variance > 1e-12 ? round($mean / sqrt($variance / $n), 2) : null;
    }
}
