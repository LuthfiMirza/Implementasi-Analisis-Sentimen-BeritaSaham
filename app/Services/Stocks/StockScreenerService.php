<?php

namespace App\Services\Stocks;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SC1 Stock Screener fundamental & harga harian IDX.
 *
 * Sumber data:
 * - Harga terakhir, perubahan %, volume, nilai transaksi, saham beredar, dan rata-rata nilai 20 hari
 *   diambil dari `idx_daily_summaries` (karena saham nonaktif tidak diperbarui harian di `stock_prices`).
 * - Market cap dihitung langsung: close IDX terbaru x COALESCE(idx.listed_shares, stocks.listed_shares).
 * - Rasio fundamental diambil dari tabel `stocks`. Bila kolom baru SC1 belum di-migrate, query tetap
 *   berjalan aman (mengembalikan NULL untuk kolom yang belum ada).
 */
class StockScreenerService
{
    /**
     * Definisi preset filter (murni filter kriteria informasi, bukan skor atau rekomendasi beli).
     *
     * @return array<string, array{label:string, description:string, filters:array<string, scalar>, sort:string, dir:string}>
     */
    public static function presets(): array
    {
        return [
            'value' => [
                'label' => 'Value',
                'description' => 'PER ≤ 12x, PBV ≤ 1,5x, ROE ≥ 10%',
                'filters' => [
                    'per_max' => 12,
                    'pbv_max' => 1.5,
                    'roe_min' => 10,
                ],
                'sort' => 'per',
                'dir' => 'asc',
            ],
            'dividen' => [
                'label' => 'Dividen',
                'description' => 'Dividend yield ≥ 4%, ROE ≥ 8%, PER > 0',
                'filters' => [
                    'dy_min' => 4,
                    'roe_min' => 8,
                    'per_min' => 0.01,
                ],
                'sort' => 'dividend_yield',
                'dir' => 'desc',
            ],
            'likuid' => [
                'label' => 'Likuid',
                'description' => 'Rata-rata nilai 20 hari ≥ Rp10 M, market cap ≥ Rp5 T',
                'filters' => [
                    'liq_min' => 10,
                    'mcap_min' => 5000,
                ],
                'sort' => 'avg_value_20d',
                'dir' => 'desc',
            ],
            'utang_rendah' => [
                'label' => 'Utang rendah',
                'description' => 'DER ≤ 0,5x, ROE ≥ 10%',
                'filters' => [
                    'der_max' => 0.5,
                    'roe_min' => 10,
                ],
                'sort' => 'der',
                'dir' => 'asc',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     paginator: LengthAwarePaginator,
     *     filters: array<string, mixed>,
     *     active_preset: ?string,
     *     sort: string,
     *     dir: string,
     *     sectors: list<string>,
     *     total_stocks: int,
     *     excluded_null_count: int,
     *     excluded_by_metric: array<string, int>,
     *     latest_idx_date: ?string,
     *     latest_fundamentals_date: ?string,
     *     schema_status: array{has_sc1_columns: bool, missing_columns: list<string>}
     * }
     */
    public function screen(array $input, int $perPage = 50): array
    {
        $presets = self::presets();
        $activePreset = isset($input['preset']) && is_string($input['preset']) && isset($presets[$input['preset']])
            ? $input['preset']
            : null;

        if ($activePreset !== null) {
            $presetDef = $presets[$activePreset];
            foreach ($presetDef['filters'] as $k => $v) {
                if (! isset($input[$k]) || $input[$k] === '') {
                    $input[$k] = $v;
                }
            }
            if (empty($input['sort'])) {
                $input['sort'] = $presetDef['sort'];
            }
            if (empty($input['dir'])) {
                $input['dir'] = $presetDef['dir'];
            }
        }

        $filters = $this->normalizeFilters($input);
        $cols = array_flip(Schema::getColumnListing('stocks'));
        $hasIdxTable = Schema::hasTable('idx_daily_summaries');

        $sc1Cols = ['roa', 'npm', 'fundamentals_source', 'financial_report_date', 'financial_currency', 'fundamentals_flags'];
        $missingCols = array_values(array_filter($sc1Cols, fn (string $c) => ! isset($cols[$c])));

        $latestIdxDate = $hasIdxTable ? DB::table('idx_daily_summaries')->max('trade_date') : null;
        $latestIdxDateStr = $latestIdxDate ? substr((string) $latestIdxDate, 0, 10) : null;

        $latestFundDate = isset($cols['fundamentals_updated_at'])
            ? DB::table('stocks')->max('fundamentals_updated_at')
            : null;
        $latestFundDateStr = $latestFundDate ? substr((string) $latestFundDate, 0, 10) : null;

        $last20Dates = $hasIdxTable
            ? DB::table('idx_daily_summaries')
                ->selectRaw('DATE(trade_date) as d')
                ->distinct()
                ->orderByDesc('d')
                ->limit(20)
                ->pluck('d')
                ->map(fn ($d) => substr((string) $d, 0, 10))
                ->values()
                ->all()
            : [];

        $baseQuery = $this->buildBaseQuery($cols, $hasIdxTable, $latestIdxDateStr, $last20Dates);

        // Terapkan filter pencarian teks & sektor dulu sebelum menghitung berapa yang gugur karena data angka kosong.
        $this->applyTextAndSectorFilters($baseQuery, $filters);

        $numericRules = $this->activeNumericRules($filters, $cols, $hasIdxTable);
        $excludedNullCount = 0;
        $excludedByMetric = [];

        if ($numericRules !== []) {
            $missingAnyQuery = clone $baseQuery;
            $missingAnyQuery->where(function (Builder $w) use ($numericRules) {
                foreach ($numericRules as $rule) {
                    $w->orWhereRaw($rule['expr'].' IS NULL');
                }
            });
            $excludedNullCount = (int) $missingAnyQuery->count();

            foreach ($numericRules as $rule) {
                $mQuery = clone $baseQuery;
                $mQuery->whereRaw($rule['expr'].' IS NULL');
                $cnt = (int) $mQuery->count();
                if ($cnt > 0) {
                    $excludedByMetric[$rule['label']] = $cnt;
                }
            }
        }

        // Terapkan seluruh filter angka: baris dengan nilai NULL otomatis tidak lolos.
        foreach ($numericRules as $rule) {
            $baseQuery->whereRaw($rule['expr'].' IS NOT NULL');
            if ($rule['min'] !== null) {
                $baseQuery->whereRaw($rule['expr'].' >= (0.0 + ?)', [$rule['min']]);
            }
            if ($rule['max'] !== null) {
                $baseQuery->whereRaw($rule['expr'].' <= (0.0 + ?)', [$rule['max']]);
            }
        }

        $sortable = $this->sortableExpressions($cols, $hasIdxTable);
        $defaultSort = $activePreset ? $presets[$activePreset]['sort'] : 'market_cap';
        $sort = isset($input['sort']) && is_string($input['sort']) && isset($sortable[$input['sort']])
            ? $input['sort']
            : (isset($sortable[$defaultSort]) ? $defaultSort : 'code');
        $dir = strtolower((string) ($input['dir'] ?? ($activePreset ? $presets[$activePreset]['dir'] : ($sort === 'code' ? 'asc' : 'desc'))));
        $dir = $dir === 'asc' ? 'asc' : 'desc';

        $sortExpr = $sortable[$sort];
        if ($sort !== 'code') {
            // Selalu taruh NULL di bagian paling bawah baik saat ASC maupun DESC (kompatibel SQLite & MySQL).
            $baseQuery->orderByRaw("CASE WHEN {$sortExpr} IS NULL THEN 1 ELSE 0 END ASC");
        }
        $baseQuery->orderByRaw("{$sortExpr} ".strtoupper($dir));
        if ($sort !== 'code') {
            $baseQuery->orderBy('s.code', 'asc');
        }

        $paginator = $baseQuery->paginate(max(10, min(100, $perPage)))->withQueryString();

        $sectors = isset($cols['sector'])
            ? DB::table('stocks')
                ->whereNotNull('sector')
                ->where('sector', '<>', '')
                ->distinct()
                ->orderBy('sector')
                ->pluck('sector')
                ->map(fn ($s) => (string) $s)
                ->values()
                ->all()
            : [];

        $totalStocks = (int) DB::table('stocks')->count();

        return [
            'paginator' => $paginator,
            'filters' => $filters,
            'active_preset' => $activePreset,
            'sort' => $sort,
            'dir' => $dir,
            'sectors' => $sectors,
            'total_stocks' => $totalStocks,
            'excluded_null_count' => $excludedNullCount,
            'excluded_by_metric' => $excludedByMetric,
            'latest_idx_date' => $latestIdxDateStr,
            'latest_fundamentals_date' => $latestFundDateStr,
            'schema_status' => [
                'has_sc1_columns' => $missingCols === [],
                'missing_columns' => $missingCols,
            ],
        ];
    }

    /**
     * @param  array<string, int>  $cols
     * @param  list<string>  $last20Dates
     */
    private function buildBaseQuery(array $cols, bool $hasIdxTable, ?string $latestIdxDateStr, array $last20Dates): Builder
    {
        $q = DB::table('stocks as s');

        if ($hasIdxTable && $latestIdxDateStr !== null) {
            // Baris IDX terbaru pada tanggal bursa terakhir (atau tanggal terakhir masing-masing saham).
            $latestPerCode = DB::table('idx_daily_summaries as d')
                ->joinSub(
                    DB::table('idx_daily_summaries')
                        ->selectRaw('stock_code, MAX(trade_date) as max_date')
                        ->groupBy('stock_code'),
                    'mx',
                    fn ($j) => $j->on('d.stock_code', '=', 'mx.stock_code')->on('d.trade_date', '=', 'mx.max_date')
                )
                ->select([
                    'd.stock_code',
                    'd.trade_date as idx_trade_date',
                    'd.close as idx_close',
                    'd.pct_change as idx_pct_change',
                    'd.volume as idx_volume',
                    'd.value as idx_value',
                    'd.listed_shares as idx_listed_shares',
                ]);

            // Fallback saham beredar dari baris IDX terbaru yang memiliki listed_shares > 0
            // (baris hari berjalan yahoo_live_sync biasanya memiliki listed_shares = NULL).
            $latestSharesPerCode = DB::table('idx_daily_summaries as ds')
                ->joinSub(
                    DB::table('idx_daily_summaries')
                        ->where('listed_shares', '>', 0)
                        ->selectRaw('stock_code, MAX(trade_date) as max_shares_date')
                        ->groupBy('stock_code'),
                    'mxs',
                    fn ($j) => $j->on('ds.stock_code', '=', 'mxs.stock_code')->on('ds.trade_date', '=', 'mxs.max_shares_date')
                )
                ->select([
                    'ds.stock_code',
                    'ds.listed_shares as fallback_idx_shares',
                ]);

            $q->leftJoinSub($latestPerCode, 'idx', fn ($j) => $j->on('idx.stock_code', '=', 's.code'));
            $q->leftJoinSub($latestSharesPerCode, 'idxs', fn ($j) => $j->on('idxs.stock_code', '=', 's.code'));

            if ($last20Dates !== []) {
                $liqSub = DB::table('idx_daily_summaries')
                    ->whereIn(DB::raw('DATE(trade_date)'), $last20Dates)
                    ->groupBy('stock_code')
                    ->selectRaw('stock_code, AVG(value) as avg_value_20d');
                $q->leftJoinSub($liqSub, 'liq', fn ($j) => $j->on('liq.stock_code', '=', 's.code'));
            }
        }

        $sharesExpr = $this->sharesExpression($cols, $hasIdxTable && $latestIdxDateStr !== null);
        $mcapExpr = $this->marketCapExpression($cols, $hasIdxTable && $latestIdxDateStr !== null);
        $liqExpr = ($hasIdxTable && $latestIdxDateStr !== null && $last20Dates !== []) ? 'liq.avg_value_20d' : 'NULL';

        $selects = [
            's.id',
            's.code',
            's.company_name',
            's.is_active',
            isset($cols['sector']) ? 's.sector' : DB::raw('NULL as sector'),
            isset($cols['per']) ? 's.per' : DB::raw('NULL as per'),
            isset($cols['pbv']) ? 's.pbv' : DB::raw('NULL as pbv'),
            isset($cols['roe']) ? 's.roe' : DB::raw('NULL as roe'),
            isset($cols['roa']) ? 's.roa' : DB::raw('NULL as roa'),
            isset($cols['der']) ? 's.der' : DB::raw('NULL as der'),
            isset($cols['npm']) ? 's.npm' : DB::raw('NULL as npm'),
            isset($cols['eps']) ? 's.eps' : DB::raw('NULL as eps'),
            isset($cols['book_value_per_share']) ? 's.book_value_per_share' : DB::raw('NULL as book_value_per_share'),
            isset($cols['dividend_yield']) ? 's.dividend_yield' : DB::raw('NULL as dividend_yield'),
            isset($cols['fundamentals_updated_at']) ? 's.fundamentals_updated_at' : DB::raw('NULL as fundamentals_updated_at'),
            isset($cols['fundamentals_source']) ? 's.fundamentals_source' : DB::raw('NULL as fundamentals_source'),
            isset($cols['financial_report_date']) ? 's.financial_report_date' : DB::raw('NULL as financial_report_date'),
            isset($cols['financial_currency']) ? 's.financial_currency' : DB::raw('NULL as financial_currency'),
            isset($cols['fundamentals_flags']) ? 's.fundamentals_flags' : DB::raw('NULL as fundamentals_flags'),
        ];

        if ($hasIdxTable && $latestIdxDateStr !== null) {
            $selects[] = 'idx.idx_trade_date';
            $selects[] = 'idx.idx_close';
            $selects[] = 'idx.idx_pct_change';
            $selects[] = 'idx.idx_volume';
            $selects[] = 'idx.idx_value';
        } else {
            $selects[] = DB::raw('NULL as idx_trade_date');
            $selects[] = DB::raw('NULL as idx_close');
            $selects[] = DB::raw('NULL as idx_pct_change');
            $selects[] = DB::raw('NULL as idx_volume');
            $selects[] = DB::raw('NULL as idx_value');
        }

        $selects[] = DB::raw("{$sharesExpr} as effective_shares");
        $selects[] = DB::raw("{$mcapExpr} as market_cap");
        $selects[] = DB::raw("{$liqExpr} as avg_value_20d");

        return $q->select($selects);
    }

    /**
     * @param  array<string, int>  $cols
     */
    private function sharesExpression(array $cols, bool $joinedIdx): string
    {
        $hasStockShares = isset($cols['listed_shares']);
        if ($joinedIdx && $hasStockShares) {
            return 'COALESCE(NULLIF(idx.idx_listed_shares, 0), NULLIF(idxs.fallback_idx_shares, 0), NULLIF(s.listed_shares, 0))';
        }
        if ($joinedIdx) {
            return 'COALESCE(NULLIF(idx.idx_listed_shares, 0), NULLIF(idxs.fallback_idx_shares, 0))';
        }
        if ($hasStockShares) {
            return 'NULLIF(s.listed_shares, 0)';
        }

        return 'NULL';
    }

    /**
     * Market cap dalam Rupiah penuh = close IDX terbaru * listed_shares.
     *
     * @param  array<string, int>  $cols
     */
    private function marketCapExpression(array $cols, bool $joinedIdx): string
    {
        if (! $joinedIdx) {
            return 'NULL';
        }
        $shares = $this->sharesExpression($cols, true);

        return "(CASE WHEN idx.idx_close > 0 AND ({$shares}) > 0 THEN (1.0 * idx.idx_close * ({$shares})) ELSE NULL END)";
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeFilters(array $input): array
    {
        $numKeys = [
            'per_min', 'per_max',
            'pbv_min', 'pbv_max',
            'roe_min', 'roe_max',
            'roa_min', 'roa_max',
            'der_min', 'der_max',
            'npm_min', 'npm_max',
            'dy_min', 'dy_max',
            'mcap_min', 'mcap_max', // dalam Miliar Rupiah di form UI
            'liq_min', 'liq_max',   // dalam Miliar Rupiah di form UI
        ];

        $out = [
            'q' => isset($input['q']) && is_string($input['q']) ? trim($input['q']) : '',
            'sector' => isset($input['sector']) && is_string($input['sector']) ? trim($input['sector']) : '',
        ];

        foreach ($numKeys as $k) {
            $raw = $input[$k] ?? null;
            if ($raw === null || $raw === '' || is_array($raw)) {
                $out[$k] = null;

                continue;
            }
            $normalized = str_replace(',', '.', trim((string) $raw));
            $out[$k] = is_numeric($normalized) ? (float) $normalized : null;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyTextAndSectorFilters(Builder $q, array $filters): void
    {
        if ($filters['q'] !== '') {
            $term = '%'.strtoupper($filters['q']).'%';
            $q->where(function (Builder $w) use ($term) {
                $w->whereRaw('UPPER(s.code) LIKE ?', [$term])
                    ->orWhereRaw('UPPER(s.company_name) LIKE ?', [$term]);
            });
        }

        if ($filters['sector'] !== '') {
            if (Schema::hasColumn('stocks', 'sector')) {
                $q->where('s.sector', $filters['sector']);
            } else {
                $q->whereRaw('1 = 0');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, int>  $cols
     * @return array<string, array{label:string, expr:string, min:?float, max:?float}>
     */
    private function activeNumericRules(array $filters, array $cols, bool $hasIdxTable): array
    {
        $mcapExpr = $this->marketCapExpression($cols, $hasIdxTable);
        $liqExpr = $hasIdxTable ? 'liq.avg_value_20d' : 'NULL';

        $defs = [
            'per' => ['label' => 'PER', 'expr' => isset($cols['per']) ? 's.per' : 'NULL', 'min' => $filters['per_min'], 'max' => $filters['per_max']],
            'pbv' => ['label' => 'PBV', 'expr' => isset($cols['pbv']) ? 's.pbv' : 'NULL', 'min' => $filters['pbv_min'], 'max' => $filters['pbv_max']],
            'roe' => ['label' => 'ROE', 'expr' => isset($cols['roe']) ? 's.roe' : 'NULL', 'min' => $filters['roe_min'], 'max' => $filters['roe_max']],
            'roa' => ['label' => 'ROA', 'expr' => isset($cols['roa']) ? 's.roa' : 'NULL', 'min' => $filters['roa_min'], 'max' => $filters['roa_max']],
            'der' => ['label' => 'DER', 'expr' => isset($cols['der']) ? 's.der' : 'NULL', 'min' => $filters['der_min'], 'max' => $filters['der_max']],
            'npm' => ['label' => 'NPM', 'expr' => isset($cols['npm']) ? 's.npm' : 'NULL', 'min' => $filters['npm_min'], 'max' => $filters['npm_max']],
            'dy' => ['label' => 'Div. Yield', 'expr' => isset($cols['dividend_yield']) ? 's.dividend_yield' : 'NULL', 'min' => $filters['dy_min'], 'max' => $filters['dy_max']],
            'mcap' => [
                'label' => 'Market Cap',
                'expr' => $mcapExpr,
                'min' => $filters['mcap_min'] !== null ? $filters['mcap_min'] * 1_000_000_000 : null,
                'max' => $filters['mcap_max'] !== null ? $filters['mcap_max'] * 1_000_000_000 : null,
            ],
            'liq' => [
                'label' => 'Likuiditas 20H',
                'expr' => $liqExpr,
                'min' => $filters['liq_min'] !== null ? $filters['liq_min'] * 1_000_000_000 : null,
                'max' => $filters['liq_max'] !== null ? $filters['liq_max'] * 1_000_000_000 : null,
            ],
        ];

        $active = [];
        foreach ($defs as $key => $d) {
            if ($d['min'] !== null || $d['max'] !== null) {
                $active[$key] = $d;
            }
        }

        return $active;
    }

    /**
     * @param  array<string, int>  $cols
     * @return array<string, string>
     */
    private function sortableExpressions(array $cols, bool $hasIdxTable): array
    {
        return [
            'code' => 's.code',
            'close' => $hasIdxTable ? 'idx.idx_close' : 'NULL',
            'pct_change' => $hasIdxTable ? 'idx.idx_pct_change' : 'NULL',
            'market_cap' => $this->marketCapExpression($cols, $hasIdxTable),
            'avg_value_20d' => $hasIdxTable ? 'liq.avg_value_20d' : 'NULL',
            'per' => isset($cols['per']) ? 's.per' : 'NULL',
            'pbv' => isset($cols['pbv']) ? 's.pbv' : 'NULL',
            'roe' => isset($cols['roe']) ? 's.roe' : 'NULL',
            'roa' => isset($cols['roa']) ? 's.roa' : 'NULL',
            'der' => isset($cols['der']) ? 's.der' : 'NULL',
            'npm' => isset($cols['npm']) ? 's.npm' : 'NULL',
            'dividend_yield' => isset($cols['dividend_yield']) ? 's.dividend_yield' : 'NULL',
        ];
    }
}
