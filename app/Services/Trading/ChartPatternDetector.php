<?php

namespace App\Services\Trading;

use Carbon\Carbon;

/**
 * Deteksi pola candle + garis support/resisten otomatis untuk tombol "Pola" di chart.
 *
 * KETERANGAN, bukan sinyal beli/jual: keunggulannya diukur terpisah oleh `patterns:evaluate`.
 * Aturannya tetap (dikunci 3 Des 2026, bukan hasil optimasi). Tanpa data masa depan:
 * - hanya candle yang SUDAH SELESAI yang dibaca;
 * - puncak/lembah baru sah setelah PIVOT candle di kanannya selesai;
 * - tanda tembus di candle i memakai garis yang sudah terbentuk sebelum candle i.
 */
class ChartPatternDetector
{
    public const PIVOT = 3;

    public const LEVEL_WINDOW = 100;     // garis dibentuk dari puncak/lembah 100 candle terakhir

    public const DISPLAY_WINDOW = 120;   // label hanya ditampilkan di 120 candle selesai terakhir

    public const MIN_TOUCHES = 3;

    public const MIN_RANGE_TICKS = 4;    // candle lebih sempit dari ini dianggap gangguan fraksi harga

    public const TREND_BARS = 5;

    public const FEED_DELAY_MINUTES = 11; // data Yahoo tertunda ±10 menit

    /** kode => [label pendek, nama, arah menurut buku] */
    public const PATTERNS = [
        'bull_engulfing' => ['BE+', 'Hijau menelan merah (bullish engulfing)', 'up'],
        'bear_engulfing' => ['BE−', 'Merah menelan hijau (bearish engulfing)', 'down'],
        'hammer' => ['H', 'Palu, ekor bawah (hammer)', 'up'],
        'shooting_star' => ['SS', 'Ekor atas (shooting star)', 'down'],
        'doji' => ['D', 'Ragu-ragu (doji)', 'neutral'],
        'break_up' => ['TEMBUS', 'Tembus atap (resisten)', 'up'],
        'break_down' => ['JEBOL', 'Jebol lantai (support)', 'down'],
    ];

    /**
     * Payload untuk chart.
     *
     * @param  list<array<string, mixed>>  $bars  bar chart (time, raw_date, raw_time?, open, high, low, close)
     * @return array{events: list<array<string, mixed>>, resistance: ?array<string, mixed>, support: ?array<string, mixed>, closed_bars: int, last_closed: ?string, window: int}
     */
    public function detect(array $bars, string $tf, ?Carbon $now = null): array
    {
        $bars = $this->closedBars($bars, $tf, $now ?? Carbon::now('Asia/Jakarta'));
        $n = count($bars);
        $from = max(0, $n - self::DISPLAY_WINDOW);

        $events = array_map(function (array $e) use ($bars) {
            $b = $bars[$e['i']];
            [$short, $name, $side] = self::PATTERNS[$e['code']];

            return [
                'time' => $b['time'], 'at' => (string) ($b['raw_time'] ?? $b['raw_date']), 'code' => $e['code'],
                'short' => $short, 'name' => $name, 'side' => $side, 'close' => $b['close'], 'level' => $e['level'],
            ];
        }, $this->events($bars, $from));

        $levels = $this->levelsAt($bars, $n, $this->pivots($bars));
        foreach (['resistance' => 1, 'support' => -1] as $key => $dir) {
            if ($levels[$key] === null) {
                continue;
            }
            $beyond = 0;
            for ($i = $levels[$key]['first']; $i < $n; $i++) {
                $beyond += ($bars[$i]['close'] - $levels[$key]['price']) * $dir > 0 ? 1 : 0;
            }
            $levels[$key] = ['price' => $levels[$key]['price'], 'touches' => $levels[$key]['touches'], 'closes_beyond' => $beyond];
        }

        return $levels + [
            'events' => $events,
            'closed_bars' => $n,
            'last_closed' => $n ? (string) ($bars[$n - 1]['raw_time'] ?? $bars[$n - 1]['raw_date']) : null,
            'window' => self::DISPLAY_WINDOW,
        ];
    }

