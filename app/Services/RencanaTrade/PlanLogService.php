<?php

namespace App\Services\RencanaTrade;

use Illuminate\Support\Facades\File;

/** Catatan rencana append-only (storage/app/rencana_trade/log.jsonl). Baris lama tidak pernah diubah. */
class PlanLogService
{
    private const KEY = ['user_id', 'date', 'ticker', 'entry', 'stop', 'target', 'days'];

    /** Catat sekali per (user, tanggal, saham, harga, hari). */
    public function append(array $plan): void
    {
        $key = $this->key($plan);
        foreach ($this->forUser($plan['user_id']) as $row) {
            if ($this->key($row) === $key) {
                return;
            }
        }
        $path = config('rencana_trade.log_path');
        File::ensureDirectoryExists(dirname($path));
        File::append($path, json_encode(['id' => bin2hex(random_bytes(8))] + $plan)."\n", true);
    }

    /** @return array<int, array<string, mixed>> urut lama ke baru */
    public function forUser(int $userId): array
    {
        $path = config('rencana_trade.log_path');
        if (! File::exists($path)) {
            return [];
        }

        return collect(explode("\n", File::get($path)))
            ->map(fn (string $line) => json_decode($line, true))
            ->filter(fn ($row) => is_array($row) && ($row['user_id'] ?? null) === $userId)
            ->values()
            ->all();
    }

    public function countOn(int $userId, string $date): int
    {
        return count(array_filter($this->forUser($userId), fn (array $r) => $r['date'] === $date));
    }

    private function key(array $row): string
    {
        return implode('|', array_map(
            fn (string $k) => is_numeric($row[$k]) ? (string) (float) $row[$k] : $row[$k],
            self::KEY
        ));
    }
}
