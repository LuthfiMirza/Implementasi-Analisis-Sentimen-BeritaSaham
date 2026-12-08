<?php

namespace App\Console\Commands;

use App\Services\Radar\AraRadarService;
use Illuminate\Console\Command;

/**
 * SC4: Radar ARA. Hanya membaca database; hasil ditulis ke storage/app/sc4/.
 * Aturan dikunci di docs/research/SC4_PROTOCOL.md.
 */
class RadarSc4AraCommand extends Command
{
    protected $signature = 'radar:sc4-ara {--out= : File hasil (default storage/app/sc4/results.json)}';

    protected $description = 'SC4: tampilkan ringkasan radar ARA dan ukur kejadian masa lalu vs tingkat dasar';

    public function handle(AraRadarService $service): int
    {
        $out = (string) ($this->option('out') ?: self::resultPath());
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0775, true);
        }

        $result = $service->study();
        file_put_contents($out, json_encode($result, JSON_UNESCAPED_UNICODE));

        $rows = [];
        foreach ($result['categories'] as $c) {
            $m = $c['metrics'];
            $rows[] = [
                $c['label'], $c['events'], $m['close_ara']['value'], $m['close_ara']['base'],
                "{$m['close_ara']['ci_low']}..{$m['close_ara']['ci_high']}", $c['locked_pct'],
                $m['r1']['value'], $m['r1']['diff'], $m['r5']['value'], $m['r5']['diff'],
                $c['more_ara'] ? 'ya' : 'tidak',
                ($c['useful']['r1'] || $c['useful']['r5']) ? 'ya' : 'tidak',
            ];
        }
        $this->table(['Kategori', 'N', 'ARA D+1 %', 'Dasar %', 'CI selisih', 'Terkunci %', 'Bersih D1', 'vs pasar', 'Bersih D5', 'vs pasar', 'Lebih sering', 'Berguna'], $rows);
        $radar = $service->radarFor();
        $this->line('Radar '.$radar['date'].': '.count($radar['items']).' saham. Hasil studi disimpan ke '.$out);

        return self::SUCCESS;
    }

    public static function resultPath(): string
    {
        return storage_path('app/sc4/results.json');
    }
}
