<?php

namespace App\Services\RencanaTrade;

use App\Models\SystemSetting;
use App\Models\Trade;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Batas risiko gabungan yang ditetapkan user sendiri: jumlah posisi riil terbuka dan rugi per pekan (Senin-Minggu WIB).
 * Alat disiplin: hanya menghitung dan memberi peringatan, tidak memblokir apa pun dan tidak mengirim order.
 *
 * Rugi pekan ini = rugi terealisasi trade riil yang ditutup pekan ini + rugi terburuk posisi riil terbuka bila semuanya
 * kena stop. Biaya dihitung seperti di PlanSizingService (0,8% dari harga beli). Posisi tanpa stop dianggap rugi penuh.
 */
class RiskLimitService
{
    private function key(User $user): string
    {
        return 'risk_limits_user_'.$user->id;
    }

    /** @return array{max_positions: int|null, weekly_loss: float|null} */
    public function limits(User $user): array
    {
        $v = SystemSetting::where('key', $this->key($user))->first()?->value ?? [];

        return [
            'max_positions' => isset($v['max_positions']) ? (int) $v['max_positions'] : null,
            'weekly_loss' => isset($v['weekly_loss']) ? (float) $v['weekly_loss'] : null,
        ];
    }

    public function save(User $user, ?int $maxPositions, ?float $weeklyLoss): void
    {
        $value = array_filter(['max_positions' => $maxPositions, 'weekly_loss' => $weeklyLoss], fn ($x) => $x !== null);
        if ($value === []) {
            SystemSetting::where('key', $this->key($user))->delete();

            return;
        }
        SystemSetting::updateOrCreate(['key' => $this->key($user)], ['value' => $value]);
    }

    /**
     * @return array{limits: array{max_positions: int|null, weekly_loss: float|null}, week_start: string, open_count: int,
     *     open_risk: float, realized_net: float, realized_loss: float, halted: bool}
     */
    public function status(User $user, ?Carbon $now = null): array
    {
        $now ??= Carbon::now('Asia/Jakarta');
        $weekStart = $now->copy()->startOfWeek()->toDateString();
        $limits = $this->limits($user);
        $fee = PlanSizingService::FEE;

        $trades = Trade::where('user_id', $user->id)->where('is_real', true)->get();
        $open = $trades->where('status', 'open');

        $openRisk = (float) $open->sum(function (Trade $t) use ($fee) {
            $entry = (float) $t->entry_price;
            $stop = (float) $t->stop_loss;
            $perShare = $stop > 0 && $stop < $entry ? ($entry - $stop) + $fee * $entry : $entry * (1 + $fee);

            return $perShare * (int) $t->lot_size;
        });

        $realizedNet = (float) $trades->filter(fn (Trade $t) => $t->status === 'closed' && $t->exit_price !== null
            && $t->exit_date && $t->exit_date->toDateString() >= $weekStart)
            ->sum(fn (Trade $t) => (((float) $t->exit_price - (float) $t->entry_price) - $fee * (float) $t->entry_price) * (int) $t->lot_size);
        $realizedLoss = max(0.0, -$realizedNet);

        return [
            'limits' => $limits,
            'week_start' => $weekStart,
            'open_count' => $open->count(),
            'open_risk' => $openRisk,
            'realized_net' => $realizedNet,
            'realized_loss' => $realizedLoss,
            'halted' => $limits['weekly_loss'] !== null && $realizedLoss >= $limits['weekly_loss'],
        ];
    }

    /**
     * Peringatan untuk satu rencana baru yang rugi terburuknya (di stop) $newRisk rupiah.
     *
     * @param  array<string, mixed>  $status  hasil status()
     * @return array<int, string>
     */
    public function warnings(array $status, float $newRisk): array
    {
        $w = [];
        $rp = fn (float $x) => 'Rp'.number_format($x, 0, ',', '.');
        $limits = $status['limits'];

        if ($limits['weekly_loss'] !== null) {
            if ($status['halted']) {
                $w[] = 'Batas rugi pekan ini yang kamu tetapkan sudah tercapai (rugi terealisasi '.$rp($status['realized_loss'])
                    .' dari batas '.$rp($limits['weekly_loss']).'). Menurut aturanmu sendiri, berhenti dulu sampai pekan depan.';
            } else {
                $worst = $status['realized_loss'] + $status['open_risk'] + $newRisk;
                if ($worst > $limits['weekly_loss']) {
                    $w[] = 'Kalau semua posisi terbuka dan rencana ini kena stop, rugi pekan ini bisa '.$rp($worst)
                        .', di atas batas '.$rp($limits['weekly_loss']).' (sudah terealisasi '.$rp($status['realized_loss'])
                        .', posisi terbuka '.$rp($status['open_risk']).').';
                }
            }
        }
        if ($limits['max_positions'] !== null && $limits['max_positions'] < $status['open_count'] + 1) {
            $w[] = 'Sudah '.$status['open_count'].' posisi riil terbuka; rencana ini melewati batas '.$limits['max_positions'].' posisi.';
        }

        return $w;
    }
}
