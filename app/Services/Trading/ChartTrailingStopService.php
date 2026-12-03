<?php

namespace App\Services\Trading;

use App\Models\Stock;
use App\Models\StockPrice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Simulasi trailing stop dari tanda Beli user: lacak puncak tertinggi sejak beli, jual saat harga turun
 * X% dari puncak. Memakai data 5 menit bila ada (lalu 15 menit, lalu harian).
 *
 * Aturan (sengaja konservatif, tanpa mengintip urutan di dalam satu bar):
 * - Titik isi: bar pertama pada hari beli (mulai jam tanda, kalau ada) yang rentangnya mencakup harga beli.
 *   Pada data harian, pelacakan mulai hari bursa berikutnya.
 * - Tiap bar: cek stop dulu dengan puncak SEBELUM bar itu, baru puncak diperbarui dengan high bar itu.
 * - Pemicu 'low': open <= stop -> jual di open (gap), low <= stop -> jual di level stop.
 *   Pemicu 'close': close <= stop -> jual di close.
 * - Level stop dibulatkan ke bawah sesuai fraksi harga BEI.
 * - Bertingkat (opsional): setelah puncak >= entry + tightAfter%, jarak trailing dirapatkan ke tightPct.
 *   Stop tidak pernah turun.
 * - Aktivasi (opsional): trailing baru dipasang setelah puncak >= entry + activateAt%. Sebelum itu hanya ada
 *   stop awal tetap di entry - preSl% (atau tanpa stop sama sekali bila preSl kosong).
 * - Impas (opsional, bersama aktivasi): begitu trailing aktif, stop minimal di harga beli.
 */
class ChartTrailingStopService
{
    /**
     * Aturan jual yang DIKUNCI 1 Des 2026 (docs/research/MANUAL_MARKS_TS_PROTOCOL.md). Jangan diubah;
     * kalau mau aturan lain, buat versi baru dengan tanggal kunci baru supaya uji maju tetap jujur.
     */
    public const LOCKED_RULE = ['pct' => 5.0, 'trigger' => 'low', 'tight_after' => 10.0, 'tight_pct' => 2.5];

    public const LOCK_DATE = '2026-12-01';

    /** Batas bar intraday yang dibaca untuk satu tanda. */
    private const BAR_LIMIT = 30000;

    /** @var array<string, list<array{t: string, open: float, high: float, low: float, close: float}>> */
    private array $cache = [];

    /** @var array<string, array<string, array<string, array{open: float, high: float, low: float, close: float}>>> [kode][interval][waktu bar] */
    private array $liveBars = [];

    /** @var array<string, array{from: string, bars: list<array{t: string, open: float, high: float, low: float, close: float}>}> arsip hasil preload(), kunci "KODE|interval" */
    private array $archive = [];

    /**
     * Muat arsip satu saham sekali untuk banyak tanda (laman chart bisa punya puluhan tanda). Hasil simulasi sama
     * persis dengan tanpa preload; yang hilang hanya query berulang per tanda.
     */
    public function preload(string $code, string $fromDate): void
    {
        $code = strtoupper($code);
        foreach (['5m', '15m'] as $interval) {
            $rows = $this->intradayRows($code, $interval, $fromDate);
            // arsip yang terpotong batas tidak boleh dipakai ulang untuk tanda yang lebih baru
            if (count($rows) < self::BAR_LIMIT) {
                $this->archive["$code|$interval"] = ['from' => $fromDate, 'bars' => $this->normalize($rows)];
            }
        }
        $this->archive["$code|1d"] = ['from' => $fromDate, 'bars' => $this->queryDaily($code, $fromDate)];
    }

    /**
     * Salinan yang ikut memakai bar berjalan (belum diarsipkan), mis. dari YahooLiveBarsService. Hanya untuk
     * PERINGATAN intraday: jurnal /pola dan trade paper tetap dihitung dari arsip.
     *
     * @param  array<string, array<string, array{open: float, high: float, low: float, close: float}>>  $barsByInterval  ['5m' => ['Y-m-d H:i:s' => bar]]
     */
    public function withLiveBars(string $code, array $barsByInterval): static
    {
        $copy = clone $this;
        $copy->cache = [];
        $copy->liveBars = [strtoupper($code) => $barsByInterval];

        return $copy;
    }

    public static function tickSize(float $price): int
    {
        return match (true) {
            $price < 200 => 1,
            $price < 500 => 2,
            $price < 2000 => 5,
            $price < 5000 => 10,
            default => 25,
        };
    }

    public static function tickFloor(float $price): float
    {
        $tick = self::tickSize($price);

        return floor($price / $tick + 1e-9) * $tick;
    }

