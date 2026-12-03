<?php

namespace App\Services\Prediction;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

/**
 * Penanda "sudah jalan minggu ini" untuk pekerjaan mingguan (segarkan data latih, latih ulang). Jadwal satu slot
 * per minggu terlewat tanpa susulan saat laptop mati/tidur (data latih macet 30 Agu - 3 Des 2026), jadi jadwal
 * kini dicek tiap jam dan penanda ini yang memutuskan perlu jalan atau tidak.
 */
class WeeklyRunMarker
{
    public function __construct(private readonly string $name) {}

    /** Awal pekan kerja data: Minggu 01:00 WIB terakhir yang sudah lewat. */
    public static function cutoff(?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now('Asia/Jakarta');
        $sunday = $now->setTimezone('Asia/Jakarta');
        $sunday = $sunday->subDays($sunday->dayOfWeek)->setTime(1, 0);

        return $sunday->gt($now) ? $sunday->subWeek() : $sunday;
    }

    public function succeededThisWeek(): bool
    {
        $at = $this->read('succeeded_at');

        return $at !== null && $at->gte(self::cutoff());
    }

    public function attemptedWithinHours(int $hours): bool
    {
        $at = $this->read('attempted_at');

        return $at !== null && $at->gt(CarbonImmutable::now('Asia/Jakarta')->subHours($hours));
    }

    public function markAttempt(): void
    {
        $this->write('attempted_at');
    }

    public function markSuccess(): void
    {
        $this->write('succeeded_at');
    }

    private function path(): string
    {
        return rtrim((string) config('prediction.marker_dir'), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$this->name.'.json';
    }

    /** @return array<string, string> */
    private function all(): array
    {
        $decoded = File::exists($this->path()) ? json_decode((string) File::get($this->path()), true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function read(string $key): ?CarbonImmutable
    {
        $value = $this->all()[$key] ?? null;

        return $value === null ? null : CarbonImmutable::parse($value);
    }

    private function write(string $key): void
    {
        File::ensureDirectoryExists(dirname($this->path()));
        File::put($this->path(), json_encode(
            array_merge($this->all(), [$key => CarbonImmutable::now('Asia/Jakarta')->toIso8601String()]),
            JSON_PRETTY_PRINT,
        ));
    }
}
