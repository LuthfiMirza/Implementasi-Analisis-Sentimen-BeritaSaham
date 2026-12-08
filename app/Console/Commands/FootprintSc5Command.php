<?php

namespace App\Console\Commands;

use App\Services\Radar\BigMoneyFootprintService;
use Illuminate\Console\Command;

/**
 * SC5: Jejak Dana Besar. Hanya membaca database; hasil ditulis ke storage/app/sc5/.
 * Aturan dikunci di docs/research/SC5_PROTOCOL.md.
 */
class FootprintSc5Command extends Command
{
    protected $signature = 'radar:sc5-jejak {--out= : File hasil (default storage/app/sc5/results.json)}';

    protected $description = 'SC5: ukur apa yang terjadi sesudah jejak dana besar (gambaran, bukan sinyal)';

    public function handle(BigMoneyFootprintService $service): int
    {
        $out = (string) ($this->option('out') ?: self::resultPath());
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0775, true);
        }

        $result = $service->study();
        file_put_contents($out, json_encode($result, JSON_UNESCAPED_UNICODE));

        $rows = [];
        foreach ($result['categories'] as $c) {
            $row = [$c['label'], $c['events']];
            foreach (['r1', 'r5'] as $h) {
                $m = $c['metrics'][$h];
                array_push($row, $m['value'], $m['diff'], "{$m['ci_low']}..{$m['ci_high']}");
            }
            $row[] = ($c['useful']['r1'] || $c['useful']['r5']) ? 'ya' : 'tidak';
            $rows[] = $row;
        }
        $this->table(['Kategori', 'N', 'Bersih D1', 'vs pasar', 'CI', 'Bersih D5', 'vs pasar', 'CI', 'Berguna'], $rows);
        $this->line('Hasil studi disimpan ke '.$out);

        return self::SUCCESS;
    }

    public static function resultPath(): string
    {
        return storage_path('app/sc5/results.json');
    }
}
