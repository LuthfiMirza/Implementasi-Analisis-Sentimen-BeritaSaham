<?php

namespace App\Console\Commands;

use App\Models\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Mengisi salinan harga harian yang dipakai untuk MELAYANI prediksi (semua saham aktif + IHSG) ke
 * config('prediction.serving_data_dir'). Data latih (data/stocks/*.csv, data/IHSG.csv) tidak disentuh.
 * Dibuat setelah ditemukan semua saham diprediksi sama karena fitur model kosong: CSV latih berhenti
 * berbulan-bulan sebelum tanggal acuan, dan sebagian besar saham tidak punya CSV sama sekali.
 */
class RefreshServingPricesCommand extends Command
{
    /** Bar harian hari ini baru dianggap final setelah jam ini (WIB). */
    private const FINAL_AT = [16, 30];

    private const CHUNK = 20;

    protected $signature = 'prediction:refresh-serving-prices
        {--if-stale : Lewati bila penutupan terakhir sudah diambil}
        {--ticker=* : Hanya saham tertentu (IHSG selalu ikut); tidak menandai pengambilan sebagai lengkap}';

    protected $description = 'Segarkan salinan harga harian untuk menghitung fitur prediksi (bukan data latih)';

    public function handle(): int
    {
        $dir = rtrim((string) config('prediction.serving_data_dir'), DIRECTORY_SEPARATOR);
        $metaPath = $dir.DIRECTORY_SEPARATOR.'refresh.json';

        $now = CarbonImmutable::now('Asia/Jakarta');
        $close = $now->setTime(...self::FINAL_AT);
        if ($now->lt($close)) {
            $close = $close->subDay();
        }
        $closeDate = $close->toDateString();

        $meta = is_file($metaPath) ? json_decode((string) file_get_contents($metaPath), true) : null;
        if ($this->option('if-stale') && ($meta['close_date'] ?? '') >= $closeDate) {
            $this->info("Sudah segar untuk penutupan {$closeDate}.");

            return self::SUCCESS;
        }

        $requested = collect($this->option('ticker'))->map(fn ($t) => strtoupper((string) $t))->filter()->values();
        $tickers = Stock::query()->where('is_active', true)
            ->when($requested->isNotEmpty(), fn ($query) => $query->whereIn('code', $requested->all()))
            ->orderBy('code')->pluck('code');
        if ($tickers->isEmpty()) {
            $this->error('Tidak ada saham aktif untuk diambil.');

            return self::FAILURE;
        }

        File::ensureDirectoryExists($dir.DIRECTORY_SEPARATOR.'stocks');
        $before = $close->addDay()->toDateString();

        // IHSG dulu: tanpa IHSG tidak ada regime pasar, dan tidak ada gunanya mengambil sisanya.
        [$indexOk] = $this->fetch(['IHSG=^JKSE'], $dir, 'max', $before);
        if ($indexOk === []) {
            $this->error('IHSG gagal diambil; salinan lama dipertahankan, dicoba lagi pada jadwal berikutnya.');

            return self::FAILURE;
        }

        $rebuilt = [];
        $invalid = [];
        foreach ($tickers->chunk(self::CHUNK) as $chunk) {
            [$ok, $failed] = $this->fetch(
                $chunk->map(fn (string $code): string => "{$code}={$code}.JK")->values()->all(),
                $dir.DIRECTORY_SEPARATOR.'stocks', '5y', $before,
            );
            array_push($rebuilt, ...$ok);
            array_push($invalid, ...$failed);
        }

        $this->info(sprintf('Selesai: %d saham diperbarui, %d gagal%s', count($rebuilt), count($invalid),
            $invalid === [] ? '.' : ': '.implode(', ', $invalid)));

        // Gangguan jaringan massal tidak ditandai selesai, supaya jadwal berikutnya mencoba lagi.
        if (count($rebuilt) * 2 < $tickers->count()) {
            return self::FAILURE;
        }
        if ($requested->isEmpty()) {
            File::put($metaPath, json_encode(['close_date' => $closeDate, 'refreshed_at' => $now->toDateTimeString(),
                'rebuilt' => count($rebuilt), 'failed' => $invalid], JSON_PRETTY_PRINT));
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $series
     * @return array{0: list<string>, 1: list<string>} [berhasil, gagal]
     */
    private function fetch(array $series, string $outputDir, string $period, string $before): array
    {
        $command = [base_path('quant/.venv-fundamentals/bin/python3'), base_path('quant/rebuild_yfinance_ohlcv.py')];
        foreach ($series as $item) {
            array_push($command, '--series', $item);
        }
        array_push($command, '--output-dir', $outputDir, '--period', $period, '--before', $before,
            '--drop-incomplete-rows', '--trim-to-last-gap');

        $result = Process::timeout(600)->run($command);
        $summary = json_decode($result->output(), true);
        if (! is_array($summary['series'] ?? null)) {
            $this->warn('Keluaran pengambil data tidak terbaca: '.mb_substr(trim($result->errorOutput()), -300));

            return [[], array_map(fn (string $item): string => strtok($item, '='), $series)];
        }

        $ok = [];
        $failed = [];
        foreach ($summary['series'] as $row) {
            if (($row['status'] ?? null) === 'rebuilt') {
                $ok[] = (string) $row['name'];
            } else {
                $failed[] = (string) $row['name'];
                $this->warn("Lewati {$row['name']}: ".implode(',', (array) ($row['issues'] ?? [])));
            }
        }

        return [$ok, $failed];
    }
}
