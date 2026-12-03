<?php

namespace App\Services\Trading;

use Carbon\Carbon;

/**
 * Bentuk besar (tombol "Bentuk" di chart): double top/bottom, segitiga, bendera.
 *
 * KETERANGAN, bukan sinyal beli/jual: keunggulannya diukur oleh `patterns:evaluate`. Aturan tetap ditulis
 * sebelum hasil uji dilihat (3 Des 2026), tidak dioptimasi.
 * - "sah" = ada candle selesai yang DITUTUP menembus garisnya; "terbentuk" = belum tembus, bisa batal.
 * - Tanpa data masa depan: bentuk baru diketahui setelah puncak/lembahnya terkonfirmasi (3 candle).
 * Pasangan cerminnya (double bottom, bear flag) dihitung dengan membalik tanda harga.
 */
class ChartShapeDetector
{
    public const PEAK_GAP = [5, 60];     // jarak dua puncak (candle)

    public const CONFIRM_BARS = 30;      // batas menunggu tembus

    public const TRIANGLE_SPAN = [10, 60];

    public const POLE_BARS = 8;

    public const POLE_RANGES = 5;        // tinggi tiang >= 5x rata-rata rentang candle sebelum tiang

    public const FLAG_BARS = [4, 20];

    public const FLAG_RETRACE = 0.5;

    public const SHOWN_CONFIRMED = 4;

    /** kode => [label di chart, nama, arah menurut buku] */
    public const NAMES = [
        'double_top' => ['DUA PUNCAK', 'Dua puncak (double top)', 'down'],
        'double_bottom' => ['DUA LEMBAH', 'Dua lembah (double bottom)', 'up'],
        'triangle_up' => ['SEGITIGA ↑', 'Segitiga tembus naik', 'up'],
        'triangle_down' => ['SEGITIGA ↓', 'Segitiga tembus turun', 'down'],
        'triangle' => ['SEGITIGA', 'Segitiga', 'neutral'],
        'bull_flag' => ['BENDERA ↑', 'Bendera naik (bull flag)', 'up'],
        'bear_flag' => ['BENDERA ↓', 'Bendera turun (bear flag)', 'down'],
    ];

    public function __construct(private readonly ChartPatternDetector $base) {}

    /**
     * Payload untuk chart: beberapa bentuk sah terbaru + semua yang sedang terbentuk.
     *
     * @param  list<array<string, mixed>>  $bars
     * @return list<array<string, mixed>>
     */
    public function detect(array $bars, string $tf, ?Carbon $now = null): array
    {
        $bars = $this->base->closedBars($bars, $tf, $now ?? Carbon::now('Asia/Jakarta'));
        $n = count($bars);
        $all = $this->shapes($bars);
        $confirmed = array_values(array_filter($all, fn ($s) => $s['status'] === 'sah' && $s['known'] >= $n - ChartPatternDetector::DISPLAY_WINDOW));
        $shown = [...array_slice($confirmed, -self::SHOWN_CONFIRMED), ...array_filter($all, fn ($s) => $s['status'] === 'terbentuk')];
        $at = fn (int $i) => (string) ($bars[$i]['raw_time'] ?? $bars[$i]['raw_date']);

        return array_map(function (array $s) use ($bars, $at) {
            [$short, $name, $side] = self::NAMES[$s['code']];

            return [
                'id' => $s['code'].'-'.$at($s['start']).'-'.$at($s['known']),
                'code' => $s['code'], 'short' => $short.($s['status'] === 'sah' ? '' : ' ?'),
                'name' => $name.($s['kind'] ? ' ('.$s['kind'].')' : ''), 'side' => $side, 'status' => $s['status'],
                'at' => $at($s['known']), 'time' => $bars[$s['known']]['time'], 'note' => $s['note'],
                'triggers' => $s['triggers'], 'cancel' => $s['cancel'],
                'lines' => array_map(fn (array $line) => array_map(
                    fn (array $p) => ['time' => $bars[$p[0]]['time'], 'value' => round($p[1], 2)], $line), $s['lines']),
            ];
        }, $shown);
    }

