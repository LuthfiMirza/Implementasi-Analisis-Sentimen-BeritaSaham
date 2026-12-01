<?php

namespace App\Services\Trading;

use App\Models\Stock;
use App\Models\StockPrice;
use Illuminate\Support\Carbon;

/**
 * Saran pola untuk tanda Beli manual. Aturan tetap (bukan hasil optimasi), hanya memakai candle harian
 * SEBELUM tanggal tanda + harga tanda itu sendiri, jadi tidak ada data masa depan.
 * DESKRIPTIF: label ini hanya merapikan jurnal, bukan sinyal beli.
 */
class PatternClassifierService
{
    /** Urutan = prioritas pengecekan. */
    public const PATTERNS = [
        'pantul-jatuh-tajam' => 'Sempat turun ≥7% sehari dalam 3 hari terakhir dan harga di/bawah low 20 hari.',
        'tembus-atas' => 'Harga di atas high 10 hari, atau ≤3,5% di bawahnya sambil naik ≥3% dari penutupan kemarin.',
        'jebol-support' => 'Harga sudah lebih dari 2,5% di bawah low 10 hari (support ditembus ke bawah).',
        'pantul-support' => 'Harga di sekitar low 10 hari (−2,5% s/d +3%).',
        'retest-setelah-tembus' => 'Dalam 3 hari terakhir ada penutupan di atas high 10 hari, sekarang turun ≥3% dari high 5 hari.',
        'higher-low' => 'Koreksi ≥2,5% dari high 5 hari tapi masih >3% di atas low 10 hari.',
    ];

    /** @return array{pola: string, alasan: string, angka: array<string, float|bool>}|null */
    public function classify(string $code, string $date, float $price): ?array
    {
        if ($price <= 0) {
            return null;
        }
        $bars = $this->dailyBefore(strtoupper($code), $date);
        $n = count($bars);
        if ($n < 25) {
            return null;
        }

        $win = fn (int $len) => array_slice($bars, $n - $len);
        $lo10 = min(array_column($win(10), 'l'));
        $lo20 = min(array_column($win(20), 'l'));
        $hi10 = max(array_column($win(10), 'h'));
        $hi5 = max(array_column($win(5), 'h'));
        $prevClose = $bars[$n - 1]['c'];

        $drop = false;
        for ($k = $n - 3; $k < $n; $k++) {
            $drop = $drop || ($bars[$k]['c'] / $bars[$k - 1]['c'] - 1 <= -0.07);
        }
        $broke = false;
        for ($k = $n - 3; $k < $n; $k++) {
            $broke = $broke || $bars[$k]['c'] > max(array_column(array_slice($bars, $k - 10, 10), 'h'));
        }

        $vL = ($price / $lo10 - 1) * 100;
        $vH10 = ($price / $hi10 - 1) * 100;
        $vH5 = ($price / $hi5 - 1) * 100;
        $chg = ($price / $prevClose - 1) * 100;

        [$pola, $alasan] = match (true) {
            $drop && $price <= $lo20 => ['pantul-jatuh-tajam', 'ada hari turun ≥7% dalam 3 hari terakhir, harga '.$this->pct(($price / $lo20 - 1) * 100).' dari low 20 hari ('.$this->num($lo20).')'],
            $vH10 >= 0 || ($vH10 >= -3.5 && $chg >= 3) => ['tembus-atas', 'harga '.$this->pct($vH10).' dari high 10 hari ('.$this->num($hi10).'), '.$this->pct($chg).' dari penutupan kemarin'],
            $vL < -2.5 => ['jebol-support', 'harga '.$this->pct($vL).' di bawah low 10 hari ('.$this->num($lo10).')'],
            $vL <= 3 => ['pantul-support', 'harga '.$this->pct($vL).' dari low 10 hari ('.$this->num($lo10).')'],
            $broke && $vH5 <= -3 => ['retest-setelah-tembus', 'baru tembus high 10 hari, sekarang '.$this->pct($vH5).' dari high 5 hari ('.$this->num($hi5).')'],
            $vH5 <= -2.5 => ['higher-low', 'koreksi '.$this->pct($vH5).' dari high 5 hari, masih '.$this->pct($vL).' di atas low 10 hari ('.$this->num($lo10).')'],
            default => ['lainnya', 'tidak cocok aturan mana pun: '.$this->pct($vL).' dari low 10 hari, '.$this->pct($vH5).' dari high 5 hari'],
        };

        // konteks (ditampilkan apa adanya, tidak dijadikan label)
        $closes = array_column($bars, 'c');
        $ma20 = array_sum(array_slice($closes, $n - 20)) / 20;
        $ma20Prev = array_sum(array_slice($closes, $n - 25, 20)) / 20;
        $hi60 = max(array_column(array_slice($bars, max(0, $n - 60)), 'h'));

        return [
            'pola' => $pola,
            'alasan' => $alasan,
            'angka' => [
                'vs_low10' => round($vL, 1), 'vs_high10' => round($vH10, 1), 'vs_high5' => round($vH5, 1),
                'vs_kemarin' => round($chg, 1), 'vs_ma20' => round(($price / $ma20 - 1) * 100, 1),
                'ma20_5hari' => round(($ma20 / $ma20Prev - 1) * 100, 1), 'vs_high60' => round(($price / $hi60 - 1) * 100, 1),
            ],
        ];
    }

    /** @return list<array{d: string, h: float, l: float, c: float}> */
    private function dailyBefore(string $code, string $date): array
    {
        $stock = Stock::where('code', $code)->first();
        if (! $stock) {
            return [];
        }
        $from = Carbon::parse($date)->subDays(130)->toDateString();
        $rows = StockPrice::canonicalize(StockPrice::query()->where('stock_id', $stock->id)
            ->whereDate('price_date', '>=', $from)->whereDate('price_date', '<', $date)
            ->whereNotNull('close')->orderBy('price_date')->get());

        $out = [];
        foreach ($rows as $r) {
            $c = (float) $r->close;
            if ($c > 0) {
                $out[] = ['d' => Carbon::parse($r->price_date)->format('Y-m-d'), 'h' => (float) ($r->high ?: $c), 'l' => (float) ($r->low ?: $c), 'c' => $c];
            }
        }

        return $out;
    }

    private function pct(float $x): string
    {
        return ($x >= 0 ? '+' : '−').number_format(abs($x), 1, ',', '.').'%';
    }

    private function num(float $x): string
    {
        return number_format($x, 0, ',', '.');
    }
}
