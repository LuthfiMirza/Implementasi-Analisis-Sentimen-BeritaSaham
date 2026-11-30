<?php

namespace App\Console\Commands;

use App\Models\NewsArticle;
use App\Models\SkippedSignal;
use App\Models\Stock;
use App\Models\Trade;
use App\Services\MarketData\IdxForeignFlowService;
use App\Services\Trading\TradeQualityGraderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Fase AC: daily automatic detector for the "IHSG + stock crash together" bounce rule found in
 * Fase AB's historical backtest (BUMI: 27 independent episodes, consistently positive discovery
 * and holdout -- the most credible finding this project has produced so far; DEWA: only 18
 * episodes, 26% from a single month, exploratory only). See
 * quant/drawdown_bounce_tracker/PROTOCOL.md, locked before this command's first real run.
 *
 * Deliberately thin -- all detection logic lives in the Python script (fetches BUMI/DEWA/IHSG
 * directly from yfinance, no DB dependency), matching the pattern used by
 * research:collect-foreign-flow and prediction:refresh-price-history.
 */
class DetectDrawdownBounceSignalCommand extends Command
{
    protected $signature = 'research:detect-drawdown-bounce-signal';

    protected $description = 'Detect new IHSG+stock drawdown-bounce signals for BUMI/DEWA (Fase AB/AC, prospective tracker)';

    /**
     * Fase BM: modal simulasi tetap Rp10jt per posisi live -- BUKAN compounding seperti backfill
     * historis (Opsi A), karena live entries dibuat satu-satu tanpa tahu urutan "modal berjalan"
     * di muka. Beda gaya sengaja, dijelaskan eksplisit di notes tiap trade supaya tidak
     * membingungkan saat dibandingkan dengan baris backfill.
     */
    private const LIVE_CAPITAL = 10_000_000.0;

    /**
     * Fase DJ: batas maksimal posisi LIVE bersamaan per ticker+strategi. Ketahuan lewat audit
     * Total Exposure (28 Agu 2026): DSSA MOMENTUM menumpuk 5 posisi beruntun (21-28 Agu, RSI14
     * tetap >60 tiap hari) karena command ini SEBELUMNYA tidak pernah cek berapa posisi sudah
     * terbuka sebelum buka yang baru -- tiap sinyal dianggap independen, masing-masing "pakai"
     * LIVE_CAPITAL sendiri-sendiri seolah modal tidak terbatas. Akibatnya Total Exposure sempat
     * DANGER (430% dari modal riil user Rp30jt) padahal setiap sinyal individualnya sah secara
     * teknikal -- akar masalahnya bukan sinyal palsu, tapi tidak ada batas pyramiding. Angka 3
     * dipilih sebagai default konservatif (bukan hasil backtest/OOS -- murni keputusan risk
     * management, bisa didiskusikan ulang kalau user mau lebih longgar/ketat).
     */
    private const MAX_CONCURRENT_POSITIONS_PER_TICKER_STRATEGY = 3;

    // Fase DG: universe ticker yg dicek beritanya -- SAMA PERSIS gabungan
    // SignalRadarService::GABUNGAN_TICKERS + MOMENTUM_TICKERS + BOTTOM_REBOUND_TICKERS (Fase
    // DB/DC). Di-hardcode terpisah (bukan reuse class itu) supaya command ini TETAP jalan mandiri
    // tanpa dependency ke App\Services\Trading -- kalau daftar ticker berubah di sana, WAJIB
    // diubah juga di sini (dicek manual, tidak ada single-source-of-truth constant bersama --
    // trade-off kesederhanaan vs duplikasi kecil, 11 ticker jarang berubah).
    private const NEWS_CONTEXT_TICKERS = ['BUMI', 'DEWA', 'BRPT', 'SMGR', 'ESSA', 'UNVR', 'TINS', 'PTRO', 'ENRG', 'RAJA', 'DSSA', 'INET'];

