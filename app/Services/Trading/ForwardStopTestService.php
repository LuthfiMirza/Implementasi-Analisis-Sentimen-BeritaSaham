<?php

namespace App\Services\Trading;

/**
 * Isi kotak "Uji B-S8" di /trades. Hanya membaca hasil uji maju; tidak menulis apa pun.
 * Rata-rata untung/rugi sengaja ditahan sampai jumlah pasangan mencapai target protokol.
 */
class ForwardStopTestService
{
    /**
     * @return array<string, mixed>
     */
    public function view(): array
    {
        $path = (string) config('forward_stop_test.latest_path');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $data = is_array($data) ? $data : [];
        $trades = collect($data['trades'] ?? []);
        $target = (int) config('forward_stop_test.target_pairs');
        $pairs = (int) ($data['summary']['pairs'] ?? 0);
        $ready = $pairs >= $target;
        $keep = 1 - (float) config('forward_stop_test.stop_pct');

        return [
            'available' => $data !== [],
            'data_date' => $data['data_date'] ?? null,
            'pairs' => $pairs,
            'target' => $target,
            'progress' => $target > 0 ? min(100, (int) round($pairs / $target * 100)) : 0,
            'hold_days' => (int) config('forward_stop_test.hold_days'),
            'avg_stop' => $ready ? ($data['summary']['avg_stop_pct'] ?? null) : null,
            'avg_no_stop' => $ready ? ($data['summary']['avg_no_stop_pct'] ?? null) : null,
            // Harga di IDX bilangan bulat: stop kena bila close <= pembulatan ke bawah dari level.
            'open' => $trades->where('status', 'open')->map(fn (array $t) => $t + [
                'stop_level' => floor((float) $t['entry_price'] * $keep + 1e-6),
            ])->values()->all(),
            'signals' => $trades->where('status', 'signal')->values()->all(),
            'waiting' => $trades->where('status', 'closed')->where('base_status', '!=', 'closed')->pluck('ticker')->values()->all(),
        ];
    }
}
