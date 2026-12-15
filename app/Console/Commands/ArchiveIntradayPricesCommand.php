<?php

namespace App\Console\Commands;

use App\Models\Stock;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Simpan bar intraday (15m) Yahoo Finance ke tabel intraday_prices secara idempotent (upsert).
 *
 * Dijalankan harian dengan jendela beberapa hari ke belakang, sehingga kalau sistem sempat mati
 * beberapa hari, run berikutnya otomatis menambal hari yang terlewat (selama masih < 60 hari).
 */
class ArchiveIntradayPricesCommand extends Command
{
    protected $signature = 'stocks:archive-intraday
        {--days=10 : Jendela hari kalender ke belakang (maks 60, batas Yahoo untuk 5m/15m)}
        {--interval=15m : Interval bar Yahoo (5m/15m/30m/60m)}
        {--stock=* : Batasi ke kode saham tertentu}
        {--no-index : Jangan ikut arsipkan IHSG (^JKSE, disimpan sebagai COMPOSITE)}
        {--concurrency=5 : Jumlah permintaan Yahoo paralel (20 sebelumnya sering kena throttle)}
        {--retries=3 : Ulangi saham yang gagal sampai sekian putaran (jeda membesar, paralel dikecilkan)}
        {--repair : Hanya ambil saham yang barnya tidak lengkap di hari-hari jendela ini}';

    protected $description = 'Arsipkan bar intraday (default 15 menit) semua saham aktif + IHSG ke tabel intraday_prices';

