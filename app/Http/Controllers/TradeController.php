<?php

namespace App\Http\Controllers;

use App\Models\SelfRadarSignalLog;
use App\Models\SkippedSignal;
use App\Models\Stock;
use App\Models\SystemSetting;
use App\Models\Trade;
use App\Services\MarketData\LiveMarketDataService;
use App\Services\Trading\ForwardMarkLevelService;
use App\Services\Trading\ForwardMarkTradeSyncService;
use App\Services\Trading\ForwardStopTestService;
use App\Services\Trading\SignalRadarService;
use App\Services\Trading\TradeChartService;
use App\Services\Trading\TradeQualityGraderService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class TradeController extends Controller
{
    /**
     * Fase CN: halaman operasional (posisi terbuka, catat/tutup/hapus manual) -- dipisah dari
     * /trades/laporan supaya tugas harian (buka/tutup posisi) tidak tenggelam di antara stats,
     * episode breakdown, dan tabel riwayat 374+ baris. Preview PnL/WR di sini SELALU GABUNGAN
     * resmi (tidak ada toggle scope) -- detail lengkap + toggle ada di laporan().
     */
    public function index(Request $request)
    {
        $trades = Trade::with('stock')
            ->where('user_id', auth()->id())
            ->orderByDesc('entry_date')
            ->get();

        $closed = $trades->where('status', 'closed');
        $open = $trades->where('status', 'open');

        $officialClosed = $closed->where('strategy_label', 'gabungan');
        $winners = $officialClosed->where('pnl_total', '>', 0);
        $losers = $officialClosed->where('pnl_total', '<=', 0);

        // Fase CO: kartu preview di halaman operasional diganti dari "Trade Closed" (292, angka
        // paling tidak informatif) ke Episode Independen -- lebih jujur menggambarkan performa,
        // sama protokol groupIntoEpisodes() yang dipakai laporan() penuh.
        $episodes = $this->groupIntoEpisodes($officialClosed);
        $episodeWins = collect($episodes)->filter(fn ($ep) => collect($ep)->avg('pnl_total') > 0);

        $preview = [
            'total_pnl' => $officialClosed->sum('pnl_total'),
            'win_rate' => $officialClosed->count() > 0
                ? round($winners->count() / $officialClosed->count() * 100, 1)
                : 0,
            'win' => $winners->count(),
            'loss' => $losers->count(),
            'closed' => $officialClosed->count(),
            'episode_count' => count($episodes),
            'episode_win_rate' => count($episodes) > 0
                ? round($episodeWins->count() / count($episodes) * 100, 1)
                : 0,
        ];

        // Fase DP: ringkasan transaksi RIIL (is_real=true) -- terpisah total dari angka paper/
        // backtest di atas, supaya pertumbuhan modal sungguhan tidak tercampur simulasi.
        $realClosed = $closed->where('is_real', true);
        $realWins = $realClosed->where('pnl_total', '>', 0)->count();
        $realSummary = [
            'pnl' => (float) $realClosed->sum('pnl_total'),
            'closed' => $realClosed->count(),
            'open' => $open->where('is_real', true)->count(),
            'win_rate' => $realClosed->count() > 0 ? round($realWins / $realClosed->count() * 100, 1) : 0,
            'win' => $realWins,
            'loss' => $realClosed->count() - $realWins,
        ];

        $stocks = Stock::where('is_active', true)->orderBy('code')->get();
        $live = $this->livePnlFor($open);

        // Fase DD: Position Sizing Calculator -- modal & risk% disimpan di system_settings
        // (global, bukan per-user -- app ini single-trader, pola sama dgn 'news_provider' yg
        // sudah ada). Dipakai buat hitung "lot disarankan" di modal Catat Trade Baru, supaya user
        // tidak asal comot jumlah lot tanpa dasar risk management yg jelas.
        $sizing = $this->positionSizingSettings();

        // Fase DE: Total Exposure Warning -- deteksi konsentrasi modal (total maupun per-sektor/
        // per-ticker) di posisi terbuka. Data nyata yg langsung memvalidasi kebutuhan fitur ini:
        // user pernah punya 3 dari 4 posisi terbuka semuanya DSSA (sektor Energy) senilai ~75%
        // total exposure -- kalau sektor itu kena sentimen negatif, ketiganya nyungsep bareng.
        $exposure = $this->buildExposureSummary($open, $sizing['capital']);

        // Data sektor per stock (utk kalkulator hipotetis client-side di modal Catat Trade Baru --
        // "kalau posisi ini ditambahkan, exposure sektor X jadi berapa%").
        $stockSectors = $stocks->mapWithKeys(fn ($s) => [$s->id => $s->sector ?? 'Lainnya']);

        $markLevels = $open->where('strategy_label', ForwardMarkTradeSyncService::LABEL)
            ->mapWithKeys(fn (Trade $t) => [$t->id => app(ForwardMarkLevelService::class)->forTrade($t)]);

        $stopTest = app(ForwardStopTestService::class)->view();

        return view('trades.index', compact('trades', 'open', 'stocks', 'live', 'preview', 'realSummary', 'sizing', 'exposure', 'stockSectors', 'markLevels', 'stopTest'));
    }

    // Ambang persentase exposure/konsentrasi -- dipakai server-side (kartu ringkasan) DAN
    // di-mirror persis di JS (kalkulator hipotetis modal Catat Trade) supaya warna/status
    // konsisten di kedua tempat.
    private const EXPOSURE_WARNING_PCT = 70.0;

    private const EXPOSURE_DANGER_PCT = 100.0;

    private const CONCENTRATION_WARNING_PCT = 40.0;

    private const CONCENTRATION_DANGER_PCT = 60.0;

    /**
     * Fase DE: ringkasan exposure -- total modal terpakai vs capital, plus breakdown per-sektor
     * & per-ticker (persentase DARI TOTAL EXPOSURE, bukan dari capital -- supaya "BUMI 75% dari
     * exposure" tetap kebaca benar walau capital belum diisi/exposure jauh di atas capital).
     *
     * @return array{total_value: float, total_pct: float|null, status: string, by_sector: array, by_ticker: array}
     */
    private function buildExposureSummary($open, ?float $capital): array
    {
        $totalValue = (float) $open->sum(fn ($t) => (float) ($t->position_value ?? 0));

        $totalPct = $capital !== null && $capital > 0 ? round($totalValue / $capital * 100, 1) : null;
        $totalStatus = $totalPct === null ? 'unknown' : match (true) {
            $totalPct >= self::EXPOSURE_DANGER_PCT => 'danger',
            $totalPct >= self::EXPOSURE_WARNING_PCT => 'warning',
            default => 'safe',
        };

        $bySector = $open->groupBy(fn ($t) => $t->stock->sector ?? 'Lainnya')
            ->map(function ($rows, $sector) use ($totalValue) {
                $value = (float) $rows->sum(fn ($t) => (float) ($t->position_value ?? 0));
                $pct = $totalValue > 0 ? round($value / $totalValue * 100, 1) : 0;

                return [
                    'label' => $sector,
                    'value' => $value,
                    'pct_of_exposure' => $pct,
                    'tickers' => $rows->pluck('ticker')->unique()->values()->all(),
                    'status' => match (true) {
                        $pct >= self::CONCENTRATION_DANGER_PCT => 'danger',
                        $pct >= self::CONCENTRATION_WARNING_PCT => 'warning',
                        default => 'safe',
                    },
                ];
            })
            ->sortByDesc('value')->values()->all();

        $byTicker = $open->groupBy('ticker')
            ->map(function ($rows, $ticker) use ($totalValue) {
                $value = (float) $rows->sum(fn ($t) => (float) ($t->position_value ?? 0));
                $pct = $totalValue > 0 ? round($value / $totalValue * 100, 1) : 0;

                return [
                    'label' => $ticker,
                    'value' => $value,
                    'pct_of_exposure' => $pct,
                    'positions' => $rows->count(),
                    'status' => match (true) {
                        $pct >= self::CONCENTRATION_DANGER_PCT => 'danger',
                        $pct >= self::CONCENTRATION_WARNING_PCT => 'warning',
                        default => 'safe',
                    },
                ];
            })
            ->sortByDesc('value')->values()->all();

        return [
            'total_value' => $totalValue,
            'total_pct' => $totalPct,
            'total_status' => $totalStatus,
            'by_sector' => $bySector,
            'by_ticker' => $byTicker,
        ];
    }

    /**
     * Fase DD: simpan modal trading + risk% per trade -- dipakai kalkulator lot disarankan.
     * Disimpan di system_settings (bukan tabel baru) -- 2 baris key-value, konsisten dgn
     * 'news_provider'/'stock_chart_mode' yg sudah ada.
     */
    public function updatePositionSizing(Request $request)
    {
        $data = $request->validate([
            'capital' => ['required', 'numeric', 'min:0'],
            'risk_pct' => ['required', 'numeric', 'min:0.1', 'max:100'],
        ]);

        SystemSetting::updateOrCreate(['key' => 'position_sizing_capital'], ['value' => ['value' => $data['capital']]]);
        SystemSetting::updateOrCreate(['key' => 'position_sizing_risk_pct'], ['value' => ['value' => $data['risk_pct']]]);

        return back()->with('status', 'Modal trading & risk per trade disimpan.');
    }

    /**
     * @return array{capital: float|null, risk_pct: float}
     */
    private function positionSizingSettings(): array
    {
        $capitalSetting = SystemSetting::where('key', 'position_sizing_capital')->first();
        $riskSetting = SystemSetting::where('key', 'position_sizing_risk_pct')->first();

        return [
            'capital' => $capitalSetting ? (float) ($capitalSetting->value['value'] ?? null) : null,
            'risk_pct' => $riskSetting ? (float) ($riskSetting->value['value'] ?? 1.0) : 1.0,
        ];
    }

    /**
     * Fase DA: halaman "Live Monitor" -- semua posisi terbuka dgn harga live, floating PnL,
     * jarak ke trailing stop (bar hijau/kuning/merah), dan sisa hari ke target waktu (10 hari
     * bursa). Dipisah dari index() (yg juga nampilin open positions tapi statis, refresh cuma
     * pas reload halaman) -- ini didesain buat dibuka pas jam bursa, auto-refresh tiap 30 detik
     * via polling ke liveData(), dibuka di HP sambil pantau tanpa perlu buka Telegram terus.
     */
    public function live(Request $request)
    {
        $positions = $this->buildLiveSnapshot();

        return view('trades.live', compact('positions'));
    }

    /**
     * Endpoint JSON dipoll Alpine.js tiap 30 detik dari halaman live(). Dipisah dari live() (yg
     * render HTML) supaya polling ringan -- tidak perlu re-render seluruh layout/navbar tiap 30
     * detik, cuma data mentah yg di-diff di client.
     */
    public function liveData(Request $request)
    {
        return response()->json(['positions' => $this->buildLiveSnapshot()]);
    }

    /**
     * Fase DB: "Signal Radar" -- halaman heads-up SEBELUM sinyal resmi dikirim (closing 15:18
     * WIB). BUKAN instruksi beli -- estimasi pakai harga BERJALAN, bisa berubah sampai closing.
     * User eksplisit minta ini stlh diskusi opsi (lihat plan.md Fase DB): "halaman rekomendasi
     * sebelum sinyal dikirim".
     */
    public function radar(Request $request, SignalRadarService $radarService)
    {
        $radar = $radarService->build();

        return view('trades.radar', compact('radar'));
    }

    public function radarData(Request $request, SignalRadarService $radarService)
    {
        return response()->json($radarService->build());
    }

    public function radarSync(Request $request)
    {
        try {
            Artisan::call('trade:sync-bsjp-live');

            return back()->with('status', '⚡ Data pergerakan live pasar sore hari ini berhasil disinkronkan ke Radar BSJP!');
        } catch (Throwable $e) {
            return back()->with('error', 'Gagal menyinkronkan data live: '.$e->getMessage());
        }
    }

    /**
     * Halaman Radar Log -- riwayat semua sinyal SELF_RADAR_V1 + form catat fill/skip/exit.
     * Data dari tabel self_radar_signal_logs, diurutkan terbaru dulu.
     */
    public function radarLog(Request $request)
    {
        $baseCapital = (float) $request->input('capital', 10000000.00); // Rp 10 Juta default

        $logs = SelfRadarSignalLog::orderByDesc('signal_date')
            ->orderBy('rank')
            ->get();

        // Ringkasan statistik
        $filled = $logs->whereNotNull('fill_price');
        $closed = $filled->whereNotNull('exit_price');
        $wins = $closed->where('result', 'WIN');
        $losses = $closed->where('result', 'LOSS');
        $draws = $closed->where('result', 'DRAW');

        $totalRealizedPnl = (float) $closed->sum(fn ($l) => $baseCapital * (($l->pnl_pct ?? 0) / 100));
        $currentCapital = $baseCapital + $totalRealizedPnl;
        $totalCapitalGrowthPct = $baseCapital > 0 ? round(($totalRealizedPnl / $baseCapital) * 100, 2) : 0.0;

        $minDate = $logs->min('signal_date');
        $maxDate = $logs->max('signal_date');

        $stats = [
            'base_capital' => $baseCapital,
            'current_capital' => $currentCapital,
            'total_realized_pnl' => $totalRealizedPnl,
            'total_capital_growth_pct' => $totalCapitalGrowthPct,
            'date_range_label' => $minDate && $maxDate ? $minDate->format('d M Y').' — '.$maxDate->format('d M Y') : '—',
            'total' => $logs->count(),
            'filled' => $filled->count(),
            'open' => $filled->whereNull('exit_price')->count(),
            'closed' => $closed->count(),
            'skipped' => $logs->where('result', 'SKIP')->count(),
            'win' => $wins->count(),
            'loss' => $losses->count(),
            'draw' => $draws->count(),
            'win_rate' => $closed->count() > 0
                ? round($wins->count() / $closed->count() * 100, 1)
                : null,
            'avg_pnl' => $closed->count() > 0
                ? round($closed->avg('pnl_pct'), 2)
                : null,
        ];

        $topPerformers = $closed->groupBy('ticker')->map(function ($items, $ticker) use ($baseCapital) {
            $trades = $items->count();
            $wins = $items->where('result', 'WIN')->count();
            $totPnlPct = (float) $items->sum('pnl_pct');
            $totPnlRp = (float) $items->sum(fn ($i) => $baseCapital * (($i->pnl_pct ?? 0) / 100));

            return [
                'ticker' => $ticker,
                'trades' => $trades,
                'wins' => $wins,
                'win_rate' => $trades > 0 ? round(($wins / $trades) * 100, 1) : 0.0,
                'tot_pnl_pct' => round($totPnlPct, 2),
                'tot_pnl_rp' => $totPnlRp,
            ];
        })->sortByDesc('tot_pnl_rp')->take(5)->values();

        return view('trades.radar_log', compact('logs', 'stats', 'baseCapital', 'topPerformers'));
    }

    /** Catat fill (entry aktual) untuk sinyal tertentu. */
    public function radarLogFill(Request $request, SelfRadarSignalLog $log)
    {
        $data = $request->validate([
            'fill_price' => ['required', 'numeric', 'min:1'],
            'filled_at' => ['nullable', 'date'],
        ]);

        $log->update([
            'fill_price' => $data['fill_price'],
            'filled_at' => $data['filled_at'] ?? now(),
            'result' => null, // reset result kalau pernah di-skip lalu berubah pikiran
        ]);

        return back()->with('status', "✅ Fill {$log->ticker} @ Rp".number_format($data['fill_price'], 0, ',', '.').' dicatat.');
    }

    /** Tandai skip -- tidak jadi beli sinyal ini. */
    public function radarLogSkip(Request $request, SelfRadarSignalLog $log)
    {
        $log->update([
            'result' => 'SKIP',
            'fill_price' => null,
            'filled_at' => null,
        ]);

        return back()->with('status', "⏭️ {$log->ticker} ({$log->signal_date->format('d M')}) ditandai SKIP.");
    }

    /** Catat exit (close posisi) -- hitung PnL otomatis dari fill_price. */
    public function radarLogExit(Request $request, SelfRadarSignalLog $log)
    {
        $data = $request->validate([
            'exit_price' => ['required', 'numeric', 'min:1'],
            'exited_at' => ['nullable', 'date'],
            'exit_reason' => ['nullable', 'string', 'max:100'],
        ]);

        $pnlPct = null;
        $result = null;
        if ($log->fill_price && $log->fill_price > 0) {
            $pnlPct = round(($data['exit_price'] - $log->fill_price) / $log->fill_price * 100, 2);
            $result = $pnlPct > 0 ? 'WIN' : ($pnlPct < 0 ? 'LOSS' : 'DRAW');
        }

        $log->update([
            'exit_price' => $data['exit_price'],
            'exited_at' => $data['exited_at'] ?? now(),
            'pnl_pct' => $pnlPct,
            'result' => $result,
        ]);

        $label = $result === 'WIN' ? '🟢 WIN' : ($result === 'LOSS' ? '🔴 LOSS' : '⚪ DRAW');
        $pnlStr = $pnlPct !== null ? " ({$pnlPct}%)" : '';

        return back()->with('status', "{$label} {$log->ticker} exit @ Rp".number_format($data['exit_price'], 0, ',', '.').$pnlStr.' dicatat.');
    }

    // Ambang jarak-ke-SL buat pewarnaan status ("danger" kalau sisa <1%, matching threshold yg
    // sudah dipakai user secara implisit -- posisi paling mepet BUMI 21 Agu ~1,01% dianggap
    // "waspada" di percakapan sebelumnya). "warning" <3% kasih ruang napas sebelum ke "danger".
    private const SL_DISTANCE_DANGER_PCT = 1.0;

    private const SL_DISTANCE_WARNING_PCT = 3.0;

    private const TRAILING_PULLBACK_PCT = 0.02; // 2% -- HARUS sama persis dgn PULLBACK_THRESHOLD

    // di check_trailing_stop.py (Fase AU) -- ini cuma DISPLAY status yg sama, bukan logic ganti.

    private const MOMENTUM_RSI30_HOT = 70.0;

    private const MOMENTUM_RSI30_EXTREME = 80.0;

    private const TIME_TARGET_DAYS = 10; // hari bursa -- sama dgn TARGET_HOLD_DAYS python.

    /**
     * Bangun snapshot semua posisi open: harga live (reuse livePnlFor -- cached 60s), status
     * jarak ke trailing stop (peak dari open_positions.json, fallback entry_price kalau belum
     * ada milestone tercatat), dan sisa hari bursa ke target waktu 10 hari. Diurutkan PALING
     * URGENT dulu (jarak ke SL paling kecil) -- itu yg paling perlu diperhatikan user duluan.
     */
    private function buildLiveSnapshot(): array
    {
        $open = Trade::with('stock')
            ->where('user_id', auth()->id())
            ->where('status', 'open')
            ->orderByDesc('entry_date')
            ->get();

        if ($open->isEmpty()) {
            return [];
        }

        $live = $this->livePnlFor($open);
        $peaks = $this->readTrackerPeaks();
        $rsi30m = $this->momentumRsi30mFor($open);

        $rows = $open->map(function (Trade $trade) use ($live, $peaks, $rsi30m) {
            $quote = $live[$trade->id] ?? null;
            $entry = (float) $trade->entry_price;
            $current = $quote['last'] ?? null;

            $trackerKey = strtoupper($trade->ticker).'|'.strtoupper($trade->strategy_label ?? '').'|'.$trade->entry_date->format('Y-m-d');
            $milestonePeak = $peaks[$trackerKey] ?? null;

            // Peak buat hitung trailing SL: nilai TERTINGGI di antara milestone tercatat, harga
            // live sekarang, dan entry_price. Milestone di tracker cuma ke-update tiap kelipatan
            // 5% (Fase AU) -- kalau harga live sekarang lebih tinggi dari milestone terakhir
            // (belum sempat ke-flag "puncak baru"), tetap dianggap peak biar SL tidak understate.
            $peakForSl = max($milestonePeak ?? $entry, $current ?? $entry, $entry);
            $trailingSl = round($peakForSl * (1 - self::TRAILING_PULLBACK_PCT), 2);

            // tanda manual uji maju: level jual & puncak dari aturan terkunci, bukan trailing 2%
            $mark = $trade->strategy_label === ForwardMarkTradeSyncService::LABEL
                ? app(ForwardMarkLevelService::class)->forTrade($trade) : null;
            if ($mark !== null) {
                $peakForSl = $mark['peak'];
                $trailingSl = $mark['stop'];
            }

            $distanceToSlPct = ($current !== null && $trailingSl > 0)
                ? round(($current - $trailingSl) / $trailingSl * 100, 2)
                : null;

            $status = 'unknown';
            if ($distanceToSlPct !== null) {
                $status = match (true) {
                    $distanceToSlPct <= self::SL_DISTANCE_DANGER_PCT => 'danger',
                    $distanceToSlPct <= self::SL_DISTANCE_WARNING_PCT => 'warning',
                    default => 'safe',
                };
            }

            if (($mark['exit'] ?? null) !== null) {
                $status = 'danger';
            }

            $tradingDaysHeld = $this->countTradingDays($trade->entry_date, now());
            $daysRemaining = self::TIME_TARGET_DAYS - $tradingDaysHeld;

            return [
                'id' => $trade->id,
                'ticker' => $trade->ticker,
                'stock_name' => $trade->stock->name ?? $trade->ticker,
                'strategy_label' => $trade->strategy_label,
                'entry_date' => $trade->entry_date->format('Y-m-d'),
                'entry_price' => $entry,
                'lot_size' => $trade->lot_size,
                'current_price' => $current,
                'is_live' => $quote['is_live'] ?? false,
                'pnl' => $quote['pnl'] ?? null,
                'pnl_percent' => $quote['pnl_percent'] ?? null,
                'rsi30m' => $rsi30m[strtoupper($trade->ticker)]['rsi'] ?? null,
                'stoch_rsi30m_k' => $rsi30m[strtoupper($trade->ticker)]['stoch_k'] ?? null,
                'stoch_rsi30m_d' => $rsi30m[strtoupper($trade->ticker)]['stoch_d'] ?? null,
                'rsi30m_hot' => ($rsi30m[strtoupper($trade->ticker)] ?? null) !== null
                    ? ($rsi30m[strtoupper($trade->ticker)]['rsi'] ?? null) >= self::MOMENTUM_RSI30_HOT
                    : false,
                'rsi30m_extreme' => ($rsi30m[strtoupper($trade->ticker)] ?? null) !== null
                    ? ($rsi30m[strtoupper($trade->ticker)]['rsi'] ?? null) >= self::MOMENTUM_RSI30_EXTREME
                    : false,
                'peak_since_entry' => $peakForSl,
                'trailing_sl' => $trailingSl,
                'stop_label' => match (true) {
                    $mark === null => 'Jarak ke Trailing Stop',
                    $mark['exit'] !== null => 'Titik jual tercapai '.substr($mark['exit']['time'], 11, 5).', level',
                    default => 'Jarak ke Level Jual',
                },
                'has_time_target' => $mark === null,
                'distance_to_sl_pct' => $distanceToSlPct,
                'status' => $status,
                'trading_days_held' => $tradingDaysHeld,
                'days_remaining_to_target' => $daysRemaining,
                'time_target_overdue' => $daysRemaining <= 0,
            ];
        });

        return $rows->sortBy(fn ($r) => $r['distance_to_sl_pct'] ?? 999)->values()->all();
    }

    /** @return array<string, array{rsi: float|null, stoch_k: float|null, stoch_d: float|null}|null> */
    private function momentumRsi30mFor($trades): array
    {
        return $trades
            ->filter(fn (Trade $trade) => str_contains(strtolower((string) $trade->strategy_label), 'momentum'))
            ->pluck('ticker')
            ->filter()
            ->mapWithKeys(fn ($ticker) => [strtoupper($ticker) => $this->fetchRsi30m(strtoupper($ticker))])
            ->all();
    }

    /** @return array{rsi: float|null, stoch_k: float|null, stoch_d: float|null}|null */
    private function fetchRsi30m(string $ticker): ?array
    {
        return Cache::store('file')->remember("trades:live-rsi30m:{$ticker}:v1", now()->addMinutes(5), function () use ($ticker) {
            try {
                $resp = Http::withHeaders(['User-Agent' => 'Mozilla/5.0'])
                    ->timeout(10)
                    ->get("https://query2.finance.yahoo.com/v8/finance/chart/{$ticker}.JK", [
                        'range' => '5d',
                        'interval' => '30m',
                    ]);

                if (! $resp->ok()) {
                    return null;
                }

                $closes = array_values(array_filter(
                    $resp->json('chart.result.0.indicators.quote.0.close') ?? [],
                    fn ($close) => $close !== null
                ));

                $rsiSeries = $this->rsiWilderSeries($closes, 14);

                return [
                    'rsi' => $this->lastNumber($rsiSeries),
                    'stoch_k' => $this->lastNumber($this->sma($this->stochRsi($rsiSeries, 14), 3)),
                    'stoch_d' => $this->lastNumber($this->sma($this->sma($this->stochRsi($rsiSeries, 14), 3), 3)),
                ];
            } catch (Throwable) {
                return null;
            }
        });
    }

    private function rsiWilder(array $closes, int $period): ?float
    {
        if (count($closes) < $period + 2) {
            return null;
        }

        $avgGain = null;
        $avgLoss = null;
        $alpha = 1 / $period;

        for ($i = 1; $i < count($closes); $i++) {
            $delta = (float) $closes[$i] - (float) $closes[$i - 1];
            $gain = max($delta, 0.0);
            $loss = max(-$delta, 0.0);

            if ($avgGain === null) {
                $avgGain = $gain;
                $avgLoss = $loss;

                continue;
            }

            $avgGain = (1 - $alpha) * $avgGain + $alpha * $gain;
            $avgLoss = (1 - $alpha) * $avgLoss + $alpha * $loss;
        }

        if ($avgLoss === null) {
            return null;
        }
        if ($avgLoss == 0.0) {
            return 100.0;
        }

        return round(100 - (100 / (1 + ($avgGain / $avgLoss))), 2);
    }

    /** @return list<float|null> */
    private function rsiWilderSeries(array $closes, int $period): array
    {
        $avgGain = null;
        $avgLoss = null;
        $alpha = 1 / $period;
        $values = [null];

        for ($i = 1; $i < count($closes); $i++) {
            $delta = (float) $closes[$i] - (float) $closes[$i - 1];
            $gain = max($delta, 0.0);
            $loss = max(-$delta, 0.0);

            if ($avgGain === null) {
                $avgGain = $gain;
                $avgLoss = $loss;
            } else {
                $avgGain = (1 - $alpha) * $avgGain + $alpha * $gain;
                $avgLoss = (1 - $alpha) * $avgLoss + $alpha * $loss;
            }

            $values[] = $avgLoss == 0.0 ? 100.0 : 100 - (100 / (1 + ($avgGain / $avgLoss)));
        }

        return $values;
    }

    /** @return list<float|null> */
    private function stochRsi(array $rsiValues, int $period): array
    {
        return array_map(function ($index) use ($rsiValues, $period) {
            $rsi = $rsiValues[$index];
            if ($rsi === null || $index + 1 < $period) {
                return null;
            }

            $window = array_values(array_filter(array_slice($rsiValues, $index + 1 - $period, $period), fn ($value) => $value !== null));
            if (count($window) < $period) {
                return null;
            }

            $min = min($window);
            $max = max($window);

            return $max == $min ? 0.0 : (($rsi - $min) / ($max - $min)) * 100;
        }, array_keys($rsiValues));
    }

    /** @return list<float|null> */
    private function sma(array $values, int $period): array
    {
        return array_map(function ($index) use ($values, $period) {
            if ($index + 1 < $period) {
                return null;
            }

            $window = array_values(array_filter(array_slice($values, $index + 1 - $period, $period), fn ($value) => $value !== null));

            return count($window) === $period ? array_sum($window) / $period : null;
        }, array_keys($values));
    }

    private function lastNumber(array $values): ?float
    {
        foreach (array_reverse($values) as $last) {
            if ($last !== null) {
                return round((float) $last, 2);
            }
        }

        return null;
    }

    /**
     * Baca open_positions.json (tracker Python, sumber kebenaran yg SAMA dipakai
     * check_trailing_stop.py) -- ambil milestone_peak per (ticker, strategy, entry_date).
     * File ini bisa berubah isinya tiap 15 menit (cron), makanya dibaca fresh tiap request
     * (tidak di-cache lama) -- data kecil (<20 baris biasanya), murah dibaca ulang.
     */
    private function readTrackerPeaks(): array
    {
        $path = base_path('quant/drawdown_bounce_tracker/open_positions.json');
        if (! is_file($path)) {
            return [];
        }

        try {
            $data = json_decode(file_get_contents($path), true);
        } catch (Throwable $e) {
            return [];
        }

        if (! is_array($data)) {
            return [];
        }

        $peaks = [];
        foreach ($data as $pos) {
            $ticker = strtoupper($pos['ticker'] ?? '');
            $strategy = strtoupper($pos['strategy'] ?? '');
            $entryDate = $pos['entry_date'] ?? '';
            if (! $ticker || ! $entryDate) {
                continue;
            }

            $key = "{$ticker}|{$strategy}|{$entryDate}";
            $peaks[$key] = (float) ($pos['milestone_peak'] ?? $pos['entry_price'] ?? 0);
        }

        return $peaks;
    }

    /**
     * Hitung hari bursa (Senin-Jumat) sejak entry_date sampai $until, INKLUSIF hari entry itu
     * sendiri (day 1 = hari entry) -- matching cara Python `df.index.normalize().nunique()`
     * ngitung "berapa hari data harga ada sejak entry". Approksimasi: cuma exclude weekend,
     * TIDAK exclude libur nasional IDX (python versi asli exclude otomatis krn tidak ada data
     * harga di hari libur bursa) -- utk display dashboard ini cukup akurat +-1 hari di sekitar
     * libur nasional, bukan sumber kebenaran (itu tetap check_trailing_stop.py cron).
     */
    private function countTradingDays(Carbon $entryDate, Carbon $until): int
    {
        $count = 0;
        $cursor = $entryDate->copy()->startOfDay();
        $end = $until->copy()->startOfDay();

        while ($cursor->lte($end)) {
            if (! $cursor->isWeekend()) {
                $count++;
            }
            $cursor->addDay();
        }

        return $count;
    }

    /**
     * Fase CN: halaman laporan lengkap -- stats resmi, toggle GABUNGAN/Semua Strategi (Fase CL),
     * episode independensi per bulan, arsip strategi lain, dan tabel riwayat penuh dengan filter
     * + pagination (Fase CM). Dipisah dari index() supaya operasional harian tetap ringkas.
     */
    public function laporan(Request $request)
    {
        $trades = Trade::with('stock')
            ->where('user_id', auth()->id())
            ->orderByDesc('entry_date')
            ->get();

        $closed = $trades->where('status', 'closed');
        $open = $trades->where('status', 'open');

        // Fase CL: toggle "GABUNGAN (resmi)" vs "Semua Strategi (gabung, ada overlap)" -- user
        // eksplisit minta bisa lihat 2 versi. "all" TIDAK menghapus caveat Fase CA di bawah: kalau
        // scope=all, legacy_ab_ac ikut dijumlah padahal TERBUKTI 100% overlap trigger dengan
        // gabungan (Fase CF) -- jadi profit yang SAMA bisa kehitung dua kali.
        $scope = $request->query('scope') === 'all' ? 'all' : 'gabungan';

        // Fase CA: kartu ringkasan RESMI (default) cuma dihitung dari strategy_label='gabungan'
        // -- 3 aturan drawdown-bounce lama (legacy_stock_only/legacy_ab_ac/GABUNGAN) TERBUKTI
        // tumpang tindih periode untuk saham yang sama (dicek langsung dari notes backfill: "ada
        // tumpang tindih periode dengan catatan lama... user pilih tetap masukkan data baru ini
        // berdampingan"). Menjumlahkan ketiganya dulu (versi sebelum Fase CA) berisiko menghitung
        // untung yang SAMA berkali-kali dengan aturan berbeda. GABUNGAN (Fase BK, aturan yang live
        // SEKARANG) dijadikan acuan resmi default; sisanya tetap tersimpan utuh (TIDAK dihapus)
        // sebagai arsip riset, ditampilkan terpisah lewat $strategyBreakdown di bawah -- KECUALI
        // user pilih scope=all secara eksplisit.
        $officialClosed = $scope === 'all' ? $closed : $closed->where('strategy_label', 'gabungan');
        $officialOpen = $scope === 'all' ? $open : $open->where('strategy_label', 'gabungan');

        // Menang/kalah dari PnL AKTUAL, bukan dari kategori `result` -- exit berbasis waktu
        // (manual_close, mis. aturan drawdown-bounce Fase AB/AC) valid juga dan sebelumnya
        // hilang sama sekali dari Win Rate karena bukan hit_target_1/2 maupun stop_loss.
        $winners = $officialClosed->where('pnl_total', '>', 0);
        $losers = $officialClosed->where('pnl_total', '<=', 0);

        $stats = [
            'total' => $officialOpen->count() + $officialClosed->count(),
            'open' => $officialOpen->count(),
            'closed' => $officialClosed->count(),
            'win' => $winners->count(),
            'loss' => $losers->count(),
            'win_rate' => $officialClosed->count() > 0
                ? round($winners->count() / $officialClosed->count() * 100, 1)
                : 0,
            'total_pnl' => $officialClosed->sum('pnl_total'),
            'avg_rr' => $officialClosed->count() > 0 ? round($officialClosed->avg('actual_rr'), 2) : 0,
            'avg_holding' => $officialClosed->count() > 0 ? round($officialClosed->avg('holding_days'), 1) : 0,
            'best_trade' => $officialClosed->sortByDesc('pnl_total')->first(),
            'worst_trade' => $officialClosed->sortBy('pnl_total')->first(),
            'expectancy' => 0,
        ];

        $avgWin = $winners->avg('pnl_percent') ?? 0;
        $avgLoss = abs($losers->avg('pnl_percent') ?? 0);
        $winRate = $stats['win_rate'] / 100;
        $stats['expectancy'] = round(($winRate * $avgWin) - ((1 - $winRate) * $avgLoss), 2);

        // Episode independence (sama protokol dipakai riset saham baru & averaging-down sesi ini,
        // lihat screen_candidates.py/research_average_down.py) -- trigger yang BERDEKATAN (jeda
        // <=15 hari kalender, per ticker) digabung jadi SATU episode. "111 trade, WR 79.3%" itu
        // MENGGELEMBUNG kalau dibaca sebagai 111 kesempatan independen -- satu koreksi panjang
        // BUMI 2 minggu bisa saja tercatat sebagai 3-4 trade terpisah karena syarat entry kena
        // ulang tiap kali harga jatuh lagi, padahal itu SATU kejadian pasar, bukan tiga.
        $episodes = $this->groupIntoEpisodes($officialClosed);
        $episodeWins = collect($episodes)->filter(fn ($ep) => collect($ep)->avg('pnl_total') > 0);
        $stats['episode_count'] = count($episodes);
        $stats['episode_win_rate'] = count($episodes) > 0
            ? round($episodeWins->count() / count($episodes) * 100, 1)
            : 0;

        // Breakdown per bulan -- dikelompokkan berdasar bulan ENTRY trade PERTAMA di tiap episode
        // (kapan episode itu MULAI), bukan bulan tiap trade mentah -- supaya episode yang
        // membentang lewat batas bulan (mis. trigger 28 Jun, trade lanjutan 3 Jul) tidak
        // terhitung dobel di 2 bulan berbeda.
        $episodesByMonth = collect($episodes)
            ->groupBy(fn ($ep) => collect($ep)->min('entry_date')->format('Y-m'));
        $monthlyBreakdown = $episodesByMonth->map(function ($eps, $month) {
            $epReturns = $eps->map(fn ($ep) => collect($ep)->avg('pnl_total'));
            $wins = $epReturns->filter(fn ($r) => $r > 0)->count();

            return [
                'month' => $month,
                'month_label' => Carbon::createFromFormat('Y-m', $month)->format('M Y'),
                'episode_count' => $eps->count(),
                'trade_count' => $eps->sum(fn ($ep) => count($ep)),
                'win_rate' => $eps->count() > 0 ? round($wins / $eps->count() * 100, 1) : 0,
                'total_pnl' => $eps->sum(fn ($ep) => collect($ep)->sum('pnl_total')),
            ];
        })->sortKeys()->values()->all();

        // Riwayat strategi LAIN (bukan GABUNGAN) -- ditampilkan terpisah, TIDAK ikut kartu resmi
        // di atas, supaya kelihatan tapi tidak tercampur/menggelembungkan angka utama.
        $strategyLabels = [
            'legacy_stock_only' => 'Legacy: Stock-Only (Fase AX-AY-BB)',
            'legacy_ab_ac' => 'Legacy: IHSG+Saham Crash (Fase AB/AC)',
            'ai_tp30' => 'AI Prediksi (TP30%/SL3%/40h)',
            'momentum' => 'Momentum (RSI>60) — EXPLORATORY',
            'bottom_rebound' => 'Bottom-Rebound (BUMI+DEWA)',
            'bottom_to_top' => 'Bottom-to-Top Swing (TINS/PACK)',
            'bsjp' => 'BSJP Momentum (Scalping 1 Malam)',
            'manual_discretionary' => 'Manual/Diskresi',
        ];
        $strategyBreakdown = [];
        foreach ($strategyLabels as $key => $label) {
            $group = $closed->where('strategy_label', $key);
            $groupOpen = $open->where('strategy_label', $key);
            if ($group->isEmpty() && $groupOpen->isEmpty()) {
                continue;
            }
            $groupWin = $group->where('pnl_total', '>', 0)->count();

            // Episode independence bukan cuma milik GABUNGAN -- strategi lain (terutama
            // legacy_stock_only/legacy_ab_ac, yang aturannya juga "beli pas jatuh tajam") sama
            // rentannya terhadap satu koreksi panjang tercatat sebagai banyak trade terpisah.
            $groupEpisodes = $this->groupIntoEpisodes($group);
            $groupEpisodeWins = collect($groupEpisodes)->filter(fn ($ep) => collect($ep)->avg('pnl_total') > 0);

            $strategyBreakdown[] = [
                'key' => $key,
                'label' => $label,
                'open' => $groupOpen->count(),
                'closed' => $group->count(),
                'win_rate' => $group->count() > 0 ? round($groupWin / $group->count() * 100, 1) : null,
                'total_pnl' => $group->sum('pnl_total'),
                'episode_count' => count($groupEpisodes),
                'episode_win_rate' => count($groupEpisodes) > 0
                    ? round($groupEpisodeWins->count() / count($groupEpisodes) * 100, 1)
                    : null,
            ];
        }

        // Fase CM: tabel "Riwayat Trading" render SEMUA closed trade tanpa pagination (374+ baris
        // dan terus tumbuh) -- terlalu berat untuk dipindai user. Dipisah dari $closed/$scope di
        // atas (yang tetap dipakai utuh untuk stats/episode -- itu WAJIB lihat semua data, tidak
        // boleh ikut kepotong pagination) -- filter+pagination cuma untuk tampilan tabel riwayat.
        $historyStrategy = $request->query('filter_strategy');
        $historyTicker = $request->query('filter_ticker');

        $history = $closed;
        if ($historyStrategy) {
            $history = $history->where('strategy_label', $historyStrategy);
        }
        if ($historyTicker) {
            $history = $history->where('ticker', $historyTicker);
        }
        $history = $history->values();

        $perPage = 30;
        $page = max(1, (int) $request->query('page', 1));
        $closedPage = new LengthAwarePaginator(
            $history->forPage($page, $perPage)->values(),
            $history->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $historyStrategyOptions = $closed->pluck('strategy_label')->filter()->unique()->sort()->values();
        $historyTickerOptions = $closed->pluck('ticker')->unique()->sort()->values();

        // Fase CX: laporan portofolio ala StockBit -- sekarang IKUT toggle $scope (GABUNGAN vs
        // Semua Strategi) sesuai keputusan user, konsisten dgn kartu ringkasan resmi di atas.
        // Sebelumnya (Fase CU) SELALU GABUNGAN, tapi user minta bisa switch supaya bisa lihat
        // performa gabungan semua strategi juga di section ini.
        $portfolioReport = $this->buildPortfolioReport($officialClosed, $officialOpen, $scope);
        $qualityGrader = app(TradeQualityGraderService::class);
        $patternAnalytics = $qualityGrader->buildPatternAnalytics($officialClosed);
        $mfeAnalytics = $qualityGrader->buildMfeExcursionAnalytics($officialClosed);

        // Fase R2-B: ringkasan P&L jujur (15m kronologis, setelah biaya) berdampingan dengan angka lama
        // tanpa menimpa kolom lama. Trade is_real=1 dan SIMULASI% tidak masuk restatement forward.
        $honestCardSummary = $this->buildHonestCardSummary($officialClosed);
        $honestStrategyComparison = $this->buildHonestStrategyComparison($closed);
        $skippedSignalsSummary = $this->buildSkippedSignalsSummary();

        return view('trades.laporan', compact(
            'stats', 'closed', 'strategyBreakdown', 'monthlyBreakdown', 'scope',
            'closedPage', 'historyStrategy', 'historyTicker', 'historyStrategyOptions', 'historyTickerOptions',
            'portfolioReport', 'patternAnalytics', 'mfeAnalytics',
            'honestCardSummary', 'honestStrategyComparison', 'skippedSignalsSummary'
        ));
    }

    private function buildHonestCardSummary($officialClosed): array
    {
        $forwardPaper = $officialClosed->filter(fn (Trade $t) => ! $t->is_real && ! str_starts_with((string) ($t->notes ?? ''), 'SIMULASI'));
        $restated = $forwardPaper->filter(fn (Trade $t) => $t->honest_method === 'exit_engine_v1_15m' && $t->honest_pnl_percent_net !== null);
        $no15mCount = $forwardPaper->filter(fn (Trade $t) => in_array($t->honest_method, ['no_15m_data', 'price_scale_mismatch'], true))->count();

        if ($restated->isEmpty()) {
            return [
                'has_honest' => false,
                'n_restated' => 0,
                'n_no15m' => $no15mCount,
            ];
        }

        $n = $restated->count();
        $honestWins = $restated->filter(fn (Trade $t) => (float) $t->honest_pnl_percent_net > 0);
        $honestLosses = $restated->filter(fn (Trade $t) => (float) $t->honest_pnl_percent_net <= 0);
        $honestGainPct = (float) $honestWins->sum(fn (Trade $t) => (float) $t->honest_pnl_percent_net);
        $honestLossPct = (float) $honestLosses->sum(fn (Trade $t) => abs((float) $t->honest_pnl_percent_net));

        $honestTotalPnlNet = (float) $restated->sum(function (Trade $t) {
            $posVal = (float) ($t->position_value ?: ((float) $t->entry_price * (float) ($t->lot_size ?: 100)));

            return $posVal * ((float) $t->honest_pnl_percent_net / 100.0);
        });

        $oldWins = $restated->filter(fn (Trade $t) => (float) ($t->pnl_percent ?? 0) > 0);
        $oldGainPct = (float) $oldWins->sum(fn (Trade $t) => (float) ($t->pnl_percent ?? 0));
        $oldLossPct = (float) $restated
            ->filter(fn (Trade $t) => (float) ($t->pnl_percent ?? 0) <= 0)
            ->sum(fn (Trade $t) => abs((float) ($t->pnl_percent ?? 0)));

        $honestEpisodes = $this->groupIntoEpisodes($restated);
        $honestEpisodeWins = collect($honestEpisodes)->filter(
            fn ($ep) => collect($ep)->avg('honest_pnl_percent_net') > 0
        );

        $feePct = (float) ($restated->first()->honest_fee_pct ?? 0.8);

        return [
            'has_honest' => true,
            'n_restated' => $n,
            'n_no15m' => $no15mCount,
            'fee_pct' => $feePct,
            'win' => $honestWins->count(),
            'loss' => $honestLosses->count(),
            'win_rate' => round($honestWins->count() / $n * 100, 1),
            'avg_gross_pct' => round((float) $restated->avg('honest_pnl_percent'), 2),
            'avg_net_pct' => round((float) $restated->avg('honest_pnl_percent_net'), 2),
            'profit_factor_net' => $honestLossPct > 0 ? round($honestGainPct / $honestLossPct, 2) : null,
            'total_pnl_net' => round($honestTotalPnlNet, 0),
            'episode_count' => count($honestEpisodes),
            'episode_win_rate' => count($honestEpisodes) > 0
                ? round($honestEpisodeWins->count() / count($honestEpisodes) * 100, 1)
                : 0,
            'old_win_rate' => round($oldWins->count() / $n * 100, 1),
            'old_avg_pct' => round((float) $restated->avg('pnl_percent'), 2),
            'old_profit_factor' => $oldLossPct > 0 ? round($oldGainPct / $oldLossPct, 2) : null,
            'old_total_pnl' => round((float) $restated->sum('pnl_total'), 0),
        ];
    }

    private function buildHonestStrategyComparison($closed): array
    {
        $forwardLabels = [
            'gabungan' => 'GABUNGAN (resmi)',
            'momentum' => 'MOMENTUM (RSI>60)',
            'bottom_rebound' => 'BOTTOM-REBOUND',
            'bottom_to_top' => 'BOTTOM-TO-TOP',
            'bsjp' => 'BSJP',
        ];

        $forwardPaper = $closed->filter(fn (Trade $t) => ! $t->is_real && ! str_starts_with((string) ($t->notes ?? ''), 'SIMULASI'));
        $rows = [];

        foreach ($forwardLabels as $key => $label) {
            $group = $forwardPaper->where('strategy_label', $key);
            if ($group->isEmpty()) {
                continue;
            }

            $restated = $group->filter(fn (Trade $t) => $t->honest_method === 'exit_engine_v1_15m' && $t->honest_pnl_percent_net !== null);
            $no15m = $group->filter(fn (Trade $t) => in_array($t->honest_method, ['no_15m_data', 'price_scale_mismatch'], true))->count();

            $n15 = $restated->count();
            if ($n15 === 0 && $no15m === 0) {
                continue;
            }

            $oldWins = $restated->filter(fn (Trade $t) => (float) ($t->pnl_percent ?? 0) > 0);
            $oldGain = (float) $oldWins->sum(fn (Trade $t) => (float) ($t->pnl_percent ?? 0));
            $oldLoss = (float) $restated->filter(fn (Trade $t) => (float) ($t->pnl_percent ?? 0) <= 0)
                ->sum(fn (Trade $t) => abs((float) ($t->pnl_percent ?? 0)));

            $netWins = $restated->filter(fn (Trade $t) => (float) $t->honest_pnl_percent_net > 0);
            $netGain = (float) $netWins->sum(fn (Trade $t) => (float) $t->honest_pnl_percent_net);
            $netLoss = (float) $restated->filter(fn (Trade $t) => (float) $t->honest_pnl_percent_net <= 0)
                ->sum(fn (Trade $t) => abs((float) $t->honest_pnl_percent_net));

            $flipped = $restated->filter(fn (Trade $t) => ((float) ($t->pnl_percent ?? 0) > 0) !== ((float) $t->honest_pnl_percent_net > 0))->count();

            $rows[] = [
                'key' => $key,
                'label' => $label,
                'n_total' => $group->count(),
                'n_15m' => $n15,
                'n_no15m' => $no15m,
                'old_avg_pct' => $n15 > 0 ? round((float) $restated->avg('pnl_percent'), 2) : null,
                'old_wr' => $n15 > 0 ? round($oldWins->count() / $n15 * 100, 1) : null,
                'old_pf' => $n15 > 0 ? ($oldLoss > 0 ? round($oldGain / $oldLoss, 2) : null) : null,
                'honest_avg_gross' => $n15 > 0 ? round((float) $restated->avg('honest_pnl_percent'), 2) : null,
                'honest_avg_net' => $n15 > 0 ? round((float) $restated->avg('honest_pnl_percent_net'), 2) : null,
                'honest_wr_net' => $n15 > 0 ? round($netWins->count() / $n15 * 100, 1) : null,
                'honest_pf_net' => $n15 > 0 ? ($netLoss > 0 ? round($netGain / $netLoss, 2) : null) : null,
                'flipped' => $flipped,
            ];
        }

        return $rows;
    }

    private function buildSkippedSignalsSummary(): array
    {
        $reasonLabels = [
            SkippedSignal::REASON_MAX_CONCURRENT => 'Batas Posisi Terbuka (Maks 3/ticker/strategi)',
            SkippedSignal::REASON_BLACKLIST => 'Blacklist Emiten (PF < 1,0)',
            SkippedSignal::REASON_GRADE_C => 'Grade C (Auto-Skip FF-1)',
            SkippedSignal::REASON_STOCK_MISSING => 'Saham Belum Terdaftar di Tabel Stocks',
            SkippedSignal::REASON_OTHER => 'Backfill Historis (Alasan Pasti Tidak Tercatat)',
        ];

        $byReasonRaw = SkippedSignal::query()
            ->selectRaw('reason, COUNT(*) as cnt')
            ->groupBy('reason')
            ->pluck('cnt', 'reason')
            ->all();

        $byStrategyRaw = SkippedSignal::query()
            ->selectRaw('strategy_label, COUNT(*) as cnt')
            ->groupBy('strategy_label')
            ->orderByDesc('cnt')
            ->get()
            ->map(fn ($r) => [
                'strategy' => (string) $r->strategy_label,
                'count' => (int) $r->cnt,
            ])
            ->values()
            ->all();

        $byReason = [];
        foreach ($reasonLabels as $code => $label) {
            $count = (int) ($byReasonRaw[$code] ?? 0);
            if ($count > 0) {
                $byReason[] = [
                    'reason' => $code,
                    'label' => $label,
                    'count' => $count,
                ];
            }
        }
        foreach ($byReasonRaw as $code => $count) {
            if (! array_key_exists($code, $reasonLabels) && (int) $count > 0) {
                $byReason[] = [
                    'reason' => (string) $code,
                    'label' => (string) $code,
                    'count' => (int) $count,
                ];
            }
        }

        return [
            'total' => (int) array_sum($byReasonRaw),
            'by_reason' => $byReason,
            'by_strategy' => $byStrategyRaw,
        ];
    }

    /**
     * Dedicated Stockbit-Inspired Portfolio & Performance View
     * URL: /trades/portfolio
     * Desain persis seperti Stockbit (Clean Light Theme), data sama persis dengan laporan?scope=all
     */
    public function stockbitPortfolio(Request $request)
    {
        $userId = auth()->id();
        if (Trade::where('user_id', $userId)->count() === 0) {
            $fallbackUser = Trade::select('user_id')->first()?->user_id;
            if ($fallbackUser) {
                $userId = $fallbackUser;
            }
        }

        $trades = Trade::with('stock')
            ->where('user_id', $userId)
            ->orderByDesc('entry_date')
            ->get();

        $closed = $trades->where('status', 'closed');
        $open = $trades->where('status', 'open');

        $scope = $request->query('scope', 'all');
        $officialClosed = $scope === 'all' ? $closed : $closed->where('strategy_label', 'gabungan');
        $officialOpen = $scope === 'all' ? $open : $open->where('strategy_label', 'gabungan');

        $winners = $officialClosed->where('pnl_total', '>', 0);
        $losers = $officialClosed->where('pnl_total', '<=', 0);

        $stats = [
            'total' => $officialOpen->count() + $officialClosed->count(),
            'open' => $officialOpen->count(),
            'closed' => $officialClosed->count(),
            'win' => $winners->count(),
            'loss' => $losers->count(),
            'win_rate' => $officialClosed->count() > 0
                ? round($winners->count() / $officialClosed->count() * 100, 1)
                : 0,
            'total_pnl' => (float) $officialClosed->sum('pnl_total'),
            'avg_rr' => $officialClosed->count() > 0 ? round($officialClosed->avg('actual_rr'), 2) : 0,
            'avg_holding' => $officialClosed->count() > 0 ? round($officialClosed->avg('holding_days'), 1) : 0,
        ];

        $portfolioReport = $this->buildPortfolioReport($officialClosed, $officialOpen, $scope);

        // Top Ribbon 5 Metrik ala Stockbit
        $latestDailyRow = $portfolioReport['daily_equity_table'][0] ?? null;
        $invested = (float) $officialOpen->sum(fn ($t) => (float) ($t->position_value ?? 0));
        $openCount = $officialOpen->count();

        // Hitung live floating PnL untuk posisi terbuka
        $liveQuotes = $this->livePnlFor($officialOpen);
        $netFloatingPnl = 0.0;
        foreach ($officialOpen as $t) {
            $quote = $liveQuotes[$t->id] ?? null;
            if ($quote && isset($quote['pnl'])) {
                $netFloatingPnl += (float) $quote['pnl'];
            }
        }
        $netFloatingPnlPct = $invested > 0 ? round($netFloatingPnl / $invested * 100, 2) : 0.0;

        // Total Equity = Saldo Kas Realisasi + Nilai Investasi Terbuka + Floating PnL
        $baseEquity = $latestDailyRow ? (float) $latestDailyRow['equity'] : (float) (self::STARTING_CAPITAL + $stats['total_pnl']);
        $totalEquity = $baseEquity + $netFloatingPnl;
        $tradingBalance = max(0, $baseEquity - $invested);

        // Logo resmi emiten dari tabel stocks
        $stockLogos = Stock::whereNotNull('logo_url')->pluck('logo_url', 'code')->toArray();

        // Top Gainers & Top Losers ala Stockbit: daftar seluruh emiten diurutkan sesuai opsi dropdown
        $leaderboard = $portfolioReport['leaderboard'] ?? [];
        $topGainers = $leaderboard; // Sorted PnL desc (emiten cuan di atas)
        $topLosers = $leaderboard;
        usort($topLosers, fn ($a, $b) => ($a['pnl'] ?? 0) <=> ($b['pnl'] ?? 0)); // Sorted PnL asc (emiten rugi di atas)

        // Realized PnL curve untuk grafik Trade Summary
        $chartData = $portfolioReport['chart'];
        $realizedCurve = [];
        foreach (($chartData['portfolioRp'] ?? []) as $eq) {
            $realizedCurve[] = round($eq - self::STARTING_CAPITAL, 0);
        }

        return view('trades.stockbit_portfolio', compact(
            'stats',
            'portfolioReport',
            'scope',
            'totalEquity',
            'invested',
            'tradingBalance',
            'openCount',
            'netFloatingPnl',
            'netFloatingPnlPct',
            'topGainers',
            'topLosers',
            'realizedCurve',
            'stockLogos'
        ));
    }

    /**
     * Fase CU: laporan portofolio ala StockBit -- diminta user setelah lihat referensi tab
     * "Portfolio" (return % vs IHSG) dan tab "Trade" (Rupiah kumulatif + leaderboard per saham).
     * Digabung jadi satu (user pilih "dua-duanya, ada toggle" lewat AskUserQuestion) supaya tidak
     * bikin 2 komponen terpisah yang isinya tumpang tindih.
     *
     * "Total Dividend Received" di referensi StockBit SENGAJA tidak diikutkan -- sistem ini tidak
     * melacak dividen sama sekali, menampilkan Rp0 di situ akan terbaca sebagai "belum ada dividen"
     * padahal kenyataannya "kita memang tidak mengukurnya". Diam-diam salah lebih buruk daripada
     * tidak ada elemen itu sama sekali.
     */
    private function buildPortfolioReport($closedTrades, $openTrades, string $scope): array
    {
        $winners = $closedTrades->where('pnl_total', '>', 0);
        $losers = $closedTrades->where('pnl_total', '<=', 0);
        $realizedGain = (float) $winners->sum('pnl_total');
        $realizedLoss = (float) abs($losers->sum('pnl_total'));

        // Leaderboard per saham -- pnl_pct dihitung relatif ke TOTAL MODAL DIKERAHKAN utk ticker
        // itu (n_trade x Rp10jt LIVE_CAPITAL per trade, bukan compounding), konsisten dgn cara
        // Fase CI melaporkan "Total PnL / Total modal dikerahkan" -- bukan rata-rata pnl_percent
        // per trade (itu akan bias ke trade kecil yg persentasenya kebetulan besar).
        $leaderboard = $closedTrades->groupBy('ticker')->map(function ($rows, $ticker) {
            $pnl = (float) $rows->sum('pnl_total');
            $capitalDeployed = $rows->count() * self::CAPITAL_PER_TRADE;

            return [
                'ticker' => $ticker,
                'trades' => $rows->count(),
                'pnl' => $pnl,
                'pnl_pct' => $capitalDeployed > 0 ? round($pnl / $capitalDeployed * 100, 2) : 0,
            ];
        })->sortByDesc('pnl')->values()->all();

        // Fase CX: metrik detail Trade Summary ala StockBit -- Max/Min pnl_pct, avg profit/loss,
        // total transaction value, total orders. Nilai % dihitung dari pnl_percent per trade (%
        // trade individual, cocok untuk "Max Profit %" dan "Max Loss %"), Rp dari pnl_total.
        $maxProfitTrade = $closedTrades->sortByDesc('pnl_total')->first();
        $maxLossTrade = $closedTrades->sortBy('pnl_total')->first();
        $totalTransactionValue = (float) $closedTrades->sum(fn ($t) => (float) ($t->position_value ?? 0));

        // Fase CX: Portfolio Allocation dari posisi terbuka (bukan closed). Value posisi = quantity
        // * entry_price -- BUKAN market value real time (kalau mau real time butuh fetch harga live
        // per ticker, jadi tambahan overhead HTTP -- untuk section ini cukup entry_value supaya
        // ringan dan tetap informatif komposisi holding).
        $allocation = $openTrades->groupBy('ticker')->map(function ($rows, $ticker) {
            $value = (float) $rows->sum(fn ($t) => (float) ($t->position_value ?? 0));

            return [
                'ticker' => $ticker,
                'positions' => $rows->count(),
                'value' => $value,
            ];
        })->sortByDesc('value')->values()->all();
        $allocationTotal = array_sum(array_column($allocation, 'value'));
        foreach ($allocation as &$a) {
            $a['pct'] = $allocationTotal > 0 ? round($a['value'] / $allocationTotal * 100, 2) : 0;
        }
        unset($a);

        $legacyChart = $this->portfolioChartData($closedTrades);
        $legacyFinalEquity = ! empty($legacyChart['portfolioRp'])
            ? (float) end($legacyChart['portfolioRp'])
            : (float) (self::STARTING_CAPITAL + $closedTrades->sum('pnl_total'));
        $legacyReturnPct = self::STARTING_CAPITAL > 0
            ? round(($legacyFinalEquity - self::STARTING_CAPITAL) / self::STARTING_CAPITAL * 100, 2)
            : 0.0;

        // Fase R3-1: seri ekuitas forward jujur (setelah biaya) untuk kartu Total Equity & tabel harian.
        $honestForward = $closedTrades->filter(fn (Trade $t) => ! $t->is_real
            && ! str_starts_with((string) ($t->notes ?? ''), 'SIMULASI')
            && $t->honest_method === 'exit_engine_v1_15m'
            && $t->honest_pnl_percent_net !== null
            && $t->honest_exit_at !== null
        )->values();

        $hasHonestEquity = $honestForward->isNotEmpty();
        $honestRealizedGain = 0.0;
        $honestRealizedLoss = 0.0;
        foreach ($honestForward as $t) {
            $pnlRp = $this->honestPnlRpFor($t);
            if ($pnlRp > 0) {
                $honestRealizedGain += $pnlRp;
            } else {
                $honestRealizedLoss += abs($pnlRp);
            }
        }

        $honestChart = $hasHonestEquity ? $this->honestPortfolioChartData($honestForward) : ['labels' => [], 'dates' => [], 'portfolioRp' => [], 'portfolioPct' => [], 'ihsgPct' => [], 'startingCapital' => self::STARTING_CAPITAL];
        $honestDailyTable = $hasHonestEquity ? $this->buildHonestDailyEquityTable($honestForward) : [];
        $honestFinalEquity = $hasHonestEquity && ! empty($honestChart['portfolioRp'])
            ? (float) end($honestChart['portfolioRp'])
            : null;
        $honestDeltaRp = $honestFinalEquity !== null ? round($honestFinalEquity - self::STARTING_CAPITAL, 0) : null;
        $honestReturnPct = $honestDeltaRp !== null && self::STARTING_CAPITAL > 0
            ? round($honestDeltaRp / self::STARTING_CAPITAL * 100, 2)
            : null;

        return [
            'scope' => $scope,
            'scope_label' => $scope === 'all' ? 'Semua Strategi' : 'GABUNGAN (resmi)',
            'profit_factor' => $realizedLoss > 0 ? round($realizedGain / $realizedLoss, 2) : null,
            'realized_gain' => $realizedGain,
            'realized_loss' => $realizedLoss,
            'honest_realized_gain' => round($honestRealizedGain, 0),
            'honest_realized_loss' => round($honestRealizedLoss, 0),
            'has_honest_equity' => $hasHonestEquity,
            'honest_final_equity' => $honestFinalEquity,
            'honest_delta_rp' => $honestDeltaRp,
            'honest_return_pct' => $honestReturnPct,
            'legacy_final_equity' => round($legacyFinalEquity, 0),
            'legacy_return_pct' => $legacyReturnPct,
            'total_trades' => $closedTrades->count(),
            'win_count' => $winners->count(),
            'loss_count' => $losers->count(),
            'total_transaction_value' => $totalTransactionValue,
            'total_orders' => $closedTrades->count() * 2, // buy + sell per trade
            'max_profit_trade' => $maxProfitTrade,
            'max_loss_trade' => $maxLossTrade,
            'max_profit_pct' => $maxProfitTrade ? (float) $maxProfitTrade->pnl_percent : null,
            'max_loss_pct' => $maxLossTrade ? (float) $maxLossTrade->pnl_percent : null,
            'avg_profit' => $winners->count() > 0 ? (float) $winners->avg('pnl_total') : null,
            'avg_loss' => $losers->count() > 0 ? (float) $losers->avg('pnl_total') : null,
            'leaderboard' => $leaderboard,
            'allocation' => $allocation,
            'allocation_total' => $allocationTotal,
            'chart' => $legacyChart,
            'daily_equity_table' => $this->buildDailyEquityTable($closedTrades),
            'honest_chart' => $honestChart,
            'honest_daily_equity_table' => $honestDailyTable,
        ];
    }

    private function honestPnlRpFor(Trade $t): float
    {
        $posVal = (float) ($t->position_value ?: ((float) $t->entry_price * (float) ($t->lot_size ?: 100)));

        return $posVal * ((float) $t->honest_pnl_percent_net / 100.0);
    }

    private function buildHonestDailyEquityTable($honestTrades): array
    {
        $trades = $honestTrades->sortBy(fn (Trade $t) => $t->honest_exit_at)->values();
        if ($trades->isEmpty()) {
            return [];
        }

        $pnlByDate = [];
        foreach ($trades as $t) {
            $exitKey = $t->honest_exit_at->format('Y-m-d');
            $pnlByDate[$exitKey] = ($pnlByDate[$exitKey] ?? 0.0) + $this->honestPnlRpFor($t);
        }

        $activityDates = collect(array_keys($pnlByDate))->unique()->sort()->values();

        $cumulativePnl = 0.0;
        $rows = [];
        foreach ($activityDates as $key) {
            $pnlDelta = $pnlByDate[$key] ?? 0.0;
            $equityBefore = self::STARTING_CAPITAL + $cumulativePnl;
            $cumulativePnl += $pnlDelta;
            $equity = self::STARTING_CAPITAL + $cumulativePnl;
            $denom = $equityBefore > 0 ? $equityBefore : self::STARTING_CAPITAL;
            $pnlPct = $denom > 0 ? round($pnlDelta / $denom * 100, 2) : 0.0;

            $rows[] = [
                'date' => $key,
                'equity' => round($equity, 0),
                'pnl' => round($pnlDelta, 0),
                'pnl_pct' => $pnlPct,
            ];
        }

        return array_slice(array_reverse($rows), 0, 30);
    }

    private function honestPortfolioChartData($honestTrades): array
    {
        $trades = $honestTrades->sortBy(fn (Trade $t) => $t->honest_exit_at)->values();
        if ($trades->isEmpty()) {
            return ['labels' => [], 'dates' => [], 'portfolioRp' => [], 'portfolioPct' => [], 'ihsgPct' => [], 'startingCapital' => self::STARTING_CAPITAL];
        }

        $startDate = $trades->min(fn (Trade $t) => $t->entry_date)->copy()->startOfDay();
        $lastExit = $trades->max(fn (Trade $t) => $t->honest_exit_at)->copy()->startOfDay();
        $endDate = now()->startOfDay()->greaterThan($lastExit) ? now()->startOfDay() : $lastExit;

        $pnlByDate = [];
        foreach ($trades as $t) {
            $exitKey = $t->honest_exit_at->format('Y-m-d');
            $pnlByDate[$exitKey] = ($pnlByDate[$exitKey] ?? 0.0) + $this->honestPnlRpFor($t);
        }

        $ihsg = $this->fetchIhsgSeries();

        $labels = [];
        $dates = [];
        $portfolioRp = [];
        $portfolioPct = [];
        $ihsgPct = [];

        $cumulativePnl = 0.0;
        $ihsgBase = null;
        $lastIhsg = null;

        for ($d = $startDate->copy(); $d->lte($endDate); $d->addDay()) {
            $key = $d->format('Y-m-d');
            if (isset($pnlByDate[$key])) {
                $cumulativePnl += $pnlByDate[$key];
            }

            if (isset($ihsg[$key])) {
                $lastIhsg = $ihsg[$key];
                $ihsgBase ??= $lastIhsg;
            }

            $equity = self::STARTING_CAPITAL + $cumulativePnl;
            $labels[] = $d->format('d M');
            $dates[] = $key;
            $portfolioRp[] = round($equity, 0);
            $portfolioPct[] = round($cumulativePnl / self::STARTING_CAPITAL * 100, 2);
            $ihsgPct[] = ($ihsgBase && $lastIhsg) ? round(($lastIhsg / $ihsgBase - 1) * 100, 2) : null;
        }

        return [
            'labels' => $labels,
            'dates' => $dates,
            'portfolioRp' => $portfolioRp,
            'portfolioPct' => $portfolioPct,
            'ihsgPct' => $ihsgPct,
            'startingCapital' => self::STARTING_CAPITAL,
        ];
    }

    /**
     * Fase CX: tabel "Total Equity Return" harian ala StockBit -- tampilkan 30 hari terakhir yg
     * ADA aktivitas (trade close, PnL berubah), dgn Equity = Modal Dikerahkan kumulatif + PnL
     * kumulatif dan daily PnL delta dari hari sebelumnya. Basis equity: keputusan user "Jujur:
     * Modal Dikerahkan + PnL Kumulatif" (bukan compounding fiktif dari Rp10jt awal, yang tidak
     * mencerminkan bagaimana strategi ini benar-benar dijalankan di sistem non-compounding kita).
     */
    private function buildDailyEquityTable($closedTrades): array
    {
        $trades = $closedTrades->sortBy(fn ($t) => $t->exit_date)->values();
        if ($trades->isEmpty()) {
            return [];
        }

        // Fase CY: pakai basis single-account compounding realistis (STARTING_CAPITAL + cumulative
        // PnL) supaya konsisten dgn chart Total Equity. Cuma tanggal dgn EXIT (PnL berubah) yg
        // masuk tabel -- tanggal entry doang tidak nambah baris karena equity tidak berubah di
        // hari entry (baru berubah pas exit).
        $pnlByDate = [];
        foreach ($trades as $t) {
            $exitKey = $t->exit_date->format('Y-m-d');
            $pnlByDate[$exitKey] = ($pnlByDate[$exitKey] ?? 0) + (float) $t->pnl_total;
        }

        $activityDates = collect(array_keys($pnlByDate))->unique()->sort()->values();

        $cumulativePnl = 0.0;
        $rows = [];
        foreach ($activityDates as $key) {
            $pnlDelta = $pnlByDate[$key] ?? 0;
            $equityBefore = self::STARTING_CAPITAL + $cumulativePnl;
            $cumulativePnl += $pnlDelta;
            $equity = self::STARTING_CAPITAL + $cumulativePnl;
            // pnl_pct daily: delta PnL hari itu / equity SEBELUM realisasi hari itu.
            $pnlPct = $equityBefore > 0 ? round($pnlDelta / $equityBefore * 100, 2) : 0.0;

            $rows[] = [
                'date' => $key,
                'equity' => round($equity, 0),
                'pnl' => round($pnlDelta, 0),
                'pnl_pct' => $pnlPct,
            ];
        }

        // Return DESC (terbaru dulu) dan batasi 30 baris paling recent -- ala tabel StockBit.
        return array_slice(array_reverse($rows), 0, 30);
    }

    private const CAPITAL_PER_TRADE = 10_000_000;

    /**
     * Fase CY: modal AWAL simulasi single-account (bukan kumulatif per-trade seperti
     * CAPITAL_PER_TRADE). Dipakai buat basis chart "Total Equity" yang compounding realistis:
     * start di Rp10jt, tiap PnL ditambah ke saldo -- angka akhir jadi ~Rp150jt (realistis akun
     * retail), bukan Rp3M yang bikin user bingung. Angka pnl_pct chart tetap dihitung relatif
     * ke modal awal ini, jadi return % konsisten dgn "kalau saya mulai Rp10jt, sekarang saldonya
     * sekian".
     */
    private const STARTING_CAPITAL = 10_000_000;

    /**
     * Bangun 3 seri chart: Rupiah kumulatif (realisasi tiap exit_date), Portfolio % vs IHSG.
     *
     * Fase CW (fix): dulu `portfolioPct = cumulative / Rp10jt * 100` -- APPLES-TO-ORANGES:
     * pembilang PnL kumulatif dari N slot (~294 trade GABUNGAN), penyebut cuma 1 slot Rp10jt.
     * Angka jadi +1400% menyesatkan (harusnya +4,77% kalau dibagi total modal yg BENERAN
     * dikerahkan). User laporan gara-gara di chart "vs IHSG" garis IHSG kelihatan RATA di dasar
     * (memang bergerak -32%, tapi tenggelam skala portfolio +1400%). Sekarang basis = total modal
     * kumulatif yg dikerahkan sampai TANGGAL ITU (bukan tetap Rp10jt, bukan juga total akhir --
     * modal dihitung incremental: tiap trade baru buka posisi = +Rp10jt modal DIKERAHKAN mulai
     * hari entry-nya, jadi persentase tiap hari mencerminkan "return thd modal yg lagi jalan hari
     * itu"). Angka `portfolioRp` (mode Rupiah) TIDAK DIUBAH -- itu Rp absolut, tetap intuitif.
     */
    private function portfolioChartData($closedTrades): array
    {
        $trades = $closedTrades->sortBy(fn ($t) => $t->exit_date)->values();
        if ($trades->isEmpty()) {
            return ['labels' => [], 'dates' => [], 'portfolioRp' => [], 'portfolioPct' => [], 'ihsgPct' => [], 'startingCapital' => self::STARTING_CAPITAL];
        }

        $startDate = $trades->min(fn ($t) => $t->entry_date)->copy()->startOfDay();
        $endDate = now()->startOfDay();

        $pnlByDate = [];
        foreach ($trades as $t) {
            $exitKey = $t->exit_date->format('Y-m-d');
            $pnlByDate[$exitKey] = ($pnlByDate[$exitKey] ?? 0) + (float) $t->pnl_total;
        }

        $ihsg = $this->fetchIhsgSeries();

        // Fase CY: basis chart pindah ke SINGLE-ACCOUNT compounding realistis.
        // portfolioRp SEKARANG = saldo akun (bukan cumulative_pnl doang) = STARTING_CAPITAL + PnL kumulatif.
        // Angka akhir ~Rp150jt (10jt + 140jt PnL) -- realistis akun retail, bukan Rp3M pool virtual.
        // portfolioPct = return% dari modal awal, jadi konsisten dgn "kalau saya mulai Rp10jt di
        // tanggal X, sekarang saldo saya Rp Y (return +Z%)". IHSG series tetap sama (normalisasi 0
        // di trade pertama), jadi perbandingan return% Portfolio vs IHSG apples-to-apples.
        $labels = [];
        $dates = [];
        $portfolioRp = [];
        $portfolioPct = [];
        $ihsgPct = [];

        $cumulativePnl = 0.0;
        $ihsgBase = null;
        $lastIhsg = null;

        for ($d = $startDate->copy(); $d->lte($endDate); $d->addDay()) {
            $key = $d->format('Y-m-d');
            if (isset($pnlByDate[$key])) {
                $cumulativePnl += $pnlByDate[$key];
            }

            if (isset($ihsg[$key])) {
                $lastIhsg = $ihsg[$key];
                $ihsgBase ??= $lastIhsg;
            }

            $equity = self::STARTING_CAPITAL + $cumulativePnl;
            $labels[] = $d->format('d M');
            $dates[] = $key; // ISO date untuk filter range di JS (labels 'd M' ambigu antar tahun)
            $portfolioRp[] = round($equity, 0);
            $portfolioPct[] = round($cumulativePnl / self::STARTING_CAPITAL * 100, 2);
            $ihsgPct[] = ($ihsgBase && $lastIhsg) ? round(($lastIhsg / $ihsgBase - 1) * 100, 2) : null;
        }

        return compact('labels', 'dates', 'portfolioRp', 'portfolioPct', 'ihsgPct') + [
            'startingCapital' => self::STARTING_CAPITAL,
        ];
    }

    /**
     * IHSG (^JKSE) daily close via endpoint publik Yahoo Finance yang sama dgn HttpMarketDataProvider
     * -- data/stocks/IHSG.csv statis SENGAJA tidak dipakai, ketinggalan ~3 minggu dari trade
     * terbaru (dicek langsung: berhenti 31 Jul, trade kita sampai 19 Agu). Cache 15 menit -- ini
     * request eksternal, jangan tembak tiap kali halaman laporan dibuka (pola sama Fase CT).
     */
    private function fetchIhsgSeries(): array
    {
        return Cache::store('file')->remember('trades:ihsg-series:v1', now()->addMinutes(15), function () {
            try {
                $resp = Http::withHeaders(['User-Agent' => 'Mozilla/5.0'])
                    ->timeout(15)
                    ->get('https://query2.finance.yahoo.com/v8/finance/chart/%5EJKSE', [
                        'range' => '2y',
                        'interval' => '1d',
                    ]);

                if (! $resp->ok()) {
                    return [];
                }

                $result = $resp->json('chart.result.0');
                if (! $result) {
                    return [];
                }

                $timestamps = $result['timestamp'] ?? [];
                $closes = $result['indicators']['quote'][0]['close'] ?? [];

                $series = [];
                foreach ($timestamps as $i => $ts) {
                    $close = $closes[$i] ?? null;
                    if ($close === null) {
                        continue;
                    }
                    $date = Carbon::createFromTimestamp($ts)->timezone('Asia/Jakarta')->format('Y-m-d');
                    $series[$date] = (float) $close;
                }

                return $series;
            } catch (Throwable $e) {
                return [];
            }
        });
    }

    /**
     * Kelompokkan trade jadi episode: per ticker, urut tanggal entry, jeda <=15 hari kalender
     * = episode yang sama. Protokol yang sama dipakai di riset Python sesi ini (Fase AY/BK/BQ/BR)
     * -- port PHP-nya di sini supaya kartu web bisa menampilkan angka yang konsisten tanpa perlu
     * lompat ke skrip Python terpisah tiap kali user mau lihat.
     *
     * @return array<int, array<int, Trade>>
     */
    private function groupIntoEpisodes($trades): array
    {
        $episodes = [];
        foreach ($trades->groupBy('ticker') as $rows) {
            $sorted = $rows->sortBy('entry_date')->values();
            $current = [$sorted[0]];
            for ($i = 1; $i < $sorted->count(); $i++) {
                // Carbon 3: diffInDays() sekarang SIGNED by default (beda dari Carbon 2 yang
                // selalu absolut) -- karena $sorted[$i] (lebih baru) dibandingkan ke tanggal
                // yang lebih lama, hasilnya NEGATIF tanpa abs(), bikin gap 20 hari lolos sebagai
                // "<=15" dan episode yang harusnya terpisah malah tergabung.
                $gapDays = abs($sorted[$i]->entry_date->diffInDays($current[count($current) - 1]->entry_date));
                if ($gapDays > 15) {
                    $episodes[] = $current;
                    $current = [$sorted[$i]];
                } else {
                    $current[] = $sorted[$i];
                }
            }
            $episodes[] = $current;
        }

        return $episodes;
    }

    /**
     * Harga terkini + P&L berjalan untuk tiap posisi terbuka, dikunci per trade id.
     *
     * Di-cache per KODE SAHAM (bukan per trade) selama market.refresh_seconds: tanpa ini tiap
     * refresh halaman menembak Yahoo Finance sekali per posisi, dan dua posisi di saham yang sama
     * akan menembak dua kali untuk harga yang identik.
     *
     * Kegagalan quote TIDAK boleh menjatuhkan halaman -- kalau Yahoo mati / rate-limit, entri
     * untuk trade itu di-set null dan view menampilkan "harga tidak tersedia", bukan angka
     * tebakan. Menampilkan P&L palsu jauh lebih berbahaya daripada tidak menampilkan apa-apa.
     */
    private function livePnlFor($open): array
    {
        if ($open->isEmpty()) {
            return [];
        }

        $ttl = (int) config('market.refresh_seconds', 60);
        $service = app(LiveMarketDataService::class);
        $quotes = [];
        $result = [];

        foreach ($open as $trade) {
            $stock = $trade->stock;
            if (! $stock) {
                $result[$trade->id] = null;

                continue;
            }

            $code = $stock->code;
            if (! array_key_exists($code, $quotes)) {
                try {
                    $quotes[$code] = Cache::remember(
                        "trade-live-quote:{$code}",
                        $ttl,
                        fn () => $service->quote($stock)
                    );
                } catch (Throwable $e) {
                    $quotes[$code] = null;
                }
            }

            $quote = $quotes[$code];
            $last = $quote['last'] ?? null;
            $entry = (float) $trade->entry_price;

            if ($last === null || $entry <= 0) {
                $result[$trade->id] = null;

                continue;
            }

            $last = (float) $last;
            // lot_size menyimpan LEMBAR (bukan jumlah lot) -- konvensi yang sama dipakai
            // TradeController::store() dan jembatan SYNC_OPEN, lihat LEMBAR_PER_LOT.
            $shares = (int) $trade->lot_size;

            $result[$trade->id] = [
                'last' => $last,
                'pnl' => ($last - $entry) * $shares,
                'pnl_percent' => ($last - $entry) / $entry * 100,
                'is_live' => (bool) ($quote['is_live'] ?? false),
                'source' => $quote['source'] ?? null,
                'fetched_at' => $quote['fetched_at'] ?? null,
            ];
        }

        return $result;
    }

    // 1 Lot = 100 lembar -- standar papan perdagangan IDX sejak 2014.
    private const LEMBAR_PER_LOT = 100;

    public function store(Request $request)
    {
        $validated = $request->validate([
            'stock_id' => 'required|exists:stocks,id',
            'entry_price' => 'required|numeric|min:1',
            'stop_loss' => 'required|numeric|min:0',
            'target_1' => 'required|numeric|min:0',
            'target_2' => 'nullable|numeric|min:0',
            'entry_zone_low' => 'nullable|numeric|min:0',
            'entry_zone_high' => 'nullable|numeric|min:0',
            'lot' => 'required|integer|min:1',
            'entry_date' => 'required|date',
            'signal_quality' => 'nullable|string',
            'dss_score' => 'nullable|numeric',
            'dss_prediction' => 'nullable|string',
            'dss_confidence' => 'nullable|numeric',
            'rr_ratio' => 'nullable|numeric',
            'notes' => 'nullable|string|max:500',
            'is_real' => 'nullable|boolean',
        ]);

        // Fase DP: checkbox "transaksi riil" di form -- unchecked tidak dikirim browser, jadi
        // default false (paper) kalau tidak dicentang.
        $validated['is_real'] = $request->boolean('is_real');

        // User input jumlah Lot (kebiasaan broker, mis. StockBit) -- disimpan ke kolom lot_size
        // sebagai lembar karena itu yang dipakai langsung oleh perhitungan PnL/position_value.
        $validated['lot_size'] = $validated['lot'] * self::LEMBAR_PER_LOT;
        unset($validated['lot']);

        $validated['user_id'] = auth()->id();
        $validated['status'] = 'open';
        $validated['result'] = 'open';
        // Kolom signal_quality NOT NULL tanpa default; form manual tidak selalu mengirimnya.
        $validated['signal_quality'] = $validated['signal_quality'] ?? 'manual';
        $validated['position_value'] = $validated['entry_price'] * $validated['lot_size'];
        // Fase CA: entry lewat form web = keputusan manual user, bukan sinyal otomatis GABUNGAN
        // -- TIDAK dihitung ke kartu ringkasan resmi (lihat TradeController::index()).
        $validated['strategy_label'] = 'manual_discretionary';

        Trade::create($validated);

        return redirect()->route('trades.index')->with('success', 'Trade berhasil dicatat!');
    }

    /**
     * Fase DP: tandai / batalkan tanda "transaksi riil" (dieksekusi di broker) pada satu trade.
     */
    public function toggleReal(Trade $trade)
    {
        if ($trade->user_id !== auth()->id()) {
            abort(403);
        }

        $trade->update(['is_real' => ! $trade->is_real]);

        return back()->with('success', $trade->is_real
            ? "Trade {$trade->ticker} ditandai sebagai transaksi RIIL."
            : "Tanda riil trade {$trade->ticker} dibatalkan (kembali ke paper).");
    }

    public function close(Request $request, Trade $trade)
    {
        if ($trade->user_id !== auth()->id()) {
            abort(403);
        }

        $validated = $request->validate([
            'exit_price' => 'required|numeric|min:0',
            'result' => 'required|in:hit_target_1,hit_target_2,stop_loss,trailing_stop_1pct,trailing_stop_1_5pct,trailing_stop,time_target,manual_close',
            'notes' => 'nullable|string|max:500',
            // Fase DO: dulu tanggal/jam keluar SELALU "sekarang" (waktu klik tombol) -- tidak
            // bisa mencatat retroaktif kalau posisi sebenarnya sudah ditutup di sekuritas
            // beberapa hari lalu (mis. trailing stop yang baru ketahuan/dicatat belakangan).
            // Nullable + fallback ke now() di bawah supaya tetap kompatibel kalau ada pemanggil
            // lain (API, test lama) yang belum kirim field ini.
            'exit_date' => 'nullable|date',
            'exit_time' => 'nullable|date_format:H:i',
        ]);

        $exitAt = null;
        if (! empty($validated['exit_date'])) {
            $exitAt = Carbon::parse($validated['exit_date'].' '.($validated['exit_time'] ?? '00:00'));
        }

        $trade->close($validated['exit_price'], $validated['result'], $exitAt);

        if (! empty($validated['notes'])) {
            $trade->update(['notes' => $validated['notes']]);
        }

        return redirect()->route('trades.index')->with('success', 'Trade ditutup!');
    }

    public function show(Trade $trade, TradeChartService $chartService)
    {
        if ($trade->user_id !== auth()->id()) {
            abort(403);
        }

        $trade->load('stock');
        $defaultTf = strtolower((string) $trade->strategy_label) === 'bsjp' ? '15m' : '1d';
        $initialChart = $chartService->buildChartPayload($trade, $defaultTf);

        return view('trades.show', [
            'trade' => $trade,
            'initialChart' => $initialChart,
        ]);
    }

    public function chartData(Request $request, Trade $trade, TradeChartService $chartService)
    {
        if ($trade->user_id !== auth()->id()) {
            abort(403);
        }

        $trade->load('stock');
        $tf = (string) $request->query('tf', '1d');

        return response()->json($chartService->buildChartPayload($trade, $tf, $request->boolean('live')));
    }

    public function destroy(Trade $trade)
    {
        if ($trade->user_id !== auth()->id()) {
            abort(403);
        }
        $trade->delete();

        return redirect()->route('trades.index')->with('success', 'Trade dihapus.');
    }
}
