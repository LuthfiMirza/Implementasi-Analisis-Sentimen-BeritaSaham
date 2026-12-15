<?php

namespace App\Console\Commands;

use App\Services\Sc0\Sc0Support;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Isi stock_prices (1d) untuk saham yang tidak ikut sinkron Yahoo harian (di luar ~130 saham aktif) dari
 * idx_daily_summaries. Hanya MENAMBAH tanggal setelah bar terakhir tiap saham; tidak pernah menimpa baris yang ada.
 *
 * Penjaga: close IDX pada bar terakhir yang ada harus cocok dengan close di DB (selisih <= --tolerance %). Konvensi
 * DB = harga disesuaikan split, IDX mentah, jadi selisih besar = kemungkinan split/penyesuaian -> kode dilewati
 * (dilaporkan). Kode karantina SC0 juga dilewati. Default dry-run; tulis dengan --write.
 *
 * Catatan data: IDX tidak selalu memberi harga buka (open=0 padahal ada transaksi). Open diganti penutupan
 * sebelumnya (dijepit ke rentang low-high), karena itu `open` pada source='idx_summary' ADALAH PERKIRAAN:
 * jangan dipakai untuk backtest yang bergantung pada harga buka.
 */
class SyncPricesFromIdxSummaryCommand extends Command
{
    public const SOURCE = 'idx_summary';

    protected $signature = 'prices:sync-idx-summary
        {--write : Tulis ke database (default dry-run)}
        {--tolerance=2 : Batas selisih close (%) pada bar terakhir yang ada sebelum kode dilewati}
        {--limit-days=45 : Hanya isi sampai sekian hari kalender ke belakang dari tanggal terakhir IDX}';

    protected $description = 'Isi harga harian (1d) saham non-Yahoo dari idx_daily_summaries (hanya tambah, tanpa timpa)';

    public function handle(): int
    {
        $write = (bool) $this->option('write');
        $tol = (float) $this->option('tolerance');

        $latest = DB::table('idx_daily_summaries')->max('trade_date');
        if (! $latest) {
            $this->warn('idx_daily_summaries kosong.');

            return self::SUCCESS;
        }
        $floor = date('Y-m-d', strtotime($latest.' -'.(int) $this->option('limit-days').' days'));

        $stockIds = Sc0Support::stockIds();                  // KODE => id
        $quarantine = Sc0Support::readQuarantine() ?? [];

        // Bar terakhir + close-nya per saham (1d, bukan seed)
        $last = [];
        foreach (DB::table('stock_prices')->where('interval_type', '1d')->where('source', '!=', 'seed')
            ->selectRaw('stock_id, MAX(price_date) as d')->groupBy('stock_id')->get() as $r) {
            $last[$r->stock_id] = substr((string) $r->d, 0, 10);
        }
        $lastClose = [];
        foreach (DB::table('stock_prices')->where('interval_type', '1d')->where('source', '!=', 'seed')->get(['stock_id', 'price_date', 'close']) as $r) {
            if (isset($last[$r->stock_id]) && substr((string) $r->price_date, 0, 10) === $last[$r->stock_id]) {
                $lastClose[$r->stock_id] = (float) $r->close;
            }
        }
        $summ = [];   // kode => tanggal => baris
        foreach (DB::table('idx_daily_summaries')->where('trade_date', '>=', $floor)->orderBy('trade_date')
            ->get(['stock_code', 'trade_date', 'previous', 'open', 'high', 'low', 'close', 'volume']) as $r) {
            $summ[strtoupper($r->stock_code)][substr((string) $r->trade_date, 0, 10)] = $r;
        }

        $toInsert = [];
        $skip = ['karantina' => [], 'tanpa_riwayat' => [], 'selisih' => [], 'tanpa_bar_pembanding' => []];
        $upToDate = 0;
        foreach ($summ as $code => $byDate) {
            $id = $stockIds[$code] ?? null;
            if ($id === null) {
                continue;
            }
            $lastDate = $last[$id] ?? null;
            $new = array_filter($byDate, fn ($r, $d) => $lastDate !== null && $d > $lastDate && (float) $r->close > 0, ARRAY_FILTER_USE_BOTH);
            if ($lastDate === null) {
                $skip['tanpa_riwayat'][] = $code;

                continue;
            }
            if ($new === []) {
                $upToDate++;

                continue;
            }
            if (isset($quarantine[$code])) {
                $skip['karantina'][] = $code;

                continue;
            }
            $ref = $byDate[$lastDate] ?? null;
            if ($ref === null || (float) $ref->close <= 0 || ! isset($lastClose[$id])) {
                $skip['tanpa_bar_pembanding'][] = $code;

                continue;
            }
            $diff = abs((float) $ref->close / $lastClose[$id] - 1) * 100;
            if ($diff > $tol) {
                $skip['selisih'][] = $code.' ('.round($diff, 1).'%)';

                continue;
            }
            foreach ($new as $d => $r) {
                $toInsert[] = ['id' => $id, 'date' => $d, 'row' => $this->normalise($r)];
            }
        }

        $this->info(($write ? '[WRITE]' : '[DRY-RUN]').' baris baru: '.count($toInsert).' | saham sudah mutakhir: '.$upToDate);
        foreach ($skip as $k => $list) {
            if ($list) {
                $this->line("Dilewati ($k): ".count($list).' — '.implode(', ', array_slice($list, 0, 12)).(count($list) > 12 ? ', ...' : ''));
            }
        }
        if (! $write) {
            $this->line('Dry-run: database tidak disentuh. Pakai --write untuk menulis.');

            return self::SUCCESS;
        }

        $now = now();
        $batch = [];
        $written = 0;
        foreach ($toInsert as $t) {
            $batch[] = ['stock_id' => $t['id'], 'price_date' => $t['date'].' 00:00:00'] + $t['row'] + [
                'source' => self::SOURCE, 'interval_type' => '1d', 'created_at' => $now, 'updated_at' => $now];
            if (count($batch) >= 500) {
                DB::table('stock_prices')->insert($batch);
                $written += count($batch);
                $batch = [];
            }
        }
        if ($batch) {
            DB::table('stock_prices')->insert($batch);
            $written += count($batch);
        }
        $this->info("Ditulis: $written baris (source=".self::SOURCE.').');

        return self::SUCCESS;
    }

    /** @return array{open: float, high: float, low: float, close: float, volume: int} */
    private function normalise(object $r): array
    {
        $close = (float) $r->close;
        $vol = (int) $r->volume;
        if ($vol <= 0) {      // tidak ada transaksi: harga = penutupan (konvensi SC0)
            return ['open' => $close, 'high' => $close, 'low' => $close, 'close' => $close, 'volume' => 0];
        }
        $high = (float) $r->high;
        $low = (float) $r->low;
        $open = (float) $r->open;
        if ($high <= 0 || $low <= 0) {
            $high = $low = $close;
        }
        if ($open <= 0) {     // IDX tidak memberi harga buka: pakai penutupan kemarin, dijepit ke [low, high]
            $prev = (float) $r->previous;
            $open = ($prev >= $low && $prev <= $high) ? $prev : $close;
        }

        return ['open' => $open, 'high' => max($high, $open, $close), 'low' => min($low, $open, $close), 'close' => $close, 'volume' => $vol];
    }
}
