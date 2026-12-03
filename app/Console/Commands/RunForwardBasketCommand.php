<?php

namespace App\Console\Commands;

use App\Services\Trading\ForwardBasketTradeSyncService;
use App\Services\Trading\ForwardPatternTradeSyncService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;

/**
 * Paper forward test keranjang momentum FWD-R6 & FWD-R6A (protokol terkunci:
 * docs/research/FORWARD_BASKET_PROTOCOL.md). PAPER saja: tidak menyentuh tabel trades,
 * tidak mengirim order, tidak mengirim Telegram.
 *
 * Dijalankan setelah bursa tutup. Snapshot harga 15:10 masih harga tengah sesi, jadi command ini
 * menyegarkan harga harian dulu (stocks:fetch-history --days=1, upsert idempoten) sebelum
 * menjalankan simulasi Python.
 *
 * Pengecekan bar final: setelah 16:30 WIB hari kerja, skrip Python menolak jalan (kode keluar 3) bila bar hari ini
 * belum ada di harga saham/IHSG atau cakupannya kurang dari 80%. Command lalu menyegarkan harga lagi dan mencoba
 * ulang; bila tetap belum final, command GAGAL tanpa menulis log (tidak ada entri dari data basi). Pada hari libur
 * bursa (hari kerja tanpa bar) hasilnya sama, dan itu wajar.
 */
class RunForwardBasketCommand extends Command
{
    protected $signature = 'research:forward-basket
        {--skip-refresh : Jangan segarkan harga harian sebelum simulasi}
        {--dry-run : Hitung & tampilkan saja, jangan tulis log/latest.json}
        {--allow-stale : Lewati pengecekan bar final (hanya untuk run manual)}
        {--attempts=4 : Maksimal percobaan bila bar hari ini belum final}
        {--retry-wait=600 : Detik jeda antar percobaan}';

    /** Kode keluar skrip Python: bar harian hari ini belum final (lihat NOT_FINAL_EXIT di run_forward.py). */
    private const NOT_FINAL = 3;

    protected $description = 'Paper forward test keranjang momentum R6 & R6+A (tulis log harian append-only)';

    public function handle(): int
    {
        if (! $this->option('skip-refresh') && ! app()->environment('testing')) {
            Artisan::call('stocks:fetch-history', ['--days' => 1]);
        }

        $python = env('PYTHON_BINARY', 'python3');
        $script = base_path('quant/forward_basket/run_forward.py');
        if (! is_file($script)) {
            $this->error("Script tidak ditemukan: {$script}");

            return self::FAILURE;
        }

        $args = [$python, $script];
        if ($this->option('dry-run')) {
            $args[] = '--dry-run';
        }

        $result = $this->runWithFinalCheck($args);
        if ($result === null) {
            return self::FAILURE;
        }

        foreach (explode("\n", trim($result->output())) as $line) {
            if ($line !== '') {
                $this->line($line);
            }
        }

        if (! $result->successful()) {
            $this->error('Forward basket gagal: '.trim($result->errorOutput()));

            return self::FAILURE;
        }

        // Cerminkan posisi paper ke /trades (amandemen 1 Des 2026). Dilewati saat --dry-run.
        if (! $this->option('dry-run')) {
            $latestPath = base_path('output/forward_basket/latest.json');
            $latest = is_file($latestPath) ? json_decode((string) file_get_contents($latestPath), true) : null;
            if (is_array($latest)) {
                $r = app(ForwardBasketTradeSyncService::class)->sync($latest);
                $this->info("Sinkron /trades (paper): {$r['opened']} dibuka, {$r['closed']} ditutup.");
                foreach ($r['skipped'] as $s) {
                    $this->warn("Dilewati: {$s}");
                }
            }
        }

        // Paper forward test pola A & B (docs/research/FORWARD_PATTERNS_PROTOCOL.md). Kegagalan di sini
        // tidak menggagalkan keranjang di atas (sudah tercatat), cukup dilaporkan.
        $patternArgs = [$python, base_path('quant/forward_basket/run_patterns.py')];
        if ($this->option('dry-run')) {
            $patternArgs[] = '--dry-run';
        }
        $pr = $this->runWithFinalCheck($patternArgs);
        if ($pr === null) {
            return self::FAILURE;
        }
        foreach (explode("\n", trim($pr->output())) as $line) {
            if ($line !== '') {
                $this->line($line);
            }
        }
        if (! $pr->successful()) {
            $this->error('Forward pola gagal: '.trim($pr->errorOutput()));

            return self::FAILURE;
        }
        if (! $this->option('dry-run')) {
            $path = base_path('output/forward_patterns/latest.json');
            $latest = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            if (is_array($latest)) {
                $r = app(ForwardPatternTradeSyncService::class)->sync($latest);
                $this->info("Sinkron /trades (pola paper): {$r['opened']} dibuka, {$r['closed']} ditutup.");
                foreach ($r['skipped'] as $s) {
                    $this->warn("Dilewati: {$s}");
                }
            }
        }

        // Paper forward test Pola B dengan stop 8% (docs/research/FORWARD_PATTERN_B_STOP_PROTOCOL.md).
        // Hanya log sendiri; tidak dicerminkan ke /trades.
        $stopArgs = [$python, base_path('quant/forward_basket/run_patterns_stop.py')];
        if ($this->option('dry-run')) {
            $stopArgs[] = '--dry-run';
        }
        $sr = $this->runWithFinalCheck($stopArgs);
        if ($sr === null) {
            return self::FAILURE;
        }
        foreach (explode("\n", trim($sr->output())) as $line) {
            if ($line !== '') {
                $this->line($line);
            }
        }
        if (! $sr->successful()) {
            $this->error('Forward pola B-S8 gagal: '.trim($sr->errorOutput()));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Jalankan skrip Python; bila keluar dengan kode 3 (bar hari ini belum final), segarkan harga lalu coba lagi.
     * Mengembalikan null bila data tetap belum final setelah semua percobaan (tidak ada yang ditulis).
     *
     * @param  list<string>  $args
     */
    private function runWithFinalCheck(array $args): ?ProcessResult
    {
        if ($this->option('allow-stale')) {
            $args[] = '--allow-stale';
        }
        $attempts = max(1, (int) $this->option('attempts'));
        $wait = max(0, (int) $this->option('retry-wait'));

        for ($i = 1; $i <= $attempts; $i++) {
            $result = Process::timeout(600)->path(base_path())->run($args);
            if ($result->exitCode() !== self::NOT_FINAL) {
                return $result;
            }
            $reason = trim($result->errorOutput());
            if ($i < $attempts) {
                $this->warn("Percobaan {$i}/{$attempts}: {$reason}. Coba lagi dalam {$wait} detik.");
                if ($wait > 0) {
                    sleep($wait);
                }
                if (! $this->option('skip-refresh') && ! app()->environment('testing')) {
                    Artisan::call('stocks:fetch-history', ['--days' => 1]);
                }
            } else {
                $this->error("Data belum final setelah {$attempts} percobaan: {$reason}. Tidak ada log yang ditulis "
                    .'(bisa juga hari libur bursa). Jalankan ulang nanti, atau pakai --allow-stale hanya bila sengaja.');
            }
        }

        return null;
    }
}
