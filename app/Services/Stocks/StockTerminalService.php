<?php

namespace App\Services\Stocks;

use App\Models\IdxDailySummary;
use App\Models\NewsArticle;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Models\Trade;
use App\Models\User;
use App\Support\PredictionDisplay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use SplFileObject;

/**
 * Data halaman satu saham (UI1 F3). Hanya membaca; tidak memanggil API prediksi atau penyedia berita.
 */
class StockTerminalService
{
    private const SERIES_DAYS = 80;

    public function __construct(private readonly PriceSeriesService $series) {}

    /** @return array<string, mixed> */
    public function build(Stock $stock, User $user): array
    {
        // Baris volume 0 adalah hari libur bursa: dibuang supaya indikator tidak terdistorsi.
        $bars = $this->series->getSeries($stock, '1d', self::SERIES_DAYS)
            ->filter(fn (StockPrice $p) => (float) $p->volume > 0)
            ->values();
        $watchlist = $this->watchlist($user);

        return [
            'summary' => $this->summary($bars),
            'technical' => $this->technical($bars),
            'foreign' => IdxDailySummary::where('stock_code', $stock->code)->orderByDesc('trade_date')->first(),
            'news' => NewsArticle::where('stock_id', $stock->id)->orderByDesc('published_at')->limit(10)->get(),
            'trades' => Trade::where('user_id', $user->id)->where('stock_id', $stock->id)
                ->orderByDesc('entry_date')->limit(15)->get(),
            'prediction' => $this->prediction($stock->code),
            'watchlist' => $watchlist,
            'inWatchlist' => $watchlist->contains(fn (array $row) => $row['id'] === $stock->id),
        ];
    }

    /**
     * @param  Collection<int, StockPrice>  $bars
     * @return array<string, mixed>|null
     */
    private function summary(Collection $bars): ?array
    {
        $last = $bars->last();
        if (! $last) {
            return null;
        }
        $prev = $bars->count() > 1 ? $bars[$bars->count() - 2] : null;
        $close = (float) $last->close;
        $prevClose = $prev ? (float) $prev->close : null;

        return [
            'date' => Carbon::parse($last->price_date),
            'open' => (float) $last->open,
            'high' => (float) $last->high,
            'low' => (float) $last->low,
            'close' => $close,
            'volume' => (float) $last->volume,
            'value' => $close * (float) $last->volume,
            'change' => $prevClose ? $close - $prevClose : null,
            'change_pct' => $prevClose ? round(($close / $prevClose - 1) * 100, 2) : null,
        ];
    }

    /**
     * @param  Collection<int, StockPrice>  $bars
     * @return array{rsi14: ?float, ma20: ?float, ma50: ?float, volume_ratio: ?float, liquidity20: ?float}
     */
    private function technical(Collection $bars): array
    {
        $closes = $bars->map(fn (StockPrice $p) => (float) $p->close)->values()->all();
        $volumes = $bars->map(fn (StockPrice $p) => (float) $p->volume)->values()->all();
        $n = count($closes);
        $ma = fn (int $len) => $n >= $len ? array_sum(array_slice($closes, -$len)) / $len : null;

        $ratio = null;
        $liquidity = null;
        if ($n >= 21) {
            $prevVolumes = array_slice($volumes, -21, 20);
            $average = array_sum($prevVolumes) / 20;
            $ratio = $average > 0 ? end($volumes) / $average : null;
            $values = array_map(fn ($c, $v) => $c * $v, array_slice($closes, -21, 20), $prevVolumes);
            $liquidity = array_sum($values) / 20;
        }

        return [
            'rsi14' => $this->rsi($closes),
            'ma20' => $ma(20),
            'ma50' => $ma(50),
            'volume_ratio' => $ratio,
            'liquidity20' => $liquidity,
        ];
    }