    /**
     * @return array<string, mixed>|null null bila tidak ada data harga setelah tanggal beli
     */
    public function simulate(string $code, string $entryDate, ?string $entryTime, float $entryPrice, float $pct, string $trigger = 'low',
        ?float $tightAfter = null, ?float $tightPct = null, ?float $activateAt = null, ?float $preSl = null, bool $breakeven = false): ?array
    {
        $usesActivation = $activateAt !== null;
        $activated = ! $usesActivation;
        $activatedAt = null;
        $tiered = $tightAfter !== null && $tightPct !== null && $tightPct > 0;
        [$bars, $source] = $this->barsFor(strtoupper($code), $entryDate);
        if ($bars === []) {
            return null;
        }

        $fillIdx = $this->fillIndex($bars, $source, $entryDate, $entryTime, $entryPrice);
        if ($fillIdx === null) {
            return null;
        }

        $f = $pct / 100;
        $peak = $entryPrice;
        $peakTime = $bars[$fillIdx]['t'];
        $stop = $usesActivation
            ? ($preSl !== null && $preSl > 0 ? self::tickFloor($entryPrice * (1 - $preSl / 100)) : null)
            : self::tickFloor($peak * (1 - $f));
        $path = $stop !== null ? [['t' => $bars[$fillIdx]['t'], 'stop' => $stop]] : [];
        $exit = null;
        $tightAt = null;
        $last = $bars[$fillIdx];

        for ($i = $fillIdx + 1, $n = count($bars); $i < $n; $i++) {
            $b = $bars[$i];
            $last = $b;
            if ($stop === null) {
                // belum ada stop (mode aktivasi tanpa stop awal)
            } elseif ($trigger === 'close') {
                if ($b['close'] <= $stop) {
                    $exit = ['price' => $b['close'], 'time' => $b['t'], 'gap' => false];
                }
            } elseif ($b['open'] <= $stop) {
                $exit = ['price' => $b['open'], 'time' => $b['t'], 'gap' => true];
            } elseif ($b['low'] <= $stop) {
                $exit = ['price' => $stop, 'time' => $b['t'], 'gap' => false];
            }
            if ($exit) {
                break;
            }
            if ($b['high'] > $peak) {
                $peak = $b['high'];
                $peakTime = $b['t'];
                if (! $activated && $peak >= $entryPrice * (1 + $activateAt / 100)) {
                    $activated = true;
                    $activatedAt = $b['t'];
                }
                if (! $activated) {
                    continue;
                }
                $dist = $f;
                if ($tiered && $peak >= $entryPrice * (1 + $tightAfter / 100)) {
                    $dist = $tightPct / 100;
                    $tightAt ??= $b['t'];
                }
                $newStop = self::tickFloor($peak * (1 - $dist));
                if ($breakeven && $usesActivation) {
                    $newStop = max($newStop, $entryPrice);
                }
                if ($stop === null || $newStop > $stop) {
                    $stop = $newStop;
                    $path[] = ['t' => $b['t'], 'stop' => $stop];
                }
            }
        }

        $pctOf = fn (float $p): float => round(($p / $entryPrice - 1) * 100, 2);

        return [
            'source' => $source,
            'fill_time' => $bars[$fillIdx]['t'],
            'entry' => $entryPrice,
            'pct' => $pct,
            'trigger' => $trigger,
            'tiered' => $tiered ? ['after' => $tightAfter, 'pct' => $tightPct, 'since' => $tightAt] : null,
            'activation' => $usesActivation ? ['at' => $activateAt, 'pre_sl' => $preSl, 'breakeven' => $breakeven, 'since' => $activatedAt] : null,
            'peak' => ['price' => $peak, 'time' => $peakTime, 'pct' => $pctOf($peak)],
            'exit' => $exit ? $exit + ['pct' => $pctOf($exit['price'])] : null,
            'open' => $exit === null,
            'stop_now' => $exit ? null : $stop,
            'last' => ['price' => $last['close'], 'time' => $last['t'], 'pct' => $pctOf($last['close'])],
            'path' => $path,
        ];
    }

