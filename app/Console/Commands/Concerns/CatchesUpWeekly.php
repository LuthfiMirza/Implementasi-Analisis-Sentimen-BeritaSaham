<?php

namespace App\Console\Commands\Concerns;

use App\Services\Prediction\WeeklyRunMarker;
use Closure;

trait CatchesUpWeekly
{
    /**
     * Jalankan latih ulang. Dengan --if-stale: hanya sekali per pekan, hanya setelah data latih pekan ini
     * disegarkan, dan percobaan gagal diulang paling cepat sehari kemudian.
     *
     * @param  Closure(): int  $run
     */
    protected function catchUpWeekly(string $name, string $subsetOption, Closure $run): int
    {
        if ($this->option('dry-run')) {
            return $run();
        }

        $marker = new WeeklyRunMarker($name);
        if ($this->option('if-stale')) {
            if ($marker->succeededThisWeek() || $marker->attemptedWithinHours(24)) {
                return self::SUCCESS;
            }
            if (! (new WeeklyRunMarker('price-history'))->succeededThisWeek()) {
                $this->info('Menunggu data latih pekan ini disegarkan.');

                return self::SUCCESS;
            }
        }

        $marker->markAttempt();
        $exit = $run();
        if ($exit === self::SUCCESS && ! $this->option($subsetOption)) {
            $marker->markSuccess();
        }

        return $exit;
    }
}
