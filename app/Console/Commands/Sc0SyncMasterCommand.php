<?php

namespace App\Console\Commands;

use App\Models\Stock;
use App\Services\Sc0\Sc0Support;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * SC0 langkah 1: tambah saham yang belum ada di master `stocks` dari kode unik idx_daily_summaries.
 * Hanya MENAMBAH; baris yang sudah ada tidak disentuh. Default dry-run.
 */
class Sc0SyncMasterCommand extends Command
{
    protected $signature = 'stocks:sc0-sync-master
        {--write : Benar-benar menulis ke database (default: dry-run, tidak menulis apa pun)}
        {--dry-run : Eksplisit dry-run (default)}
        {--sample=10 : Jumlah contoh baris yang ditampilkan}';

    protected $description = 'SC0: tambahkan saham baru ke master stocks dari idx_daily_summaries (hanya menambah)';

    public function handle(): int
    {
        $write = (bool) $this->option('write') && ! $this->option('dry-run');

        $idx = Sc0Support::idxCodes();
        $existing = DB::table('stocks')->pluck('code')->map(fn ($c) => strtoupper($c))->flip()->all();
        $hasShares = Sc0Support::stocksHasListedShares();

        $new = array_diff_key($idx, $existing);

        $this->info(($write ? '[WRITE]' : '[DRY-RUN]').' kode IDX unik: '.count($idx).' | sudah di stocks: '.count($existing).' | baru: '.count($new));

        $sample = array_slice($new, 0, max(0, (int) $this->option('sample')));
        if ($sample !== []) {
            $this->table(['kode', 'nama', 'saham beredar', 'yahoo_symbol'], array_map(
                fn ($r) => [$r['code'], $r['name'] ?? $r['code'], $r['listed_shares'] ?? '-', $r['code'].'.JK'],
                $sample
            ));
        }

        if (! $write) {
            $this->line('Dry-run: tidak ada yang ditulis. Pakai --write untuk menambah.');
            if (! $hasShares) {
                $this->warn('Kolom stocks.listed_shares belum ada (migration belum dijalankan); saham beredar baru tersimpan setelah migrate.');
            }

            return self::SUCCESS;
        }

        if (! $hasShares) {
            $this->error('Kolom stocks.listed_shares belum ada. Jalankan migration 2026_12_08_130000 dulu.');

            return self::FAILURE;
        }

        $now = now();
        $rows = [];
        foreach ($new as $r) {
            $rows[] = [
                'code' => $r['code'],
                'company_name' => $r['name'] ?: $r['code'],
                'exchange' => 'IDX',
                'yahoo_symbol' => $r['code'].'.JK',
                // Nonaktif: jadwal berita/harga/radar hanya memproses saham is_active.
                'is_active' => false,
                'listed_shares' => $r['listed_shares'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            Stock::query()->insertOrIgnore($chunk);
        }
        $this->info('Ditambahkan: '.count($rows).' saham.');

        return self::SUCCESS;
    }
}