    /**
     * Simulasi kotak Posisi: target (jual limit), stop tetap, trailing X% dari puncak (opsional), batas waktu.
     * Urutan dalam satu bar konservatif: stop dicek dulu, baru target. Gap melewati level = jual di open.
     *
     * @return array<string, mixed>|null
     */
    public function simulatePosition(string $code, string $entryDate, ?string $entryTime, float $entry, ?float $tp, ?float $sl,
        ?float $trailPct, ?string $endAt): ?array
    {
        [$bars, $source] = $this->barsFor(strtoupper($code), $entryDate);
        if ($bars === []) {
            return null;
        }
        $fillIdx = $this->fillIndex($bars, $source, $entryDate, $entryTime, $entry);
        if ($fillIdx === null) {
            return null;
        }
        $f = ($trailPct ?? 0) > 0 ? $trailPct / 100 : null;
        $endKey = $endAt === null ? null : (strlen($endAt) <= 10 ? $endAt.' 23:59:59' : $endAt);

        $stop = $sl !== null && $sl > 0 ? $sl : null;
        $stopKind = 'sl';
        if ($f !== null) {
            $t0 = self::tickFloor($entry * (1 - $f));
            if ($stop === null || $t0 > $stop) {
                $stop = $t0;
                $stopKind = 'trail';
            }
        }
        $peak = $entry;
        $peakTime = $bars[$fillIdx]['t'];
        $low = $entry;
        $path = $stop !== null ? [['t' => $bars[$fillIdx]['t'], 'stop' => $stop]] : [];
        $exit = null;
        $last = $bars[$fillIdx];
        $reachedEnd = false;

        for ($i = $fillIdx + 1, $n = count($bars); $i < $n; $i++) {
            $b = $bars[$i];
            if ($endKey !== null && $b['t'] > $endKey) {
                $reachedEnd = true;
                break;
            }
            $last = $b;
            if ($stop !== null && $b['open'] <= $stop) {
                $exit = ['price' => $b['open'], 'time' => $b['t'], 'reason' => $stopKind, 'gap' => true];
            } elseif ($stop !== null && $b['low'] <= $stop) {
                $exit = ['price' => $stop, 'time' => $b['t'], 'reason' => $stopKind, 'gap' => false];
            } elseif ($tp !== null && $tp > 0 && $b['open'] >= $tp) {
                $exit = ['price' => $b['open'], 'time' => $b['t'], 'reason' => 'tp', 'gap' => true];
            } elseif ($tp !== null && $tp > 0 && $b['high'] >= $tp) {
                $exit = ['price' => $tp, 'time' => $b['t'], 'reason' => 'tp', 'gap' => false];
            }
            if ($exit) {
                $low = min($low, $exit['price']);
                break;
            }
            $low = min($low, $b['low']);
            if ($b['high'] > $peak) {
                $peak = $b['high'];
                $peakTime = $b['t'];
                if ($f !== null) {
                    $ns = self::tickFloor($peak * (1 - $f));
                    if ($stop === null || $ns > $stop) {
                        $stop = $ns;
                        $stopKind = 'trail';
                        $path[] = ['t' => $b['t'], 'stop' => $stop];
                    }
                }
            }
        }
        if (! $exit && $reachedEnd && $last !== $bars[$fillIdx]) {
            $exit = ['price' => $last['close'], 'time' => $last['t'], 'reason' => 'end', 'gap' => false];
        }

        $pctOf = fn (float $p): float => round(($p / $entry - 1) * 100, 2);

        return [
            'source' => $source,
            'fill_time' => $bars[$fillIdx]['t'],
            'entry' => $entry,
            'peak' => ['price' => $peak, 'time' => $peakTime, 'pct' => $pctOf($peak)],
            'low' => ['price' => $low, 'pct' => $pctOf($low)],
            'exit' => $exit ? $exit + ['pct' => $pctOf($exit['price'])] : null,
            'open' => $exit === null,
            'stop_now' => $exit ? null : $stop,
            'last' => ['price' => $last['close'], 'time' => $last['t'], 'pct' => $pctOf($last['close'])],
            'path' => $path,
        ];
    }

    /** @return array{0: list<array{t: string, open: float, high: float, low: float, close: float}>, 1: string} */
    private function barsFor(string $code, string $entryDate): array
    {
        foreach (['5m', '15m'] as $interval) {
            $bars = $this->intradayFrom($code, $interval, $entryDate);
            if ($bars !== [] && str_starts_with($bars[0]['t'], $entryDate)) {
                return [$bars, $interval];
            }
        }

        return [$this->dailyFrom($code, $entryDate), '1d'];
    }

    /** @param list<array{t: string, open: float, high: float, low: float, close: float}> $bars */
    private function fillIndex(array $bars, string $source, string $entryDate, ?string $entryTime, float $price): ?int
    {
        if ($source === '1d') {
            // harian: tidak tahu jam beli, anggap terisi di hari itu dan pelacakan mulai besoknya
            return str_starts_with($bars[0]['t'], $entryDate) ? 0 : null;
        }
        $lastOfDay = null;
        foreach ($bars as $i => $b) {
            if (! str_starts_with($b['t'], $entryDate)) {
                break;
            }
            $lastOfDay = $i;
            if ($entryTime !== null && $b['t'] < $entryTime) {
                continue;
            }
            if ($b['low'] <= $price && $price <= $b['high']) {
                return $i;
            }
        }

        // harga tidak tersentuh di data intraday: anggap beli di bar terakhir hari itu (close)
        return $lastOfDay;
    }

