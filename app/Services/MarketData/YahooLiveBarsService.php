<?php

namespace App\Services\MarketData;

use App\Models\Stock;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Bar Yahoo terbaru untuk MODE LIVE di chart (/trades/{id} dan /pola/{kode}).
 *
 * HANYA untuk tampilan: hasilnya digabung di memori ke payload chart dan TIDAK ditulis ke intraday_prices /
 * stock_prices, supaya arsip riset dan aturan jual terkunci tetap memakai data arsip. Harga Yahoo untuk IDX
 * tertunda sekitar 10 menit, jadi "live" di sini bukan harga tick bursa.
 */
class YahooLiveBarsService
{
    private const CACHE_SECONDS = 20;

    /**
     * @param  '5m'|'15m'|'1d'  $interval
     * @return array{ok: bool, bars: array<string, array{open: float, high: float, low: float, close: float, volume: float}>, market_time: ?string, price: ?float}
     *                                                                                                                                                             kunci bars: 'Y-m-d H:i:s' (intraday, awal bar, WIB) atau 'Y-m-d' (harian)
     */
    public function fetch(string $ticker, string $interval): array
    {
        $key = "live-bars:{$ticker}:{$interval}";
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }

        $empty = ['ok' => false, 'bars' => [], 'market_time' => null, 'price' => null];
        try {
            $stock = Stock::where('code', $ticker)->first();
            $symbol = trim((string) ($stock?->yahoo_symbol ?: $ticker.'.JK'));
            $res = Http::withHeaders(['User-Agent' => 'Mozilla/5.0'])->timeout(8)
                ->get('https://query1.finance.yahoo.com/v8/finance/chart/'.rawurlencode($symbol), ['interval' => $interval, 'range' => '5d']);
            $result = $res->successful() ? ($res->json()['chart']['result'][0] ?? null) : null;
        } catch (\Throwable $e) {
            report($e);
            $result = null;
        }

        if ($result === null) {
            Cache::put($key, $empty, self::CACHE_SECONDS);

            return $empty;
        }

        $meta = $result['meta'] ?? [];
        $out = [
            'ok' => true,
            'bars' => $this->bucket($result, $interval),
            'market_time' => isset($meta['regularMarketTime'])
                ? Carbon::createFromTimestamp((int) $meta['regularMarketTime'], 'Asia/Jakarta')->toDateTimeString() : null,
            'price' => isset($meta['regularMarketPrice']) ? (float) $meta['regularMarketPrice'] : null,
        ];
        Cache::put($key, $out, self::CACHE_SECONDS);

        return $out;
    }

    /**
     * Kelompokkan ke awal bar. Yahoo mengirim bar berjalan dua kali (baris rata interval + cuplikan bertimestamp
     * transaksi terakhir, mis. 10:07:02): keduanya digabung ke bar yang sama.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, array{open: float, high: float, low: float, close: float, volume: float}>
     */
    private function bucket(array $result, string $interval): array
    {
        $q = $result['indicators']['quote'][0] ?? [];
        $step = match ($interval) {
            '5m' => 300, '15m' => 900, default => 0
        };
        $bars = [];

        foreach (($result['timestamp'] ?? []) as $i => $ts) {
            $o = $q['open'][$i] ?? null;
            $h = $q['high'][$i] ?? null;
            $l = $q['low'][$i] ?? null;
            $c = $q['close'][$i] ?? null;
            if ($o === null || $h === null || $l === null || $c === null || $c <= 0) {
                continue;
            }
            $at = Carbon::createFromTimestamp($step > 0 ? $ts - ($ts % $step) : $ts, 'Asia/Jakarta');
            $k = $step > 0 ? $at->toDateTimeString() : $at->toDateString();
            $bar = ['open' => round((float) $o, 2), 'high' => round((float) $h, 2), 'low' => round((float) $l, 2),
                'close' => round((float) $c, 2), 'volume' => (float) ($q['volume'][$i] ?? 0)];

            if (isset($bars[$k])) {
                $bars[$k]['high'] = max($bars[$k]['high'], $bar['high']);
                $bars[$k]['low'] = min($bars[$k]['low'], $bar['low']);
                $bars[$k]['close'] = $bar['close'];
                $bars[$k]['volume'] += $bar['volume'];
            } else {
                $bars[$k] = $bar;
            }
        }
        ksort($bars);

        return $bars;
    }
}
