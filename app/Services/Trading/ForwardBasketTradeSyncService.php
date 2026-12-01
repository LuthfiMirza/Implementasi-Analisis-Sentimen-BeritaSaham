<?php

namespace App\Services\Trading;

use App\Models\Stock;
use App\Models\Trade;
use Carbon\Carbon;

/**
 * Mencerminkan portofolio paper forward test keranjang momentum (FWD-R6 & FWD-R6A) ke tabel trades
 * supaya tampil di /trades. Sumber kebenaran evaluasi tetap storage/app/forward_basket/log.jsonl
 * (lihat amandemen di docs/research/FORWARD_BASKET_PROTOCOL.md). Semua baris berlabel paper
 * (is_real = false) dan strategy_label sendiri.
 *
 * Idempoten: dibanding isi portofolio terbaru (output/forward_basket/latest.json):
 * - saham dipegang tapi belum ada trade open  -> buat trade open;
 * - trade open tapi saham sudah tidak dipegang -> tutup di harga jual terakhir dari riwayat events.
 * Perubahan porsi (rebalance parsial / rem eksposur 50%) tidak membuat baris baru.
 */
class ForwardBasketTradeSyncService
{
    public const LABELS = ['FWD-R6' => 'basket_r6', 'FWD-R6A' => 'basket_r6a'];

    private const USER_ID = 2;

    /**
     * @return array{opened: int, closed: int, skipped: array<int, string>}
     */
    public function sync(array $latest): array
    {
        $opened = 0;
        $closed = 0;
        $skipped = [];

        foreach (self::LABELS as $portfolio => $label) {
            $p = $latest['portfolios'][$portfolio] ?? null;
            if (! is_array($p)) {
                continue;
            }
            $holdings = $p['holdings'] ?? [];
            $events = $p['events'] ?? [];

            $open = Trade::where('strategy_label', $label)->where('status', 'open')->get()->keyBy('ticker');

            foreach ($holdings as $ticker => $h) {
                if ($open->has($ticker)) {
                    continue;
                }
                $stock = Stock::where('code', $ticker)->first();
                if (! $stock) {
                    $skipped[] = "{$label}:{$ticker} (tidak ada di tabel stocks)";

                    continue;
                }
                $entry = (float) ($h['avg_entry_price'] ?? $h['price']);
                $shares = (int) floor((float) $h['shares']);
                $entryDate = $h['entry_date'] ?? $p['data_date'];
                Trade::create([
                    'user_id' => self::USER_ID,
                    'stock_id' => $stock->id,
                    'ticker' => $ticker,
                    'direction' => 'long',
                    'signal_quality' => 'basket',
                    'entry_price' => round($entry, 2),
                    // Strategi keranjang tidak memakai SL/target per saham; diisi nilai referensi
                    // (kolom wajib). Keluar hanya lewat rebalance bulanan / filter tren IHSG.
                    'stop_loss' => 0,
                    'target_1' => 0,
                    'lot_size' => $shares,
                    'quantity' => $shares,
                    'position_value' => round($shares * $entry, 2),
                    'status' => 'open',
                    'result' => 'open',
                    'entry_date' => $entryDate,
                    'trade_date' => $entryDate,
                    'is_real' => false,
                    'strategy_label' => $label,
                    'notes' => "PAPER — forward test {$portfolio} (keranjang 10 saham momentum, rebalance bulanan, filter tren IHSG"
                        .($label === 'basket_r6a' ? ' + rem cepat MA50' : '').'). Bukan transaksi riil. '
                        .'Protokol: docs/research/FORWARD_BASKET_PROTOCOL.md',
                ]);
                $opened++;
            }

            foreach ($open as $ticker => $trade) {
                if (array_key_exists($ticker, $holdings)) {
                    continue;
                }
                $sell = collect($events)
                    ->filter(fn ($e) => ($e['ticker'] ?? null) === $ticker && ($e['side'] ?? null) === 'sell')
                    ->last();
                if (! $sell) {
                    $skipped[] = "{$label}:{$ticker} (tidak ditemukan event jual)";

                    continue;
                }
                $trade->close((float) $sell['price'], (string) ($sell['reason'] ?? 'rebalance'), Carbon::parse($sell['date']));
                $closed++;
            }
        }

        return ['opened' => $opened, 'closed' => $closed, 'skipped' => $skipped];
    }
}
