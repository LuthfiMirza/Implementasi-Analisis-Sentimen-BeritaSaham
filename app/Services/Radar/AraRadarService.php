<?php

namespace App\Services\Radar;

use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * SC4: Radar ARA. Aturan dikunci di docs/research/SC4_PROTOCOL.md. Hanya membaca database.
 */
class AraRadarService
{
    public const CATEGORIES = [
        'ara' => 'Tutup di ARA',
        'dekat_ara' => 'Dekat ARA (≥70% batas)',
        'beruntun' => 'ARA beruntun (≥2 hari)',
        'volume' => 'Volume ≥3× rata-rata 20 hari',
    ];

    protected const BOARDS = ['1', '2', '5'];

    protected const MIN_VALUE = 1_000_000_000;

    private const FEE_PCT = 0.8;

    private const BOOTSTRAP = 2000;

    private const SEED = 20261208;

    private const MIN_SAMPLE = 30;

    public static function limitPct(int $previous): int
    {
        return $previous <= 200 ? 35 : ($previous <= 5000 ? 25 : 20);
    }

    /** Harga ARA: previous × (1 + batas) dibulatkan ke bawah ke fraksi harga. */
    public static function araPrice(int $previous): int
    {
        $raw = intdiv($previous * (100 + self::limitPct($previous)), 100);
        $tick = $raw < 200 ? 1 : ($raw < 500 ? 2 : ($raw < 2000 ? 5 : ($raw < 5000 ? 10 : 25)));

        return intdiv($raw, $tick) * $tick;
    }

    /**
     * Isi radar pada hari data resmi terbaru (atau tanggal yang diminta).
     *
     * @return array{date: ?string, items: list<array<string, mixed>>}
     */
    public function radarFor(?string $date = null): array
    {
        $dates = $this->tradingDates();
        $date ??= $dates === [] ? null : $dates[count($dates) - 1];
        $i = $date === null ? false : array_search($date, $dates, true);
        if ($i === false) {
            return ['date' => null, 'items' => []];
        }

        $bars = $this->loadBars($dates[max(0, $i - 20)], $date);
        $items = [];
        foreach ($bars as $code => $series) {
            $s = $this->signal($series, $dates, $i);
            if ($s !== null && $s['categories'] !== []) {
                $items[] = ['code' => (string) $code] + $s;
            }
        }
        usort($items, fn ($a, $b) => [$b['change_pct'], $a['code']] <=> [$a['change_pct'], $b['code']]);

        return ['date' => $date, 'items' => $items];
    }

    /** Studi historis atas seluruh data resmi yang ada. */
    public function study(): array
    {
        $dates = $this->tradingDates();
        $bars = $this->loadBars(null, null);
        $n = count($dates);

        // Per tanggal sinyal: jumlah semesta & hasil D+1/D+5 semesta, serta tiap kategori.
        $days = [];
        $excluded = ['locked' => 0, 'no_open' => 0, 'ret1_missing' => 0, 'ret5_missing' => 0];
        for ($i = 0; $i < $n - 1; $i++) {
            $universe = ['n' => 0, 'close_ara' => 0, 'touch_ara' => 0, 'locked' => 0, 'r1' => [0.0, 0], 'r5' => [0.0, 0]];
            $cats = [];
            foreach ($bars as $series) {
                $s = $this->signal($series, $dates, $i);
                if ($s === null) {
                    continue;
                }
                $o = $this->outcome($series, $dates, $i);
                $this->add($universe, $o);
                foreach ($s['categories'] as $c) {
                    $cats[$c] ??= ['n' => 0, 'close_ara' => 0, 'touch_ara' => 0, 'locked' => 0, 'r1' => [0.0, 0], 'r5' => [0.0, 0]];
                    $this->add($cats[$c], $o);
                    $excluded['locked'] += (int) $o['locked'];
                    $excluded['no_open'] += (int) $o['no_open'];
                    if (! $o['locked'] && ! $o['no_open']) {
                        $excluded['ret1_missing'] += (int) ($o['r1'] === null);
                        $excluded['ret5_missing'] += (int) ($o['r5'] === null && $i + 5 < $n);
                    }
                }
            }
            if ($universe['n'] > 0) {
                $days[$dates[$i]] = ['u' => $universe, 'c' => $cats];
            }
        }

        $results = [];
        foreach (static::CATEGORIES as $key => $label) {
            $results[$key] = ['label' => $label] + $this->summarize($days, $key);
        }

        return [
            'generated_at' => now('Asia/Jakarta')->toDateTimeString(),
            'date_range' => ['min' => $dates[0] ?? null, 'max' => $dates[$n - 1] ?? null],
            'signal_days' => count($days),
            'categories' => $results,
            'excluded' => $excluded,
        ];
    }

