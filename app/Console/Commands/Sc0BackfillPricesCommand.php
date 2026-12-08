<?php

namespace App\Console\Commands;

use App\Services\Sc0\Sc0Support;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * SC0 langkah 2: riwayat harga harian >= 2 tahun dari sumber cadangan (yfinance .JK).
 * Baris diberi source='sc0_backfill'; tanggal yang sudah ada dilewati. Default dry-run:
 * mengambil data ke file cache JSONL (bukan database) supaya bisa diverifikasi.
 */
class Sc0BackfillPricesCommand extends Command
{
    protected $signature = 'prices:sc0-backfill
        {--write : Benar-benar menulis ke stock_prices (default: dry-run, hanya tulis file cache)}
        {--dry-run : Eksplisit dry-run (default)}
        {--years=2 : Panjang riwayat dalam tahun}
        {--code=* : Batasi ke kode tertentu}
        {--limit=0 : Batasi jumlah kode (0 = semua)}
        {--quarantine-file= : Path karantina (default storage/app/sc0/quarantine.json)}
        {--cache= : Path cache JSONL (default storage/app/sc0/backfill_cache.jsonl)}
        {--use-cache : Pakai cache yang sudah ada, jangan ambil ulang dari Yahoo}
        {--python= : Interpreter Python (default env PYTHON_BINARY / python3)}
        {--script= : Skrip pengambil (default scripts/sc0_fetch_yfinance.py)}
        {--timeout=3600 : Batas waktu skrip (detik)}';

    protected $description = 'SC0: backfill harga harian semua kode IDX dari yfinance (source=sc0_backfill)';

    public function handle(): int
    {
        $write = (bool) $this->option('write') && ! $this->option('dry-run');
        $years = max(0.1, (float) $this->option('years'));

        $idx = Sc0Support::idxCodes();
        $codes = array_keys($idx);
        if ($this->option('code')) {
            $want = array_map(fn ($c) => strtoupper(trim($c)), (array) $this->option('code'));
            $codes = array_values(array_intersect($codes, $want));
        }
        if ((int) $this->option('limit') > 0) {
            $codes = array_slice($codes, 0, (int) $this->option('limit'));
        }

        $cache = $this->option('cache') ?: storage_path('app/sc0/backfill_cache.jsonl');

        if (! $this->option('use-cache')) {
            $python = $this->option('python') ?: env('PYTHON_BINARY', 'python3');
            $script = $this->option('script') ?: base_path('scripts/sc0_fetch_yfinance.py');
            $this->info(count($codes).' kode, mengambil '.$years.' tahun ke '.$cache.' ...');
            [$exit, $out] = Sc0Support::runFetcher($python, $script, $codes, $cache, $years, (int) $this->option('timeout'));
            $this->line($out);
            if ($exit !== 0) {
                $this->error('Skrip pengambil gagal (exit '.$exit.').');

                return self::FAILURE;
            }
        }

        $bars = Sc0Support::readCache($cache);
        $failed = Sc0Support::readFailed($cache);
        $stockIds = Sc0Support::stockIds();
        $existing = Sc0Support::existingDates();

        $quarantine = Sc0Support::readQuarantine($this->option('quarantine-file') ?: null);
        $quarantineMissing = $quarantine === null;
        if ($write && $quarantineMissing) {
            $this->error('Daftar karantina belum ada. Jalankan prices:sc0-verify --from-cache=... dulu (menulis storage/app/sc0/quarantine.json).');

            return self::FAILURE;
        }
        $quarantine ??= [];

        $perCode = [];
        $toInsert = [];
        $quarSkipped = [];
        $skipped = 0;
        $noStock = [];
        foreach ($codes as $code) {
            $rows = $bars[$code] ?? [];
            $perCode[$code] = count($rows);
            if ($rows === []) {
                continue;
            }
            if (isset($quarantine[$code])) {
                $quarSkipped[] = $code;

                continue;
            }
            $id = $stockIds[$code] ?? null;
            if ($id === null) {
                $noStock[] = $code;
            }
            foreach ($rows as $date => $r) {
                // Bar hari ini (WIB) belum final selama sesi berjalan.
                if ($date >= now('Asia/Jakarta')->toDateString()) {
                    continue;
                }
                if (isset($existing[$code][$date])) {
                    $skipped++;

                    continue;
                }
                $toInsert[] = ['code' => $code, 'stock_id' => $id, 'date' => $date, 'r' => $r];
            }
        }

        $counts = array_values(array_filter($perCode, fn ($n) => $n > 0));
        $this->info(($write ? '[WRITE]' : '[DRY-RUN]').' kode berhasil: '.count($counts).'/'.count($codes).' | gagal: '.count($failed));
        if ($counts) {
            $this->line('Bar per kode (diambil) min/median/maks: '.min($counts).' / '.Sc0Support::median($counts).' / '.max($counts));
        }
        $this->line('Bar baru yang akan ditulis: '.count($toInsert).' | dilewati (sudah ada): '.$skipped);
        if ($quarantineMissing) {
            $this->warn('Daftar karantina belum ada: jalankan prices:sc0-verify sebelum --write.');
        } else {
            $this->line('Kode dikarantina (tidak ditulis): '.count($quarSkipped).($quarSkipped ? ' ('.implode(', ', array_slice($quarSkipped, 0, 20)).(count($quarSkipped) > 20 ? ', ...' : '').')' : ''));
        }
        if ($noStock) {
            $this->warn(count($noStock).' kode belum ada di stocks (jalankan stocks:sc0-sync-master --write dulu); barisnya tidak ditulis.');
        }

        if (! $write) {
            $this->line('Dry-run: database tidak disentuh. Pakai --write untuk menulis.');

            return self::SUCCESS;
        }

        $now = now();
        $batch = [];
        $written = 0;
        foreach ($toInsert as $t) {
            if ($t['stock_id'] === null) {
                continue;
            }
            $r = $t['r'];
            $batch[] = [
                'stock_id' => $t['stock_id'],
                'price_date' => $t['date'].' 00:00:00',
                'open' => $r['open'] ?? null,
                'high' => $r['high'] ?? null,
                'low' => $r['low'] ?? null,
                'close' => $r['close'],
                'volume' => $r['volume'] ?? null,
                'source' => Sc0Support::SOURCE,
                'interval_type' => '1d',
                'created_at' => $now,
                'updated_at' => $now,
            ];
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
        $this->info('Ditulis: '.$written.' bar.');

        return self::SUCCESS;
    }
}
