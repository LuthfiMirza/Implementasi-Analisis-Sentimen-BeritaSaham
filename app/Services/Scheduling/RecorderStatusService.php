<?php

namespace App\Services\Scheduling;

use App\Services\System\SchedulerProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Status pencatat bukti uji maju: kapan tiap pencatat terakhir menulis dan apakah ada hari yang bolong.
 *
 * Hanya membaca. Penilaiannya dari DATA yang benar-benar ada, bukan dari "job pernah dijalankan".
 *
 * Aturan status untuk pencatat harian:
 * - ok    : sudah memuat hari bursa terakhir yang lewat jatuh temponya.
 * - warn  : tertinggal 1-2 hari kerja tanpa harga harian (bisa libur bursa, bisa job gagal), atau ada bolong
 *           di 10 hari bursa terakhir.
 * - late  : tertinggal hari yang bursanya buka, tertinggal >= 3 hari kerja, atau belum pernah menulis.
 * Kalender libur bursa tidak tersedia, jadi hari bursa = hari yang harga hariannya ada.
 */
class RecorderStatusService
{
    private const LOOKBACK_DAYS = 30;

    private const HOLE_WINDOW = 10;

    private const LOG_TAIL_BYTES = 3_000_000;

    private const NEWS_WARN_HOURS = 24;

    private const NEWS_LATE_HOURS = 72;

    public function __construct(private SchedulerProbe $scheduler) {}

    /**
     * @return array{checked_at: string, overall: string, late: int, warn: int,
     *     rows: list<array{key: string, label: string, status: string, last: string, note: string}>}
     */
    public function report(?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone('Asia/Jakarta');
        $since = $now->subDays(self::LOOKBACK_DAYS)->toDateString();
        $traded = $this->priceDates($since);
        $paths = config('recorders.paths');

        $rows = [
            $this->schedulerRow($now),
            $this->dailyRow('prices', 'Harga harian', '15:40', $traded, $traded, $now, false),
            $this->dailyRow('intraday_15m', 'Arsip intraday 15 menit', '16:50', $this->intradayDates('15m', $since), $traded, $now),
            $this->dailyRow('intraday_5m', 'Arsip intraday 5 menit', '17:00', $this->intradayDates('5m', $since), $traded, $now),
            $this->dailyRow('idx_summary', 'Ringkasan IDX (arus asing)', '19:30', $this->idxDates($since), $traded, $now),
            $this->dailyRow('prediction_log', 'Tebakan harian model', '20:00', $this->predictionDates(), $traded, $now),
            $this->dailyRow('basket', 'Keranjang momentum (paper)', '20:00', $this->basketDates($paths['basket_log']), $traded, $now),
            // Dua berkas ini hanya menyimpan keadaan terbaru, jadi bolong di masa lalu tidak bisa diperiksa.
            $this->dailyRow('patterns', 'Pola hijau (paper)', '20:00', $this->latestDate($paths['patterns_latest']), $traded, $now, false),
            $this->dailyRow('patterns_stop', 'Uji stop pola (paper)', '20:00', $this->latestDate($paths['patterns_stop_latest']), $traded, $now, false),
            $this->newsRow($now),
        ];

        $late = count(array_filter($rows, fn (array $r) => $r['status'] === 'late'));
        $warn = count(array_filter($rows, fn (array $r) => $r['status'] === 'warn'));

        return [
            'checked_at' => $now->format('d M H:i'),
            'overall' => $late > 0 ? 'late' : ($warn > 0 ? 'warn' : 'ok'),
            'late' => $late,
            'warn' => $warn,
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<string>  $recorded  tanggal Y-m-d yang punya catatan
     * @param  list<string>  $traded  tanggal Y-m-d yang bursanya buka (harga harian ada)
     * @return array{key: string, label: string, status: string, last: string, note: string}
     */
    private function dailyRow(string $key, string $label, string $due, array $recorded, array $traded, CarbonImmutable $now, bool $checkHoles = true): array
    {
        sort($recorded);
        $last = $recorded === [] ? null : $recorded[count($recorded) - 1];
        if ($last === null) {
            return $this->row($key, $label, 'late', '-', 'Belum ada catatan dalam '.self::LOOKBACK_DAYS.' hari.');
        }

        $missed = $this->weekdaysBetween($last, $this->expectedDate($due, $now));
        if ($missed !== []) {
            $missedTraded = array_values(array_intersect($missed, $traded));
            if ($missedTraded !== []) {
                return $this->row($key, $label, 'late', $this->human($last), 'Tertinggal: '.$this->list($missedTraded).' (bursa buka).');
            }
            if (count($missed) >= 3) {
                return $this->row($key, $label, 'late', $this->human($last), 'Tertinggal '.count($missed).' hari kerja.');
            }

            return $this->row($key, $label, 'warn', $this->human($last), 'Belum ada untuk '.$this->list($missed).'; bisa libur bursa, bisa job gagal.');
        }

        if ($checkHoles) {
            $window = array_slice($traded, -self::HOLE_WINDOW);
            $holes = array_values(array_filter($window, fn (string $d) => $d >= $recorded[0] && $d < $last && ! in_array($d, $recorded, true)));
            if ($holes !== []) {
                return $this->row($key, $label, 'warn', $this->human($last), 'Bolong: '.$this->list($holes).'.');
            }
        }

        return $this->row($key, $label, 'ok', $this->human($last), '');
    }

    private function schedulerRow(CarbonImmutable $now): array
    {
        $last = $this->scheduler->lastRunAt()?->setTimezone('Asia/Jakarta');
        $fresh = $last !== null && $last->diffInSeconds($now, true) <= SchedulerProbe::STALE_AFTER_SECONDS;

        return $this->row('scheduler', 'Penjadwal (cron)', $fresh ? 'ok' : 'late', $last?->format('d M H:i') ?? '-',
            $fresh ? '' : 'Tidak jalan dalam 3 menit terakhir; semua pencatat ikut berhenti.');
    }

    private function newsRow(CarbonImmutable $now): array
    {
        $value = DB::table('news_articles')->max('created_at');
        if (! $value) {
            return $this->row('news', 'Berita masuk', 'late', '-', 'Belum ada berita.');
        }
        $last = CarbonImmutable::parse($value, config('app.timezone'))->setTimezone('Asia/Jakarta');
        $hours = (int) $last->diffInHours($now, true);
        $status = $hours >= self::NEWS_LATE_HOURS ? 'late' : ($hours >= self::NEWS_WARN_HOURS ? 'warn' : 'ok');

        return $this->row('news', 'Berita masuk', $status, $last->format('d M H:i'), $status === 'ok' ? '' : "Tidak ada berita baru selama {$hours} jam.");
    }

    /** Hari dengan harga harian untuk >= 80% saham dibanding hari sebelumnya (sama dengan pengejar job). */
    private function priceDates(string $since): array
    {
        $counts = [];
        $rows = DB::table('stock_prices')->where('interval_type', '1d')->where('source', '<>', 'seed')
            ->where('price_date', '>=', $since)
            ->selectRaw('DATE(price_date) as d, COUNT(*) as n')->groupByRaw('DATE(price_date)')->orderBy('d')->get();
        $previous = 0;
        foreach ($rows as $row) {
            if ($previous === 0 || $row->n >= PostMarketCatchUpService::MIN_COVERAGE * $previous) {
                $counts[] = (string) $row->d;
                $previous = (int) $row->n;
            }
        }

        return $counts;
    }

    /** Hari yang bar penutupan sesi 2 (>= 15:45) sudah diarsip. */
    private function intradayDates(string $interval, string $since): array
    {
        return DB::table('intraday_prices')->where('interval', $interval)->where('bar_time', '>=', $since)
            ->whereRaw("TIME(bar_time) >= '15:45:00'")
            ->selectRaw('DISTINCT DATE(bar_time) as d')->pluck('d')->map(fn ($d) => (string) $d)->all();
    }

    /** Hanya data resmi IDX; isian sementara Yahoo tidak memuat arus asing. */
    private function idxDates(string $since): array
    {
        return DB::table('idx_daily_summaries')->where('source', '<>', 'yahoo_live_sync')->where('trade_date', '>=', $since)
            ->selectRaw('DISTINCT DATE(trade_date) as d')->pluck('d')->map(fn ($d) => (string) $d)->all();
    }

    /** Hanya tebakan tepat waktu; entri terlambat tidak dihitung sebagai bukti. */
    private function predictionDates(): array
    {
        $dates = [];
        foreach ($this->tailLines((string) config('prediction.log_path')) as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry) && ($entry['status'] ?? null) === 'ok' && ! ($entry['late'] ?? false) && isset($entry['feature_date'])) {
                $dates[$entry['feature_date']] = true;
            }
        }

        return array_keys($dates);
    }

