<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Cadangan harian: dump database + arsip storage/app ke folder di luar repo.
 * Hasil ditulis ke folder ".partial" dulu, baru diganti nama bila lengkap. Tidak menyertakan .env.
 */
class BackupDataCommand extends Command
{
    protected $signature = 'backup:data {--if-stale : Lewati bila hari ini sudah punya cadangan lengkap}';

    protected $description = 'Cadangkan database dan storage/app ke folder cadangan';

    public function handle(): int
    {
        $root = rtrim((string) config('backup_data.dir'), '/');
        $today = now('Asia/Jakarta')->format('Y-m-d');
        if ($this->option('if-stale') && glob("{$root}/{$today}_*[0-9]") !== []) {
            return self::SUCCESS;
        }

        $name = now('Asia/Jakarta')->format('Y-m-d_His');
        $partial = "{$root}/{$name}.partial";
        File::ensureDirectoryExists($partial, 0700, true);
        chmod($root, 0700); // berisi email dan hash kata sandi

        try {
            $this->dumpDatabase("{$partial}/database.sql");
            $this->archiveStorage("{$partial}/storage-app.tar.gz");
        } catch (RuntimeException $e) {
            File::deleteDirectory($partial);
            $this->error('Cadangan gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        rename($partial, "{$root}/{$name}");
        $this->prune($root);
        $size = collect(File::files("{$root}/{$name}"))->sum(fn ($f) => $f->getSize());
        $this->info(sprintf('Cadangan selesai: %s/%s (%.1f MB)', $root, $name, $size / 1_048_576));

        return self::SUCCESS;
    }

    private function dumpDatabase(string $target): void
    {
        $db = config('database.connections.mysql');
        $result = Process::timeout(1800)->env(['MYSQL_PWD' => (string) $db['password']])->run([
            (string) config('backup_data.mysqldump'),
            '--host='.$db['host'], '--port='.$db['port'], '--user='.$db['username'],
            '--single-transaction', '--quick', '--routines', '--default-character-set=utf8mb4',
            '--result-file='.$target, $db['database'],
        ]);
        if ($result->failed()) {
            throw new RuntimeException('mysqldump: '.trim($result->errorOutput()));
        }
        // mysqldump menulis baris penutup hanya bila selesai penuh.
        $handle = is_file($target) ? fopen($target, 'r') : false;
        if (! $handle) {
            throw new RuntimeException('file dump tidak dibuat');
        }
        fseek($handle, -min(200, filesize($target)), SEEK_END);
        $tail = (string) stream_get_contents($handle);
        fclose($handle);
        if (! str_contains($tail, 'Dump completed')) {
            throw new RuntimeException('dump database tidak lengkap');
        }
        if (Process::timeout(1800)->run(['gzip', '-f', $target])->failed()) {
            throw new RuntimeException('gzip gagal');
        }
    }

    private function archiveStorage(string $target): void
    {
        $source = rtrim((string) config('backup_data.storage_path'), '/');
        $excludes = array_map(fn (string $e) => '--exclude='.$e, (array) config('backup_data.exclude'));
        $result = Process::timeout(1800)->run([
            'tar', '-czf', $target, ...$excludes, '-C', dirname($source), basename($source),
        ]);
        if ($result->failed()) {
            throw new RuntimeException('tar: '.trim($result->errorOutput()));
        }
    }

    /** Sisakan N cadangan lengkap terbaru. Hanya folder bernama tanggal buatan perintah ini yang disentuh. */
    private function prune(string $root): void
    {
        $done = array_values(array_filter(
            File::directories($root),
            fn (string $d) => preg_match('/^\d{4}-\d{2}-\d{2}_\d{6}$/', basename($d)) === 1
        ));
        rsort($done);
        foreach (array_slice($done, max(1, (int) config('backup_data.keep'))) as $old) {
            File::deleteDirectory($old);
        }
    }
}
