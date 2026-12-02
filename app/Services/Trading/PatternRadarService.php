<?php

namespace App\Services\Trading;

use App\Models\Stock;
use App\Models\StockPrice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Radar harian Lab Pola: saham yang baru jatuh tajam bervolume, dan saham yang sudah membentuk "dasar" di atas
 * support setelah jatuh tajam. DAFTAR KANDIDAT untuk dinilai manual lewat uji maju, BUKAN sinyal beli.
 * Aturan mekanisnya (PC1, 2 Des 2026) gagal uji sejarah, jadi radar tidak boleh dibaca sebagai strategi.
 */
class PatternRadarService
{
    public const CRASH_PCT = -7.0;      // hari turun >= 7%

    public const VOL_MULT = 2.0;        // volume >= 2x rata-rata 20 hari sebelumnya

    public const MIN_VALUE = 20e9;      // median nilai transaksi 60 hari >= Rp20 miliar

    public const MIN_PRICE = 50.0;

    public const NEW_DAYS = 4;          // "baru" = jatuh tajam 0..4 hari bursa lalu

    public const BASE_DAYS = 25;        // "dasar" = jatuh tajam 5..25 hari bursa lalu

    public const UNDERCUT = 0.98;       // low t0 tertembus > 2% = masih membuat low baru

    public const BASE_MAX_ABOVE = 1.08; // dasar: harga maks 8% di atas support

    public const BREAK = 0.975;         // batal bila close < support - 2,5%

    /** @return array{tanggal: ?string, jatuh_hari_ini: int, baru: list<array<string, mixed>>, dasar: list<array<string, mixed>>} */
    public function radar(): array
    {
        return Cache::remember('pattern_lab.radar.'.now('Asia/Jakarta')->format('Y-m-d-H'), now()->addMinutes(30), fn () => $this->compute());
    }

    /** @return array{tanggal: ?string, jatuh_hari_ini: int, baru: list<array<string, mixed>>, dasar: list<array<string, mixed>>} */
    public function compute(): array
    {
        $since = now('Asia/Jakarta')->subDays(150)->toDateString();
        $all = [];
        $latest = null;
        foreach (Stock::where('is_active', true)->orderBy('code')->get() as $stock) {
            $bars = StockPrice::canonicalize(StockPrice::where('stock_id', $stock->id)->whereDate('price_date', '>=', $since)
                ->whereNotNull('close')->orderBy('price_date')->get())
                ->map(fn ($r) => [
                    'd' => Carbon::parse($r->price_date)->format('Y-m-d'), 'o' => (float) ($r->open ?: $r->close),
                    'h' => (float) ($r->high ?: $r->close), 'l' => (float) ($r->low ?: $r->close),
                    'c' => (float) $r->close, 'v' => (float) $r->volume,
                ])->filter(fn ($b) => $b['c'] > 0)->values()->all();
            if (count($bars) < 90) {
                continue;
            }
            $all[$stock->code] = ['nama' => $stock->company_name, 'bars' => $bars];
            $latest = max($latest ?? '', end($bars)['d']);
        }

        $cut = $latest ? Carbon::parse($latest)->subDays(7)->toDateString() : null;
        $baru = [];
        $dasar = [];
        $hariIni = 0;
        foreach ($all as $kode => $s) {
            $bars = $s['bars'];
            $n = count($bars);
            if ($cut !== null && $bars[$n - 1]['d'] < $cut) {
                continue;
            }
            if (! $this->liquid($bars)) {
                continue;
            }
            $ev = $this->latestCrash($bars);
            if ($ev === null) {
                continue;
            }
            $k = $n - 1 - $ev;
            if ($k === 0) {
                $hariIni++;
            }
            $S = min(array_column(array_slice($bars, $ev), 'l'));
            $last = $bars[$n - 1]['c'];
            $undercut = $k > 0 && min(array_column(array_slice($bars, $ev + 1), 'l')) < $bars[$ev]['l'] * self::UNDERCUT;
            $row = [
                'kode' => $kode, 'nama' => $s['nama'], 'harga' => $last, 'tgl_jatuh' => $bars[$ev]['d'], 'hari_lalu' => $k,
                'turun' => round(($bars[$ev]['c'] / $bars[$ev - 1]['c'] - 1) * 100, 1),
                'vol_x' => round($bars[$ev]['v'] / $this->avgVol($bars, $ev), 1),
                'support' => $S, 'jarak' => round(($last / $S - 1) * 100, 1),
                'antrean' => ChartTrailingStopService::tickFloor($S * 1.01), 'batal_di' => ChartTrailingStopService::tickFloor($S * self::BREAK),
                'masih_turun' => $undercut, 'putus' => $last < $S * self::BREAK,
            ];
            if ($k <= self::NEW_DAYS) {
                $baru[] = $row;
            } elseif ($k <= self::BASE_DAYS && ! $undercut && $last >= $S * self::BREAK && $last <= $S * self::BASE_MAX_ABOVE) {
                $dasar[] = $row;
            }
        }
        usort($baru, fn ($a, $b) => [$a['hari_lalu'], -$a['vol_x']] <=> [$b['hari_lalu'], -$b['vol_x']]);
        usort($dasar, fn ($a, $b) => [$a['jarak'], $a['hari_lalu']] <=> [$b['jarak'], $b['hari_lalu']]);

        return ['tanggal' => $latest, 'jatuh_hari_ini' => $hariIni, 'baru' => $baru, 'dasar' => $dasar];
    }

