<?php

namespace App\Console\Commands;

use App\Models\RaporPickLog;
use App\Services\Rapor\RaporCollectorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * SC2 langkah 1: salin pick dari sumber yang sudah ada (HANYA MEMBACA sumbernya).
 * Default --dry-run (tidak menulis ke database; menulis pratinjau JSON ke storage/app/sc2/).
 * Mode tulis ke rapor_pick_logs hanya dengan --write.
 */
class RaporCollectCommand extends Command
{
    protected $signature = 'rapor:collect
        {--write : Benar-benar menulis pick baru ke tabel append-only rapor_pick_logs (default: dry-run)}
        {--dry-run : Eksplisit dry-run (default)}
        {--basket-log= : Override path log JSONL forward_basket}
        {--patterns-log= : Override path log JSONL forward_patterns}
        {--cache= : Path keluaran cache dry-run (default storage/app/sc2/collected_picks.json)}';

    protected $description = 'SC2: kumpulkan pick dari forward_basket, forward_patterns, self_radar, dan bsjp (default dry-run)';

    public function handle(RaporCollectorService $collector): int
    {
        $write = (bool) $this->option('write') && ! $this->option('dry-run');

        $paths = array_filter([
            'forward_basket_path' => $this->option('basket-log') ?: null,
            'forward_patterns_path' => $this->option('patterns-log') ?: null,
        ]);

        $res = $collector->collect($paths);
        $catalog = RaporCollectorService::sourceCatalog();

        $this->info(($write ? '[WRITE]' : '[DRY-RUN]').' Pengumpulan pick Rapor Akurasi (SC2)');
        $tableRows = [];
        foreach ($res['summary_by_source'] as $src => $st) {
            $extra = isset($st['basket_cash_rows']) ? " (baris kas: {$st['basket_cash_rows']})" : '';
            $tableRows[] = [
                $src,
                $catalog[$src]['origin'] ?? $src,
                $st['total'].$extra,
                $st['forward'],
                $st['unverified'],
                $st['new'],
            ];
        }
        $this->table(['Sumber', 'Asal Data', 'Total Unik', 'Forward (<09:00)', 'Tidak Terverifikasi', 'Baru'], $tableRows);
        $this->line('Duplikat / sudah tercatat dilewati: '.$res['duplicates_skipped']);

        $cachePath = (string) ($this->option('cache') ?: storage_path('app/sc2/collected_picks.json'));
        $cacheDir = dirname($cachePath);
        if (! is_dir($cacheDir)) {
            mkdir($cacheDir, 0775, true);
        }
        file_put_contents($cachePath, json_encode([
            'generated_at' => now()->toIso8601String(),
            'summary_by_source' => $res['summary_by_source'],
            'duplicates_skipped' => $res['duplicates_skipped'],
            'candidates' => $res['candidates'],
            'new_candidates' => $res['new_candidates'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $hasTable = Schema::hasTable('rapor_pick_logs');
        if (! $write) {
            $this->line("Dry-run: database tidak disentuh. Pratinjau disimpan ke {$cachePath}.");
            if (! $hasTable) {
                $this->warn('Tabel rapor_pick_logs belum di-migrate.');
            }

            return self::SUCCESS;
        }

        if (! $hasTable) {
            $this->error('Tabel rapor_pick_logs belum ada. Jalankan migration SC2 dulu.');

            return self::FAILURE;
        }

        $chainBefore = RaporPickLog::verifyChain();
        if (! $chainBefore['valid']) {
            $this->error('Rantai hash rapor_pick_logs rusak sebelum penulisan: '.$chainBefore['reason']);

            return self::FAILURE;
        }

        $written = $collector->persistNewCandidates($res['new_candidates']);
        $chainAfter = RaporPickLog::verifyChain();
        $this->info("Ditulis {$written} pick baru. Verifikasi rantai hash ({$chainAfter['checked']} baris): ".($chainAfter['valid'] ? 'VALID' : 'RUSAK'));

        return $chainAfter['valid'] ? self::SUCCESS : self::FAILURE;
    }
}
