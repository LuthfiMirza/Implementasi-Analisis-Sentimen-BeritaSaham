<?php

namespace App\Services\Trading;

use App\Models\Trade;
use App\Services\MarketData\YahooLiveBarsService;
use Illuminate\Support\Carbon;

/**
 * Satu sumber angka untuk tanda Beli uji maju (aturan jual TERKUNCI), dipakai alert Telegram dan kartu /trades.
 * Data: arsip intraday + bila diminta bar Yahoo berjalan (tertunda sekitar 10 menit). Hanya membaca.
 */
class ForwardMarkLevelService
{
    public function __construct(
        private readonly ChartTrailingStopService $trailing,
        private readonly YahooLiveBarsService $live,
    ) {}

    /** @return array{sim: ?array<string, mixed>, live_ok: bool} */
    public function simulate(string $code, string $date, ?string $time, float $price, bool $withLive): array
    {
        $L = ChartTrailingStopService::LOCKED_RULE;
        $trailing = $this->trailing;
        $liveOk = false;
        if ($withLive) {
            $feeds = ['5m' => $this->live->fetch($code, '5m'), '15m' => $this->live->fetch($code, '15m')];
            $liveOk = $feeds['5m']['ok'];
            $trailing = $trailing->withLiveBars($code, array_map(fn (array $f) => $f['bars'], $feeds));
        }

        return [
            'sim' => $trailing->simulate($code, $date, $time, $price, $L['pct'], $L['trigger'], $L['tight_after'], $L['tight_pct']),
            'live_ok' => $liveOk,
        ];
    }

    /**
     * Ringkasan level untuk kartu trade tanda manual. Trade open ikut memakai bar berjalan; trade closed hanya arsip.
     *
     * @return array{initial_stop: float, stop: float, trail_pct: float, tight_pct: float, tighten_price: float, tightened: bool,
     *     peak: float, peak_pct: float, peak_time: ?string, exit: ?array{price: float, time: string}, as_of: ?string, live: bool}
     */
    public function forTrade(Trade $trade): array
    {
        $L = ChartTrailingStopService::LOCKED_RULE;
        $entry = (float) $trade->entry_price;
        $date = Carbon::parse($trade->entry_date)->format('Y-m-d');
        $time = $trade->indicators_snapshot['bar_time'] ?? null;
        $r = $this->simulate(strtoupper((string) $trade->ticker), $date, $time, $entry, $trade->status === 'open');
        $sim = $r['sim'];

        $initial = ChartTrailingStopService::tickFloor($entry * (1 - $L['pct'] / 100));
        $peak = (float) ($sim['peak']['price'] ?? $entry);
        $tightened = $peak >= $entry * (1 + $L['tight_after'] / 100);
        $path = $sim['path'] ?? [];
        $raw = $entry * (1 + $L['tight_after'] / 100);
        $tick = ChartTrailingStopService::tickSize($raw);

        return [
            'initial_stop' => $initial,
            // level jual yang berlaku; bila sudah tercapai: level terakhir sebelum keluar
            'stop' => (float) ($sim['stop_now'] ?? ($path !== [] ? $path[count($path) - 1]['stop'] : $initial)),
            'trail_pct' => (float) ($tightened ? $L['tight_pct'] : $L['pct']),
            'tight_pct' => (float) $L['tight_pct'],
            'tighten_price' => (float) (ceil($raw / $tick - 1e-9) * $tick),
            'tightened' => $tightened,
            'peak' => $peak,
            'peak_pct' => $entry > 0 ? round(($peak / $entry - 1) * 100, 2) : 0.0,
            'peak_time' => $sim['peak']['time'] ?? null,
            'exit' => ($sim['exit'] ?? null) !== null ? ['price' => (float) $sim['exit']['price'], 'time' => $sim['exit']['time']] : null,
            'as_of' => $sim['last']['time'] ?? null,
            'live' => $r['live_ok'],
        ];
    }
}
