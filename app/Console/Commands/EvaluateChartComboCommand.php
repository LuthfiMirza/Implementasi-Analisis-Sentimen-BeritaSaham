<?php

namespace App\Console\Commands;

use App\Services\Trading\ChartPatternDetector;
use App\Services\Trading\ChartShapeDetector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Uji gabungan sinyal KF1. Aturan dikunci di plan.md Fase PA5 SEBELUM dijalankan: pemicu naik (tembus resisten,
 * double bottom, segitiga tembus naik, bendera naik) + volume >= 1,5x rata-rata 20 candle + close di atas MA20 +
 * IHSG di atas penutupan kemarin. Beli di open candle berikutnya, jual di penutupan hari itu, biaya 0,4%,
 * dibandingkan dengan semua saham layak pada tanggal & jam yang sama. Hanya bar 15 menit.
 */
class EvaluateChartComboCommand extends EvaluateChartPatternsCommand
{
    public const TRIGGERS = ['break_up', 'double_bottom', 'triangle_up', 'bull_flag'];

    public const STAGES = [
        'pemicu' => 'Pemicu saja',
        'volume' => '+ volume 1,5x',
        'ma20' => '+ volume + di atas MA20',
        'kf1' => 'Lengkap (KF1): + IHSG naik',
    ];

    private const RULES_LOCKED = '2026-12-03';

    private const BARS = 20;

    private const VOLUME_RATIO = 1.5;

    private const MIN_SIGNALS = 100;

    private const MIN_T = 2.0;

    private const INDEX = 'COMPOSITE';

    protected $signature = 'patterns:evaluate-combo {--from= : hanya sinyal sejak tanggal ini} {--to= : data sampai tanggal ini} {--out= : file JSON hasil}';

    protected $description = 'Uji gabungan sinyal KF1 (pemicu naik + volume + MA20 + IHSG) terhadap beli acak, bar 15 menit';

