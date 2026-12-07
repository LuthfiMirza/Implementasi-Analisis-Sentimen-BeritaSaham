<?php

namespace App\Console\Commands;

use App\Services\Prediction\PredictionLogScorerService;
use Illuminate\Console\Command;

class ScorePredictionLogCommand extends Command
{
    protected $signature = 'prediction:score-log';

    protected $description = 'Nilai log tebakan harian setelah 5 bar perdagangan ke output/prediction_log/scorecard.json';

    public function handle(PredictionLogScorerService $scorer): int
    {
        $scorecard = $scorer->score();
        $counts = $scorecard['counts'] ?? [];

        $this->info(sprintf(
            'Scorecard diperbarui: %d dinilai, %d menunggu 5 bar, %d terlambat dikecualikan, %d data_unavailable.',
            (int) ($counts['scored_entries'] ?? 0),
            (int) ($counts['pending_maturity_entries'] ?? 0),
            (int) ($counts['excluded_late_entries'] ?? 0),
            (int) ($counts['excluded_unavailable_entries'] ?? 0),
        ));

        return self::SUCCESS;
    }
}
