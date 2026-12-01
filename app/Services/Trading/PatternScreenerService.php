<?php

namespace App\Services\Trading;

use App\Models\Stock;
use App\Models\StockPrice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lab Pola: saring saham yang "enak di-swing" seperti BUMI: likuid, naik-turun harian lebar, sering berayun.
 * DESKRIPTIF (apa yang terjadi 60 hari bursa terakhir), bukan sinyal beli dan bukan prediksi.
 */
class PatternScreenerService
{
    public const WINDOW = 60;

    /** Syarat lolos daftar utama. */
    public const MIN_VALUE_M = 50.0;      // nilai transaksi median >= Rp50 miliar/hari

    public const MIN_RANGE_PCT = 3.5;     // rata-rata (high-low)/close kemarin >= 3,5%

    public const MIN_PRICE = 50.0;

    /** @return list<array<string, mixed>> diurutkan dari skor tertinggi */
    public function rank(): array
    {
        return Cache::remember('pattern_lab.screen.'.now('Asia/Jakarta')->format('Y-m-d'), now()->addHours(6), fn () => $this->compute());
    }

    /** @return list<array<string, mixed>> */
    public function compute(): array
    {
        $intra = Schema::hasTable('intraday_prices')
            ? DB::table('intraday_prices')->where('interval', '5m')->distinct()->pluck('stock_code')->flip()->all()
            : [];
        $since = now('Asia/Jakarta')->subDays(140)->toDateString();
        $rows = [];
        $latest = null;

        foreach (Stock::where('is_active', true)->orderBy('code')->get() as $stock) {
            $bars = StockPrice::canonicalize(StockPrice::where('stock_id', $stock->id)->whereDate('price_date', '>=', $since)
                ->whereNotNull('close')->orderBy('price_date')->get())
                ->map(fn ($r) => [
                    'date' => Carbon::parse($r->price_date)->format('Y-m-d'),
                    'h' => (float) ($r->high ?: $r->close), 'l' => (float) ($r->low ?: $r->close),
                    'c' => (float) $r->close, 'v' => (float) $r->volume,
                ])->filter(fn ($b) => $b['c'] > 0)->values()->all();
            if (count($bars) < self::WINDOW + 6) {
                continue;
            }
            $m = $this->metrics($bars);
            $m['kode'] = $stock->code;
            $m['nama'] = $stock->company_name;
            $m['data5m'] = isset($intra[$stock->code]);
            $rows[] = $m;
            $latest = max($latest ?? '', $m['tanggal']);
        }

        // buang saham yang datanya sudah basi (lebih dari 7 hari kalender dari data terbaru)
        $cut = $latest ? Carbon::parse($latest)->subDays(7)->toDateString() : null;
        $rows = array_values(array_filter($rows, fn ($r) => $cut === null || $r['tanggal'] >= $cut));
        foreach ($rows as &$r) {
            $r['lolos'] = $r['nilai_m'] >= self::MIN_VALUE_M && $r['range_harian'] >= self::MIN_RANGE_PCT && $r['harga'] >= self::MIN_PRICE;
            $r['skor'] = round($r['ayunan'] * 2 + $r['pantul'] * 3 - $r['efisiensi'] * 10, 1);
        }
        unset($r);
        usort($rows, fn ($a, $b) => [$b['lolos'], $b['skor']] <=> [$a['lolos'], $a['skor']]);

        return $rows;
    }

    /**
     * @param  list<array{date: string, h: float, l: float, c: float, v: float}>  $bars
     * @return array<string, mixed>
     */
    public function metrics(array $bars): array
    {
        $n = count($bars);
        $w = array_slice($bars, $n - self::WINDOW);
        $c = array_column($w, 'c');

        $values = array_map(fn ($b) => $b['c'] * $b['v'], $w);
        sort($values);
        $mid = intdiv(count($values), 2);
        $median = count($values) % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;

        $ranges = [];
        for ($i = $n - self::WINDOW; $i < $n; $i++) {
            $ranges[] = ($bars[$i]['h'] - $bars[$i]['l']) / $bars[$i - 1]['c'] * 100;
        }
        $path = 0.0;
        for ($i = 1; $i < count($c); $i++) {
            $path += abs($c[$i] - $c[$i - 1]);
        }
        $lo = min(array_column($w, 'l'));
        $hi = max(array_column($w, 'h'));

        // koreksi >= 8% dari high 5 hari, lalu dalam 10 hari high >= close * 1,08
        $dip = 0;
        $ok = 0;
        $lastEv = -99;
        for ($i = $n - self::WINDOW; $i < $n - 10; $i++) {
            $hi5 = max(array_column(array_slice($bars, $i - 5, 5), 'h'));
            if ($bars[$i]['c'] <= $hi5 * 0.92 && $i - $lastEv >= 5) {
                $lastEv = $i;
                $dip++;
                if (max(array_column(array_slice($bars, $i + 1, 10), 'h')) >= $bars[$i]['c'] * 1.08) {
                    $ok++;
                }
            }
        }
        $last = $c[count($c) - 1];

        return [
            'tanggal' => $w[count($w) - 1]['date'],
            'harga' => $last,
            'nilai_m' => round($median / 1e9, 1),
            'range_harian' => round(array_sum($ranges) / count($ranges), 1),
            'efisiensi' => $path > 0 ? round(abs($last - $c[0]) / $path, 2) : 0.0,
            'ayunan' => $this->zigzagLegs($c, 0.08),
            'dip' => $dip,
            'pantul' => $ok,
            'chg60' => round(($last / $c[0] - 1) * 100, 1),
            'lebar_rentang' => $lo > 0 ? round(($hi / $lo - 1) * 100) : 0,
            'posisi' => $hi > $lo ? (int) round(($last - $lo) / ($hi - $lo) * 100) : 50,
        ];
    }

    /** @param list<float> $c */
    private function zigzagLegs(array $c, float $th): int
    {
        $legs = 0;
        $dir = 0;
        $ext = $c[0];
        foreach (array_slice($c, 1) as $x) {
            if ($dir >= 0) {
                $ext = max($ext, $x);
                if ($x <= $ext * (1 - $th)) {
                    $legs++;
                    $dir = -1;
                    $ext = $x;
                }
            }
            if ($dir < 0) {
                $ext = min($ext, $x);
                if ($x >= $ext * (1 + $th)) {
                    $legs++;
                    $dir = 1;
                    $ext = $x;
                }
            }
        }

        return $legs;
    }
}
