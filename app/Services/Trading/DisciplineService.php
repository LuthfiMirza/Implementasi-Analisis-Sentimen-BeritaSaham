<?php

namespace App\Services\Trading;

use App\Models\Trade;
use App\Models\User;
use App\Services\RencanaTrade\PlanLogService;
use App\Services\RencanaTrade\PlanSizingService;
use App\Services\Stocks\PriceSeriesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Evaluasi disiplin (UI1 R4): membandingkan trade riil dengan rencana yang dicatat sebelumnya.
 * Menilai kebiasaan, bukan strategi. Hanya membaca; tidak menulis apa pun.
 */
class DisciplineService
{
    /** Halaman Rencana Trade baru ada sejak tanggal ini; trade sebelumnya tidak bisa punya rencana. */
    public const START = '2026-12-03';

    /** Rencana dianggap milik sebuah trade bila dicatat paling lama sekian hari sebelum tanggal masuk. */
    public const PLAN_WINDOW_DAYS = 7;

    public function __construct(
        private readonly PlanLogService $plans,
        private readonly PlanSizingService $sizing,
        private readonly PriceSeriesService $prices,
    ) {}

    /** @return array<string, mixed> */
    public function report(User $user): array
    {
        $plans = collect($this->plans->forUser($user->id));
        $trades = Trade::with('stock')->where('user_id', $user->id)->where('is_real', true)
            ->orderByDesc('entry_date')->orderByDesc('id')->get();
        [$counted, $older] = $trades->partition(fn (Trade $t) => $t->entry_date && $t->entry_date->toDateString() >= self::START);

        $rows = $counted->map(fn (Trade $t) => $this->evaluate($t, $plans))->values();
        $planned = $rows->whereNotNull('plan');
        $closed = $planned->where('closed', true);

        return [
            'rows' => $rows->all(),
            'older_count' => $older->count(),
            'total' => $rows->count(),
            'with_plan' => $planned->count(),
            'closed_with_plan' => $closed->count(),
            'stop_respected' => $closed->where('stop_ok', true)->count(),
            'loss_exceeded' => $closed->where('loss_ok', false)->count(),
            'oversized' => $planned->where('size_ok', false)->count(),
            'open_below_stop' => $rows->where('below_stop', true)->count(),
            'worst' => $closed->filter(fn (array $r) => $r['net_loss'] > 0)->sortByDesc('net_loss')->first(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $plans
     * @return array<string, mixed>
     */
    private function evaluate(Trade $trade, Collection $plans): array
    {
        $entryDate = $trade->entry_date->toDateString();
        $earliest = Carbon::parse($entryDate)->subDays(self::PLAN_WINDOW_DAYS)->toDateString();
        $plan = $plans->filter(fn (array $p) => strtoupper((string) $p['ticker']) === strtoupper((string) $trade->ticker)
            && $p['date'] >= $earliest && $p['date'] <= $entryDate)->last();

        $shares = (int) $trade->lot_size;
        $entry = (float) $trade->entry_price;
        $closed = $trade->status === 'closed' && $trade->exit_price !== null;
        $netLoss = $closed ? (($entry - (float) $trade->exit_price) + PlanSizingService::FEE * $entry) * $shares : null;

        $row = [
            'id' => $trade->id,
            'ticker' => $trade->ticker,
            'entry_date' => $trade->entry_date,
            'entry' => $entry,
            'shares' => $shares,
            'closed' => $closed,
            'exit' => $closed ? (float) $trade->exit_price : null,
            'net_loss' => $netLoss,
            'plan' => null,
            'size_ok' => null,
            'stop_ok' => null,
            'loss_ok' => null,
            'below_stop' => null,
        ];
        if (! $plan) {
            return $row;
        }

        $stop = (float) $plan['stop'];
        $plannedShares = (int) $plan['lots'] * PlanSizingService::LOT;
        $plannedLoss = $plannedShares * (((float) $plan['entry'] - $stop) + PlanSizingService::FEE * (float) $plan['entry']);
        $tick = $this->sizing->tick($stop);

        $row['plan'] = ['date' => Carbon::parse($plan['date']), 'stop' => $stop, 'shares' => $plannedShares, 'max_loss' => $plannedLoss];
        $row['size_ok'] = $shares <= $plannedShares;
        if ($closed) {
            // Toleransi satu fraksi harga untuk keluar tepat di sekitar stop.
            $row['stop_ok'] = (float) $trade->exit_price >= $stop - $tick;
            $row['loss_ok'] = $netLoss <= $plannedLoss + $tick * $shares;
        } elseif ($trade->stock) {
            $last = $this->prices->latestSnapshot($trade->stock);
            $row['below_stop'] = $last && $last->price_date->toDateString() >= $entryDate ? (float) $last->close < $stop : null;
        }

        return $row;
    }
}