    /** RSI Wilder 14. @param list<float> $closes */
    private function rsi(array $closes): ?float
    {
        if (count($closes) < 15) {
            return null;
        }
        $gain = 0.0;
        $loss = 0.0;
        for ($i = 1; $i < count($closes); $i++) {
            $d = $closes[$i] - $closes[$i - 1];
            $up = max($d, 0.0);
            $down = max(-$d, 0.0);
            if ($i <= 14) {
                $gain += $up / 14;
                $loss += $down / 14;
            } else {
                $gain = ($gain * 13 + $up) / 14;
                $loss = ($loss * 13 + $down) / 14;
            }
        }

        if ($loss == 0.0) {
            return $gain == 0.0 ? 50.0 : 100.0;
        }

        return round(100 - 100 / (1 + $gain / $loss), 1);
    }

    /** Tebakan terakhir dari log harian model; null bila belum ada. @return array<string, mixed>|null */
    private function prediction(string $code): ?array
    {
        $path = (string) config('prediction.log_path');
        if (! is_file($path)) {
            return null;
        }

        $needle = '"ticker":"'.$code.'"';
        $latest = null;
        foreach (new SplFileObject($path) as $line) {
            if (! str_contains((string) $line, $needle)) {
                continue;
            }
            $row = json_decode((string) $line, true);
            if (! is_array($row) || ($row['status'] ?? null) !== 'ok') {
                continue;
            }
            // Tanggal terbaru menang; pada tanggal sama pakai varian teknikal.
            $key = ($row['feature_date'] ?? '').(($row['variant'] ?? '') === 'technical' ? 'b' : 'a');
            if ($latest === null || $key >= $latest['key']) {
                $latest = ['key' => $key, 'date' => $row['feature_date'] ?? null,
                    'label' => PredictionDisplay::statusLabel($row['direction'] ?? null)];
            }
        }

        return $latest;
    }

    /**
     * Angka pasar per saham untuk daftar (watchlist). Satu query harga dan satu query berita untuk semua saham.
     *
     * @param  Collection<int, Stock>  $stocks
     * @return Collection<int, array<string, mixed>> kunci = stock_id
     */
    public function marketMetrics(Collection $stocks): Collection
    {
        $ids = $stocks->pluck('id');
        $prices = StockPrice::whereIn('stock_id', $ids)
            ->where('interval_type', '1d')
            ->where('price_date', '>=', now()->subDays(60))
            ->where('volume', '>', 0)
            ->get()
            ->groupBy('stock_id');
        $news = NewsArticle::whereIn('stock_id', $ids)
            ->where('published_at', '>=', now()->subDays(3))
            ->get(['stock_id', 'sentiment_label'])
            ->groupBy('stock_id');

        return $stocks->mapWithKeys(function (Stock $stock) use ($prices, $news): array {
            $bars = StockPrice::canonicalize($prices->get($stock->id, collect())->sortBy('price_date')->values());
            $last = $bars->last();
            $prev = $bars->count() > 1 ? $bars[$bars->count() - 2] : null;
            $prior = $bars->slice(0, -1)->take(-20);
            $average = $prior->count() === 20 ? $prior->avg(fn (StockPrice $p) => (float) $p->volume) : null;
            $labels = $news->get($stock->id, collect())->countBy('sentiment_label');

            return [$stock->id => [
                'date' => $last ? Carbon::parse($last->price_date) : null,
                'close' => $last ? (float) $last->close : null,
                'change_pct' => $last && $prev && (float) $prev->close > 0
                    ? round(((float) $last->close / (float) $prev->close - 1) * 100, 2) : null,
                'volume_ratio' => $last && $average ? (float) $last->volume / $average : null,
                'value' => $last ? (float) $last->close * (float) $last->volume : null,
                'spark' => $bars->take(-20)->map(fn (StockPrice $p) => (float) $p->close)->values()->all(),
                'positive' => (int) ($labels['positive'] ?? 0),
                'negative' => (int) ($labels['negative'] ?? 0),
                'neutral' => (int) ($labels['neutral'] ?? 0),
            ]];
        });
    }

    /** @return Collection<int, array{id: int, code: string, close: ?float, change_pct: ?float}> */
    private function watchlist(User $user): Collection
    {
        $stocks = $user->watchlistStocks()->get();
        $metrics = $this->marketMetrics($stocks);

        return $stocks->map(fn (Stock $stock): array => [
            'id' => $stock->id,
            'code' => $stock->code,
            'close' => $metrics[$stock->id]['close'],
            'change_pct' => $metrics[$stock->id]['change_pct'],
        ])->values();
    }
}
