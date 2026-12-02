<?php

namespace App\Services\Scheduling;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Pengejar job pasca-pasar yang terlewat (Mac tidur / mati di menit jadwalnya).
 *
 * Latar: scheduler Laravel (dailyAt) hanya cocok di menit persis dan tidak mengejar. Pada 2 Des 2026 Mac tidur
 * 14:31-18:23, sehingga fetch-history 15:10, arsip intraday 16:15/16:25, dan forward-basket 17:15 tidak berjalan.
 *
 * Cara kerja (dijalankan tiap menit pada sore-malam hari bursa):
 * - Tiap job punya "jatuh tempo" (jam jadwal + jeda aman) dan cek DATA: sudah ada hasil hari ini atau belum.
 *   Bukan penanda "pernah jalan", jadi job yang jalan tapi gagal juga ikut dikejar.
 * - Hanya job yang aman diulang (idempoten) dan bermakna bila telat. Alert/Telegram yang sensitif waktu
 *   (scan BSJP, broadcast sore, trailing alert) SENGAJA tidak dikejar: alert basi lebih buruk daripada tidak ada.
 * - Selain fetch-history, job hanya dikejar bila harga harian hari ini sudah ada (hari libur bursa = tidak ada data,
 *   jadi tidak membuang waktu memanggil Yahoo berkali-kali).
 * - Maksimal 3 percobaan per job per hari, berjarak minimal 30 menit. Status di storage/app/scheduler_catchup/{tanggal}.json.
 */
class PostMarketCatchUpService
{
    public const MAX_ATTEMPTS = 3;

    public const RETRY_GAP_MIN = 30;

    public const MIN_COVERAGE = 0.8;

    /** @var (callable(string): int)|null */
    private $runner;

    /** @param (callable(string): int)|null $runner untuk tes: menggantikan Artisan::call */
    public function __construct(?callable $runner = null)
    {
        $this->runner = $runner;
    }

    /** @return list<array{key: string, command: string, due: string, needs_daily: bool, after?: string}> */
    public function jobs(): array
    {
        return [
            ['key' => 'fetch-history', 'command' => 'stocks:fetch-history --days=1', 'due' => '15:30', 'needs_daily' => false],
            ['key' => 'archive-15m', 'command' => 'stocks:archive-intraday --days=5', 'due' => '16:35', 'needs_daily' => true],
            ['key' => 'archive-5m', 'command' => 'stocks:archive-intraday --days=5 --interval=5m', 'due' => '16:45', 'needs_daily' => true],
            // tanda uji maju butuh bar 5m hari ini; dijalankan setiap kali arsip 5m dikejar (idempoten)
            ['key' => 'sync-forward-marks', 'command' => 'trades:sync-forward-marks', 'due' => '16:45', 'needs_daily' => true, 'after' => 'archive-5m'],
            // job asli 18:30 bisa menunggu bar final s/d ~40 menit, beri jeda sampai 19:20
            ['key' => 'forward-basket', 'command' => 'research:forward-basket', 'due' => '19:20', 'needs_daily' => true],
        ];
    }

