<?php

namespace App\Console\Commands;

use App\Models\SkippedSignal;
use App\Models\Trade;
use Illuminate\Console\Command;
use PDO;

/**
 * Fase R2-A: One-time (idempotent) backfill of historical skipped signals by comparing
 * detector tables in quant/drawdown_bounce_tracker/tracker.sqlite3 against forward
 * (non-SIMULASI) rows in MySQL `trades`.
 */
class BackfillSkippedSignalsCommand extends Command
{
    protected $signature = 'signals:backfill-skipped
        {--from=2026-08-12 : Earliest entry_date (inclusive) to inspect}
        {--sqlite= : Optional override path to tracker.sqlite3}
        {--dry-run : Report counts without writing to skipped_signals}';

    protected $description = 'Backfill skipped_signals from tracker.sqlite3 signals that never opened a Trade in MySQL';

    /** @var array<string, array{table: string, signal_type_col: ?string, default_signal_type: ?string}> */
    private const SOURCES = [
        'gabungan' => [
            'table' => 'signals',
            'signal_type_col' => 'signal_type',
            'default_signal_type' => 'ret2d',
        ],
        'momentum' => [
            'table' => 'momentum_signals',
            'signal_type_col' => null,
            'default_signal_type' => 'rsi14',
        ],
        'bottom_rebound' => [
            'table' => 'bottom_rebound_signals',
            'signal_type_col' => null,
            'default_signal_type' => 'rebound5pct',
        ],
        'bottom_to_top' => [
            'table' => 'tins_bottom_to_top_signals',
            'signal_type_col' => null,
            'default_signal_type' => 'bottom_to_top',
        ],
    ];

    public function handle(): int
    {
        $from = (string) $this->option('from');
        $dryRun = (bool) $this->option('dry-run');
        $sqlitePath = (string) ($this->option('sqlite') ?: base_path('quant/drawdown_bounce_tracker/tracker.sqlite3'));

        if (! is_file($sqlitePath)) {
            $this->error("File SQLite tidak ditemukan: {$sqlitePath}");

            return self::FAILURE;
        }

        $pdo = new PDO('sqlite:'.$sqlitePath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $existingTables = $pdo
            ->query("SELECT name FROM sqlite_master WHERE type='table'")
            ->fetchAll(PDO::FETCH_COLUMN);

        $totalInserted = 0;
        $totalSkippedFound = 0;
        $rows = [];

        foreach (self::SOURCES as $strategy => $meta) {
            $table = $meta['table'];
            if (! in_array($table, $existingTables, true)) {
                $this->warn("Tabel {$table} tidak ada di SQLite, dilewati.");

                continue;
            }

            $sigTypeSelect = $meta['signal_type_col']
                ? "{$meta['signal_type_col']} AS signal_type"
                : 'NULL AS signal_type';

            $stmt = $pdo->prepare(
                "SELECT ticker, trigger_date, entry_date, entry_price, {$sigTypeSelect}
                 FROM {$table}
                 WHERE entry_date >= :from
                 ORDER BY entry_date ASC, ticker ASC"
            );
            $stmt->execute([':from' => $from]);
            $signals = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Load existing forward (non-SIMULASI) trades for this strategy (including open/closed/real)
            $existingTradeKeys = Trade::query()
                ->where('strategy_label', $strategy)
                ->where(function ($q) {
                    $q->whereNull('notes')->orWhere('notes', 'not like', 'SIMULASI%');
                })
                ->whereDate('entry_date', '>=', $from)
                ->get(['ticker', 'entry_date'])
                ->map(fn (Trade $t) => strtoupper(trim($t->ticker)).'|'.$t->entry_date?->toDateString())
                ->flip()
                ->all();

            $matchedCount = 0;
            $missingCount = 0;
            $createdCount = 0;

            foreach ($signals as $sig) {
                $ticker = strtoupper(trim((string) $sig['ticker']));
                $entryDate = substr((string) $sig['entry_date'], 0, 10);
                $triggerDate = ! empty($sig['trigger_date']) ? substr((string) $sig['trigger_date'], 0, 10) : null;
                $entryPrice = (float) $sig['entry_price'];
                $signalType = ! empty($sig['signal_type'])
                    ? (string) $sig['signal_type']
                    : $meta['default_signal_type'];

                $key = "{$ticker}|{$entryDate}";
                if (isset($existingTradeKeys[$key])) {
                    $matchedCount++;

                    continue;
                }

                $missingCount++;
                $totalSkippedFound++;

                if (! $dryRun) {
                    $record = SkippedSignal::firstOrCreate(
                        [
                            'ticker' => $ticker,
                            'strategy_label' => $strategy,
                            'entry_date' => $entryDate,
                            'reason' => SkippedSignal::REASON_OTHER,
                        ],
                        [
                            'trigger_date' => $triggerDate,
                            'entry_price' => round($entryPrice, 2),
                            'signal_type' => $signalType ? mb_substr($signalType, 0, 32) : null,
                            'detail' => 'backfill: alasan pasti tidak tercatat',
                        ]
                    );

                    if ($record->wasRecentlyCreated) {
                        $createdCount++;
                        $totalInserted++;
                    }
                }
            }

            $rows[] = [
                $strategy,
                $table,
                count($signals),
                $matchedCount,
                $missingCount,
                $dryRun ? '(dry-run)' : $createdCount,
            ];
        }

        $this->table(
            ['Strategi', 'Tabel SQLite', 'Total Sinyal', 'Ada di Trades', 'Dilewati', 'Baru Disimpan'],
            $rows
        );

        $mode = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$mode}Selesai backfill skipped_signals sejak {$from}: {$totalSkippedFound} sinyal dilewati ditemukan, {$totalInserted} baris baru disimpan.");

        return self::SUCCESS;
    }
}
