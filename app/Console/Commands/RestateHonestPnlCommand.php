<?php

namespace App\Console\Commands;

use App\Models\Trade;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/**
 * Fase R2-B: Recompute honest chronological 15m P&L for all closed forward paper trades
 * into dedicated `honest_*` columns WITHOUT overwriting any legacy columns (`exit_price`,
 * `pnl_percent`, `pnl_total`, `result`, `exit_date`) and WITHOUT touching `is_real = 1`
 * or `SIMULASI%` rows.
 */
class RestateHonestPnlCommand extends Command
{
    protected $signature = 'trades:restate-honest-pnl
        {--dry-run : Compute and display summary without writing to database (default unless --write is passed)}
        {--write : Persist computed honest_* columns to database}
        {--fee=0.8 : Round-trip transaction cost percentage (default 0.8%)}
        {--strategy= : Optional strategy_label filter (default: all forward strategies)}
        {--max-hold-days=10 : Safe trading-day cap when neither SL nor TS triggers}';

    protected $description = 'Restate closed forward paper trades into honest_* columns using exit_engine.py on 15m bars';

    public function handle(): int
    {
        $write = (bool) $this->option('write') && ! (bool) $this->option('dry-run');
        $feePct = (float) $this->option('fee');
        $strategyFilter = $this->option('strategy') ? strtolower(trim((string) $this->option('strategy'))) : null;
        $maxHoldDays = $this->option('max-hold-days') !== null && $this->option('max-hold-days') !== ''
            ? (int) $this->option('max-hold-days')
            : 10;

        $query = Trade::query()
            ->where('status', 'closed')
            ->where('is_real', false)
            ->where(function ($q) {
                $q->whereNull('notes')->orWhere('notes', 'not like', 'SIMULASI%');
            });

        if ($strategyFilter) {
            $query->where('strategy_label', $strategyFilter);
        }

        $trades = $query->orderBy('entry_date')->orderBy('id')->get();

        if ($trades->isEmpty()) {
            $this->info('Tidak ada trade forward paper (closed, is_real=0, non-SIMULASI) yang cocok.');

            return self::SUCCESS;
        }

        $tickers = $trades
            ->pluck('ticker')
            ->map(fn ($t) => strtoupper(trim((string) $t)))
            ->unique()
            ->values()
            ->all();

        $stockCodeCandidates = [];
        foreach ($tickers as $tk) {
            $stockCodeCandidates[] = $tk;
            $stockCodeCandidates[] = $tk.'.JK';
        }

        $minEntryDate = $trades->min('entry_date')?->toDateString() ?? '2026-08-01';

        $barRows = DB::table('intraday_prices')
            ->select(['stock_code', 'bar_time', 'open', 'high', 'low', 'close'])
            ->where('interval', '15m')
            ->whereIn('stock_code', $stockCodeCandidates)
            ->where('bar_time', '>=', $minEntryDate.' 00:00:00')
            ->orderBy('stock_code')
            ->orderBy('bar_time')
            ->get();

        $barsByTicker = [];
        foreach ($barRows as $row) {
            $cleanTicker = strtoupper(preg_replace('/\.JK$/i', '', (string) $row->stock_code));
            $barsByTicker[$cleanTicker][] = [
                (string) $row->bar_time,
                (float) $row->open,
                (float) $row->high,
                (float) $row->low,
                (float) $row->close,
            ];
        }

        $payload = [
            'fee_pct' => $feePct,
            'max_hold_days' => $maxHoldDays,
            'bars_by_ticker' => $barsByTicker,
            'trades' => $trades->map(fn (Trade $t) => [
                'id' => $t->id,
                'ticker' => strtoupper(trim((string) $t->ticker)),
                'strategy' => strtoupper((string) ($t->strategy_label ?: 'gabungan')),
                'entry_date' => $t->entry_date?->toDateString(),
                'entry_price' => (float) $t->entry_price,
                'old_result' => $t->result,
                'old_pnl_percent' => $t->pnl_percent !== null ? (float) $t->pnl_percent : null,
            ])->values()->all(),
        ];

        $python = env('PYTHON_BINARY', 'python3');
        $script = base_path('quant/drawdown_bounce_tracker/restate_honest_pnl.py');
        if (! is_file($script)) {
            $this->error("Script tidak ditemukan: {$script}");

            return self::FAILURE;
        }

        $proc = Process::timeout(120)
            ->input(json_encode($payload, JSON_UNESCAPED_SLASHES))
            ->run([$python, $script]);

        if (! $proc->successful()) {
            $this->error('Gagal menjalankan restate_honest_pnl.py: '.trim($proc->errorOutput()));

            return self::FAILURE;
        }

        $decoded = json_decode($proc->output(), true);
        if (! is_array($decoded) || ! isset($decoded['results']) || ! is_array($decoded['results'])) {
            $this->error('Output JSON dari restate_honest_pnl.py tidak valid.');

            return self::FAILURE;
        }

        $resultsById = [];
        foreach ($decoded['results'] as $r) {
            $resultsById[(int) $r['id']] = $r;
        }

        $now = Carbon::now();
        $summaryByStrategy = [];
        $updatedCount = 0;

        foreach ($trades as $trade) {
            $res = $resultsById[$trade->id] ?? null;
            if (! $res) {
                continue;
            }

            $strat = (string) ($trade->strategy_label ?: 'unknown');
            if (! isset($summaryByStrategy[$strat])) {
                $summaryByStrategy[$strat] = [
                    'n_total' => 0,
                    'n_15m' => 0,
                    'n_no15m' => 0,
                    'old_sum' => 0.0,
                    'gross_sum' => 0.0,
                    'net_sum' => 0.0,
                    'net_wins' => 0,
                    'net_gain' => 0.0,
                    'net_loss' => 0.0,
                    'flipped' => 0,
                ];
            }

            $summaryByStrategy[$strat]['n_total']++;

            if (($res['honest_method'] ?? null) === 'exit_engine_v1_15m' && $res['honest_pnl_percent_net'] !== null) {
                $oldPct = (float) ($trade->pnl_percent ?? 0.0);
                $grossPct = (float) $res['honest_pnl_percent'];
                $netPct = (float) $res['honest_pnl_percent_net'];

                $summaryByStrategy[$strat]['n_15m']++;
                $summaryByStrategy[$strat]['old_sum'] += $oldPct;
                $summaryByStrategy[$strat]['gross_sum'] += $grossPct;
                $summaryByStrategy[$strat]['net_sum'] += $netPct;
                if ($netPct > 0) {
                    $summaryByStrategy[$strat]['net_wins']++;
                    $summaryByStrategy[$strat]['net_gain'] += $netPct;
                } else {
                    $summaryByStrategy[$strat]['net_loss'] += abs($netPct);
                }
                if (($oldPct > 0) !== ($netPct > 0)) {
                    $summaryByStrategy[$strat]['flipped']++;
                }
            } else {
                $summaryByStrategy[$strat]['n_no15m']++;
            }

            if ($write) {
                // Strictly update ONLY honest_* columns; never overwrite legacy columns.
                DB::table('trades')
                    ->where('id', $trade->id)
                    ->where('is_real', false)
                    ->update([
                        'honest_exit_price' => $res['honest_exit_price'],
                        'honest_exit_at' => $res['honest_exit_at'],
                        'honest_result' => $res['honest_result'],
                        'honest_pnl_percent' => $res['honest_pnl_percent'],
                        'honest_pnl_percent_net' => $res['honest_pnl_percent_net'],
                        'honest_fee_pct' => $res['honest_fee_pct'],
                        'honest_method' => $res['honest_method'],
                        'honest_note' => $res['honest_note'],
                        'honest_computed_at' => $now,
                    ]);
                $updatedCount++;
            }
        }

        $tableRows = [];
        ksort($summaryByStrategy);
        foreach ($summaryByStrategy as $strat => $s) {
            $n15 = $s['n_15m'];
            $oldAvg = $n15 > 0 ? sprintf('%+.2f%%', $s['old_sum'] / $n15) : '—';
            $grossAvg = $n15 > 0 ? sprintf('%+.2f%%', $s['gross_sum'] / $n15) : '—';
            $netAvg = $n15 > 0 ? sprintf('%+.2f%%', $s['net_sum'] / $n15) : '—';
            $wr = $n15 > 0 ? sprintf('%.1f%%', $s['net_wins'] / $n15 * 100) : '—';
            $pf = $n15 > 0
                ? ($s['net_loss'] > 0 ? sprintf('%.2f', $s['net_gain'] / $s['net_loss']) : '∞')
                : '—';

            $tableRows[] = [
                $strat,
                $s['n_total'],
                $n15,
                $s['n_no15m'],
                $oldAvg,
                $grossAvg,
                $netAvg,
                $wr,
                $pf,
                $s['flipped'],
            ];
        }

        $this->table(
            ['Strategi', 'Total', '15m OK', 'No 15m', 'Lama Avg', 'Jujur Kotor', "Jujur Net (-{$feePct}%)", 'WR Net', 'PF Net', 'Berubah Arah'],
            $tableRows
        );

        if ($write) {
            $this->info("Selesai (--write): {$updatedCount} trade forward paper diperbarui kolom honest_* (kolom lama tidak diubah).");
        } else {
            $this->info("[DRY-RUN] {$trades->count()} trade dievaluasi tanpa menulis ke database. Jalankan dengan --write untuk menyimpan.");
        }

        return self::SUCCESS;
    }
}