    /** @return list<array{key: string, action: string, detail: string}> */
    public function run(?Carbon $now = null, bool $dryRun = false): array
    {
        $now = ($now ?? Carbon::now('Asia/Jakarta'))->copy()->setTimezone('Asia/Jakarta');
        $date = $now->toDateString();
        $report = [];
        if ($now->isWeekend()) {
            return $report;
        }

        $state = $this->loadState($date);
        $dailyReady = $this->dailyDataPresent($date);
        $ranThisTick = [];

        foreach ($this->jobs() as $job) {
            $key = $job['key'];
            if ($now->format('H:i') < $job['due']) {
                continue;
            }

            if (isset($job['after'])) {
                if (! in_array($job['after'], $ranThisTick, true)) {
                    continue;
                }
            } elseif ($this->isDone($key, $date)) {
                continue;
            }

            if ($job['needs_daily'] && ! $dailyReady) {
                $report[] = ['key' => $key, 'action' => 'tunggu', 'detail' => 'harga harian hari ini belum ada (libur bursa / fetch-history belum berhasil)'];

                continue;
            }

            $s = $state[$key] ?? ['attempts' => 0, 'last' => null, 'exit' => null];
            if (! isset($job['after'])) {
                if ($s['attempts'] >= self::MAX_ATTEMPTS) {
                    continue;   // sudah menyerah hari ini, dicatat saat percobaan terakhir
                }
                if ($s['last'] && Carbon::parse($s['last'])->diffInMinutes($now, true) < self::RETRY_GAP_MIN) {
                    continue;
                }
            }

            if ($dryRun) {
                $report[] = ['key' => $key, 'action' => 'akan-dikejar', 'detail' => $job['command']];

                continue;
            }

            $exit = $this->execute($job['command']);
            $s = ['attempts' => $s['attempts'] + 1, 'last' => $now->toIso8601String(), 'exit' => $exit];
            $state[$key] = $s;
            $this->saveState($date, $state);
            $ranThisTick[] = $key;

            if ($key === 'fetch-history') {
                $dailyReady = $this->dailyDataPresent($date);
            }
            $done = isset($job['after']) ? $exit === 0 : $this->isDone($key, $date);
            $report[] = ['key' => $key, 'action' => $done ? 'dikejar-berhasil' : 'dikejar-belum-lengkap',
                'detail' => "{$job['command']} (exit {$exit}, percobaan {$s['attempts']}/".self::MAX_ATTEMPTS.')'];
        }

        return $report;
    }

    public function isDone(string $key, string $date): bool
    {
        return match ($key) {
            'fetch-history' => $this->dailyDataPresent($date),
            'archive-15m' => $this->intradayComplete('15m', $date),
            'archive-5m' => $this->intradayComplete('5m', $date),
            'forward-basket' => $this->basketLogged($date),
            default => false,
        };
    }

    /** Harga harian hari ini ada untuk >= 80% saham dibanding hari bursa sebelumnya. */
    public function dailyDataPresent(string $date): bool
    {
        $q = fn () => DB::table('stock_prices')->where('interval_type', '1d')->where('source', '<>', 'seed');
        $today = $q()->whereDate('price_date', $date)->count();
        if ($today === 0) {
            return false;
        }
        $prevDate = $q()->whereDate('price_date', '<', $date)->max('price_date');
        $prev = $prevDate ? $q()->whereDate('price_date', $prevDate)->count() : 0;

        return $prev === 0 || $today >= self::MIN_COVERAGE * $prev;
    }

    /** Bar penutupan sesi 2 hari ini sudah diarsip (bar terakhir >= 15:45). */
    public function intradayComplete(string $interval, string $date): bool
    {
        return DB::table('intraday_prices')->where('interval', $interval)
            ->where('bar_time', '>=', $date.' 15:45:00')->where('bar_time', '<', $date.' 23:59:59')->exists();
    }

    /** Log forward basket (append-only) sudah memuat data_date hari ini. */
    public function basketLogged(string $date): bool
    {
        $path = storage_path('app/forward_basket/log.jsonl');
        if (! File::exists($path)) {
            return false;
        }
        $tail = $this->tail($path, 16384);

        return str_contains($tail, '"data_date": "'.$date.'"') || str_contains($tail, '"data_date":"'.$date.'"');
    }

    private function execute(string $command): int
    {
        if ($this->runner) {
            return ($this->runner)($command);
        }
        try {
            return Artisan::call($command);
        } catch (\Throwable $e) {
            report($e);

            return 1;
        }
    }

    private function statePath(string $date): string
    {
        return storage_path("app/scheduler_catchup/{$date}.json");
    }

    /** @return array<string, array{attempts: int, last: ?string, exit: ?int}> */
    private function loadState(string $date): array
    {
        $p = $this->statePath($date);

        return File::exists($p) ? (array) json_decode(File::get($p), true) : [];
    }

    /** @param array<string, mixed> $state */
    private function saveState(string $date, array $state): void
    {
        File::ensureDirectoryExists(dirname($this->statePath($date)));
        File::put($this->statePath($date), json_encode($state, JSON_PRETTY_PRINT));
    }

    private function tail(string $path, int $bytes): string
    {
        $size = filesize($path) ?: 0;
        $fh = fopen($path, 'rb');
        fseek($fh, max(0, $size - $bytes));
        $s = (string) stream_get_contents($fh);
        fclose($fh);

        return $s;
    }
}