    /**
     * Semua kejadian mulai indeks $from, masing-masing hanya memakai data sampai candle itu.
     * $bars harus berisi candle yang sudah selesai saja.
     *
     * @param  list<array<string, mixed>>  $bars
     * @return list<array{i: int, code: string, level: ?float}>
     */
    public function events(array $bars, int $from = 0): array
    {
        $out = [];
        $pivots = $this->pivots($bars);

        for ($i = max(1, $from), $n = count($bars); $i < $n; $i++) {
            $code = $this->candlePattern($bars, $i);
            if ($code !== null) {
                $out[] = ['i' => $i, 'code' => $code, 'level' => null];
            }
            $levels = $this->levelsAt($bars, $i, $pivots);
            $close = $bars[$i]['close'];
            $prev = $bars[$i - 1]['close'];
            $r = $levels['resistance']['price'] ?? null;
            $s = $levels['support']['price'] ?? null;
            if ($r !== null && $close > $r && $prev <= $r) {
                $out[] = ['i' => $i, 'code' => 'break_up', 'level' => $r];
            }
            if ($s !== null && $close < $s && $prev >= $s) {
                $out[] = ['i' => $i, 'code' => 'break_down', 'level' => $s];
            }
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $bars */
    public function candlePattern(array $bars, int $i): ?string
    {
        if ($i < self::TREND_BARS + 1) {
            return null;
        }
        $b = $bars[$i];
        $p = $bars[$i - 1];
        $tick = $this->tick($b['close']);
        $range = $b['high'] - $b['low'];
        if ($range < self::MIN_RANGE_TICKS * $tick) {
            return null;
        }
        $body = abs($b['close'] - $b['open']);
        $top = $b['high'] - max($b['open'], $b['close']);
        $bottom = min($b['open'], $b['close']) - $b['low'];
        $trend = $p['close'] - $bars[$i - 1 - self::TREND_BARS]['close']; // arah 5 candle sebelumnya
        $prevBody = abs($p['close'] - $p['open']);
        $engulfs = $prevBody > 0 && $body > $prevBody;
        $shortWick = max($tick, 0.1 * $range);

        return match (true) {
            $engulfs && $trend < 0 && $b['close'] > $b['open'] && $p['close'] < $p['open']
                && $b['open'] <= $p['close'] && $b['close'] >= $p['open'] => 'bull_engulfing',
            $engulfs && $trend > 0 && $b['close'] < $b['open'] && $p['close'] > $p['open']
                && $b['open'] >= $p['close'] && $b['close'] <= $p['open'] => 'bear_engulfing',
            $trend < 0 && $bottom >= 2 * max($body, $tick) && $top <= $shortWick => 'hammer',
            $trend > 0 && $top >= 2 * max($body, $tick) && $bottom <= $shortWick => 'shooting_star',
            $body <= 0.1 * $range => 'doji',
            default => null,
        };
    }

    /**
     * Puncak (high) dan lembah (low): ekstrem di antara PIVOT candle kiri-kanannya.
     *
     * @param  list<array<string, mixed>>  $bars
     * @return array{high: list<array{i: int, price: float}>, low: list<array{i: int, price: float}>}
     */
    public function pivots(array $bars): array
    {
        $out = ['high' => [], 'low' => []];
        for ($i = self::PIVOT, $n = count($bars); $i < $n - self::PIVOT; $i++) {
            foreach (['high', 'low'] as $key) {
                $window = array_column(array_slice($bars, $i - self::PIVOT, 2 * self::PIVOT + 1), $key);
                $extreme = $key === 'high' ? max($window) : min($window);
                $last = $out[$key] === [] ? null : $out[$key][count($out[$key]) - 1]['i'];
                if ($bars[$i][$key] == $extreme && ($last === null || $i - $last > self::PIVOT)) {
                    $out[$key][] = ['i' => $i, 'price' => (float) $bars[$i][$key]];
                }
            }
        }

        return $out;
    }

    /**
     * Garis yang diketahui sebelum candle $end (hanya memakai $bars[0..$end-1]).
     *
     * @param  list<array<string, mixed>>  $bars
     * @param  array{high: list<array{i: int, price: float}>, low: list<array{i: int, price: float}>}  $pivots
     * @return array{resistance: ?array{price: float, touches: int, first: int}, support: ?array{price: float, touches: int, first: int}}
     */
    public function levelsAt(array $bars, int $end, array $pivots): array
    {
        if ($end < 2 * self::PIVOT + 1) {
            return ['resistance' => null, 'support' => null];
        }
        $start = max(0, $end - self::LEVEL_WINDOW);
        $sum = 0.0;
        for ($i = $start; $i < $end; $i++) {
            $sum += $bars[$i]['high'] - $bars[$i]['low'];
        }
        $reference = $bars[$end - 1]['close'];
        $tolerance = max($this->tick($reference), 0.35 * $sum / ($end - $start));

        $found = [];
        foreach (['resistance' => 'high', 'support' => 'low'] as $name => $key) {
            $inWindow = array_values(array_filter($pivots[$key], fn ($p) => $p['i'] >= $start && $end > $p['i'] + self::PIVOT));
            $best = null;
            foreach ($inWindow as $candidate) {
                // resisten harus di atas (atau pas di) harga terakhir, support di bawahnya
                if (($candidate['price'] - $reference) * ($key === 'high' ? 1 : -1) < -$tolerance) {
                    continue;
                }
                $members = array_filter($inWindow, fn ($p) => abs($p['price'] - $candidate['price']) <= $tolerance);
                $touches = count($members);
                if ($touches >= self::MIN_TOUCHES && ($best === null || $touches >= $best['touches'])) { // seri: yang terbaru
                    $best = ['price' => $candidate['price'], 'touches' => $touches, 'first' => reset($members)['i']];
                }
            }
            $found[$name] = $best;
        }

        // garis bersilang tidak bermakna: simpan yang sentuhannya lebih banyak
        if ($found['resistance'] && $found['support'] && $found['support']['price'] >= $found['resistance']['price']) {
            $found[$found['support']['touches'] > $found['resistance']['touches'] ? 'resistance' : 'support'] = null;
        }

        return $found;
    }

    /**
     * Buang candle yang masih berjalan (dan bar cuplikan di luar kelipatan menit pada 5m/15m).
     *
     * @param  list<array<string, mixed>>  $bars
     * @return list<array<string, mixed>>
     */
    public function closedBars(array $bars, string $tf, Carbon $now): array
    {
        return array_values(array_filter($bars, function (array $b) use ($tf, $now) {
            if (in_array($tf, ['5m', '15m', '1h'], true)) {
                $raw = (string) $b['raw_time'];
                if ($tf !== '1h' && ((int) substr($raw, 14, 2) % (int) $tf !== 0 || substr($raw, 17, 2) !== '00')) {
                    return false;
                }
                $start = Carbon::parse($tf === '1h' ? substr($raw, 0, 13).':00:00' : $raw, 'Asia/Jakarta');
                $minutes = $tf === '1h' ? 60 : (int) $tf;

                return $start->addMinutes($minutes + self::FEED_DELAY_MINUTES)->lessThanOrEqualTo($now);
            }
            $day = Carbon::parse((string) $b['raw_date'], 'Asia/Jakarta');
            if ($tf === '1w') {
                $day = $day->startOfWeek(Carbon::MONDAY)->addDays(4);
            }

            return $day->setTime(16, 30)->lessThanOrEqualTo($now);
        }));
    }

    public function tick(float $price): int
    {
        return $price < 200 ? 1 : ($price < 500 ? 2 : ($price < 2000 ? 5 : ($price < 5000 ? 10 : 25)));
    }
}
