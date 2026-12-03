<?php

namespace App\Services\RencanaTrade;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Pemanggil quant/research_tm1/plan_data.py (JSON lewat stdin/stdout, read-only). */
class PlanDataService
{
    public function info(string $ticker, float $stopPct, float $targetPct, int $days): array
    {
        return $this->call(['action' => 'info', 'ticker' => $ticker, 'stop_pct' => $stopPct,
            'target_pct' => $targetPct, 'days' => $days]);
    }

    /** @return array<string, array<string, mixed>> hasil per id rencana */
    public function evaluate(array $plans): array
    {
        return $plans === [] ? [] : ($this->call(['action' => 'evaluate', 'plans' => array_values($plans)])['hasil'] ?? []);
    }

    private function call(array $payload): array
    {
        $process = new Process([config('rencana_trade.python_binary'), config('rencana_trade.script')], base_path());
        $process->setInput(json_encode($payload));
        $process->setTimeout(config('rencana_trade.timeout'));
        $process->run();

        $result = json_decode($process->getOutput(), true);
        if (! $process->isSuccessful() || ! is_array($result)) {
            report(new RuntimeException('plan_data.py gagal: '.mb_substr($process->getErrorOutput(), -1000)));
            throw new RuntimeException('Data harga tidak bisa dibaca. Cek MySQL dan Python, lalu coba lagi.');
        }
        if (isset($result['error'])) {
            throw new RuntimeException($result['error']);
        }

        return $result;
    }
}
