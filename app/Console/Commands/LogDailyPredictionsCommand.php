<?php

namespace App\Console\Commands;

use App\Services\Prediction\PredictionDailyLoggerService;
use Illuminate\Console\Command;

class LogDailyPredictionsCommand extends Command
{
    protected $signature = 'prediction:log-daily
        {--if-stale : Lewati bila salinan harga hari ini belum tersedia atau penutupan terakhir sudah tercatat}';

    protected $description = 'Catat tebakan harian seluruh saham aktif ke log append-only (PRED1 P0)';

    public function handle(PredictionDailyLoggerService $logger): int
    {
        $result = $logger->logDaily((bool) $this->option('if-stale'));

        $this->info((string) ($result['message'] ?? 'Selesai.'));

        return self::SUCCESS;
    }
}
