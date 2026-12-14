<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** backup:data: mysqldump dipalsukan dengan skrip kecil; tar dan gzip asli. */
class BackupDataCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 03:00:00');
        $this->dir = storage_path('framework/testing/backup_data');
        File::deleteDirectory($this->dir);
        File::ensureDirectoryExists($this->dir.'/src/app/rencana_trade');
        File::ensureDirectoryExists($this->dir.'/src/app/sentiment_model');
        File::put($this->dir.'/src/app/rencana_trade/log.jsonl', "{}\n");
        File::put($this->dir.'/src/app/sentiment_model/besar.bin', 'x');
        $this->fakeDump('-- Dump completed');
        config(['backup_data.dir' => $this->dir.'/out', 'backup_data.storage_path' => $this->dir.'/src/app',
            'backup_data.keep' => 2, 'backup_data.mysqldump' => $this->dir.'/fake-mysqldump']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function fakeDump(string $lastLine): void
    {
        File::put($this->dir.'/fake-mysqldump', "#!/bin/sh\nfor a in \"\$@\"; do case \"\$a\" in --result-file=*) printf 'CREATE TABLE t(i int);\\n{$lastLine}\\n' > \"\${a#--result-file=}\";; esac; done\n");
        chmod($this->dir.'/fake-mysqldump', 0755);
    }

    /** @return list<string> */
    private function backups(): array
    {
        return array_map('basename', File::isDirectory($this->dir.'/out') ? File::directories($this->dir.'/out') : []);
    }

    public function test_writes_database_and_storage_without_the_model_folder(): void
    {
        $this->artisan('backup:data')->assertSuccessful();

        $path = $this->dir.'/out/'.$this->backups()[0];
        $this->assertStringContainsString('CREATE TABLE', gzdecode(File::get($path.'/database.sql.gz')));
        $list = shell_exec('tar -tzf '.escapeshellarg($path.'/storage-app.tar.gz'));
        $this->assertStringContainsString('app/rencana_trade/log.jsonl', $list);
        $this->assertStringNotContainsString('besar.bin', $list);
    }

    public function test_incomplete_dump_fails_and_leaves_nothing_behind(): void
    {
        $this->fakeDump('-- terpotong');

        $this->artisan('backup:data')->expectsOutputToContain('dump database tidak lengkap')->assertFailed();

        $this->assertSame([], $this->backups());
    }

    public function test_if_stale_runs_once_a_day_and_old_backups_are_pruned(): void
    {
        foreach (['2026-12-14 03:00:00', '2026-12-14 04:00:00', '2026-12-15 03:00:00', '2026-12-16 03:00:00'] as $at) {
            Carbon::setTestNow($at);
            $this->artisan('backup:data', ['--if-stale' => true])->assertSuccessful();
        }

        $days = array_map(fn ($n) => substr($n, 0, 10), $this->backups());
        sort($days);
        $this->assertSame(['2026-12-15', '2026-12-16'], $days);
    }

    public function test_is_scheduled_hourly_so_a_sleeping_laptop_catches_up(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'backup:data'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('--if-stale', $event->command);
        $this->assertSame('10 * * * *', $event->expression);
    }
}
