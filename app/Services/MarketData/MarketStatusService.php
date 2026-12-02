<?php

namespace App\Services\MarketData;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Status pasar untuk banner Dashboard & Market Intelligence, dihitung dari data IHSG sungguhan (bukan teks tetap).
 * Hanya DESKRIPTIF. Satu-satunya aturan pasar yang terbukti di riset R5 adalah "filter tren" (MA50 > MA200) sebagai
 * rem risiko; tidak ada saran alokasi atau beli di sini.
 */
class MarketStatusService
{
    public function __construct(private readonly MarketBreadthAndMacroService $breadth) {}

    /** @return array<string, mixed> */
    public function status(): array
    {
        $series = Cache::store(app()->environment('testing') ? 'array' : 'file')
            ->remember('market:status-ihsg:v1', now()->addMinutes(20), fn () => $this->loadSeries());

        $result = $this->fromSeries($series['dates'], $series['closes'], $series['source']);
        try {
            $b = $this->breadth->computeLatestBreadth();
            $result['breadth'] = ($b['total_active'] ?? 0) > 0 ? $b : null;
        } catch (Throwable) {
            $result['breadth'] = null;
        }

        return $result;
    }

    /**
     * @param  list<string>  $dates
     * @param  list<float>  $closes
     * @return array<string, mixed>
     */
    public function fromSeries(array $dates, array $closes, string $source = 'data'): array
    {
        $n = count($closes);
        if ($n < 60) {
            return ['available' => false, 'status' => 'DATA IHSG BELUM LENGKAP', 'severity' => 'amber',
                'headline' => 'Data IHSG belum cukup untuk menghitung status pasar.', 'description' => 'Butuh minimal 60 hari data penutupan IHSG.',
                'sumber' => $source];
        }
        $last = $closes[$n - 1];
        $prev = $closes[$n - 2];
        $ma = fn (int $p) => $n >= $p ? array_sum(array_slice($closes, $n - $p)) / $p : null;
        $ma20 = $ma(20);
        $ma50 = $ma(50);
        $ma200 = $ma(200);
        $trendOn = $ma200 !== null && $ma50 > $ma200;
        $aboveMa50 = $last >= $ma50;

        [$status, $severity, $headline] = match (true) {
            ! $trendOn && ! $aboveMa50 => ['PASAR LEMAH', 'rose', 'Filter tren IHSG mati: MA50 di bawah MA200 dan IHSG di bawah MA50'],
            ! $trendOn && $aboveMa50 => ['PEMULIHAN BELUM TERKONFIRMASI', 'amber', 'IHSG sudah di atas MA50, tetapi MA50 masih di bawah MA200 (filter tren belum hidup)'],
            $trendOn && $aboveMa50 => ['TREN NAIK', 'emerald', 'Filter tren IHSG hidup: MA50 di atas MA200 dan IHSG di atas MA50'],
            default => ['KOREKSI DALAM TREN NAIK', 'amber', 'MA50 masih di atas MA200, tetapi IHSG sedang di bawah MA50'],
        };

        return [
            'available' => true, 'status' => $status, 'severity' => $severity, 'headline' => $headline,
            'tanggal' => $dates[$n - 1] ?? null, 'close' => round($last, 2), 'change_pct' => round(($last / $prev - 1) * 100, 2),
            'ma20' => round($ma20, 2), 'ma50' => round($ma50, 2), 'ma200' => $ma200 !== null ? round($ma200, 2) : null,
            'vs_ma20' => round(($last / $ma20 - 1) * 100, 2), 'vs_ma50' => round(($last / $ma50 - 1) * 100, 2),
            'trend_on' => $trendOn, 'rsi14' => $this->rsi($closes), 'sumber' => $source,
            'description' => 'Status dihitung otomatis dari penutupan IHSG. Filter tren (MA50 > MA200) adalah satu-satunya aturan pasar yang terbukti '
                .'sebagai rem risiko di riset kita (drawdown sekitar separuh); ini bukan sinyal beli dan bukan saran alokasi.',
        ];
    }

    /** @return array{dates: list<string>, closes: list<float>, source: string} */
    private function loadSeries(): array
    {
        $fresh = app()->environment('testing') ? null : $this->fetchYahoo();
        if ($fresh !== null) {
            return $fresh + ['source' => 'yahoo'];
        }

        return $this->fromCsv() + ['source' => 'csv (statis, bisa tertinggal)'];
    }

    /** @return array{dates: list<string>, closes: list<float>}|null */
    private function fetchYahoo(): ?array
    {
        try {
            $resp = Http::withHeaders(['User-Agent' => 'Mozilla/5.0'])->timeout(8)
                ->get('https://query2.finance.yahoo.com/v8/finance/chart/%5EJKSE', ['range' => '2y', 'interval' => '1d']);
            if (! $resp->ok()) {
                return null;
            }
            $res = $resp->json('chart.result.0');
            $ts = $res['timestamp'] ?? [];
            $cl = $res['indicators']['quote'][0]['close'] ?? [];
            $dates = [];
            $closes = [];
            foreach ($ts as $i => $t) {
                if (isset($cl[$i]) && (float) $cl[$i] > 0) {
                    $dates[] = gmdate('Y-m-d', (int) $t + 7 * 3600);
                    $closes[] = (float) $cl[$i];
                }
            }

            return count($closes) >= 60 ? ['dates' => $dates, 'closes' => $closes] : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{dates: list<string>, closes: list<float>} */
    private function fromCsv(): array
    {
        $path = base_path('data/stocks/IHSG.csv');
        $dates = [];
        $closes = [];
        if (is_file($path) && ($f = fopen($path, 'r'))) {
            $head = fgetcsv($f, 0, ',', '"', '\\') ?: [];
            $di = array_search('Date', $head, true);
            $ci = array_search('Close', $head, true);
            while (($row = fgetcsv($f, 0, ',', '"', '\\')) !== false) {
                if ($di !== false && $ci !== false && isset($row[$ci]) && (float) $row[$ci] > 0) {
                    $dates[] = (string) $row[$di];
                    $closes[] = (float) $row[$ci];
                }
            }
            fclose($f);
        }

        return ['dates' => array_slice($dates, -400), 'closes' => array_slice($closes, -400)];
    }

    /** @param list<float> $closes */
    private function rsi(array $closes, int $period = 14): ?float
    {
        $n = count($closes);
        if ($n <= $period) {
            return null;
        }
        $gain = 0.0;
        $loss = 0.0;
        for ($i = 1; $i <= $period; $i++) {
            $d = $closes[$i] - $closes[$i - 1];
            $gain += max($d, 0);
            $loss += max(-$d, 0);
        }
        $gain /= $period;
        $loss /= $period;
        for ($i = $period + 1; $i < $n; $i++) {
            $d = $closes[$i] - $closes[$i - 1];
            $gain = ($gain * ($period - 1) + max($d, 0)) / $period;
            $loss = ($loss * ($period - 1) + max(-$d, 0)) / $period;
        }

        return $loss == 0.0 ? 100.0 : round(100 - 100 / (1 + $gain / $loss), 1);
    }
}