    private function basketDates(string $path): array
    {
        $dates = [];
        foreach ($this->tailLines($path) as $line) {
            if (preg_match('/"data_date":\s*"(\d{4}-\d{2}-\d{2})"/', $line, $m)) {
                $dates[$m[1]] = true;
            }
        }

        return array_keys($dates);
    }

    private function latestDate(string $path): array
    {
        $data = File::exists($path) ? json_decode(File::get($path), true) : null;

        return is_array($data) && is_string($data['data_date'] ?? null) ? [$data['data_date']] : [];
    }

    private function tailLines(string $path): array
    {
        if (! File::exists($path)) {
            return [];
        }
        $size = filesize($path) ?: 0;
        $handle = fopen($path, 'rb');
        fseek($handle, max(0, $size - self::LOG_TAIL_BYTES));
        if ($size > self::LOG_TAIL_BYTES) {
            fgets($handle); // buang baris yang terpotong
        }
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return array_values(array_filter(explode("\n", $content)));
    }

    /** Hari kerja terakhir yang jam jatuh temponya sudah lewat. */
    private function expectedDate(string $due, CarbonImmutable $now): string
    {
        $day = $now->format('H:i') >= $due ? $now : $now->subDay();
        while ($day->isWeekend()) {
            $day = $day->subDay();
        }

        return $day->toDateString();
    }

    /** @return list<string> hari kerja sesudah $after sampai $until */
    private function weekdaysBetween(string $after, string $until): array
    {
        $days = [];
        for ($d = CarbonImmutable::parse($after)->addDay(); $d->toDateString() <= $until; $d = $d->addDay()) {
            if (! $d->isWeekend()) {
                $days[] = $d->toDateString();
            }
        }

        return $days;
    }

    private function human(string $date): string
    {
        return CarbonImmutable::parse($date)->format('d M');
    }

    private function list(array $dates): string
    {
        $shown = implode(', ', array_map(fn (string $d) => $this->human($d), array_slice($dates, -3)));

        return count($dates) > 3 ? $shown.' dan '.(count($dates) - 3).' hari lain' : $shown;
    }

    private function row(string $key, string $label, string $status, string $last, string $note): array
    {
        return compact('key', 'label', 'status', 'last', 'note');
    }
}