    public function handle(): int
    {
        if (! Schema::hasTable('intraday_prices')) {
            $this->error('Tabel intraday_prices belum ada. Jalankan: php artisan migrate');

            return self::FAILURE;
        }

        $interval = (string) $this->option('interval');
        // Batas riwayat Yahoo: 1m hanya 7 hari, 5m/15m/30m 60 hari.
        $days = min($interval === '1m' ? 7 : 60, max(1, (int) $this->option('days')));
        $concurrency = max(1, min(20, (int) $this->option('concurrency')));
        $retries = max(0, (int) $this->option('retries'));
        $codes = collect((array) $this->option('stock'))
            ->map(fn ($c) => strtoupper(trim((string) $c)))
            ->filter()
            ->values();

        $symbols = Stock::query()
            ->where('is_active', true)
            ->when($codes->isNotEmpty(), fn ($q) => $q->whereIn('code', $codes->all()))
            ->orderBy('code')
            ->get()
            ->mapWithKeys(fn (Stock $s) => [$s->code => trim((string) ($s->yahoo_symbol ?: $s->code.'.JK'))])
            ->all();

        if (! $this->option('no-index') && $codes->isEmpty()) {
            $symbols['COMPOSITE'] = '^JKSE';
        }

        if ($this->option('repair')) {
            $symbols = $this->onlyIncomplete($symbols, $interval, $days);
            if ($symbols === []) {
                $this->info("Repair {$interval}: semua saham lengkap di jendela {$days} hari, tidak ada yang diambil.");

                return self::SUCCESS;
            }
        }

        $total = count($symbols);
        $totalBars = 0;
        $pending = $symbols;
        $round = 0;

        while ($pending !== [] && $round <= $retries) {
            if ($round > 0) {
                $this->warn('Putaran ulang '.$round.': '.count($pending).' simbol gagal, jeda '.(2 ** $round).' dtk, paralel '.max(1, intdiv($concurrency, $round + 1)));
                sleep(2 ** $round);
            }
            $width = $round === 0 ? $concurrency : max(1, intdiv($concurrency, $round + 1));
            $failed = [];

            foreach (array_chunk($pending, $width, true) as $chunk) {
                $responses = Http::pool(fn ($pool) => collect($chunk)->map(
                    fn ($symbol, $code) => $pool->as($code)
                        ->withHeaders(['User-Agent' => 'Mozilla/5.0'])
                        ->timeout(20)
                        ->get('https://query1.finance.yahoo.com/v8/finance/chart/'.rawurlencode($symbol), [
                            'interval' => $interval,
                            'range' => $days.'d',
                        ])
                )->values()->all());

                foreach ($chunk as $code => $symbol) {
                    $res = $responses[$code] ?? null;
                    if (! $res instanceof Response || ! $res->successful()) {
                        $failed[$code] = $symbol;

                        continue;
                    }

                    $rows = $this->parseBars($res->json(), $code, $interval);
                    foreach (array_chunk($rows, 500) as $part) {
                        DB::table('intraday_prices')->upsert(
                            $part,
                            ['stock_code', 'interval', 'bar_time'],
                            ['open', 'high', 'low', 'close', 'volume', 'source', 'updated_at']
                        );
                    }
                    $totalBars += count($rows);
                }
                usleep(250_000);   // napas antar kelompok supaya tidak dianggap burst
            }

            $pending = $failed;
            $round++;
        }

        $ok = $total - count($pending);
        $this->info(sprintf(
            'Arsip intraday %s selesai: %d bar dari %d simbol (jendela %d hari).%s',
            $interval,
            $totalBars,
            $ok,
            $days,
            $pending ? ' Gagal: '.implode(', ', array_keys($pending)) : ''
        ));
        if ($total > 0 && $ok / $total < 0.9) {
            $this->warn(sprintf('PERINGATAN cakupan %s %.0f%% (<90%%): %d dari %d simbol gagal.', $interval, 100 * $ok / $total, count($pending), $total));
            \Log::warning('stocks:archive-intraday cakupan rendah', ['interval' => $interval, 'ok' => $ok, 'total' => $total]);
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseBars(?array $json, string $code, string $interval): array
    {
        $result = $json['chart']['result'][0] ?? null;
        $timestamps = $result['timestamp'] ?? [];
        $quote = $result['indicators']['quote'][0] ?? [];
        $now = now('Asia/Jakarta')->toDateTimeString();
        $rows = [];
        $step = $this->intervalSeconds($interval);

        foreach ($timestamps as $i => $ts) {
            // Bar yang masih berjalan (run di tengah sesi) diberi timestamp transaksi terakhir,
            // mis. 11:59:51, bukan awal bar. Bar seperti itu duplikat bar resmi dan tidak pernah
            // tertimpa upsert, jadi dilewati; bar lengkapnya ikut tersimpan di run berikutnya.
            if ($step > 0 && $ts % $step !== 0) {
                continue;
            }

            $o = $quote['open'][$i] ?? null;
            $h = $quote['high'][$i] ?? null;
            $l = $quote['low'][$i] ?? null;
            $c = $quote['close'][$i] ?? null;
            if ($o === null || $h === null || $l === null || $c === null || $c <= 0) {
                continue; // bar kosong (jeda siang / suspensi)
            }

            $rows[] = [
                'stock_code' => $code,
                'interval' => $interval,
                'bar_time' => Carbon::createFromTimestamp($ts, 'Asia/Jakarta')->toDateTimeString(),
                'open' => round((float) $o, 2),
                'high' => round((float) $h, 2),
                'low' => round((float) $l, 2),
                'close' => round((float) $c, 2),
                'volume' => (int) ($quote['volume'][$i] ?? 0),
                'source' => 'yahoo_chart',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }

    /**
     * Mode --repair: simbol yang punya bar kurang dari ambang pada salah satu hari bursa di jendela.
     * Hari bursa = tanggal yang barnya ada di >=50% simbol aktif; ambang = ~80% jumlah bar penuh sehari.
     *
     * @param  array<string, string>  $symbols
     * @return array<string, string>
     */
    private function onlyIncomplete(array $symbols, string $interval, int $days): array
    {
        $perDay = match ($interval) {
            '1m' => 280, '5m' => 60, '15m' => 20, '30m' => 10, default => 4,
        };
        $since = now('Asia/Jakarta')->subDays($days)->startOfDay()->toDateTimeString();
        $rows = DB::table('intraday_prices')
            ->where('interval', $interval)->where('bar_time', '>=', $since)
            ->selectRaw('stock_code, DATE(bar_time) as d, COUNT(*) as n')->groupBy('stock_code', 'd')->get();

        $perDate = [];
        foreach ($rows as $r) {
            $perDate[$r->d][$r->stock_code] = (int) $r->n;
        }
        $tradingDays = array_keys(array_filter($perDate, fn ($stocks) => count($stocks) >= max(1, count($symbols)) * 0.5));
        if ($tradingDays === []) {
            return $symbols;
        }

        return array_filter($symbols, function ($symbol, $code) use ($tradingDays, $perDate, $perDay) {
            foreach ($tradingDays as $d) {
                if (($perDate[$d][$code] ?? 0) < $perDay) {
                    return true;
                }
            }

            return false;
        }, ARRAY_FILTER_USE_BOTH);
    }

    private function intervalSeconds(string $interval): int
    {
        if (preg_match('/^(\d+)(m|h)$/', $interval, $m)) {
            return (int) $m[1] * ($m[2] === 'h' ? 3600 : 60);
        }

        return 0;
    }
}
