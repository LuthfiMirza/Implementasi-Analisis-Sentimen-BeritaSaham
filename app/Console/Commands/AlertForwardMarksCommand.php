<?php

namespace App\Console\Commands;

use App\Services\Trading\ForwardMarkAlertService;
use Illuminate\Console\Command;

class AlertForwardMarksCommand extends Command
{
    protected $signature = 'trades:alert-forward-marks {--dry-run : hitung saja, tidak mengirim Telegram dan tidak mencatat}';

    protected $description = 'Peringatan Telegram tanda Beli uji maju sesuai aturan jual terkunci (bar berjalan, tanpa menutup trade)';

    public function handle(ForwardMarkAlertService $alerts): int
    {
        $lines = $alerts->run((bool) $this->option('dry-run'));
        foreach ($lines ?: ['Tidak ada tanda uji maju yang perlu dipantau.'] as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
