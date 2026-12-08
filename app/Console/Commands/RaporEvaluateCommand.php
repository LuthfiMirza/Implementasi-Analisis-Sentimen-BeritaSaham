<?php

namespace App\Console\Commands;

use App\Services\Rapor\RaporEvaluatorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SC2 langkah 2: evaluasi hasil 1/3/5/10 hari bursa untuk setiap pick.
 * Default --dry-run (tidak menulis ke database; menulis hasil ke storage/app/sc2/evaluations.json).
 * Mode tulis ke rapor_pick_evaluations hanya dengan --write.
 */
class RaporEvaluateCommand extends Command
{
    protected $signature = 'rapor:evaluate
        {--write : Benar-benar menulis hasil evaluasi ke tabel rapor_pick_evaluations (default: dry-run)}
        {--dry-run : Eksplisit dry-run (default)}
        {--from-cache= : Baca daftar pick dari file JSON hasil rapor:collect dry-run}
        {--ihsg-csv=* : Override path berkas CSV IHSG lokal}
        {--out= : Path keluaran JSON evaluasi (default storage/app/sc2/evaluations.json)}';

    protected $description = 'SC2: evaluasi hasil 1/3/5/10 hari bursa dengan return berantai IDX, biaya 0,8%, dan pembanding acak/IHSG (default dry-run)';

    public function handle(RaporEvaluatorService $evaluator): int
    {
        $write = (bool) $this->option('write') && ! $this->option('dry-run');
        $fromCache = $this->option('from-cache');

        $picks = [];
        $originMode = '';

        if ($fromCache) {
            if (! is_file((string) $fromCache)) {
                $this->error("Berkas cache pick tidak ditemukan: {$fromCache}");

                return self::FAILURE;
            }
            $decoded = json_decode((string) file_get_contents((string) $fromCache), true);
            $picks = is_array($decoded['candidates'] ?? null) ? $decoded['candidates'] : [];
            $originMode = "cache {$fromCache}";
        } elseif (Schema::hasTable('rapor_pick_logs')) {
            $picks = DB::table('rapor_pick_logs')
                ->orderBy('id')
                ->get()
                ->map(fn ($r) => (array) $r)
                ->all();
            $originMode = 'tabel rapor_pick_logs';
        } else {
            $defaultCache = storage_path('app/sc2/collected_picks.json');
            if (is_file($defaultCache)) {
                $decoded = json_decode((string) file_get_contents($defaultCache), true);
                $picks = is_array($decoded['candidates'] ?? null) ? $decoded['candidates'] : [];
                $originMode = "cache {$defaultCache} (fallback karena tabel belum di-migrate)";
            } else {
                $this->warn('Tabel rapor_pick_logs belum ada dan cache belum dibuat. Jalankan rapor:collect dulu.');

                return self::SUCCESS;
            }
        }

        $ihsgPaths = array_values(array_filter((array) $this->option('ihsg-csv')));
        $res = $evaluator->evaluatePicks($picks, RaporEvaluatorService::HORIZONS, $ihsgPaths ?: null);

        $this->info(($write ? '[WRITE]' : '[DRY-RUN]')." Evaluasi Rapor Akurasi [{$originMode}] — ".count($picks).' pick x 4 horizon');
        $this->line('Tanggal bursa resmi IDX: '.count($res['trading_dates']).' hari | Tanggal IHSG lokal tersedia: '.$res['ihsg_loaded_dates'].' hari');
        $this->line('Status evaluasi (semua horizon): '.json_encode($res['status_counts']));

        foreach (RaporEvaluatorService::HORIZONS as $h) {
            $sum = RaporEvaluatorService::summarizeBySource($picks, $res['evaluations'], $h);
            $rows = [];
            foreach ($sum as $src => $s) {
                $rows[] = [
                    $src,
                    "{$s['forward_completed']}/{$s['forward_total']}",
                    $s['unverified_total'],
                    $s['sample_sufficient'] ? ($s['win_rate_pct'].'%') : 'sampel belum cukup (<30)',
                    $s['mean_net_pct'] !== null ? sprintf('%+.2f%%', $s['mean_net_pct']) : '—',
                    $s['median_net_pct'] !== null ? sprintf('%+.2f%%', $s['median_net_pct']) : '—',
                    $s['mean_vs_random_pct'] !== null ? sprintf('%+.2f pp', $s['mean_vs_random_pct']) : '—',
                    $s['ci95_low_pct'] !== null ? sprintf('[%+.2f%%, %+.2f%%]', $s['ci95_low_pct'], $s['ci95_high_pct']) : '—',
                ];
            }
            $this->line("--- Horizon {$h} Hari Bursa (hanya pick FORWARD, biaya 0,8%) ---");
            $this->table(['Sumber', 'Selesai/Fwd', 'Tak Terverif.', 'Tingkat Menang', 'Rata-rata Net', 'Median Net', 'vs Acak', 'IK 95%'], $rows);
        }

        $outPath = (string) ($this->option('out') ?: storage_path('app/sc2/evaluations.json'));
        $outDir = dirname($outPath);
        if (! is_dir($outDir)) {
            mkdir($outDir, 0775, true);
        }
        file_put_contents($outPath, json_encode([
            'generated_at' => now()->toIso8601String(),
            'origin' => $originMode,
            'picks_count' => count($picks),
            'status_counts' => $res['status_counts'],
            'summaries' => array_combine(
                RaporEvaluatorService::HORIZONS,
                array_map(fn ($h) => RaporEvaluatorService::summarizeBySource($picks, $res['evaluations'], $h), RaporEvaluatorService::HORIZONS)
            ),
            'evaluations' => $res['evaluations'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        if (! $write) {
            $this->line("Dry-run: database tidak disentuh. Hasil evaluasi disimpan ke {$outPath}.");

            return self::SUCCESS;
        }

        if ($fromCache) {
            $this->error('Mode --write tidak boleh memakai --from-cache; jalankan terhadap tabel rapor_pick_logs.');

            return self::FAILURE;
        }

        if (! Schema::hasTable('rapor_pick_evaluations')) {
            $this->error('Tabel rapor_pick_evaluations belum ada. Jalankan migration SC2 dulu.');

            return self::FAILURE;
        }

        $written = $evaluator->persistEvaluations($res['evaluations']);
        $this->info("Ditulis / diperbarui {$written} baris evaluasi di rapor_pick_evaluations.");

        return self::SUCCESS;
    }
}
