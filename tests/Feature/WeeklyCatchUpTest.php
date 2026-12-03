<?php

namespace Tests\Feature;

use App\Services\Prediction\WeeklyRunMarker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class WeeklyCatchUpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        File::deleteDirectory(config('prediction.marker_dir'));
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(config('prediction.marker_dir'));
        parent::tearDown();
    }

    public function test_cutoff_is_the_last_passed_sunday_one_am(): void
    {
        $cutoff = fn (string $at): string => WeeklyRunMarker::cutoff(CarbonImmutable::parse($at, 'Asia/Jakarta'))->format('Y-m-d H:i');

        $this->assertSame('2026-11-29 01:00', $cutoff('2026-12-03 10:00'));
        $this->assertSame('2026-11-29 01:00', $cutoff('2026-12-06 00:30'));
        $this->assertSame('2026-12-06 01:00', $cutoff('2026-12-06 01:00'));
    }

    public function test_missed_week_is_caught_up_once_and_excludes_unfinished_day(): void
    {
        $this->fakeRefresh('rebuilt');

        $this->artisan('prediction:refresh-price-history', ['--if-stale' => true])->assertExitCode(0);
        $this->travel(7)->hours();
        $this->artisan('prediction:refresh-price-history', ['--if-stale' => true])->assertExitCode(0);

        Process::assertRanTimes(fn () => true, 2); // saham + IHSG, satu kali saja
        Process::assertRan(fn ($process) => in_array('--before', $process->command, true)
            && in_array('2026-12-03', $process->command, true));
    }

    public function test_incomplete_refresh_is_retried_after_a_pause(): void
    {
        $this->fakeRefresh('rebuilt', 'invalid');

        $this->artisan('prediction:refresh-price-history', ['--if-stale' => true])->assertExitCode(0);
        $this->artisan('prediction:refresh-price-history', ['--if-stale' => true])->assertExitCode(0);
        Process::assertRanTimes(fn () => true, 2);

        $this->travel(7)->hours();
        $this->artisan('prediction:refresh-price-history', ['--if-stale' => true])->assertExitCode(0);
        Process::assertRanTimes(fn () => true, 4);
    }

    public function test_scheduled_retrain_waits_for_fresh_training_data(): void
    {
        foreach (['prediction:retrain-production', 'prediction:retrain-volatile'] as $command) {
            $this->artisan($command, ['--if-stale' => true])
                ->expectsOutputToContain('Menunggu data latih')
                ->assertExitCode(0);
        }
    }

    private function fakeRefresh(string ...$statuses): void
    {
        Process::fake(['*' => Process::result(output: json_encode(['series' => array_map(
            fn (string $status): array => ['name' => 'BBCA', 'status' => $status, 'rows' => 1, 'date_start' => 'a', 'date_end' => 'b', 'issues' => []],
            $statuses,
        )]))]);
    }
}
