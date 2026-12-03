<?php

namespace App\Services\Stocks;

use App\Models\Stock;
use App\Models\StockPrice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PriceSeriesService
{
    public function getSeries(Stock $stock, string $interval = '1d', int $limit = 90): Collection
    {
        return $this->normalizedSeries($stock, $interval, $limit)
            ->take(-1 * $limit)
            ->values();
    }

    public function latestSnapshot(Stock $stock, string $interval = '1d')
    {
        return $this->normalizedSeries($stock, $interval, 1)->last();
    }

    public function latestWithChange(Stock $stock, string $interval = '1d'): array
    {
        $latest = $this->normalizedSeries($stock, $interval, 2)->take(-2)->values();

        $last = $latest->last();
        $previous = $latest->count() > 1 ? $latest->first() : null;

        $changePct = null;
        if ($last && $previous && $previous->close) {
            $changePct = (($last->close - $previous->close) / $previous->close) * 100;
        }

        return [
            'latest' => $last,
            'previous' => $previous,
            'change_pct' => $changePct ? round($changePct, 2) : null,
        ];
    }

    /** Seri kanonik; bila $limit diisi, hanya baris untuk $limit tanggal terakhir yang dibaca dari database. */
    protected function normalizedSeries(Stock $stock, string $interval = '1d', ?int $limit = null): Collection
    {
        $query = StockPrice::where('stock_id', $stock->id)
            ->when($interval, fn ($q) => $q->where('interval_type', $interval));

        $from = $limit !== null && $limit > 0 ? $this->firstDateOfLast($query, $limit) : null;

        $rows = $query->when($from, fn ($q) => $q->where('price_date', '>=', $from))
            ->get()
            ->sortBy('price_date')
            ->values();

        return StockPrice::canonicalize($rows);
    }

    /** Tanggal tertua di antara $limit tanggal terakhir yang akan dipakai canonicalize() (seed hanya bila tak ada data lain). */
    private function firstDateOfLast(Builder $query, int $limit): ?string
    {
        $real = (clone $query)->where(fn ($q) => $q->where('source', '<>', 'seed')->orWhereNull('source'));
        $source = (clone $real)->exists() ? $real : clone $query;

        return $source->toBase()->selectRaw('DATE(price_date) as day')->distinct()
            ->orderByDesc('day')->limit($limit)->get()->last()?->day;
    }
}
