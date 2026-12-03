<?php

namespace App\Console\Commands;

use App\Services\Analytics\EvaluationSnapshotService;
use Illuminate\Console\Command;

class RefreshEvaluationSnapshotCommand extends Command
{
    protected $signature = 'evaluasi:refresh';

    protected $description = 'Hitung ulang hasil laman /evaluasi untuk semua saham aktif dan simpan di cache';

    public function handle(EvaluationSnapshotService $snapshots): int
    {
        $started = microtime(true);
        $snapshot = $snapshots->refresh();
        $this->info(sprintf('Evaluasi %d saham dihitung dalam %.0f detik (%s).',
            count($snapshot['results']), microtime(true) - $started, $snapshot['computed_at']));

        return self::SUCCESS;
    }
}
