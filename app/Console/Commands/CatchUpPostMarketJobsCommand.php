<?php

namespace App\Console\Commands;

use App\Services\Scheduling\PostMarketCatchUpService;
use Illuminate\Console\Command;

class CatchUpPostMarketJobsCommand extends Command
{
    protected $signature = 'scheduler:catch-up {--dry-run : Hanya tampilkan job yang akan dikejar}';

    protected $description = 'Jalankan ulang job pasca-pasar (fetch-history, arsip intraday, sinkron tanda, forward-basket) yang terlewat hari ini';

    public function handle(PostMarketCatchUpService $service): int
    {
        $report = $service->run(dryRun: (bool) $this->option('dry-run'));
        foreach ($report as $r) {
            $this->line('['.now('Asia/Jakarta')->format('Y-m-d H:i:s')."] catch-up {$r['key']}: {$r['action']} — {$r['detail']}");
        }

        return self::SUCCESS;
    }
}
