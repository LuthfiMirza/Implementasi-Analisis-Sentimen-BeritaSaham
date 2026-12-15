<?php

namespace App\Console\Commands;

use App\Models\IdxDailySummary;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Mengambil ringkasan saham harian IDX yang disimpan manual dari browser (Cmd+S) di folder Downloads, lalu
 * memberinya nama YYYYMMDD.json di inbox dan memuatnya ke database. Idx.co.id memblokir unduhan otomatis, jadi
 * unduhan tetap dilakukan user di browser; perintah ini hanya merapikan langkah sesudahnya.
 *
 * Hanya menyentuh file yang isinya terlihat seperti ringkasan saham IDX (memuat "StockCode" di awal file);
 * file lain di folder itu tidak dibaca penuh dan tidak dipindah.
 */
class ImportIdxDownloadsCommand extends Command
{
    private const MIN_ROWS = 500;

    private const MIN_BYTES = 100_000;

    private const MAX_BYTES = 15_000_000;

    protected $signature = 'idx:import-downloads
        {--dir= : Folder asal file (default: ~/Downloads)}
        {--days=14 : Hanya file yang diubah dalam sekian hari terakhir}
        {--dry-run : Tampilkan apa yang akan dilakukan tanpa memindahkan atau memuat apa pun}
        {--force : Tetap impor tanggal yang sudah punya data resmi di database}';

    protected $description = 'Impor ringkasan saham IDX yang disimpan dari browser di folder Downloads ke inbox, lalu muat ke database';

    public function handle(): int
    {
        $dir = rtrim((string) ($this->option('dir') ?: (getenv('HOME') ?: '').'/Downloads'), '/');
        if (! is_dir($dir)) {
            $this->error("Folder tidak ditemukan: {$dir}");

            return self::FAILURE;
        }
        $inbox = rtrim((string) config('market_alerts.inbox_dir'), '/');
        $dry = (bool) $this->option('dry-run');
        $since = time() - max(1, (int) $this->option('days')) * 86400;
        $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();

        $imported = 0;
        $seen = 0;
        foreach (scandir($dir) ?: [] as $name) {
            $path = $dir.'/'.$name;
            if (! is_file($path) || ! in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['json', 'txt', 'html', 'htm'], true)) {
                continue;
            }
            $size = (int) filesize($path);
            if ($size < self::MIN_BYTES || $size > self::MAX_BYTES || (int) filemtime($path) < $since) {
                continue;
            }
            if (! str_contains((string) file_get_contents($path, false, null, 0, 30_000), 'StockCode')) {
                continue;
            }
            $seen++;

            [$json, $rows] = $this->extract((string) file_get_contents($path));
            if ($rows === null) {
                $this->warn("  {$name}: mirip data IDX tetapi isinya tidak terbaca, dilewati. Simpan ulang sebagai 'Page Source' atau JSON.");

                continue;
            }
            $dates = array_values(array_unique(array_map(fn ($r) => substr((string) ($r['Date'] ?? ''), 0, 10), $rows)));
            if (count($rows) < self::MIN_ROWS || count($dates) !== 1 || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $dates[0])) {
                $this->warn("  {$name}: bukan ringkasan satu hari yang lengkap (".count($rows).' baris), dilewati. Mungkin halaman tantangan atau data terpotong.');

                continue;
            }
            $iso = $dates[0];
            $date = CarbonImmutable::parse($iso);
            if ($date->isWeekend() || $iso > $today) {
                $this->warn("  {$name}: tanggal {$iso} tidak valid sebagai hari bursa, dilewati.");

                continue;
            }
            $official = IdxDailySummary::whereDate('trade_date', $iso)->where('source', '<>', 'yahoo_live_sync')->count();
            if ($official >= self::MIN_ROWS && ! $this->option('force')) {
                $this->line("  {$name}: {$iso} sudah punya data resmi di database, dilewati (pakai --force untuk timpa).");

                continue;
            }
            $target = $inbox.'/'.$date->format('Ymd').'.json';
            if (is_file($target)) {
                $this->line("  {$name}: {$iso} sudah menunggu di inbox, dilewati.");

                continue;
            }
            if ($dry) {
                $this->info("  [DRY-RUN] {$name} -> {$date->format('Ymd')}.json ({$iso}, ".count($rows).' saham)');
                $imported++;

                continue;
            }
            if (! is_dir($inbox)) {
                mkdir($inbox, 0775, true);
            }
            file_put_contents($target, $json);
            unlink($path);
            $this->info("✓ {$name} -> inbox/{$date->format('Ymd')}.json ({$iso}, ".count($rows).' saham)');
            $imported++;
        }

        if ($seen === 0) {
            $this->warn("Tidak ada file ringkasan IDX di {$dir} (dicari: .json/.txt/.html, 14 hari terakhir, 100 KB sampai 15 MB).");
            $this->line('Buka tautan GetStockSummary di browser, lalu Cmd+S dan simpan ke folder itu.');

            return self::FAILURE;
        }
        if ($imported > 0 && ! $dry) {
            return $this->call('idx:fetch-daily-summary', ['--inbox-only' => true]);
        }

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: array<int, array<string, mixed>>|null} JSON apa adanya dan barisnya */
    private function extract(string $raw): array
    {
        $try = function (string $text): ?array {
            $decoded = json_decode(trim($text), true);
            $rows = is_array($decoded) ? ($decoded['data'] ?? $decoded['rows'] ?? (array_is_list($decoded) ? $decoded : null)) : null;

            return is_array($rows) && $rows !== [] && is_array($rows[0] ?? null) && isset($rows[0]['StockCode']) ? $rows : null;
        };

        if (($rows = $try($raw)) !== null) {
            return [trim($raw), $rows];
        }
        // Browser kadang menyimpan JSON sebagai halaman HTML (<pre>...</pre>).
        $text = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5);
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $json = substr($text, $start, $end - $start + 1);
            if (($rows = $try($json)) !== null) {
                return [$json, $rows];
            }
        }

        return ['', null];
    }
}