    private function add(array &$bucket, array $o): void
    {
        $bucket['n']++;
        $bucket['close_ara'] += (int) $o['close_ara'];
        $bucket['touch_ara'] += (int) $o['touch_ara'];
        $bucket['locked'] += (int) $o['locked'];
        foreach (['r1', 'r5'] as $h) {
            if ($o[$h] !== null) {
                $bucket[$h][0] += $o[$h];
                $bucket[$h][1]++;
            }
        }
    }

    /** Ringkasan satu kategori: porsi vs tingkat dasar, selisih per tanggal, interval bootstrap per tanggal. */
    private function summarize(array $days, string $cat): array
    {
        $dates = array_keys(array_filter($days, fn ($d) => isset($d['c'][$cat])));
        $mid = array_keys($days)[intdiv(count($days), 2)] ?? null;

        $metrics = [];
        foreach (['close_ara', 'touch_ara', 'r1', 'r5'] as $m) {
            $perDate = []; // [jumlah nilai kategori, jumlah selisih, bobot, jumlah nilai dasar, separuh]
            foreach ($dates as $date) {
                $c = $days[$date]['c'][$cat];
                $u = $days[$date]['u'];
                if ($m[0] === 'r') {
                    [$sum, $w] = $c[$m];
                    if ($w === 0 || $u[$m][1] === 0) {
                        continue;
                    }
                    $base = $u[$m][0] / $u[$m][1];
                } else {
                    [$sum, $w] = [$c[$m] * 100.0, $c['n']];
                    $base = $u[$m] * 100.0 / $u['n'];
                }
                $perDate[] = [$sum, $sum - $base * $w, $w, $base * $w, $date < $mid ? 0 : 1];
            }

            $w = array_sum(array_column($perDate, 2));
            $half = function (int $h) use ($perDate): ?array {
                $rows = array_filter($perDate, fn ($r) => $r[4] === $h);
                $w = array_sum(array_column($rows, 2));

                return $w === 0 ? null : [
                    'value' => round(array_sum(array_column($rows, 0)) / $w, 3),
                    'diff' => round(array_sum(array_column($rows, 1)) / $w, 3),
                ];
            };
            [$lo, $hi] = $this->bootstrap($perDate);
            $metrics[$m] = [
                'n' => $w,
                'dates' => count($perDate),
                'value' => $w === 0 ? null : round(array_sum(array_column($perDate, 0)) / $w, 3),
                'base' => $w === 0 ? null : round(array_sum(array_column($perDate, 3)) / $w, 3),
                'diff' => $w === 0 ? null : round(array_sum(array_column($perDate, 1)) / $w, 3),
                'ci_low' => $lo,
                'ci_high' => $hi,
                'first_half' => $half(0),
                'second_half' => $half(1),
            ];
        }

        $events = array_sum(array_map(fn ($d) => $days[$d]['c'][$cat]['n'], $dates));
        $locked = array_sum(array_map(fn ($d) => $days[$d]['c'][$cat]['locked'], $dates));

        $moreAra = $this->passes($metrics['close_ara'], 'diff');
        $useful = [];
        foreach (['r1', 'r5'] as $h) {
            $m = $metrics[$h];
            $useful[$h] = $this->passes($m, 'diff') && $m['value'] > 0
                && $m['first_half']['value'] > 0 && $m['second_half']['value'] > 0;
        }

        return [
            'events' => $events,
            'locked_pct' => $events === 0 ? null : round($locked * 100 / $events, 1),
            'metrics' => $metrics,
            'more_ara' => $moreAra,
            'useful' => $useful,
        ];
    }

