<?php

namespace App\Console\Commands;

use App\Services\Trading\ChartPatternDetector;
use App\Services\Trading\ChartShapeDetector;
use Illuminate\Support\Carbon;

/**
 * Uji PA6: pemicu dan syarat KF1 yang sama pada candle HARIAN, saham ditahan beberapa hari. Aturan dikunci di
 * plan.md SEBELUM dijalankan. Masukan CSV disiapkan quant/research_pa6/export_daily.py.
 * Beli di open hari bursa berikutnya, jual di close hari ke-10, biaya 0,4%, dibandingkan dengan semua saham
 * layak pada tanggal sinyal yang sama. Karena masa tahan saling tumpang tindih, t dihitung per bulan.
 */
class EvaluateDailyComboCommand extends EvaluateChartComboCommand
{
    private const PRIMARY = 10;

    private const HOLDS = [5, 10, 20];

    private const LIQUIDITY = 20e9;

    private const LIQUIDITY_BARS = 20;

    private const JUMP = 0.35;   // perubahan close harian di atas ini = artefak data

    private const HALF = '2024-04-30';

    protected $signature = 'patterns:evaluate-daily {--prices= : CSV ticker,date,open,high,low,close,volume} {--index= : CSV date,close IHSG} {--out= : file JSON hasil}';

    protected $description = 'Uji pemicu gabungan KF1 pada candle harian (tahan 10 hari) terhadap beli acak';

