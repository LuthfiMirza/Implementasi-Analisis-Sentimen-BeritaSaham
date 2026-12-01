<?php

namespace App\Services\Trading;

use App\Models\Stock;
use App\Models\Trade;
use Carbon\Carbon;

/**
 * Mencerminkan paper forward test pola A (jenuh jual) & B (hijau kuat) ke tabel trades
 * (protokol: docs/research/FORWARD_PATTERNS_PROTOCOL.md). Sumber evaluasi tetap
 * storage/app/forward_patterns/log.jsonl.
 *
 * Idempoten, dicocokkan per (strategy_label, ticker, entry_date):
 * - trade berstatus open/closed di output yang belum ada -> dibuat (is_real = false);
 * - trade yang di output sudah closed tapi di DB masih open -> ditutup di harga exit simulasi.
 * Status "signal" (menunggu entry besok) belum dibuat di /trades.
 */
class ForwardPatternTradeSyncService
{
    public const LABELS = ['pola_jenuh_jual', 'pola_hijau_kuat'];

    private const USER_ID = 2;

    /**
     * @return array{opened: int, closed: int, skipped: array<int, string>}
     */
    public function sync(array $latest): array
    {
        $opened = 0;
        $closed = 0;
        $skipped = [];

        foreach ($latest['trades'] ?? [] as $t) {
            $label = (string) ($t['strategy_label'] ?? '');
            if (! in_array($label, self::LABELS, true) || ! in_array($t['status'] ?? '', ['open', 'closed'], true)) {
                continue;
            }
            $ticker = (string) $t['ticker'];
            $trade = Trade::where('strategy_label', $label)->where('ticker', $ticker)
                ->whereDate('entry_date', $t['entry_date'])->first();

            if (! $trade) {
                $stock = Stock::where('code', $ticker)->first();
                if (! $stock) {
                    $skipped[] = "{$label}:{$ticker} (tidak ada di tabel stocks)";

                    continue;
                }
                $entry = (float) $t['entry_price'];
                $shares = (int) ($t['shares'] ?? 100);
                $patternName = $label === 'pola_jenuh_jual' ? 'Jenuh jual (A)' : 'Hijau kuat (B)';
                $trade = Trade::create([
                    'user_id' => self::USER_ID,
                    'stock_id' => $stock->id,
                    'ticker' => $ticker,
                    'direction' => 'long',
                    'signal_quality' => 'pola',
                    'entry_price' => round($entry, 2),
                    // Pola ini tanpa SL/target: keluar tetap di hari bursa ke-20. Kolom wajib diisi 0.
                    'stop_loss' => 0,
                    'target_1' => 0,
                    'lot_size' => $shares,
                    'quantity' => $shares,
                    'position_value' => round($shares * $entry, 2),
                    'status' => 'open',
                    'result' => 'open',
                    'entry_date' => $t['entry_date'],
                    'trade_date' => $t['entry_date'],
                    'is_real' => false,
                    'strategy_label' => $label,
                    'indicators_snapshot' => [
                        'signal_date' => $t['signal_date'], 'rsi_14' => $t['rsi'] ?? null,
                        'ret_1d_pct' => $t['ret_pct'] ?? null, 'vol_ratio_ma20' => $t['vol_x'] ?? null,
                        'ihsg_trend_on' => $t['ihsg_trend_on'] ?? null,
                    ],
                    'notes' => "PAPER — forward test pola {$patternName}, sinyal {$t['signal_date']}. Beli close besok, "
                        .'jual close hari bursa ke-20. Bukan transaksi riil. Protokol: docs/research/FORWARD_PATTERNS_PROTOCOL.md',
                ]);
                $opened++;
            }

            if (($t['status'] ?? '') === 'closed' && $trade->status === 'open') {
                $trade->close((float) $t['exit_price'], 'time_target', Carbon::parse($t['exit_date']));
                $closed++;
            }
        }

        return ['opened' => $opened, 'closed' => $closed, 'skipped' => $skipped];
    }
}