    private function passes(array $m, string $key): bool
    {
        return $m['n'] >= self::MIN_SAMPLE && $m['ci_low'] !== null && $m['ci_low'] > 0
            && ($m['first_half'][$key] ?? 0) > 0 && ($m['second_half'][$key] ?? 0) > 0;
    }

    /** Interval 98,75% (Bonferroni 4 kategori) untuk selisih terbobot, resampling per tanggal. */
    private function bootstrap(array $perDate): array
    {
        $k = count($perDate);
        if ($k < 2) {
            return [null, null];
        }
        $diff = array_column($perDate, 1);
        $weight = array_column($perDate, 2);
        $rng = new Randomizer(new Mt19937(self::SEED));
        $stats = [];
        for ($b = 0; $b < self::BOOTSTRAP; $b++) {
            $s = 0.0;
            $w = 0;
            for ($j = 0; $j < $k; $j++) {
                $x = $rng->getInt(0, $k - 1);
                $s += $diff[$x];
                $w += $weight[$x];
            }
            $stats[] = $s / $w;
        }
        sort($stats);

        return [
            round($stats[(int) floor(self::BOOTSTRAP * 0.00625)], 3),
            round($stats[(int) ceil(self::BOOTSTRAP * 0.99375) - 1], 3),
        ];
    }

    /**
     * Sinyal pada hari ke-$i; null bila saham di luar semesta hari itu. Hanya memakai data ≤ D.
     */
    protected function signal(array $series, array $dates, int $i): ?array
    {
        $b = $series[$dates[$i]] ?? null;
        if ($b === null || ! in_array($b['board'], self::BOARDS, true) || $b['previous'] <= 10
            || $b['volume'] <= 0 || $b['value'] < self::MIN_VALUE) {
            return null;
        }

        $limit = self::limitPct($b['previous']);
        $change = ($b['close'] / $b['previous'] - 1) * 100;
        $cats = [];
        $isAra = $b['close'] === self::araPrice($b['previous']);

        if ($isAra) {
            $cats[] = 'ara';
            $y = $i > 0 ? ($series[$dates[$i - 1]] ?? null) : null;
            if ($y !== null && in_array($y['board'], self::BOARDS, true) && $y['previous'] > 10
                && $y['volume'] > 0 && $y['close'] === self::araPrice($y['previous'])) {
                $cats[] = 'beruntun';
            }
        } elseif ($change >= 0.7 * $limit) {
            $cats[] = 'dekat_ara';
        }

        $multiple = null;
        if ($i >= 20) {
            $sum = 0;
            $complete = true;
            for ($j = $i - 20; $j < $i; $j++) {
                if (! isset($series[$dates[$j]])) {
                    $complete = false;
                    break;
                }
                $sum += $series[$dates[$j]]['volume'];
            }
            if ($complete && $sum > 0) {
                $multiple = $b['volume'] / ($sum / 20);
                if ($multiple >= 3) {
                    $cats[] = 'volume';
                }
            }
        }

        return [
            'categories' => $cats,
            'close' => $b['close'],
            'change_pct' => round($change, 2),
            'limit_pct' => $limit,
            'volume_multiple' => $multiple === null ? null : round($multiple, 1),
            'value' => $b['value'],
        ];
    }