    public function handle(ChartPatternDetector $detector, ChartShapeDetector $shapes): int
    {
        $prices = $this->option('prices') ?: base_path('output/research/pa6/input/prices.csv');
        $indexFile = $this->option('index') ?: base_path('output/research/pa6/input/ihsg.csv');
        if (! is_file($prices) || ! is_file($indexFile)) {
            $this->error('Masukan belum ada. Jalankan dulu: python3 quant/research_pa6/export_daily.py');

            return self::FAILURE;
        }
        $now = Carbon::now('Asia/Jakarta');
        $indexUp = $this->indexDays($indexFile);

        $stages = array_fill_keys(array_keys(self::STAGES), array_fill_keys(self::HOLDS, []));
        $triggers = array_fill_keys(self::TRIGGERS, []);
        $base = array_fill_keys(self::HOLDS, []);
        $stocks = [];
        $period = [];

        foreach ($this->readPrices($prices) as $ticker => $rows) {
            $bars = $detector->closedBars($rows, '1d', $now);
            $forward = $this->holdingReturns($bars);
            foreach ($forward as $i => $returns) {
                $date = $bars[$i]['raw_date'];
                $stocks[$ticker] = true;
                $period[$date] = true;
                foreach ($returns as $hold => $r) {
                    $base[$hold][$date] ??= [0.0, 0];
                    $base[$hold][$date][0] += $r;
                    $base[$hold][$date][1]++;
                }
            }
            if ($forward === []) {
                continue;
            }

            $found = [];
            foreach ([...$detector->events($bars), ...$shapes->events($bars)] as $e) {
                if (in_array($e['code'], self::TRIGGERS, true) && isset($forward[$e['i']])) {
                    $found[$e['i']][$e['code']] = true;
                }
            }
            ksort($found);

            foreach ($found as $i => $codes) {
                $date = $bars[$i]['raw_date'];
                $passed = [
                    'pemicu' => true,
                    'volume' => $this->volumeSurge($bars, $i),
                    'ma20' => $this->aboveAverage($bars, $i),
                    'kf1' => $indexUp[$date] ?? false,
                ];
                foreach ($forward[$i] as $hold => $r) {
                    $signal = ['date' => $date, 'ret' => $r, 'ticker' => $ticker];
                    foreach ($passed as $stage => $ok) {
                        if (! $ok) {
                            break;
                        }
                        $stages[$stage][$hold][] = $signal;
                    }
                    if ($hold === self::PRIMARY) {
                        foreach (array_keys($codes) as $code) {
                            $triggers[$code][] = $signal;
                        }
                    }
                }
            }
        }

        if ($stages['pemicu'][self::PRIMARY] === []) {
            $this->warn('Tidak ada sinyal yang bisa dinilai pada data ini.');

            return self::SUCCESS;
        }

        ksort($period);
        $result = [
            'aturan' => 'PA6', 'interval' => '1d', 'dijalankan' => $now->toDateTimeString(), 'aturan_dikunci' => '2026-12-03',
            'periode' => [array_key_first($period), array_key_last($period)], 'saham' => count($stocks),
            'biaya_pct' => self::COST_PCT, 'tahan_utama' => self::PRIMARY, 'batas_paruh' => self::HALF, 'tahap' => [], 'per_pemicu' => [],
        ];
        $table = [];
        foreach (self::STAGES as $stage => $label) {
            foreach (self::HOLDS as $hold) {
                $row = $this->monthly($stages[$stage][$hold], $base[$hold]);
                $result['tahap'][$stage]['nama'] = $label;
                $result['tahap'][$stage]['h'.$hold] = $row;
                $table[] = $this->tableRow($label, $hold, $row);
            }
        }
        foreach ($triggers as $code => $signals) {
            $row = $this->monthly($signals, $base[self::PRIMARY]);
            $result['per_pemicu'][$code] = $row;
            $table[] = $this->tableRow('hanya '.$code, self::PRIMARY, $row);
        }

        $final = $result['tahap']['kf1']['h'.self::PRIMARY];
        $result['syarat'] = [
            'n_minimal_100' => ($final['n'] ?? 0) >= 100,
            'untung_setelah_biaya' => ($final['bersih_pct'] ?? -1) > 0,
            'kalahkan_acak_t_2' => ($final['selisih_vs_acak_pct'] ?? 0) > 0 && ($final['t_per_bulan'] ?? 0) >= 2.0,
            'positif_dua_paruh' => ($final['selisih_paruh_1_pct'] ?? 0) > 0 && ($final['selisih_paruh_2_pct'] ?? 0) > 0,
        ];
        $result['lulus'] = ! in_array(false, $result['syarat'], true);

        $out = $this->option('out') ?: base_path('output/research/pa6/result_daily.json');
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0775, true);
        }
        file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT));

        $this->line("Periode {$result['periode'][0]} s/d {$result['periode'][1]} | {$result['saham']} saham | candle harian");
        $this->table(['Tahap', 'Tahan', 'n', 'Bersih %', 'Acak bersih %', 'Naik %', 'Selisih', 't bulanan', 'Paruh 1', 'Paruh 2'], $table);
        foreach ($result['syarat'] as $name => $ok) {
            $this->line(($ok ? 'ya    ' : 'TIDAK ').$name);
        }
        $this->line($result['lulus'] ? 'LULUS uji ini; tetap wajib uji maju.' : 'TIDAK LULUS.');
        $this->line('Hasil: '.$out);

        return self::SUCCESS;
    }

    /** @return iterable<string, list<array<string, mixed>>> */
    private function readPrices(string $file): iterable
    {
        $handle = fopen($file, 'r');
        $header = fgetcsv($handle, escape: '');
        $stocks = [];
        while (($line = fgetcsv($handle, escape: '')) !== false) {
            $r = array_combine($header, $line);
            $open = (float) $r['open'];
            $close = (float) $r['close'];
            if ($open <= 0 || $close <= 0) {
                continue;
            }
            $date = substr($r['date'], 0, 10);
            $stocks[$r['ticker']][$date] = ['time' => $date, 'raw_date' => $date, 'open' => $open, 'close' => $close,
                'high' => max((float) $r['high'], $open, $close), 'low' => min((float) $r['low'] ?: $close, $open, $close),
                'volume' => (float) $r['volume']];
        }
        fclose($handle);
        ksort($stocks);

        foreach ($stocks as $ticker => $days) {
            ksort($days);
            yield $ticker => array_values($days);
        }
    }

    /** @return array<string, bool> tanggal => IHSG ditutup di atas hari bursa sebelumnya */
    private function indexDays(string $file): array
    {
        $handle = fopen($file, 'r');
        $header = fgetcsv($handle, escape: '');
        $closes = [];
        while (($line = fgetcsv($handle, escape: '')) !== false) {
            $r = array_combine($header, $line);
            $closes[substr($r['date'], 0, 10)] = (float) $r['close'];
        }
        fclose($handle);
        ksort($closes);

        $up = [];
        $previous = null;
        foreach ($closes as $date => $close) {
            $up[$date] = $previous !== null && $close > $previous;
            $previous = $close;
        }

        return $up;
    }

    /**
     * Return (%) per masa tahan: beli open hari berikutnya, jual close hari ke-N. Hanya hari yang layak.
     *
     * @param  list<array<string, mixed>>  $bars
     * @return array<int, array<int, float>>
     */
    private function holdingReturns(array $bars): array
    {
        $n = count($bars);
        $jumps = [0];
        for ($k = 1; $k < $n; $k++) {
            $jumps[$k] = $jumps[$k - 1] + (abs($bars[$k]['close'] / $bars[$k - 1]['close'] - 1) > self::JUMP ? 1 : 0);
        }

        $out = [];
        for ($i = self::LIQUIDITY_BARS; $i < $n - 1; $i++) {
            $value = 0.0;
            for ($k = $i - self::LIQUIDITY_BARS; $k < $i; $k++) {
                $value += $bars[$k]['close'] * $bars[$k]['volume'];
            }
            if ($value / self::LIQUIDITY_BARS < self::LIQUIDITY || $bars[$i + 1]['volume'] <= 0) {
                continue;
            }
            foreach (self::HOLDS as $hold) {
                $exit = $i + $hold;
                if ($exit >= $n || $jumps[$exit] - $jumps[$i - self::LIQUIDITY_BARS] > 0) {
                    continue;
                }
                $out[$i][$hold] = ($bars[$exit]['close'] / $bars[$i + 1]['open'] - 1) * 100;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{date: string, ret: float, ticker: string}>  $signals
     * @param  array<string, array{0: float, 1: int}>  $base
     * @return array<string, mixed>
     */
    private function monthly(array $signals, array $base): array
    {
        if ($signals === []) {
            return ['n' => 0];
        }
        $months = [];
        $halves = [1 => [], 2 => []];
        $excess = [];
        foreach ($signals as $s) {
            $diff = $s['ret'] - $base[$s['date']][0] / $base[$s['date']][1];
            $excess[] = $diff;
            $months[substr($s['date'], 0, 7)][] = $diff;
            $halves[$s['date'] <= self::HALF ? 1 : 2][] = $diff;
        }
        $average = fn (array $x) => $x === [] ? null : array_sum($x) / count($x);
        $mean = $average(array_column($signals, 'ret'));
        $diff = $average($excess);
        $half = fn (int $h) => $halves[$h] === [] ? null : round($average($halves[$h]), 3);
        $monthly = array_values(array_map($average, $months));

        return [
            'n' => count($signals),
            'saham' => count(array_unique(array_column($signals, 'ticker'))),
            'bulan' => count($months),
            'bersih_pct' => round($mean - self::COST_PCT, 3),
            'acak_bersih_pct' => round($mean - $diff - self::COST_PCT, 3),
            'naik_pct' => round(100 * count(array_filter($signals, fn ($s) => $s['ret'] > 0)) / count($signals), 1),
            'selisih_vs_acak_pct' => round($diff, 3),
            't_per_bulan' => $this->tStat($monthly),
            'selisih_bulan_biasa_pct' => round($average($monthly), 3),   // tiap bulan berbobot sama
            'bulan_unggul' => count(array_filter($monthly, fn ($m) => $m > 0)),
            'selisih_paruh_1_pct' => $half(1),
            'selisih_paruh_2_pct' => $half(2),
        ];
    }

    private function tableRow(string $label, int $hold, array $row): array
    {
        return [$label, $hold.' hari', $row['n'], $row['bersih_pct'] ?? '-', $row['acak_bersih_pct'] ?? '-', $row['naik_pct'] ?? '-',
            $row['selisih_vs_acak_pct'] ?? '-', $row['t_per_bulan'] ?? '-', $row['selisih_paruh_1_pct'] ?? '-', $row['selisih_paruh_2_pct'] ?? '-'];
    }
}
