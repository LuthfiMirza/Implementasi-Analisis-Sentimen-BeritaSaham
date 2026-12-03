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

    public function test_retries_when_final_bar_missing_then_succeeds(): void
    {
        Process::fake([
            '*run_forward.py*' => Process::sequence()
                ->push(Process::result(output: '', errorOutput: 'Data 2026-12-02 belum final: IHSG terakhir 2026-12-01', exitCode: 3))
                ->push(Process::result(output: "Data s/d 2026-12-02\n[FWD-R6] ekuitas Rp18,000,000")),
            '*run_patterns.py*' => Process::result(output: '[POLA] data s/d 2026-12-02'),
        ]);

        $this->artisan('research:forward-basket', ['--dry-run' => true, '--skip-refresh' => true, '--retry-wait' => 0])
            ->expectsOutputToContain('Percobaan 1/4')
            ->expectsOutputToContain('[FWD-R6] ekuitas')
            ->assertSuccessful();

        Process::assertRanTimes(fn ($p) => str_contains(implode(' ', (array) $p->command), 'run_forward.py'), 2);
        Process::assertRanTimes(fn ($p) => str_contains(implode(' ', (array) $p->command), 'run_patterns.py'), 1);
    }

    public function test_fails_without_writing_anything_when_data_never_becomes_final(): void
    {
        Process::fake([
            '*run_forward.py*' => Process::result(output: '', errorOutput: 'Data 2026-12-02 belum final: harga saham terakhir 2026-12-01', exitCode: 3),
            '*run_patterns.py*' => Process::result(output: '[POLA] tidak boleh jalan'),
        ]);

        $this->artisan('research:forward-basket', ['--skip-refresh' => true, '--attempts' => 2, '--retry-wait' => 0])
            ->expectsOutputToContain('Data belum final setelah 2 percobaan')
            ->assertFailed();

        Process::assertRanTimes(fn ($p) => str_contains(implode(' ', (array) $p->command), 'run_forward.py'), 2);
        // skrip pola & sinkron /trades tidak boleh jalan di atas data basi
        Process::assertNotRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'run_patterns.py'));
    }

    public function test_allow_stale_flag_is_passed_to_both_scripts(): void
    {
        Process::fake(['*' => Process::result(output: 'ok')]);

        $this->artisan('research:forward-basket', ['--dry-run' => true, '--skip-refresh' => true, '--allow-stale' => true])->assertSuccessful();

        Process::assertRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'run_forward.py') && in_array('--allow-stale', (array) $p->command, true));
        Process::assertRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'run_patterns.py') && in_array('--allow-stale', (array) $p->command, true));
    }

    public function test_runs_pattern_b_stop_script_after_patterns(): void
    {
        Process::fake([
            '*run_patterns_stop.py*' => Process::result(output: '[POLA B-S8] data s/d 2026-12-07'),
            '*' => Process::result(output: 'ok'),
        ]);

        $this->artisan('research:forward-basket', ['--dry-run' => true, '--skip-refresh' => true])
            ->expectsOutputToContain('[POLA B-S8]')
            ->assertSuccessful();

        Process::assertRan(fn ($p) => str_contains(implode(' ', (array) $p->command), 'run_patterns_stop.py')
            && in_array('--dry-run', (array) $p->command, true));
    }

    public function test_other_failures_are_not_retried(): void
    {
        Process::fake(['*' => Process::result(output: '', errorOutput: 'boom', exitCode: 1)]);

        $this->artisan('research:forward-basket', ['--skip-refresh' => true, '--retry-wait' => 0])->assertFailed();

        Process::assertRanTimes(fn ($p) => true, 1);
    }

    public function test_is_scheduled_on_weekdays_after_market_close(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command ?? '', 'research:forward-basket'));

        $this->assertCount(1, $events);
        $this->assertSame('30 18 * * 1-5', $events->first()->expression);
        // retry bar-final bisa makan sampai ~30 menit: jangan blokir scheduler lain
        $this->assertTrue($events->first()->runInBackground);
    }
}
