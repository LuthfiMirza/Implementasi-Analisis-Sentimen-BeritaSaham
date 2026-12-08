<?php

namespace App\Console\Commands;

use App\Services\News\NewsEffectStudyService;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * SC3: studi efek berita. Hanya membaca database; hasil ditulis ke storage/app/sc3/.
 * Aturan dikunci di docs/research/SC3_PROTOCOL.md.
 */
class NewsSc3EffectCommand extends Command
{
    protected $signature = 'news:sc3-effect
        {--out= : File hasil (default storage/app/sc3/results.json)}
        {--commodities= : File harga komoditas (default storage/app/sc3/commodities.json)}
        {--no-fetch : Jangan ambil ulang harga komoditas}';

    protected $description = 'SC3: ukur efek berita ke harga (event study), mood harian, dan korelasi komoditas';

    public function handle(NewsEffectStudyService $study): int
    {
        $out = (string) ($this->option('out') ?: self::resultPath());
        $commodityFile = (string) ($this->option('commodities') ?: storage_path('app/sc3/commodities.json'));

        foreach ([dirname($out), dirname($commodityFile)] as $dir) {
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }

        if (! $this->option('no-fetch')) {
            $p = new Process([(string) env('PYTHON_BINARY', 'python3'), base_path('scripts/sc3_fetch_commodities.py'), '--out', $commodityFile]);
            $p->setTimeout(300);
            $p->run();
            $this->line(trim($p->getOutput().$p->getErrorOutput()));
            if (! $p->isSuccessful()) {
                $this->warn('Harga komoditas gagal diambil; memakai file lama bila ada.');
            }
        }

        $commodity = is_file($commodityFile) ? json_decode((string) file_get_contents($commodityFile), true) : null;
        $result = $study->runStudy(is_array($commodity) ? $commodity : null);
        file_put_contents($out, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        $this->info('Artikel: '.json_encode($result['article_stats']));
        $this->info('Kejadian: '.json_encode($result['event_stats']));
        $rows = [];
        foreach (array_merge($result['overall_groups'], $result['sector_groups']) as $g) {
            foreach ($g['windows'] as $w => $d) {
                $rows[] = [$g['label'], $w, $d['n'], $d['mean_ar_pct'], $d['placebo_mean_ar_pct'], $d['p_holm'], $d['first_half_mean_ar_pct'], $d['second_half_mean_ar_pct'], $d['verdict']];
            }
        }
        $this->table(['Kelompok', 'Hari', 'N', 'AR %', 'Placebo %', 'p Holm', 'Awal', 'Akhir', 'Vonis'], $rows);
        foreach ($result['commodities']['pairs'] as $c) {
            $this->line("{$c['commodity_name']}: r hari sama {$c['same_day_r']} (n={$c['same_day_n']}), lag-1 {$c['lag1_r']} (n={$c['lag1_n']})");
        }
        $this->info('Disimpan ke '.$out);

        return self::SUCCESS;
    }

    public static function resultPath(): string
    {
        return storage_path('app/sc3/results.json');
    }
}
