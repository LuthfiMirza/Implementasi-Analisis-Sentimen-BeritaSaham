<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class RunForwardBasketCommandTest extends TestCase
{
    public function test_runs_python_script_and_passes_dry_run_flag(): void
    {
        Process::fake([
            '*' => Process::result(output: "Data s/d 2026-11-30\n[FWD-R6] ekuitas Rp18,000,000"),
        ]);

        $this->artisan('research:forward-basket', ['--dry-run' => true, '--skip-refresh' => true])
            ->expectsOutputToContain('[FWD-R6] ekuitas')
            ->assertSuccessful();

        Process::assertRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'quant/forward_basket/run_forward.py')
            && in_array('--dry-run', (array) $process->command, true));
    }

    public function test_reports_failure_when_script_fails(): void
    {
        Process::fake(['*' => Process::result(output: '', errorOutput: 'boom', exitCode: 1)]);

        $this->artisan('research:forward-basket', ['--skip-refresh' => true])
            ->expectsOutputToContain('Forward basket gagal')
            ->assertFailed();
    }

    public function test_is_scheduled_on_weekdays_after_market_close(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command ?? '', 'research:forward-basket'));

        $this->assertCount(1, $events);
        $this->assertSame('15 17 * * 1-5', $events->first()->expression);
    }
}