    /** @return list<array{t: string, open: float, high: float, low: float, close: float}> */
    private function intradayFrom(string $code, string $interval, string $fromDate): array
    {
        $key = "$code|$interval|$fromDate";
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $bars = $this->fromArchive("$code|$interval", $fromDate, $fromDate.' 00:00:00')
            ?? $this->normalize($this->intradayRows($code, $interval, $fromDate));

        return $this->cache[$key] = $this->mergeLive($bars, $code, $interval, $fromDate);
    }

    /** @return list<object> */
    private function intradayRows(string $code, string $interval, string $fromDate): array
    {
        if (! Schema::hasTable('intraday_prices')) {
            return [];
        }

        return DB::table('intraday_prices')->where('stock_code', $code)->where('interval', $interval)
            ->where('bar_time', '>=', $fromDate.' 00:00:00')->orderBy('bar_time')->limit(self::BAR_LIMIT)
            ->get(['bar_time', 'open', 'high', 'low', 'close'])->all();
    }

    /**
     * @param  list<object>  $rows
     * @return list<array{t: string, open: float, high: float, low: float, close: float}>
     */
    private function normalize(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $c = (float) $r->close;
            if ($c <= 0) {
                continue;
            }
            $o = (float) ($r->open ?: $c);
            $out[] = ['t' => (string) $r->bar_time, 'open' => $o,
                'high' => max((float) $r->high, $o, $c), 'low' => min((float) ($r->low ?: $c), $o, $c), 'close' => $c];
        }

        return $out;
    }

    /**
     * Potongan arsip preload mulai $floor, atau null bila arsipnya tidak mencakup tanggal itu.
     *
     * @return list<array{t: string, open: float, high: float, low: float, close: float}>|null
     */
    private function fromArchive(string $key, string $fromDate, string $floor): ?array
    {
        $archive = $this->archive[$key] ?? null;
        if ($archive === null || $fromDate < $archive['from']) {
            return null;
        }
        $bars = $archive['bars'];
        $lo = 0;
        $hi = count($bars);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($bars[$mid]['t'] < $floor) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return array_slice($bars, $lo);
    }

    /**
     * Gabungkan bar berjalan ke bar arsip. Bar yang ada di keduanya (arsip diambil saat bar belum final):
     * rentangnya digabung dan close memakai yang terbaru.
     *
     * @param  list<array{t: string, open: float, high: float, low: float, close: float}>  $archive
     * @return list<array{t: string, open: float, high: float, low: float, close: float}>
     */
    private function mergeLive(array $archive, string $code, string $interval, string $fromDate): array
    {
        $live = $this->liveBars[$code][$interval] ?? [];
        if ($live === []) {
            return $archive;
        }
        $byTime = array_column($archive, null, 't');
        foreach ($live as $t => $b) {
            $c = (float) $b['close'];
            if ($t < $fromDate.' 00:00:00' || $c <= 0) {
                continue;
            }
            $o = (float) ($b['open'] ?: $c);
            $high = max((float) $b['high'], $o, $c);
            $low = min((float) ($b['low'] ?: $c), $o, $c);
            $old = $byTime[$t] ?? null;
            $byTime[$t] = $old === null
                ? ['t' => $t, 'open' => $o, 'high' => $high, 'low' => $low, 'close' => $c]
                : ['t' => $t, 'open' => $old['open'], 'high' => max($old['high'], $high), 'low' => min($old['low'], $low), 'close' => $c];
        }
        ksort($byTime);

        return array_values($byTime);
    }

    /** @return list<array{t: string, open: float, high: float, low: float, close: float}> */
    private function dailyFrom(string $code, string $fromDate): array
    {
        $bars = $this->fromArchive("$code|1d", $fromDate, $fromDate);

        // potongan kosong ditanyakan langsung: canonicalize() memakai baris seed hanya bila tidak ada data lain
        return $bars === null || $bars === [] ? $this->queryDaily($code, $fromDate) : $bars;
    }

    /** @return list<array{t: string, open: float, high: float, low: float, close: float}> */
    private function queryDaily(string $code, string $fromDate): array
    {
        $stock = Stock::where('code', $code)->first();
        if (! $stock) {
            return [];
        }
        $rows = StockPrice::canonicalize(StockPrice::query()->where('stock_id', $stock->id)
            ->whereDate('price_date', '>=', $fromDate)->whereNotNull('close')->orderBy('price_date')->get());

        $out = [];
        foreach ($rows as $r) {
            $c = (float) $r->close;
            if ($c <= 0) {
                continue;
            }
            $o = (float) ($r->open ?: $c);
            $out[] = ['t' => Carbon::parse($r->price_date)->format('Y-m-d'), 'open' => $o,
                'high' => max((float) ($r->high ?: $c), $o, $c), 'low' => min((float) ($r->low ?: $c), $o, $c), 'close' => $c];
        }

        return $out;
    }
}