    public function handle(): int
    {
        // Pastikan posisi open yang sudah kena Lapis 1 (-3.5% SL) atau Lapis 2 (2% Trailing Stop)
        // ditutup lebih dulu sebelum mengecek batas pyramiding (MAX_CONCURRENT_POSITIONS_PER_TICKER_STRATEGY).
        if (! app()->environment('testing')) {
            Artisan::call('research:check-trailing-stop-alert');
        }

        // Fase DG: News-in-Signal -- cache berita+sentimen terbaru per ticker DITULIS SEBELUM
        // python script jalan (pola sama persis refreshClosedTradesCache() di
        // CheckTelegramCommandsCommand.php). detect_signal.py SENGAJA tidak pernah query MySQL
        // langsung (resilience pattern -- lihat docstring lama di telegram_commands.py), jadi PHP
        // (yg SUDAH asumsikan DB nyala saat command artisan ini jalan) yg jembatani datanya lewat
        // file cache, bukan python connect ke MySQL sendiri.
        $this->refreshNewsContextCache();

        $python = env('PYTHON_BINARY', 'python3');
        $script = base_path('quant/drawdown_bounce_tracker/detect_signal.py');

        if (! is_file($script)) {
            $this->error("Script tidak ditemukan: {$script}");

            return self::FAILURE;
        }

        $result = Process::timeout(300)->run([$python, $script]);

        $outputLines = explode("\n", trim($result->output()));
        foreach ($outputLines as $line) {
            if ($line !== '') {
                $this->line($line);
            }
        }

        $this->syncOpenSignalsToTradeJournal($outputLines);

        if (! $result->successful()) {
            $this->error('Gagal mendeteksi sinyal: '.trim($result->errorOutput()));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Fase BM: jembatan sinyal live -> web Trade Journal (pasangan dari SYNC_CLOSE Fase BJ yang
     * sudah ada). detect_signal.py mencetak "SYNC_OPEN|TICKER|HARGA|TANGGAL|STRATEGI|DETAIL"
     * begitu sinyal baru terdaftar ke open_positions.json -- di sini kita buat record `trades`
     * status 'open' berlabel LIVE (BUKAN simulasi) supaya sinyal live otomatis kelihatan di
     * Trade Journal tanpa perlu /open manual dulu. Penutupannya reuse jembatan SYNC_CLOSE yang
     * sudah ada di CheckTelegramCommandsCommand -- tidak perlu logika baru untuk exit.
     */
    private function syncOpenSignalsToTradeJournal(array $outputLines): void
    {
        foreach ($outputLines as $line) {
            if (! str_starts_with($line, 'SYNC_OPEN|')) {
                continue;
            }

            [, $ticker, $price, $dateStr, $strategy, $detail] = array_pad(explode('|', $line), 6, null);
            if (! $ticker || ! is_numeric($price)) {
                continue;
            }

            $this->syncPositionToJournal((string) $ticker, (float) $price, (string) $dateStr, (string) ($strategy ?: 'GABUNGAN'), $detail);
        }

        // Resilient fallback: sinkronkan juga entri dari open_positions.json
        // jika ada sinyal yang sudah tercatat di JSON tapi belum sempat masuk ke DB Trade Journal (mis. akibat timeout terdahulu)
        if (! app()->environment('testing')) {
            $this->syncActiveOpenPositionsJson();
        }
    }

    private function syncPositionToJournal(string $ticker, float $price, string $dateStr, string $strategy, ?string $detail): void
    {
        try {
            $strategyUpper = strtoupper($strategy);
            $strategyLabel = match ($strategyUpper) {
                'MOMENTUM' => "MOMENTUM ({$detail})",
                'BOTTOM_REBOUND' => "BOTTOM-REBOUND ({$detail})",
                'BOTTOM_TO_TOP' => "BOTTOM-TO-TOP ({$detail})",
                default => 'GABUNGAN, jenis: '.($detail ?: 'ret2d'),
            };
            $strategyLabelColumn = match ($strategyUpper) {
                'MOMENTUM' => 'momentum',
                'BOTTOM_REBOUND' => 'bottom_rebound',
                'BOTTOM_TO_TOP' => 'bottom_to_top',
                default => 'gabungan',
            };

            $grader = app(TradeQualityGraderService::class);
            if ($strategyUpper === 'GABUNGAN' && $grader->isBlacklisted($ticker)) {
                $this->recordSkippedSignal(
                    $ticker,
                    $strategyLabelColumn,
                    $dateStr,
                    $price,
                    $detail,
                    SkippedSignal::REASON_BLACKLIST,
                    "{$ticker} termasuk daftar blacklist PF < 1.0 (auto-entry GABUNGAN dilewati)."
                );
                $this->warn("Sync Trade Journal (open): {$ticker} termasuk daftar blacklist PF < 1.0 -- auto-entry GABUNGAN dilewati.");

                return;
            }

            $stock = Stock::where('code', $ticker)->first();
            if (! $stock) {
                $this->recordSkippedSignal(
                    $ticker,
                    $strategyLabelColumn,
                    $dateStr,
                    $price,
                    $detail,
                    SkippedSignal::REASON_STOCK_MISSING,
                    "Saham {$ticker} tidak ditemukan di tabel stocks."
                );
                $this->warn("Sync Trade Journal (open): saham {$ticker} tidak ditemukan di tabel stocks -- dilewati.");

                return;
            }

            $exists = Trade::where('ticker', $ticker)
                ->whereDate('entry_date', $dateStr)
                ->where('strategy_label', $strategyLabelColumn)
                ->where('notes', 'like', 'LIVE — sinyal otomatis%')
                ->exists();
            if ($exists) {
                return; // idempotent -- jangan dobel kalau command jalan ulang
            }

            $openCountForStrategy = Trade::where('ticker', $ticker)
                ->where('strategy_label', $strategyLabelColumn)
                ->where('status', 'open')
                ->count();
            if ($openCountForStrategy >= self::MAX_CONCURRENT_POSITIONS_PER_TICKER_STRATEGY) {
                $this->recordSkippedSignal(
                    $ticker,
                    $strategyLabelColumn,
                    $dateStr,
                    $price,
                    $detail,
                    SkippedSignal::REASON_MAX_CONCURRENT,
                    "Sudah {$openCountForStrategy} posisi {$strategyLabelColumn} terbuka (batas ".self::MAX_CONCURRENT_POSITIONS_PER_TICKER_STRATEGY.').'
                );
                $this->warn("Sync Trade Journal (open): {$ticker} sudah {$openCountForStrategy} posisi ".
                    "{$strategyLabelColumn} terbuka (batas ".self::MAX_CONCURRENT_POSITIONS_PER_TICKER_STRATEGY.
                    "), sinyal baru @ Rp{$price} ({$dateStr}) dilewati -- tetap tercatat di ".
                    'open_positions.json untuk alert Telegram, tapi tidak dibuka otomatis di Trade Journal.');

                return;
            }

            $entryPrice = (float) $price;
            $quantity = (int) (floor(self::LIVE_CAPITAL / $entryPrice / 100) * 100);
            if ($quantity <= 0) {
                $quantity = 100;
            }

            $slPct = $strategyLabelColumn === 'bottom_to_top' ? 0.03 : 0.035;
            $notes = "LIVE — sinyal otomatis {$strategyLabel}. Modal simulasi tetap Rp10.000.000 ".
                '(bukan compounding). Exit dipantau otomatis via research:check-trailing-stop-alert '.
                '(trailing stop 2% / target waktu 10 hari) -- posisi ini juga terdaftar di '.
                'open_positions.json untuk alert Telegram.';

            $indicators = $grader->computeIndicatorsForDate($stock, $dateStr);
            $foreignFlow = app(IdxForeignFlowService::class)->summarize($ticker, 5);
            if (is_array($foreignFlow)) {
                $indicators['foreign_status'] = $foreignFlow['status'];
                $indicators['foreign_net_1d_rp'] = $foreignFlow['net_1d_rp'];
                $indicators['foreign_net_5d_rp'] = $foreignFlow['net_5d_rp'];
                $indicators['foreign_buy_days'] = $foreignFlow['buy_days'];
            }
            $graded = $grader->gradeTrade($ticker, $strategyLabelColumn, $indicators, $notes, $detail);

            $hasTechnicalData = ($indicators['lower_wick_pct'] ?? null) !== null
                || ($indicators['rsi_14'] ?? null) !== null
                || ($indicators['vol_ratio_ma20'] ?? null) !== null;

            if ($hasTechnicalData && $graded['grade'] === 'C') {
                $this->recordSkippedSignal(
                    $ticker,
                    $strategyLabelColumn,
                    $dateStr,
                    $price,
                    $detail,
                    SkippedSignal::REASON_GRADE_C,
                    sprintf('Grade C (skor %d, sizing 0%% — aturan FF-1 Auto-Skip).', $graded['quality_score'])
                );
                $this->warn(sprintf(
                    'Sync Trade Journal (open): %s (%s) mendapat Grade C (skor %d, sizing 0%% — aturan FF-1 Auto-Skip) -- tidak dibuka di /trades.',
                    $ticker,
                    $strategyLabel,
                    $graded['quality_score']
                ));

                return;
            }

            Trade::create([
                'user_id' => 2,
                'stock_id' => $stock->id,
                'ticker' => $ticker,
                'direction' => 'long',
                'signal_quality' => $graded['grade'],
                'dss_score' => $graded['quality_score'],
                'dss_status' => $graded['dss_status'],
                'dss_prediction' => $graded['dss_prediction'],
                'indicators_snapshot' => $graded['snapshot'],
                'entry_price' => $entryPrice,
                'stop_loss' => round($entryPrice * (1 - $slPct), 2),
                'target_1' => round($entryPrice * (1 + 0.05), 2),
                'lot_size' => $quantity,
                'quantity' => $quantity,
                'position_value' => round($quantity * $entryPrice, 2),
                'status' => 'open',
                'entry_date' => $dateStr,
                'trade_date' => $dateStr,
                'result' => 'open',
                'notes' => $notes,
                'strategy_label' => $strategyLabelColumn,
            ]);

            $this->info("Sync Trade Journal: {$ticker} dibuka otomatis di web (entry Rp{$price}, {$dateStr}, {$strategyLabel}).");
        } catch (Throwable $e) {
            $this->warn("Sync Trade Journal (open) gagal untuk {$ticker} (DB mungkin mati): ".$e->getMessage());
        }
    }

    private function recordSkippedSignal(
        string $ticker,
        string $strategyLabel,
        string $entryDate,
        float $entryPrice,
        ?string $signalType,
        string $reason,
        string $reasonDetail
    ): void {
        SkippedSignal::firstOrCreate(
            [
                'ticker' => strtoupper(trim($ticker)),
                'strategy_label' => $strategyLabel,
                'entry_date' => $entryDate,
                'reason' => $reason,
            ],
            [
                'trigger_date' => null,
                'entry_price' => round($entryPrice, 2),
                'signal_type' => $signalType ? mb_substr($signalType, 0, 32) : null,
                'detail' => $reasonDetail,
            ]
        );
    }

    private function syncActiveOpenPositionsJson(): void
    {
        $path = base_path('quant/drawdown_bounce_tracker/open_positions.json');
        if (! is_file($path)) {
            return;
        }

        try {
            $positions = json_decode((string) file_get_contents($path), true);
            if (! is_array($positions)) {
                return;
            }

            foreach ($positions as $p) {
                $ticker = $p['ticker'] ?? null;
                $price = $p['entry_price'] ?? null;
                $dateStr = $p['entry_date'] ?? null;
                $strategy = $p['strategy'] ?? 'GABUNGAN';
                $detail = $p['signal_type'] ?? null;

                if (! $ticker || ! is_numeric($price) || ! $dateStr) {
                    continue;
                }

                $this->syncPositionToJournal((string) $ticker, (float) $price, (string) $dateStr, (string) $strategy, $detail);
            }
        } catch (Throwable $e) {
            $this->warn('Gagal membaca open_positions.json saat sinkronisasi: '.$e->getMessage());
        }
    }

    /**
     * Fase DG: News-in-Signal -- tulis cache 3 berita TERBARU (ANY AGE, tidak dibatasi window
     * ketat -- ticker sepi berita spt DEWA bisa saja terakhir 8 hari lalu, tetap ditampilkan
     * dgn tanggalnya biar user tahu itu "stale", bukan disembunyikan diam-diam jadi "tidak ada
     * berita sama sekali") per ticker yg dipantau, dibaca detect_signal.py buat lampirkan konteks
     * berita ke alert sinyal BELI (cegah beli di saham yg lagi ada bad news padahal technical
     * bagus). `sentiment_label` (BUKAN ml_sentiment_label) -- field yg sama dipakai halaman /news
     * publik (resources/views/news/index.blade.php), sudah "final" method output (rule-based/
     * hybrid), konsisten dgn yg user lihat di web.
     *
     * Kegagalan (DB mati dst) TIDAK BOLEH menggagalkan seluruh command -- deteksi sinyal +
     * alert dasar (tanpa konteks berita) harus tetap jalan, News-in-Signal murni tambahan.
     */
    private function refreshNewsContextCache(): void
    {
        $cachePath = base_path('quant/drawdown_bounce_tracker/news_context_cache.json');

        try {
            $context = [];
            foreach (self::NEWS_CONTEXT_TICKERS as $ticker) {
                $stock = Stock::where('code', $ticker)->first();
                if (! $stock) {
                    $context[$ticker] = [];

                    continue;
                }

                $context[$ticker] = NewsArticle::where('stock_id', $stock->id)
                    ->whereNotNull('sentiment_label')
                    ->whereNotNull('published_at')
                    ->orderByDesc('published_at')
                    ->limit(3)
                    ->get(['title', 'sentiment_label', 'published_at'])
                    ->map(fn (NewsArticle $a) => [
                        'title' => $a->title,
                        'sentiment' => $a->sentiment_label,
                        'published_at' => $a->published_at->toIso8601String(),
                    ])
                    ->values()->all();
            }

            file_put_contents($cachePath, json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            $this->warn('Gagal refresh cache konteks berita (DB mungkin mati): '.$e->getMessage());
        }
    }
}
