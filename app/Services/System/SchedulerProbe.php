<?php

namespace App\Services\System;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Cek apakah scheduler Laravel hidup.
 *
 * Mac ini menjalankan scheduler lewat LaunchAgent `com.luthfimirza.sentimena.scheduler` yang
 * memanggil `artisan schedule:run` tiap 60 detik (gaya cron) -- BUKAN proses `schedule:work` yang
 * terus hidup. Jadi pgrep `schedule:work` saja selalu bilang "inactive" walau scheduler jalan.
 * Solusinya: tiap `schedule:run` mulai, AppServiceProvider mencatat heartbeat ke cache; scheduler
 * dianggap hidup kalau heartbeat masih segar ATAU ada proses `schedule:work`.
 *
 * Dipisah dari HealthController supaya test bisa mengganti hasilnya lewat container.
 */
class SchedulerProbe
{
    public const HEARTBEAT_KEY = 'scheduler:last_run_at';

    // schedule:run jalan tiap 60 detik; beri kelonggaran untuk run yang lambat/telat.
    public const STALE_AFTER_SECONDS = 180;

    public function recordHeartbeat(): void
    {
        try {
            Cache::put(self::HEARTBEAT_KEY, now()->toIso8601String(), now()->addDay());
        } catch (Throwable) {
            // Cache (database) bisa down -- jangan sampai bikin scheduler-nya ikut gagal.
        }
    }

    public function lastRunAt(): ?CarbonImmutable
    {
        try {
            $value = Cache::get(self::HEARTBEAT_KEY);
        } catch (Throwable) {
            return null;
        }

        return $value ? CarbonImmutable::parse($value) : null;
    }

    public function workerPid(): ?int
    {
        $pid = exec("pgrep -f 'artisan schedule:work'");

        return ! empty($pid) ? (int) $pid : null;
    }

    /**
     * @return array{status: string, mode: string|null, pid: int|null, last_run_at: string|null}
     */
    public function status(): array
    {
        $pid = $this->workerPid();
        $lastRun = $this->lastRunAt();
        $fresh = $lastRun !== null && $lastRun->diffInSeconds(now(), true) <= self::STALE_AFTER_SECONDS;

        return [
            'status' => ($pid !== null || $fresh) ? 'ok' : 'inactive',
            'mode' => $pid !== null ? 'schedule:work' : ($fresh ? 'schedule:run' : null),
            'pid' => $pid,
            'last_run_at' => $lastRun?->toIso8601String(),
        ];
    }
}
