<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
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
 */
class RunForwardBasketCommand extends Command
{
    protected $signature = 'research:forward-basket
        {--skip-refresh : Jangan segarkan harga harian sebelum simulasi}
        {--dry-run : Hitung & tampilkan saja, jangan tulis log/latest.json}';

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

        $result = Process::timeout(600)->path(base_path())->run($args);

        foreach (explode("\n", trim($result->output())) as $line) {
            if ($line !== '') {
                $this->line($line);
            }
        }

        if (! $result->successful()) {
            $this->error('Forward basket gagal: '.trim($result->errorOutput()));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