    /**
     * Kejadian "sah" untuk uji: indeks = candle saat bentuk itu pertama kali bisa diketahui sudah tembus.
     *
     * @param  list<array<string, mixed>>  $bars
     * @return list<array{i: int, code: string, level: ?float}>
     */
    public function events(array $bars): array
    {
        return array_values(array_map(
            fn ($s) => ['i' => $s['known'], 'code' => $s['code'], 'level' => $s['level']],
            array_filter($this->shapes($bars), fn ($s) => $s['status'] === 'sah')
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $bars  candle selesai
     * @return list<array<string, mixed>> diurutkan menurut candle diketahui
     */
    public function shapes(array $bars): array
    {
        $mirror = array_map(fn (array $b) => ['open' => -$b['open'], 'high' => -$b['low'], 'low' => -$b['high'], 'close' => -$b['close']] + $b, $bars);

        $all = [
            ...$this->doubleTops($bars, 'double_top', 1),
            ...$this->doubleTops($mirror, 'double_bottom', -1),
            ...$this->triangles($bars),
            ...$this->flags($bars, 'bull_flag', 1),
            ...$this->flags($mirror, 'bear_flag', -1),
        ];
        usort($all, fn ($a, $b) => [$a['known'], $a['code']] <=> [$b['known'], $b['code']]);

        return $all;
    }

    /** @return list<array<string, mixed>> */
    private function doubleTops(array $bars, string $code, int $sign): array
    {
        $n = count($bars);
        $highs = $this->base->pivots($bars)['high'];
        $found = [];

        foreach ($highs as $j => $second) {
            $knownAt = $second['i'] + ChartPatternDetector::PIVOT;
            [$range, $tick] = $this->unit($bars, $knownAt + 1);
            $tolerance = max($tick, 0.5 * $range);

            for ($m = $j - 1; $m >= 0; $m--) {
                $first = $highs[$m];
                $gap = $second['i'] - $first['i'];
                if ($gap > self::PEAK_GAP[1]) {
                    break;
                }
                if ($gap < self::PEAK_GAP[0]) {
                    continue;
                }
                $between = array_slice($bars, $first['i'] + 1, $gap - 1);
                $top = max($first['price'], $second['price']);
                if (max(array_column($between, 'high')) > $top + $tolerance) {
                    break;
                }
                if (abs($first['price'] - $second['price']) > $tolerance) {
                    continue;
                }
                $lows = array_column($between, 'low');
                $neck = min($lows);
                $before = array_column(array_slice($bars, max(0, $first['i'] - 20), min(20, $first['i'])), 'low');
                if (min($first['price'], $second['price']) - $neck < max(4 * $tick, 2 * $range) || $before === [] || min($before) > $neck) {
                    continue;
                }

                $breakAt = null;
                $last = min($n - 1, $second['i'] + self::CONFIRM_BARS);
                for ($k = $second['i'] + 1; $k <= $last; $k++) {
                    if ($bars[$k]['close'] > $top + $tolerance) {
                        break 2; // batal: puncak ditembus
                    }
                    if ($bars[$k]['close'] < $neck) {
                        $breakAt = $k;
                        break;
                    }
                }
                if ($breakAt === null && $n - 1 >= $second['i'] + self::CONFIRM_BARS) {
                    break; // kedaluwarsa
                }

                $known = $breakAt === null ? $n - 1 : max($breakAt, $knownAt);
                $zigzag = [[$first['i'], $first['price']], [$first['i'] + 1 + array_search($neck, $lows), $neck], [$second['i'], $second['price']]];
                if ($breakAt !== null) {
                    $zigzag[] = [$breakAt, $bars[$breakAt]['close']];
                }
                $trigger = $this->trigger($sign > 0 ? 'below' : 'above', $sign * $neck);
                $shape = $this->shape($code, $first['i'], $known, $breakAt !== null, $neck, $sign,
                    [$zigzag, [[$first['i'], $neck], [$known, $neck]]],
                    $breakAt !== null ? 'candle ditutup menembus batas '.$this->num($neck) : $this->waitText([$trigger]));
                if ($breakAt === null) {
                    $cancel = $this->trigger($sign > 0 ? 'above' : 'below', $sign * ($top + $tolerance));
                    $shape = ['triggers' => [$trigger], 'cancel' => 'Batal bila candle ditutup '.$this->side($cancel).'.'] + $shape;
                }
                $found[$breakAt === null ? 'open' : $known] = $shape;
                break; // cukup pasangan terdekat
            }
        }

        return array_values($found);
    }

    /** @return list<array<string, mixed>> */
    private function triangles(array $bars): array
    {
        $n = count($bars);
        $pivots = $this->base->pivots($bars);
        $moments = array_unique(array_map(fn ($p) => $p['i'] + ChartPatternDetector::PIVOT, [...$pivots['high'], ...$pivots['low']]));
        sort($moments);
        $found = [];
        $forming = null;

        foreach ($moments as $idx => $e) {
            $known = fn (array $list) => array_slice(array_values(array_filter($list, fn ($p) => $e >= $p['i'] + ChartPatternDetector::PIVOT)), -2);
            $h = $known($pivots['high']);
            $l = $known($pivots['low']);
            if (count($h) < 2 || count($l) < 2 || max($h[0]['i'], $l[0]['i']) >= min($h[1]['i'], $l[1]['i'])) {
                continue;
            }
            $start = min($h[0]['i'], $l[0]['i']);
            $latest = max($h[1]['i'], $l[1]['i']);
            if ($latest - $start < self::TRIANGLE_SPAN[0] || $latest - $start > self::TRIANGLE_SPAN[1]) {
                continue;
            }
            [$range, $tick] = $this->unit($bars, $e + 1);
            $tolerance = max($tick, 0.5 * $range);
            $dh = $h[1]['price'] - $h[0]['price'];
            $dl = $l[1]['price'] - $l[0]['price'];
            $kind = match (true) {
                abs($dh) <= $tolerance && $dl > $tolerance => 'atap rata',
                abs($dl) <= $tolerance && $dh < -$tolerance => 'dasar rata',
                $dh < -$tolerance && $dl > $tolerance => 'simetris',
                default => null,
            };
            if ($kind === null) {
                continue;
            }
            $upper = fn (int $x) => $kind === 'atap rata' ? max($h[0]['price'], $h[1]['price']) : $h[0]['price'] + $dh * ($x - $h[0]['i']) / ($h[1]['i'] - $h[0]['i']);
            $lower = fn (int $x) => $kind === 'dasar rata' ? min($l[0]['price'], $l[1]['price']) : $l[0]['price'] + $dl * ($x - $l[0]['i']) / ($l[1]['i'] - $l[0]['i']);
            if ($upper($start) - $lower($start) < max(4 * $tick, 2 * $range) || $upper($e) <= $lower($e)) {
                continue;
            }
            for ($x = $start; $x <= $latest; $x++) {
                if ($bars[$x]['close'] > $upper($x) + $tolerance || $bars[$x]['close'] < $lower($x) - $tolerance) {
                    continue 2;
                }
            }

            $next = $moments[$idx + 1] ?? null;
            $last = min($n - 1, $latest + self::CONFIRM_BARS, $next ?? $n - 1);
            $breakAt = null;
            $up = false;
            for ($k = $latest + 1; $k <= $last && $upper($k) > $lower($k); $k++) {
                if ($bars[$k]['close'] > $upper($k) || $bars[$k]['close'] < $lower($k)) {
                    $breakAt = $k;
                    $up = $bars[$k]['close'] > $upper($k);
                    break;
                }
            }
            if ($breakAt === null && ($next !== null || $n - 1 >= $latest + self::CONFIRM_BARS || $upper($n - 1) <= $lower($n - 1))) {
                continue;
            }

            $at = $breakAt === null ? $n - 1 : max($breakAt, $e);
            $code = $breakAt === null ? 'triangle' : ($up ? 'triangle_up' : 'triangle_down');
            $level = $breakAt === null ? null : ($up ? $upper($breakAt) : $lower($breakAt));
            $shape = $this->shape($code, $start, $at, $breakAt !== null, $level, 1,
                [[[$h[0]['i'], $upper($h[0]['i'])], [$at, $upper($at)]], [[$l[0]['i'], $lower($l[0]['i'])], [$at, $lower($at)]]],
                $breakAt !== null ? 'candle ditutup menembus batas '.$this->num($level) : $this->waitText([$this->trigger('above', $upper($at)), $this->trigger('below', $lower($at))]),
                $kind);
            if ($breakAt === null) {
                $forming = ['triggers' => [$this->trigger('above', $upper($at)), $this->trigger('below', $lower($at))]] + $shape;
            } else {
                $found[$code.$breakAt] ??= $shape;
            }
        }

        return array_values($forming ? [...$found, $forming] : $found);
    }

    /** @return list<array<string, mixed>> */
    private function flags(array $bars, string $code, int $sign): array
    {
        $n = count($bars);
        $found = [];
        $forming = null;
        [$minBars, $maxBars] = self::FLAG_BARS;

        for ($t = self::POLE_BARS; $t < $n; $t++) {
            $pole = array_slice($bars, $t - self::POLE_BARS, self::POLE_BARS + 1);
            $top = $bars[$t]['high'];
            if ($top < max(array_column($pole, 'high'))) {
                continue;
            }
            $lows = array_column(array_slice($pole, 0, self::POLE_BARS), 'low');
            $base = $t - self::POLE_BARS + array_search(min($lows), $lows);
            if ($base < 20) {
                continue;
            }
            [$range, $tick] = $this->unit($bars, $base);
            $height = $top - $bars[$base]['low'];
            if ($height < max(6 * $tick, self::POLE_RANGES * $range)) {
                continue;
            }

            $floor = $top - self::FLAG_RETRACE * $height;
            $breakAt = null;
            $alive = true;
            for ($k = $t + 1; $k <= min($n - 1, $t + $maxBars + 1); $k++) {
                if ($k - $t - 1 >= $minBars) {
                    [$slope, $upper] = $this->channel($bars, $t + 1, $k - 1);
                    if ($slope <= 0 && $bars[$k]['close'] > $upper + $slope * $k) {
                        $breakAt = $k;
                        break;
                    }
                }
                if ($bars[$k]['high'] > $top || $bars[$k]['low'] < $floor) {
                    $alive = false; // tiang berlanjut atau koreksi terlalu dalam
                    break;
                }
            }

            $end = $breakAt !== null ? $breakAt - 1 : $n - 1;
            if ($breakAt === null && (! $alive || $end - $t < $minBars || $end - $t > $maxBars)) {
                continue;
            }
            [$slope, $upper, $lower] = $this->channel($bars, $t + 1, $end);
            if ($breakAt === null && $slope > 0) {
                continue;
            }
            $at = $breakAt ?? $n - 1;
            $line = $upper + $slope * $at;
            $trigger = $this->trigger($sign > 0 ? 'above' : 'below', $sign * $line);
            $shape = $this->shape($code, $base, $at, $breakAt !== null, $line, $sign, [
                [[$base, $bars[$base]['low']], [$t, $top]],
                [[$t + 1, $upper + $slope * ($t + 1)], [$at, $line]],
                [[$t + 1, $lower + $slope * ($t + 1)], [$at, $lower + $slope * $at]],
            ], $breakAt !== null ? 'candle ditutup menembus batas bendera '.$this->num($line) : $this->waitText([$trigger]));

            if ($breakAt === null) {
                $cancel = $this->trigger($sign > 0 ? 'below' : 'above', $sign * $floor);
                $forming = ['triggers' => [$trigger], 'cancel' => 'Batal bila harga sempat '.$this->side($cancel).' (koreksi lebih dari separuh tiang).'] + $shape;
            } elseif (! isset($found[$breakAt]) || $top > $found[$breakAt]['pole']) {
                $found[$breakAt] = $shape + ['pole' => $top];
            }
        }

        return array_values($forming ? [...$found, $forming] : $found);
    }

    /**
     * Saluran bendera: kemiringan dari regresi harga tutup, garis atas/bawah digeser membungkus candle.
     *
     * @return array{0: float, 1: float, 2: float} kemiringan, intersep atas, intersep bawah (x = indeks)
     */
    private function channel(array $bars, int $from, int $to): array
    {
        $count = $to - $from + 1;
        $meanX = ($from + $to) / 2;
        $meanY = array_sum(array_column(array_slice($bars, $from, $count), 'close')) / $count;
        $num = $den = 0.0;
        for ($x = $from; $x <= $to; $x++) {
            $num += ($x - $meanX) * ($bars[$x]['close'] - $meanY);
            $den += ($x - $meanX) ** 2;
        }
        $slope = $den > 0 ? $num / $den : 0.0;
        $upper = -INF;
        $lower = INF;
        for ($x = $from; $x <= $to; $x++) {
            $upper = max($upper, $bars[$x]['high'] - $slope * $x);
            $lower = min($lower, $bars[$x]['low'] - $slope * $x);
        }

        return [$slope, $upper, $lower];
    }

    /** @return array{0: float, 1: int} rata-rata rentang 100 candle sebelum $end, dan fraksi harga */
    private function unit(array $bars, int $end): array
    {
        $slice = array_slice($bars, max(0, $end - ChartPatternDetector::LEVEL_WINDOW), min($end, ChartPatternDetector::LEVEL_WINDOW));

        return [
            array_sum(array_map(fn ($b) => $b['high'] - $b['low'], $slice)) / max(1, count($slice)),
            $this->base->tick(abs((float) $bars[$end - 1]['close'])),
        ];
    }

    /**
     * @param  list<list<array{0: int, 1: float}>>  $lines
     * @return array<string, mixed>
     */
    private function shape(string $code, int $start, int $known, bool $confirmed, ?float $level, int $sign, array $lines, string $note, ?string $kind = null): array
    {
        return [
            'code' => $code, 'kind' => $kind, 'start' => $start, 'known' => $known, 'status' => $confirmed ? 'sah' : 'terbentuk',
            'level' => $level === null ? null : $sign * $level, 'note' => $note, 'triggers' => [], 'cancel' => null,
            'lines' => array_map(fn (array $line) => array_map(fn (array $p) => [$p[0], $sign * $p[1]], $line), $lines),
        ];
    }

    /**
     * Batas yang ditunggu, harga asli (sudah dibalik untuk pola cermin).
     *
     * @return array{dir: 'above'|'below', price: float}
     */
    private function trigger(string $dir, float $price): array
    {
        return ['dir' => $dir, 'price' => round($price, 2)];
    }

    /** "di atas X" dibulatkan ke bawah dan "di bawah X" ke atas, supaya angka di layar tidak lebih ketat dari aturan. */
    private function side(array $trigger): string
    {
        return $trigger['dir'] === 'above' ? 'di atas '.$this->num(floor($trigger['price'])) : 'di bawah '.$this->num(ceil($trigger['price']));
    }

    /** @param list<array{dir: string, price: float}> $triggers */
    private function waitText(array $triggers): string
    {
        return 'jadi bila candle ditutup '.implode(' atau ', array_map(fn (array $t) => $this->side($t), $triggers));
    }

    private function num(float $price): string
    {
        return number_format(abs($price), 0, ',', '.');
    }
}
