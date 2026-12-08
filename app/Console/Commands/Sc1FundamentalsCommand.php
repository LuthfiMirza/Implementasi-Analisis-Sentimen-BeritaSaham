<?php

namespace App\Console\Commands;

use App\Services\Stocks\StockScreenerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * SC1: ambil fundamental semua kode di tabel stocks via scripts/sc1_fetch_fundamentals.py.
 *
 * Aturan wajib:
 * - Default --dry-run (hanya menulis cache di storage/app/sc1/, tidak menyentuh DB).
 * - Mode tulis hanya dengan --write (dan semua kolom SC1 harus sudah di-migrate).
 * - TIDAK mengubah is_active.
 * - Angka yang tidak tersedia disimpan NULL (tidak mempertahankan angka lama, tidak menebak).
 * - Menghitung ulang PER & PBV terhadap close IDX terbaru bila tersedia (agar selaras dengan harga IDX).
 */
class Sc1FundamentalsCommand extends Command
{
    public const SOURCE = 'yfinance_sc1';

    public const SC1_REQUIRED_COLUMNS = [
        'screener_sector',
        'roa',
        'npm',
        'fundamentals_source',
        'financial_report_date',
        'financial_currency',
        'fundamentals_fx_rate',
        'fundamentals_flags',
    ];

    protected $signature = 'stocks:sc1-fundamentals
        {--write : Benar-benar menulis ke tabel stocks (default: dry-run, hanya tulis cache)}
        {--dry-run : Eksplisit dry-run (default)}
        {--code=* : Batasi ke kode tertentu}
        {--limit=0 : Batasi jumlah kode (0 = semua)}
        {--workers=3 : Jumlah worker paralel skrip Python}
        {--resume : Lanjutkan cache yang ada (hanya ambil ulang kode yang belum ada / error)}
        {--cache= : Path cache JSONL (default storage/app/sc1/fundamentals_cache.jsonl)}
        {--use-cache : Pakai cache JSONL yang sudah ada tanpa memanggil Yahoo ulang}
        {--python= : Interpreter Python (default env PYTHON_BINARY / python3)}
        {--script= : Skrip pengambil (default scripts/sc1_fetch_fundamentals.py)}
        {--timeout=3600 : Batas waktu proses Python (detik)}
        {--max-error-pct=20 : Batalkan --write bila persentase kode gagal diambil melebihi ini}';

    protected $description = 'SC1: ambil fundamental semua saham dari yfinance (default dry-run ke storage/app/sc1/)';

