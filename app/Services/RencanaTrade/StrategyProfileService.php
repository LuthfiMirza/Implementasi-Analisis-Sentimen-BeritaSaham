<?php

namespace App\Services\RencanaTrade;

use Illuminate\Support\Facades\File;

/** Profil strategi asal dari hasil riset TM1 (T3 + T4). S7 (portofolio bulanan) tidak berlaku per rencana. */
class StrategyProfileService
{
    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        $summary = $this->read(config('rencana_trade.summary_path'))['strategi'] ?? [];
        $risk = $this->read(config('rencana_trade.risk_path'));
        $out = [];
        foreach ($summary as $code => $s) {
            if (! isset($s['luas'])) {
                continue;
            }
            $out[$code] = [
                'nama' => $s['nama'],
                'n' => $s['luas']['n'],
                'net' => $s['luas']['avg'],
                'net_p1' => $s['luas']['avg_P1'],
                'net_p2' => $s['luas']['avg_P2'],
                'pf' => $s['luas']['pf'],
                'keputusan' => $s['mengikat'],
                'risiko' => $risk[$code]['B_100_trade'] ?? null,
            ];
        }
        uksort($out, 'strnatcmp');

        return $out;
    }

    private function read(string $path): array
    {
        return File::exists($path) ? (json_decode(File::get($path), true) ?: []) : [];
    }
}