    /** Hasil pada D+1 (dan D+5): ARA, terkunci, dan return bersih bila dibeli di open D+1. */
    private function outcome(array $series, array $dates, int $i): array
    {
        $o = ['close_ara' => false, 'touch_ara' => false, 'locked' => false, 'no_open' => false, 'r1' => null, 'r5' => null];
        $e = $series[$dates[$i + 1]] ?? null;
        if ($e === null || $e['volume'] <= 0 || $e['previous'] <= 10 || $e['close'] <= 0) {
            return $o;
        }

        $ara = self::araPrice($e['previous']);
        $normal = in_array($e['board'], self::BOARDS, true);
        $o['close_ara'] = $normal && $e['close'] === $ara;
        $o['touch_ara'] = $normal && $e['high'] === $ara;
        if ($e['open'] <= 0) {
            $o['no_open'] = true;

            return $o;
        }
        if ($normal && (int) round($e['open']) === $ara && $e['low'] === $ara) {
            $o['locked'] = true;

            return $o;
        }

        $factor = $e['close'] / $e['open'];
        $o['r1'] = ($factor - 1) * 100 - self::FEE_PCT;
        for ($j = $i + 2; $j <= $i + 5; $j++) {
            $d = isset($dates[$j]) ? ($series[$dates[$j]] ?? null) : null;
            if ($d === null || $d['previous'] <= 0 || $d['close'] <= 0) {
                return $o;
            }
            $factor *= $d['close'] / $d['previous'];
        }
        $o['r5'] = ($factor - 1) * 100 - self::FEE_PCT;

        return $o;
    }

    /** @return list<string> */
    private function tradingDates(): array
    {
        return $this->official()->selectRaw('DATE(trade_date) as d')->distinct()->orderBy('d')
            ->pluck('d')->map(fn ($d) => substr((string) $d, 0, 10))->all();
    }

    private function official()
    {
        return DB::table('idx_daily_summaries')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '<>', 'yahoo_live_sync'));
    }

    /** @return array<string, array<string, array<string, mixed>>> [kode][tanggal] */
    private function loadBars(?string $from, ?string $to): array
    {
        $q = $this->official();
        if ($from !== null) {
            $q->whereRaw('DATE(trade_date) >= ?', [$from]);
        }
        if ($to !== null) {
            $q->whereRaw('DATE(trade_date) <= ?', [$to]);
        }

        $out = [];
        foreach ($q->select(['stock_code', 'trade_date', 'remarks', 'previous', 'open', 'high', 'low', 'close', 'volume', 'value', 'frequency', 'foreign_net'])->cursor() as $r) {
            $out[strtoupper(trim((string) $r->stock_code))][substr((string) $r->trade_date, 0, 10)] = [
                'board' => substr((string) $r->remarks, 4, 1),
                'previous' => (int) $r->previous,
                'open' => (float) $r->open,
                'high' => (int) $r->high,
                'low' => (int) $r->low,
                'close' => (int) $r->close,
                'volume' => (int) $r->volume,
                'value' => (float) $r->value,
                'frequency' => (int) $r->frequency,
                'foreign_net' => (int) $r->foreign_net,
            ];
        }
        if ($to === null) {
            $this->fillMissingOpens($out);
        }

        return $out;
    }

    /** IDX menulis open = 0 bila tanpa pre-opening; diisi dari rasio open/close Yahoo (sama dengan rapor SC2). */
    private function fillMissingOpens(array &$bars): void
    {
        $rows = DB::table('stock_prices as p')
            ->join('stocks as s', 's.id', '=', 'p.stock_id')
            ->where('p.price_date', '>=', '2026-05-29')
            ->where('p.open', '>', 0)
            ->where('p.close', '>', 0)
            ->where(fn ($q) => $q->whereNull('p.source')->orWhereNotIn('p.source', ['seed', 'command']))
            ->select(['s.code', 'p.price_date', 'p.open', 'p.close'])
            ->cursor();

        foreach ($rows as $r) {
            $code = strtoupper((string) $r->code);
            $date = substr((string) $r->price_date, 0, 10);
            $bar = $bars[$code][$date] ?? null;
            if ($bar === null || $bar['open'] > 0 || $bar['volume'] <= 0 || $bar['close'] <= 0) {
                continue;
            }
            $bars[$code][$date]['open'] = $bar['close'] * ((float) $r->open / (float) $r->close);
        }
    }
}
