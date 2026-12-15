<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Paper forward test RB2: saham gap turun >=3% dibeli 09:15, dijual penutupan hari bursa berikutnya (protokol terkunci:
 * docs/research/FORWARD_GAP_REVERSAL_PROTOCOL.md). PAPER saja: tidak menyentuh trades/order/Telegram.
 * Baris log ditulis setelah hari D+1 lengkap; idempotent per tanggal; append-only.
 */
class RunForwardGapReversalCommand extends Command
{
    public const START = '2026-12-16';
    public const FEE = 0.8;
    public const TOP = 10;
    public const GAP = -3.0;
    public const MIN_VALUE = 2_000_000_000;

    protected $signature = 'research:forward-gap-reversal {--dry-run : Hitung & tampilkan saja, jangan tulis log}';

    protected $description = 'Paper forward test RB2: gap turun >=3%, beli 09:15, jual penutupan besok';

    public function handle(): int
    {
        if (! Schema::hasTable('intraday_prices')) {
            $this->error('Tabel intraday_prices belum ada.');

            return self::FAILURE;
        }

        $logPath = storage_path('app/forward_gap_reversal/log.jsonl');
        $done = [];
        if (is_file($logPath)) {
            foreach (file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
                $r = json_decode($l, true);
                if (is_array($r) && isset($r['date'])) {
                    $done[$r['date']] = true;
                }
            }
        }

        // Muat semua bar sejak (mulai - 20 hari): per saham -> per hari -> bar.
        $bars = DB::table('intraday_prices')->where('interval', '15m')
            ->where('bar_time', '>=', Carbon::parse(self::START)->subDays(20)->toDateString().' 00:00:00')
            ->whereRaw('MINUTE(bar_time) % 15 = 0 AND SECOND(bar_time) = 0')
            ->whereRaw("TIME(bar_time) BETWEEN '09:00:00' AND '16:00:00'")
            ->where('stock_code', '!=', 'COMPOSITE')
            ->orderBy('stock_code')->orderBy('bar_time')
            ->get(['stock_code', 'bar_time', 'open', 'close', 'volume'])->groupBy('stock_code');

        $days = [];   // stock => date => rows (hanya hari lengkap >=20 bar)
        $count = [];  // date => jumlah saham lengkap
        foreach ($bars as $code => $rows) {
            foreach ($rows->groupBy(fn ($r) => substr($r->bar_time, 0, 10)) as $d => $dr) {
                if ($dr->count() >= 20) {
                    $days[$code][$d] = $dr->values();
                    $count[$d] = ($count[$d] ?? 0) + 1;
                }
            }
        }
        $dates = array_keys(array_filter($count, fn ($n) => $n >= 50));
        sort($dates);

        $newRows = [];
        $pending = [];
        foreach ($dates as $i => $d) {
            if ($d < self::START || isset($done[$d])) {
                continue;
            }
            $next = $dates[$i + 1] ?? null;
            $res = $this->evaluate($days, $d, $next);
            if ($next === null) {
                $pending = $res['picks'];
                $this->info("$d: ".count($res['picks']).' kandidat, menunggu penutupan hari berikutnya.');

                continue;
            }
            $newRows[$d] = $res;
            $this->info("$d: ".count($res['picks']).' kandidat'.($res['picks'] ? ', net rata-rata '.round(array_sum(array_column($res['picks'], 'net_pct')) / count($res['picks']), 2).'%' : '').", universe {$res['universe_n']}");
        }

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        File::ensureDirectoryExists(dirname($logPath));
        foreach ($newRows as $d => $x) {
            // Baris penanda hari tanpa kandidat (ticker null) supaya hari itu tercatat sebagai diproses.
            $list = $x['picks'] ?: [['ticker' => null]];
            foreach ($list as $p) {
                file_put_contents($logPath, json_encode($p + ['date' => $d, 'exit_date' => $x['exit_date'],
                    'universe_n' => $x['universe_n'], 'universe_ret' => round($x['universe_ret'], 4)], JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
            }
        }
        File::ensureDirectoryExists(base_path('output/forward_gap_reversal'));
        file_put_contents(base_path('output/forward_gap_reversal/latest.json'), json_encode([
            'data_date' => end($dates) ?: null, 'generated_at' => now()->toIso8601String(), 'pending' => $pending,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /** @return array{picks: list<array<string,mixed>>, universe_n: int, universe_ret: float, exit_date: ?string} */
    private function evaluate(array $days, string $d, ?string $next): array
    {
        $univ = [];
        foreach ($days as $code => $byDay) {
            $today = $byDay[$d] ?? null;
            if (! $today || substr($today[0]->bar_time, 11, 5) !== '09:00' || $today->count() < 3) {
                continue;
            }
            $prev = array_filter($byDay, fn ($v, $k) => $k < $d, ARRAY_FILTER_USE_BOTH);
            ksort($prev);
            if (count($prev) < 5) {
                continue;
            }
            $vals = array_map(fn ($rows) => $rows->sum(fn ($r) => (float) $r->close * (float) $r->volume), array_slice($prev, -10));
            sort($vals);
            $mid = count($vals);
            $median = $mid % 2 ? $vals[intdiv($mid, 2)] : ($vals[$mid / 2 - 1] + $vals[$mid / 2]) / 2;
            $pc = (float) end($prev)->last()->close;
            if ($pc <= 0 || $median < self::MIN_VALUE) {
                continue;
            }
            $entry = (float) $today[1]->open;
            $exit = $next && isset($byDay[$next]) ? (float) $byDay[$next]->last()->close : null;
            if ($entry <= 0 || ($next && ($exit === null || $exit <= 0))) {
                continue;
            }
            $univ[$code] = ['gap' => ((float) $today[0]->open / $pc - 1) * 100, 'entry' => $entry, 'exit' => $exit];
        }

        $cand = array_filter($univ, fn ($u) => $u['gap'] <= self::GAP && $u['gap'] > -35);
        uksort($cand, fn ($a, $b) => $cand[$a]['gap'] <=> $cand[$b]['gap'] ?: strcmp($a, $b));
        $picks = [];
        $rank = 0;
        foreach (array_slice($cand, 0, self::TOP, true) as $code => $u) {
            $row = ['ticker' => $code, 'rank' => ++$rank, 'gap_pct' => round($u['gap'], 3), 'entry' => $u['entry']];
            if ($u['exit'] !== null) {
                $g = ($u['exit'] / $u['entry'] - 1) * 100;
                $row += ['exit' => $u['exit'], 'gross_pct' => round($g, 3), 'net_pct' => round($g - self::FEE, 3)];
            }
            $picks[] = $row;
        }
        $rets = array_filter(array_map(fn ($u) => $u['exit'] ? ($u['exit'] / $u['entry'] - 1) * 100 : null, $univ), fn ($x) => $x !== null);

        return ['picks' => $picks, 'universe_n' => count($univ), 'universe_ret' => $rets ? array_sum($rets) / count($rets) : 0.0, 'exit_date' => $next];
    }
}
