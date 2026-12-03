<?php

namespace App\Services\RencanaTrade;

/**
 * Hitungan lot dan titik impas satu rencana beli (TM2 §4). Murni aritmetika, bukan ramalan.
 */
class PlanSizingService
{
    public const FEE = 0.008;

    public const LOT = 100;

    /** Fraksi harga IDX. */
    public function tick(float $price): int
    {
        return match (true) {
            $price < 200 => 1,
            $price < 500 => 2,
            $price < 2000 => 5,
            $price < 5000 => 10,
            default => 25,
        };
    }

    /** Stop dibulatkan ke bawah, target ke atas: sisi yang lebih berat. */
    public function snap(float $price, bool $up): int
    {
        $tick = $this->tick($price);

        return (int) (($up ? ceil($price / $tick - 1e-9) : floor($price / $tick + 1e-9)) * $tick);
    }

    /**
     * @return array<string, int|float|null>
     */
    public function size(float $entry, float $stop, float $target, float $capital, float $maxLoss): array
    {
        $stop = $this->snap($stop, false);
        $target = $this->snap($target, true);
        $risk = ($entry - $stop) + self::FEE * $entry;
        $reward = ($target - $entry) - self::FEE * $entry;
        $lotsByRisk = (int) floor($maxLoss / ($risk * self::LOT));
        $lotsByCash = (int) floor($capital / ($entry * self::LOT * (1 + self::FEE / 2)));
        $lots = max(0, min($lotsByRisk, $lotsByCash));
        $shares = $lots * self::LOT;

        return [
            'entry' => $entry,
            'stop' => $stop,
            'target' => $target,
            'stop_pct' => ($entry - $stop) / $entry,
            'target_pct' => ($target - $entry) / $entry,
            'lots' => $lots,
            'lots_by_risk' => $lotsByRisk,
            'lots_by_cash' => $lotsByCash,
            'value' => $shares * $entry,
            'capital_share' => $shares * $entry / $capital,
            'loss_at_stop' => $shares * $risk,
            'gain_at_target' => $shares * $reward,
            'breakeven' => $reward > 0 ? $risk / ($risk + $reward) : null,
        ];
    }
}
