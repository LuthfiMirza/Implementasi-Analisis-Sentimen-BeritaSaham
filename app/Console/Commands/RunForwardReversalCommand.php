<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Paper forward test RB1: beli 10 saham yang paling turun di bar 15 menit pertama (protokol terkunci:
 * docs/research/FORWARD_REVERSAL_BAR1_PROTOCOL.md). PAPER saja: tidak menyentuh trades/order/Telegram.
 * Menambal hari yang terlewat sejak tanggal mulai; idempotent per tanggal; log append-only.
 */
class RunForwardReversalCommand extends Command
{
    public const START = '2026-12-16';
    public const FEE = 0.8;
    public const TOP = 10;

    protected $signature = 'research:forward-reversal {--dry-run : Hitung & tampilkan saja, jangan tulis log}';

    protected $description = 'Paper forward test RB1: 10 saham paling turun di bar pertama, beli 09:15 jual penutupan';

    public function handle(): int
    {
        if (! Schema::hasTable('intraday_prices')) {
            $this->error('Tabel intraday_prices belum ada.');

            return self::FAILURE;
        }

        $logPath = storage_path('app/forward_reversal/log.jsonl');
        $done = [];
        if (is_file($logPath)) {
            foreach (file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
                $r = json_decode($l, true);
                if (is_array($r) && isset($r['date'])) {
                    $done[$r['date']] = true;
                }
            }
        }

        $dates = DB::table('intraday_prices')->where('interval', '15m')
            ->where('bar_time', '>=', self::START.' 00:00:00')
            ->selectRaw('DATE(bar_time) d')->distinct()->orderBy('d')->pluck('d')->all();

        $new = [];
        foreach ($dates as $d) {
            if (isset($done[$d])) {
                continue;
            }
            $rows = $this->pickFor($d);
            if ($rows === null) {
                $this->warn("$d: data belum final/cukup, dilewati.");

                continue;
            }
            $new[$d] = $rows;
            $this->info("$d: ".count($rows['picks']).' saham, net rata-rata '.round($rows['avg_net'], 2).'%, pasar '.round($rows['universe_gross'], 2).'% kotor');
        }

        if ($this->option('dry-run') || $new === []) {
            return self::SUCCESS;
        }

        File::ensureDirectoryExists(dirname($logPath));
        foreach ($new as $d => $x) {
            foreach ($x['picks'] as $p) {
                file_put_contents($logPath, json_encode($p + ['date' => $d, 'universe_n' => $x['universe_n'],
                    'universe_gross' => round($x['universe_gross'], 4)], JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
            }
        }
        $last = array_key_last($new);
        File::ensureDirectoryExists(base_path('output/forward_reversal'));
        file_put_contents(base_path('output/forward_reversal/latest.json'), json_encode([
            'data_date' => $last, 'generated_at' => now()->toIso8601String(), 'days_logged' => count($done) + count($new),
            'picks' => $new[$last]['picks'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /** @return array<string,mixed>|null null = hari belum lengkap (mis. libur atau arsip belum jalan) */
    private function pickFor(string $d): ?array
    {
        $from = Carbon::parse($d)->subDays(20)->toDateString();
        $bars = DB::table('intraday_prices')->where('interval', '15m')
            ->whereBetween('bar_time', [$from.' 00:00:00', $d.' 23:59:59'])
            ->whereRaw('MINUTE(bar_time) % 15 = 0 AND SECOND(bar_time) = 0')
            ->whereRaw("TIME(bar_time) BETWEEN '09:00:00' AND '16:00:00'")
            ->where('stock_code', '!=', 'COMPOSITE')
            ->orderBy('stock_code')->orderBy('bar_time')
            ->get(['stock_code', 'bar_time', 'open', 'close', 'volume'])->groupBy('stock_code');

        $univ = [];
        foreach ($bars as $code => $rows) {
            $byDay = $rows->groupBy(fn ($r) => substr($r->bar_time, 0, 10));
            $today = $byDay->get($d);
            if (! $today || $today->count() < 20 || substr($today[0]->bar_time, 11, 5) !== '09:00' || $today->count() < 3) {
                continue;
            }
            $prevDays = $byDay->filter(fn ($v, $k) => $k < $d && $v->count() >= 20)->sortKeys();
            if ($prevDays->isEmpty()) {
                continue;
            }
            $pc = (float) $prevDays->last()->last()->close;
            $v0 = $prevDays->slice(-10)->map(fn ($v) => substr($v[0]->bar_time, 11, 5) === '09:00' ? (float) $v[0]->volume : null)->filter(fn ($x) => $x !== null);
            if ($pc <= 0 || $v0->count() < 7 || $v0->avg() <= 0) {
                continue;
            }
            $entry = (float) $today[1]->open;
            $exit = (float) $today->last()->close;
            if ($entry <= 0 || $exit <= 0) {
                continue;
            }
            $univ[$code] = ['bar1_ret' => ((float) $today[0]->close / $pc - 1) * 100, 'entry' => $entry, 'exit' => $exit];
        }

        if (count($univ) < 50) {
            return null;
        }
        uksort($univ, fn ($a, $b) => $univ[$a]['bar1_ret'] <=> $univ[$b]['bar1_ret'] ?: strcmp($a, $b));
        $gross = fn (array $u) => ($u['exit'] / $u['entry'] - 1) * 100;
        $picks = [];
        $rank = 0;
        foreach (array_slice($univ, 0, self::TOP, true) as $code => $u) {
            $g = $gross($u);
            $picks[] = ['ticker' => $code, 'rank' => ++$rank, 'bar1_ret' => round($u['bar1_ret'], 3), 'entry' => $u['entry'],
                'exit' => $u['exit'], 'gross_pct' => round($g, 3), 'net_pct' => round($g - self::FEE, 3)];
        }

        return ['picks' => $picks, 'universe_n' => count($univ), 'universe_gross' => array_sum(array_map($gross, $univ)) / count($univ),
            'avg_net' => array_sum(array_column($picks, 'net_pct')) / count($picks)];
    }
}
