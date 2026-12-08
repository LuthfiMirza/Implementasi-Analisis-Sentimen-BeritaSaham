<?php

namespace App\Services\Stocks;

use App\Services\News\NewsEffectStudyService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * SC6: skor peringkat saham (rumus tetap, belum terbukti). Aturan dikunci di docs/research/SC6_PROTOCOL.md.
 * Hanya membaca. Fundamental memakai nilai tabel `stocks` saat ini, jadi hanya sah untuk hari terbaru.
 */
class StockScoreService
{
    public const WEIGHTS = ['momentum' => 45, 'fundamental' => 30, 'likuiditas' => 15, 'sentimen' => 10];

    public const TOP = 10;

    private const MOMENTUM_DAYS = 126;

    private const MIN_AVG_VALUE = 10_000_000_000;

    private const BOARDS = ['1', '2', '5'];

    /** @param  list<string>|null  $ihsgPaths */
    public function __construct(private ?array $ihsgPaths = null) {}

    /**
     * Peringkat pada hari data resmi terbaru.
     *
     * @return array{date: ?string, items: list<array<string, mixed>>, skipped_no_fundamental: int, ihsg: array<string, mixed>}
     */
    public function rank(): array
    {
        $dates = StockScreenerService::officialEod()
            ->selectRaw('DATE(trade_date) as d')->distinct()->orderByDesc('d')
            ->limit(self::MOMENTUM_DAYS + 1)->pluck('d')
            ->map(fn ($d) => substr((string) $d, 0, 10))->reverse()->values()->all();

        $date = $dates === [] ? null : $dates[count($dates) - 1];
        $empty = ['date' => $date, 'items' => [], 'skipped_no_fundamental' => 0, 'ihsg' => $this->marketFilter($date)];
        if (count($dates) <= self::MOMENTUM_DAYS) {
            return $empty;
        }

        $candidates = $this->priceCandidates($dates);
        $fundamentals = DB::table('stocks')->whereIn('code', array_keys($candidates))
            ->get(['id', 'code', 'company_name', 'roe', 'per', 'pbv'])->keyBy(fn ($s) => strtoupper($s->code));

        $skipped = 0;
        foreach ($candidates as $code => $c) {
            $s = $fundamentals[$code] ?? null;
            $filled = $s === null ? 0 : count(array_filter([$s->roe, $s->per, $s->pbv], fn ($v) => $v !== null));
            if ($filled < 2) {
                $skipped++;
                unset($candidates[$code]);

                continue;
            }
            $candidates[$code] += [
                'stock_id' => (int) $s->id,
                'name' => (string) $s->company_name,
                'roe' => $s->roe === null ? null : (float) $s->roe,
                'per' => $s->per === null ? null : (float) $s->per,
                'pbv' => $s->pbv === null ? null : (float) $s->pbv,
            ];
        }

        $momentum = self::percentiles(array_map(fn ($c) => $c['return_126'], $candidates));
        $liquidity = self::percentiles(array_map(fn ($c) => $c['avg_value'], $candidates));
        $roe = self::percentiles(array_filter(array_map(fn ($c) => $c['roe'], $candidates), fn ($v) => $v !== null));
        // PER/PBV rendah bagus: peringkat atas nilai negatifnya; nilai <= 0 diberi 0.
        $cheap = [];
        foreach (['per', 'pbv'] as $m) {
            $cheap[$m] = self::percentiles(array_map(
                fn ($v) => -$v,
                array_filter(array_map(fn ($c) => $c[$m], $candidates), fn ($v) => $v !== null && $v > 0)
            ));
        }
        $news = $this->sentiment(array_column($candidates, 'stock_id'), $date);

        $items = [];
        foreach ($candidates as $code => $c) {
            $parts = [];
            if ($c['roe'] !== null) {
                $parts[] = $roe[$code];
            }
            foreach (['per', 'pbv'] as $m) {
                if ($c[$m] !== null) {
                    $parts[] = $c[$m] > 0 ? $cheap[$m][$code] : 0.0;
                }
            }
            $n = $news[$c['stock_id']] ?? ['positive' => 0, 'negative' => 0, 'total' => 0];
            $scores = [
                'momentum' => $momentum[$code],
                'fundamental' => array_sum($parts) / count($parts),
                'likuiditas' => $liquidity[$code],
                'sentimen' => $n['total'] < 3 ? 50.0 : 50 + 50 * ($n['positive'] - $n['negative']) / $n['total'],
            ];
            $total = 0.0;
            foreach (self::WEIGHTS as $k => $w) {
                $total += $scores[$k] * $w / 100;
            }
            $items[] = [
                'code' => (string) $code,
                'score' => round($total, 1),
                'scores' => array_map(fn ($v) => (int) round($v), $scores),
                'news_count' => $n['total'],
            ] + $c;
        }
        usort($items, fn ($a, $b) => [$b['score'], $a['code']] <=> [$a['score'], $b['code']]);

        return ['items' => $items, 'skipped_no_fundamental' => $skipped] + $empty;
    }

