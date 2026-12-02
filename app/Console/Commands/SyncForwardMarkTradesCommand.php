<?php

namespace App\Console\Commands;

use App\Services\Trading\ForwardMarkTradeSyncService;
use Illuminate\Console\Command;

/**
 * Menyapu semua tanda Beli uji maju: membuat trade paper untuk tanda yang sudah terisi, menutup yang kena trailing stop
 * terkunci, dan membersihkan trade open milik tanda yang sudah dihapus. Dijadwalkan setelah arsip data 5 menit.
 */
class SyncForwardMarkTradesCommand extends Command
{
    protected $signature = 'trades:sync-forward-marks';

    protected $description = 'Cerminkan tanda Beli uji maju (chart) ke tabel trades sebagai PAPER, tutup yang kena trailing stop terkunci';

    public function handle(ForwardMarkTradeSyncService $svc): int
    {
        $r = $svc->syncAll();
        $this->info("Sinkron tanda uji maju: {$r['opened']} dibuka, {$r['closed']} ditutup, {$r['updated']} diperbarui, {$r['removed']} dihapus.");

        return self::SUCCESS;
    }
}