    public function handle(ChartPatternDetector $detector, ChartShapeDetector $shapes): int
    {
        $from = $this->option('from') ?: '0000-00-00';
        $to = $this->option('to') ?: '9999-12-31';
        $now = Carbon::now('Asia/Jakarta');

        [$index, $previousClose] = $this->indexSeries($this->bars15m(self::INDEX, $to, $detector, $now));

        $signals = array_fill_keys(array_keys(self::STAGES), []);
        $base = [];
        $dates = [];
        $stocks = 0;

        $codes = DB::table('intraday_prices')->where('interval', '15m')->distinct()->orderBy('stock_code')->pluck('stock_code')
            ->reject(fn ($c) => in_array($c, [self::INDEX, 'IHSG', 'JKSE', '^JKSE'], true));

        foreach ($codes as $code) {
            $bars = $this->bars15m($code, $to, $detector, $now);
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

            $triggered = [];
            foreach ([...$detector->events($bars), ...$shapes->events($bars)] as $e) {
                if (in_array($e['code'], self::TRIGGERS, true)) {
                    $triggered[$e['i']] = true; // beberapa pemicu di candle yang sama dihitung satu
                }
            }
            ksort($triggered);

            foreach (array_keys($triggered) as $i) {
                if (! isset($forward[$i]) || $bars[$i]['raw_date'] < $from) {
                    continue;
                }
                $signal = ['key' => $bars[$i]['raw_time'], 'date' => $bars[$i]['raw_date'], 'code' => $code] + $forward[$i];
                $passed = [
                    'pemicu' => true,
                    'volume' => $this->volumeSurge($bars, $i),
                    'ma20' => $this->aboveAverage($bars, $i),
                    'kf1' => $this->indexUp($bars[$i], $index, $previousClose),
                ];
                foreach ($passed as $stage => $ok) {
                    if (! $ok) {
                        break; // bertahap: tiap tahap memuat syarat sebelumnya
                    }
                    $signals[$stage][] = $signal;
                }
            }
        }

        if ($signals['pemicu'] === []) {
            $this->warn('Tidak ada sinyal yang bisa dinilai pada data ini.');

            return self::SUCCESS;
        }

        ksort($dates);
        $result = [
            'aturan' => 'KF1', 'interval' => '15m', 'dijalankan' => $now->toDateTimeString(), 'aturan_dikunci' => self::RULES_LOCKED,
            'sejak' => $this->option('from'), 'periode' => [array_key_first($dates), array_key_last($dates)],
            'hari' => count($dates), 'saham' => $stocks, 'biaya_pct' => self::COST_PCT, 'tahap' => [],
        ];
        $table = [];
        foreach (self::STAGES as $stage => $label) {
            $row = ['nama' => $label, 'n' => count($signals[$stage]), 'saham' => count(array_unique(array_column($signals[$stage], 'code')))];
            foreach (['h4' => 0, 'eod' => 1] as $horizon => $col) {
                $row[$horizon] = $this->summarise($signals[$stage], $horizon, $col, $base);
            }
            $result['tahap'][$stage] = $row;
            $table[] = [$label, $row['n'], $row['eod']['bersih_pct'] ?? '-', $row['eod']['acak_bersih_pct'] ?? '-', $row['eod']['naik_pct'] ?? '-',
                $row['eod']['t_per_hari'] ?? '-', $row['h4']['bersih_pct'] ?? '-', $row['h4']['t_per_hari'] ?? '-'];
        }

        $final = $result['tahap']['kf1'];
        $result['syarat'] = [
            'n_minimal_'.self::MIN_SIGNALS => $final['n'] >= self::MIN_SIGNALS,
            'untung_setelah_biaya' => ($final['eod']['bersih_pct'] ?? -1) > 0,
            'kalahkan_acak_t_'.self::MIN_T => ($final['eod']['selisih_vs_acak_pct'] ?? 0) > 0 && ($final['eod']['t_per_hari'] ?? 0) >= self::MIN_T,
        ];
        $result['lulus'] = ! in_array(false, $result['syarat'], true);

        $out = $this->option('out') ?: base_path('output/research/pa5/result_15m.json');
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0775, true);
        }
        file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT));

        $this->line("Periode {$result['periode'][0]} s/d {$result['periode'][1]} | {$result['hari']} hari | {$stocks} saham | bar 15m");
        $this->table(['Tahap', 'n', 'Tutup hari bersih %', 'Acak bersih %', 'Naik %', 't', '4 bar bersih %', 't'], $table);
        foreach ($result['syarat'] as $name => $ok) {
            $this->line(($ok ? 'ya    ' : 'TIDAK ').$name);
        }
        $this->line($result['lulus'] ? 'KF1 LULUS uji ini; tetap wajib uji maju.' : 'KF1 TIDAK LULUS.');
        $this->line('Hasil: '.$out);

        return self::SUCCESS;
    }

    /** @return list<array<string, mixed>> candle 15 menit yang sudah selesai */
    private function bars15m(string $code, string $to, ChartPatternDetector $detector, Carbon $now): array
    {
        $rows = DB::table('intraday_prices')->where('stock_code', $code)->where('interval', '15m')
            ->where('bar_time', '<=', $to.' 23:59:59')->where('close', '>', 0)->where('open', '>', 0)
            ->orderBy('bar_time')->get(['bar_time', 'open', 'high', 'low', 'close', 'volume']);

        return $detector->closedBars($rows->map(fn ($r) => [
            'raw_time' => (string) $r->bar_time, 'raw_date' => substr((string) $r->bar_time, 0, 10),
            'open' => (float) $r->open, 'high' => max((float) $r->high, (float) $r->open, (float) $r->close),
            'low' => min((float) ($r->low ?: $r->close), (float) $r->open, (float) $r->close),
            'close' => (float) $r->close, 'volume' => (float) $r->volume,
        ])->all(), '15m', $now);
    }

    /**
     * @param  list<array<string, mixed>>  $bars
     * @return array{0: array<string, array<string, float>>, 1: array<string, float>} [tanggal => [jam => close]], [tanggal => close hari sebelumnya]
     */
    private function indexSeries(array $bars): array
    {
        $days = [];
        foreach ($bars as $b) {
            $days[$b['raw_date']][$b['raw_time']] = $b['close'];
        }
        $previous = [];
        $last = null;
        foreach ($days as $date => $closes) {
            if ($last !== null) {
                $previous[$date] = $last;
            }
            $last = $closes[array_key_last($closes)];
        }

        return [$days, $previous];
    }

    /** IHSG pada jam candle itu (bar terakhir <= jam tersebut) di atas penutupan hari bursa sebelumnya. */
    private function indexUp(array $bar, array $index, array $previousClose): bool
    {
        $date = $bar['raw_date'];
        if (! isset($previousClose[$date])) {
            return false;
        }
        $now = null;
        foreach ($index[$date] as $time => $close) {
            if ($time > $bar['raw_time']) {
                break;
            }
            $now = $close;
        }

        return $now !== null && $now > $previousClose[$date];
    }

    protected function volumeSurge(array $bars, int $i): bool
    {
        if ($i < self::BARS) {
            return false;
        }
        $average = array_sum(array_column(array_slice($bars, $i - self::BARS, self::BARS), 'volume')) / self::BARS;

        return $average > 0 && $bars[$i]['volume'] >= self::VOLUME_RATIO * $average;
    }

    protected function aboveAverage(array $bars, int $i): bool
    {
        return $i >= self::BARS - 1
            && $bars[$i]['close'] > array_sum(array_column(array_slice($bars, $i - self::BARS + 1, self::BARS), 'close')) / self::BARS;
    }

    /**
     * @param  list<array<string, mixed>>  $signals
     * @param  array<string, array{0: float, 1: float, 2: int}>  $base
     * @return array<string, mixed>|null
     */
    private function summarise(array $signals, string $horizon, int $col, array $base): ?array
    {
        if ($signals === []) {
            return null;
        }
        $returns = array_column($signals, $horizon);
        $byDate = [];
        foreach ($signals as $s) {
            $byDate[$s['date']][] = $s[$horizon] - $base[$s['key']][$col] / $base[$s['key']][2];
        }
        $daily = array_map(fn ($x) => array_sum($x) / count($x), array_values($byDate));
        $excess = array_merge(...array_values($byDate));
        $mean = array_sum($returns) / count($returns);
        $diff = array_sum($excess) / count($excess);

        return [
            'hari' => count($daily),
            'bersih_pct' => round($mean - self::COST_PCT, 3),
            'acak_bersih_pct' => round($mean - $diff - self::COST_PCT, 3),
            'naik_pct' => round(100 * count(array_filter($returns, fn ($r) => $r > 0)) / count($returns), 1),
            'selisih_vs_acak_pct' => round($diff, 3),
            't_per_hari' => $this->tStat($daily),
        ];
    }
}