    /**
     * Peringkat persentil 0–100 (seri = rata-rata).
     *
     * @param  array<string, float>  $values
     * @return array<string, float>
     */
    public static function percentiles(array $values): array
    {
        $n = count($values);
        if ($n < 2) {
            return array_map(fn () => 100.0, $values);
        }
        asort($values);
        $keys = array_keys($values);
        $sorted = array_values($values);
        $out = [];
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j + 1 < $n && $sorted[$j + 1] == $sorted[$i]) {
                $j++;
            }
            for ($k = $i; $k <= $j; $k++) {
                $out[$keys[$k]] = ($i + $j) / 2 / ($n - 1) * 100;
            }
            $i = $j + 1;
        }

        return $out;
    }

    /** Rem R5: IHSG SMA50 > SMA200 pada close D. `on` = null bila data IHSG tidak sampai D. */
    public function marketFilter(?string $date): array
    {
        $paths = $this->ihsgPaths ?? [
            storage_path('app/serving_prices/IHSG.csv'),
            base_path('quant/forward_basket/cache/ihsg.csv'),
        ];
        $closes = [];
        foreach ($paths as $path) {
            if (! is_file($path) || ($fh = fopen($path, 'r')) === false) {
                continue;
            }
            $head = array_flip(array_map('strtolower', fgetcsv($fh, escape: '') ?: []));
            while (isset($head['date'], $head['close']) && ($row = fgetcsv($fh, escape: '')) !== false) {
                $d = substr((string) ($row[$head['date']] ?? ''), 0, 10);
                $close = (float) ($row[$head['close']] ?? 0);
                if ($close > 0) {
                    $closes[$d] = $close;
                }
            }
            fclose($fh);
        }
        ksort($closes);
        $closes = array_filter($closes, fn ($d) => $date !== null && $d <= $date, ARRAY_FILTER_USE_KEY);

        if (count($closes) < 200 || array_key_last($closes) !== $date) {
            return ['on' => null, 'last_date' => $closes === [] ? null : array_key_last($closes), 'sma50' => null, 'sma200' => null];
        }
        $sma50 = array_sum(array_slice($closes, -50)) / 50;
        $sma200 = array_sum(array_slice($closes, -200)) / 200;

        return ['on' => $sma50 > $sma200, 'last_date' => $date, 'sma50' => round($sma50), 'sma200' => round($sma200)];
    }

    /**
     * Saham yang lolos syarat harga & likuiditas, beserta return 126 hari.
     *
     * @param  list<string>  $dates  127 hari bursa terakhir, naik
     * @return array<string, array{close: int, return_126: float, avg_value: float}>
     */
    private function priceCandidates(array $dates): array
    {
        $index = array_flip($dates);
        $rows = StockScreenerService::officialEod()
            ->whereRaw('DATE(trade_date) >= ?', [$dates[0]])
            ->select(['stock_code', 'trade_date', 'remarks', 'previous', 'close', 'volume', 'value'])
            ->cursor();

        $acc = [];
        $last = count($dates) - 1;
        foreach ($rows as $r) {
            $i = $index[substr((string) $r->trade_date, 0, 10)] ?? null;
            if ($i === null) {
                continue;
            }
            $code = strtoupper(trim((string) $r->stock_code));
            $a = $acc[$code] ?? ['n' => 0, 'factor' => 1.0, 'value' => 0.0, 'last' => null];
            if ($i > 0 && $r->previous > 0 && $r->close > 0) {
                $a['factor'] *= $r->close / $r->previous;
                $a['n']++;
            }
            if ($i > $last - 20) {
                $a['value'] += (float) $r->value;
            }
            if ($i === $last && in_array(substr((string) $r->remarks, 4, 1), self::BOARDS, true)
                && $r->previous > 10 && $r->volume > 0) {
                $a['last'] = (int) $r->close;
            }
            $acc[$code] = $a;
        }

        $out = [];
        foreach ($acc as $code => $a) {
            if ($a['last'] === null || $a['n'] < self::MOMENTUM_DAYS || $a['value'] / 20 < self::MIN_AVG_VALUE) {
                continue;
            }
            $out[$code] = ['close' => $a['last'], 'return_126' => round(($a['factor'] - 1) * 100, 2), 'avg_value' => $a['value'] / 20];
        }

        return $out;
    }

    /**
     * Hitungan berita 30 hari sampai D 16:00 WIB; jam tidak diketahui dianggap setelah tutup.
     *
     * @param  list<int>  $stockIds
     * @return array<int, array{positive: int, negative: int, total: int}>
     */
    private function sentiment(array $stockIds, string $date): array
    {
        $end = Carbon::parse($date.' 16:00:00', 'Asia/Jakarta');
        $start = $end->copy()->subDays(30);
        $rows = DB::table('news_articles')
            ->whereIn('stock_id', $stockIds)
            ->whereIn('sentiment_label', ['positive', 'neutral', 'negative'])
            ->where('published_at', '>=', $start->copy()->subDay()->toDateTimeString())
            ->where('published_at', '<=', $end->copy()->addDay()->toDateTimeString())
            ->orderBy('published_at')->orderBy('id')
            ->get(['stock_id', 'title', 'published_at', 'created_at', 'source_provider', 'sentiment_label']);

        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            $ts = NewsEffectStudyService::normalizeArticleTimestamp(
                (string) $r->published_at,
                $r->created_at === null ? null : (string) $r->created_at,
                $r->source_provider === null ? null : (string) $r->source_provider
            );
            $pub = $ts['pub_wib'];
            $late = $ts['time_unknown'] ? $pub->toDateString() >= $date : $pub->gt($end);
            if ($ts['is_future_corrupt'] || $late || $pub->lt($start)) {
                continue;
            }
            $key = $r->stock_id.'|'.mb_strtolower(trim((string) $r->title));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[(int) $r->stock_id] ??= ['positive' => 0, 'negative' => 0, 'total' => 0];
            $out[(int) $r->stock_id]['total']++;
            if ($r->sentiment_label !== 'neutral') {
                $out[(int) $r->stock_id][$r->sentiment_label]++;
            }
        }

        return $out;
    }
}
