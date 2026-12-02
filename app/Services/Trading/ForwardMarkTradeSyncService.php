<?php

namespace App\Services\Trading;

use App\Models\ChartAnnotation;
use App\Models\Stock;
use App\Models\Trade;
use Illuminate\Support\Carbon;

/**
 * Mencerminkan tanda Beli UJI MAJU (chart_annotations) ke tabel trades sebagai PAPER
 * (protokol: docs/research/MANUAL_MARKS_TS_PROTOCOL.md). Sumber kebenaran tetap tanda itu sendiri dan jurnal di /pola.
 *
 * - Hanya tanda yang lolos ChartAnnotation::isForward() (tanggal candle > tanggal kunci, dipasang maks 3 hari setelahnya).
 * - Trade baru dibuat setelah ada data intraday untuk hari itu (ChartTrailingStopService::simulate != null). Aturan "terisi"
 *   SAMA dengan jurnal /pola: bar pertama yang rentangnya memuat harga tanda; bila tak ada, bar terakhir hari itu.
 * - Ditutup otomatis oleh aturan jual terkunci (LOCKED_RULE) di harga & jam keluar hasil simulasi; trade yang sudah closed tidak diubah.
 * - Trade open ikut bergeser bila tanda digeser, dan dihapus bila tandanya dihapus / tak lagi memenuhi syarat.
 * - is_real SELALU false. Tidak menyentuh trade riil, order, atau Telegram.
 *
 * Idempoten. Identitas lewat penanda "[tanda#ID]" di kolom notes.
 */
class ForwardMarkTradeSyncService
{
    public const LABEL = 'tanda_manual_maju';

    private const SHARES = 100;

    public function __construct(private readonly ChartTrailingStopService $trailing) {}

    /** @return array{opened: int, closed: int, updated: int, removed: int} */
    public function syncAll(): array
    {
        $total = ['opened' => 0, 'closed' => 0, 'updated' => 0, 'removed' => 0];
        $validIds = [];
        $marks = ChartAnnotation::where('kind', 'buy')->whereDate('bar_date', '>', ChartTrailingStopService::LOCK_DATE)
            ->orderBy('id')->get()->filter(fn (ChartAnnotation $a) => $a->isForward());

        foreach ($marks as $a) {
            $validIds[] = $a->id;
            foreach ($this->syncMark($a) as $k => $n) {
                $total[$k] += $n;
            }
        }

        foreach (Trade::where('strategy_label', self::LABEL)->where('status', 'open')->get() as $t) {
            $id = $this->markId($t);
            if ($id === null || ! in_array($id, $validIds, true)) {
                $t->delete();
                $total['removed']++;
            }
        }

        return $total;
    }

    /** @return array{opened: int, closed: int, updated: int, removed: int} */
    public function syncMark(ChartAnnotation $a): array
    {
        $out = ['opened' => 0, 'closed' => 0, 'updated' => 0, 'removed' => 0];
        if (! $a->isForward()) {
            $out['removed'] = $this->removeFor($a->id);

            return $out;
        }

        $L = ChartTrailingStopService::LOCKED_RULE;
        $date = $a->bar_date->format('Y-m-d');
        $time = $a->bar_time?->format('Y-m-d H:i:s');
        $price = (float) $a->price;
        $sim = $this->trailing->simulate($a->stock_code, $date, $time, $price, $L['pct'], $L['trigger'], $L['tight_after'], $L['tight_pct']);
        $trade = $this->findTrade($a->id);

        if (! $trade) {
            $stock = Stock::where('code', $a->stock_code)->first();
            if ($sim === null || ! $stock) {
                return $out;   // data intraday hari itu belum ada / saham tidak dikenal: tunggu sapuan berikutnya
            }
            $trade = Trade::create([
                'user_id' => $a->user_id,
                'stock_id' => $stock->id,
                'ticker' => $a->stock_code,
                'direction' => 'long',
                'signal_quality' => 'tanda manual',
                'entry_price' => round($price, 2),
                'stop_loss' => ChartTrailingStopService::tickFloor($price * (1 - $L['pct'] / 100)),
                'target_1' => 0,   // tanpa target: keluar oleh trailing stop terkunci
                'lot_size' => self::SHARES,
                'quantity' => self::SHARES,
                'position_value' => round(self::SHARES * $price, 2),
                'status' => 'open',
                'result' => 'open',
                'entry_date' => $date,
                'trade_date' => $date,
                'is_real' => false,
                'strategy_label' => self::LABEL,
                'indicators_snapshot' => [
                    'annotation_id' => $a->id, 'pola' => trim((string) $a->note) ?: null, 'bar_time' => $time,
                    'timeframe' => $a->timeframe, 'pola_auto' => $a->meta['pola_auto']['pola'] ?? null,
                    'locked_rule' => $L + ['lock_date' => ChartTrailingStopService::LOCK_DATE],
                ],
                'notes' => $this->notes($a),
            ]);
            $out['opened']++;
        } elseif ($trade->status === 'open') {
            // tanda digeser: trade open mengikuti (trade closed tidak pernah diubah)
            $fresh = ['entry_price' => round($price, 2), 'entry_date' => $date, 'trade_date' => $date,
                'stop_loss' => ChartTrailingStopService::tickFloor($price * (1 - $L['pct'] / 100)),
                'position_value' => round(self::SHARES * $price, 2)];
            $snap = (array) $trade->indicators_snapshot;
            $snap['pola'] = trim((string) $a->note) ?: null;
            $snap['bar_time'] = $time;
            $trade->fill($fresh + ['indicators_snapshot' => $snap, 'notes' => $this->notes($a)]);
            if ($trade->isDirty()) {
                $trade->save();
                $out['updated']++;
            }
        }

        if ($sim !== null && $trade->status === 'open' && ! empty($sim['exit'])) {
            $trade->close((float) $sim['exit']['price'], 'trailing_stop', Carbon::parse($sim['exit']['time']));
            $out['closed']++;
        }

        return $out;
    }

    /** Hapus trade OPEN milik tanda ini (tanda dihapus / tak lagi memenuhi syarat). Trade closed dipertahankan. */
    public function removeFor(int $annotationId): int
    {
        $t = $this->findTrade($annotationId);
        if ($t && $t->status === 'open' && ! $t->is_real) {
            $t->delete();

            return 1;
        }

        return 0;
    }

    private function findTrade(int $annotationId): ?Trade
    {
        return Trade::where('strategy_label', self::LABEL)->where('notes', 'like', '%[tanda#'.$annotationId.']%')->first();
    }

    private function markId(Trade $t): ?int
    {
        return preg_match('/\[tanda#(\d+)\]/', (string) $t->notes, $m) ? (int) $m[1] : null;
    }

    private function notes(ChartAnnotation $a): string
    {
        $pola = trim((string) $a->note) !== '' ? trim((string) $a->note) : 'belum diberi pola';

        return "PAPER — uji maju tanda Beli manual [tanda#{$a->id}], pola: {$pola}. Jual: trailing 5% lalu 2,5% setelah +10% "
            .'(aturan terkunci 1 Des 2026, hasil belum termasuk biaya). Bukan transaksi riil. Protokol: docs/research/MANUAL_MARKS_TS_PROTOCOL.md';
    }
}