    /**
     * Posisi harga terakhir tiap saham (daftar swing) terhadap supportnya, dengan label pola yang sama seperti jurnal.
     * Memakai penutupan terakhir sebagai "harga tanda" hipotetis.
     *
     * @param  list<string>  $codes
     * @return list<array<string, mixed>>
     */
    public function posisi(array $codes): array
    {
        $key = 'pattern_lab.posisi.'.now('Asia/Jakarta')->format('Y-m-d-H').'.'.md5(implode(',', $codes));

        return Cache::remember($key, now()->addMinutes(30), function () use ($codes) {
            $clf = app(PatternClassifierService::class);
            $out = [];
            foreach ($codes as $kode) {
                $stock = Stock::where('code', $kode)->first();
                $rows = $stock ? StockPrice::canonicalize(StockPrice::where('stock_id', $stock->id)->whereNotNull('close')
                    ->orderByDesc('price_date')->limit(2)->get()) : collect();
                if ($rows->count() < 2) {
                    continue;
                }
                $last = (float) $rows->last()->close;
                $prev = (float) $rows->first()->close;
                $date = Carbon::parse($rows->last()->price_date)->addDay()->toDateString();
                $r = $clf->classify($kode, $date, $last);
                if (! $r) {
                    continue;
                }
                $out[] = ['kode' => $kode, 'harga' => $last, 'hari_ini' => round(($last / $prev - 1) * 100, 1), 'pola' => $r['pola'],
                    'alasan' => $r['alasan'], 'vs_low10' => $r['angka']['vs_low10'], 'vs_high5' => $r['angka']['vs_high5'], 'vs_ma20' => $r['angka']['vs_ma20']];
            }
            usort($out, fn ($a, $b) => abs($a['vs_low10']) <=> abs($b['vs_low10']));

            return $out;
        });
    }

    /** @param list<array{d: string, o: float, h: float, l: float, c: float, v: float}> $bars */
    private function liquid(array $bars): bool
    {
        $n = count($bars);
        $vals = array_map(fn ($b) => $b['c'] * $b['v'], array_slice($bars, $n - 61, 60));
        sort($vals);

        return $vals[intdiv(count($vals), 2)] >= self::MIN_VALUE && $bars[$n - 2]['c'] >= self::MIN_PRICE;
    }

    /** Indeks hari jatuh tajam bervolume yang paling baru dalam BASE_DAYS+1 hari terakhir, atau null. */
    private function latestCrash(array $bars): ?int
    {
        $n = count($bars);
        for ($i = $n - 1; $i >= max(21, $n - 1 - self::BASE_DAYS); $i--) {
            $ret = ($bars[$i]['c'] / $bars[$i - 1]['c'] - 1) * 100;
            if ($ret <= self::CRASH_PCT && $bars[$i]['v'] >= self::VOL_MULT * $this->avgVol($bars, $i)) {
                return $i;
            }
        }

        return null;
    }

    private function avgVol(array $bars, int $i): float
    {
        $v = array_column(array_slice($bars, $i - 20, 20), 'v');

        return max(1.0, array_sum($v) / count($v));
    }
}