    public function handle(): int
    {
        $write = (bool) $this->option('write') && ! $this->option('dry-run');

        $query = DB::table('stocks')->orderBy('code');
        $filterCodes = array_values(array_filter(array_map(
            fn ($c) => strtoupper(trim((string) $c)),
            (array) $this->option('code')
        )));
        if ($filterCodes !== []) {
            $query->whereIn('code', $filterCodes);
        }
        if ((int) $this->option('limit') > 0) {
            $query->limit((int) $this->option('limit'));
        }

        $codes = $query->pluck('code')->map(fn ($c) => strtoupper(trim((string) $c)))->values()->all();
        if ($codes === []) {
            $this->warn('Tidak ada kode saham yang cocok di tabel stocks.');

            return self::SUCCESS;
        }

        $cache = (string) ($this->option('cache') ?: storage_path('app/sc1/fundamentals_cache.jsonl'));
        $cacheDir = dirname($cache);
        if (! is_dir($cacheDir)) {
            mkdir($cacheDir, 0775, true);
        }

        if (! $this->option('use-cache')) {
            $python = (string) ($this->option('python') ?: env('PYTHON_BINARY', 'python3'));
            $script = (string) ($this->option('script') ?: base_path('scripts/sc1_fetch_fundamentals.py'));
            $codesFile = $cache.'.codes';
            file_put_contents($codesFile, implode("\n", $codes)."\n");

            $this->info(($write ? '[WRITE]' : '[DRY-RUN]').' Mengambil fundamental '.count($codes).' kode ke '.$cache.' ...');
            $cmd = [
                $python,
                $script,
                '--codes-file', $codesFile,
                '--out', $cache,
                '--workers', (string) max(1, (int) $this->option('workers')),
            ];
            if ($this->option('resume')) {
                $cmd[] = '--resume';
            }
            $proc = new Process($cmd);
            $proc->setTimeout(max(30, (int) $this->option('timeout')));
            $proc->run();
            @unlink($codesFile);

            $outText = trim($proc->getOutput().$proc->getErrorOutput());
            if ($outText !== '') {
                $this->line($outText);
            }
            if (! $proc->isSuccessful()) {
                $this->error('Skrip pengambil fundamental gagal (exit '.($proc->getExitCode() ?? 1).').');

                return self::FAILURE;
            }
        }

        if (! is_file($cache)) {
            $this->error('File cache tidak ditemukan: '.$cache);

            return self::FAILURE;
        }

        $rows = $this->readJsonl($cache);
        $idxCloses = $this->latestIdxCloses();

        $metrics = ['per', 'pbv', 'roe', 'roa', 'der', 'npm', 'eps', 'book_value_per_share', 'dividend_yield', 'screener_sector', 'financial_report_date'];
        $coverage = array_fill_keys($metrics, 0);
        $errorCount = 0;
        $nonIdrCount = 0;
        $flaggedCount = 0;
        $prepared = [];

        foreach ($codes as $code) {
            $r = $rows[$code] ?? ['code' => $code, 'error' => 'missing_in_cache', 'flags' => ['missing_in_cache']];
            $hasError = isset($r['error']);
            if ($hasError) {
                $errorCount++;
            }

            $flags = array_values(array_unique(array_map('strval', (array) ($r['flags'] ?? []))));
            $ccy = isset($r['financial_currency']) && $r['financial_currency'] !== '' ? strtoupper((string) $r['financial_currency']) : null;
            if ($ccy !== null && $ccy !== 'IDR') {
                $nonIdrCount++;
            }

            $eps = $this->numOrNull($r['eps'] ?? null);
            $bvps = $this->numOrNull($r['book_value_per_share'] ?? null);
            $per = $this->numOrNull($r['per'] ?? null);
            $pbv = $this->numOrNull($r['pbv'] ?? null);

            // Bila harga penutupan IDX terbaru tersedia dan EPS/BVPS valid, selaraskan PER & PBV dengan close IDX terbaru.
            $idxClose = $idxCloses[$code] ?? null;
            if (! $hasError && $idxClose !== null && $idxClose > 0) {
                if ($eps !== null) {
                    if ($eps > 0) {
                        $candPer = $idxClose / $eps;
                        if ($candPer > 0 && $candPer <= 1000) {
                            $per = round($candPer, 4);
                        } else {
                            $per = null;
                            $flags[] = 'per_idx_out_of_bounds:'.round($candPer, 4);
                        }
                    } else {
                        $per = null;
                    }
                }
                if ($bvps !== null) {
                    if ($bvps > 0) {
                        $candPbv = $idxClose / $bvps;
                        if ($candPbv > 0 && $candPbv <= 200) {
                            $pbv = round($candPbv, 4);
                        } else {
                            $pbv = null;
                            $flags[] = 'pbv_idx_out_of_bounds:'.round($candPbv, 4);
                        }
                    } else {
                        $pbv = null;
                    }
                }
            }

            // EPS/BVPS harus sejalan dengan ROE. Bila bertentangan (trailingEps Yahoo sering salah),
            // tidak diketahui mana yang benar -> EPS, PER, dan ROE disembunyikan.
            $roe = $this->numOrNull($r['roe'] ?? null);
            if ($eps !== null && $bvps !== null && $bvps > 0 && $roe !== null) {
                $implied = $eps / $bvps * 100;
                if (max(abs($implied), abs($roe)) >= 3) {
                    $ratio = $roe != 0.0 ? $implied / $roe : 0.0;
                    if ($ratio < 0.4 || $ratio > 2.5) {
                        $flags[] = 'eps_roe_inconsistent:'.round($implied, 1).'_vs_'.round($roe, 1);
                        $eps = $per = $roe = null;
                    }
                }
            }

            $flags = array_values(array_unique($flags));
            if ($flags !== []) {
                $flaggedCount++;
            }

            $payload = [
                'screener_sector' => (! $hasError && ! empty($r['sector'])) ? (string) $r['sector'] : null,
                'per' => $hasError ? null : $per,
                'pbv' => $hasError ? null : $pbv,
                'roe' => $hasError ? null : $roe,
                'roa' => $hasError ? null : $this->numOrNull($r['roa'] ?? null),
                'der' => $hasError ? null : $this->numOrNull($r['der'] ?? null),
                'npm' => $hasError ? null : $this->numOrNull($r['npm'] ?? null),
                'eps' => $hasError ? null : $eps,
                'book_value_per_share' => $hasError ? null : $bvps,
                'dividend_yield' => $hasError ? null : $this->numOrNull($r['dividend_yield'] ?? null),
                'fundamentals_updated_at' => ! empty($r['fetched_at']) ? (string) $r['fetched_at'] : now()->toDateString(),
                'fundamentals_source' => self::SOURCE,
                'financial_report_date' => (! $hasError && ! empty($r['financial_report_date'])) ? (string) $r['financial_report_date'] : null,
                'financial_currency' => $ccy,
                'fundamentals_fx_rate' => $this->numOrNull($r['fx_rate'] ?? null),
                'fundamentals_flags' => $flags !== [] ? json_encode($flags, JSON_UNESCAPED_UNICODE) : null,
            ];

            foreach ($metrics as $m) {
                if ($payload[$m] !== null && $payload[$m] !== '') {
                    $coverage[$m]++;
                }
            }
            $prepared[$code] = $payload;
        }

        $total = count($codes);
        $this->info(($write ? '[WRITE]' : '[DRY-RUN]')." Total kode: {$total} | gagal ambil: {$errorCount} | laporan non-IDR: {$nonIdrCount} | punya catatan/flag: {$flaggedCount}");
        $this->table(
            ['Kolom', 'Terisi', 'Kosong (NULL)', 'Cakupan'],
            array_map(
                fn (string $m) => [
                    $m,
                    $coverage[$m],
                    $total - $coverage[$m],
                    sprintf('%.1f%%', $total > 0 ? ($coverage[$m] / $total) * 100 : 0),
                ],
                $metrics
            )
        );

        $missingCols = $this->missingSc1Columns();
        if (! $write) {
            $this->line('Dry-run: database tidak disentuh. Pakai --write untuk menulis ke tabel stocks.');
            if ($missingCols !== []) {
                $this->warn('Kolom SC1 yang belum di-migrate: '.implode(', ', $missingCols));
            }

            return self::SUCCESS;
        }

        $maxErrorPct = (float) $this->option('max-error-pct');
        if ($total > 0 && $errorCount * 100 / $total > $maxErrorPct) {
            $this->error("{$errorCount} dari {$total} kode gagal diambil (> {$maxErrorPct}%). Database tidak diubah agar angka lama tidak tertimpa kosong.");

            return self::FAILURE;
        }

        if ($missingCols !== []) {
            $this->error('Kolom SC1 belum lengkap di tabel stocks ('.implode(', ', $missingCols).'). Jalankan migration SC1 dulu.');

            return self::FAILURE;
        }

        $now = now();
        $updated = 0;
        foreach ($prepared as $code => $payload) {
            // Hanya perbarui kolom fundamental & screener_sector (TIDAK menyentuh is_active, company_name, listed_shares).
            // Kolom `sector` lama tidak disentuh: dipakai penilaian relevansi berita.
            $payload['updated_at'] = $now;
            $updated += DB::table('stocks')->where('code', $code)->update($payload);
        }

        $this->info("Ditulis ke tabel stocks: {$updated} baris diperbarui (is_active tidak diubah).");

        return self::SUCCESS;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readJsonl(string $file): array
    {
        $out = [];
        $fh = @fopen($file, 'r');
        if (! $fh) {
            return $out;
        }
        while (($line = fgets($fh)) !== false) {
            $row = json_decode(trim($line), true);
            if (is_array($row) && ! empty($row['code'])) {
                $out[strtoupper((string) $row['code'])] = $row;
            }
        }
        fclose($fh);

        return $out;
    }

    /**
     * Harga penutupan IDX pada tanggal terbaru masing-masing kode.
     *
     * @return array<string, float>
     */
    private function latestIdxCloses(): array
    {
        if (! Schema::hasTable('idx_daily_summaries')) {
            return [];
        }

        $rows = StockScreenerService::officialEod('idx_daily_summaries as d', 'd.')
            ->joinSub(
                StockScreenerService::officialEod()
                    ->selectRaw('stock_code, MAX(trade_date) as max_date')
                    ->groupBy('stock_code'),
                'm',
                fn ($j) => $j->on('d.stock_code', '=', 'm.stock_code')->on('d.trade_date', '=', 'm.max_date')
            )
            ->where('d.close', '>', 0)
            ->get(['d.stock_code', 'd.close']);

        $out = [];
        foreach ($rows as $r) {
            $out[strtoupper(trim((string) $r->stock_code))] = (float) $r->close;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function missingSc1Columns(): array
    {
        $existing = array_flip(Schema::getColumnListing('stocks'));
        $missing = [];
        foreach (self::SC1_REQUIRED_COLUMNS as $col) {
            if (! isset($existing[$col])) {
                $missing[] = $col;
            }
        }

        return $missing;
    }

    private function numOrNull(mixed $v): ?float
    {
        if ($v === null || $v === '' || is_bool($v) || ! is_numeric($v)) {
            return null;
        }
        $f = (float) $v;

        return (is_nan($f) || is_infinite($f)) ? null : $f;
    }
}
