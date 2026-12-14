<?php

namespace App\Console\Commands;

use App\Services\Trading\RealPositionAlertService;
use Illuminate\Console\Command;

class AlertRealPositionsCommand extends Command
{
    protected $signature = 'trades:alert-real-positions {--dry-run : periksa saja, tidak mengirim Telegram dan tidak mencatat}';

    protected $description = 'Peringatan Telegram saat posisi riil yang terbuka menyentuh stop atau target (tanpa menutup trade)';

    public function handle(RealPositionAlertService $alerts): int
    {
        $lines = $alerts->run((bool) $this->option('dry-run'));
        foreach ($lines ?: ['Tidak ada posisi riil yang terbuka.'] as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
