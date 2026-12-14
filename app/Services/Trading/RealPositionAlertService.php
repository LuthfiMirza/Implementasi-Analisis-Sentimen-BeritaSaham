<?php

namespace App\Services\Trading;

use App\Models\Trade;
use App\Services\MarketData\YahooLiveBarsService;
use App\Services\RencanaTrade\PlanSizingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Peringatan Telegram untuk posisi RIIL yang masih terbuka saat harga menyentuh stop atau target yang dicatat di trade
 * (tombol "Catat sebagai trade" menyalinnya dari Rencana Trade). Hanya memberi tahu: tidak menutup trade, tidak
 * mengirim order, tidak menulis ke tabel harga.
 *
 * Yang diperiksa hanya bar 5 menit yang dimulai sesudah trade dicatat pada hari beli, atau mulai hari berikutnya,
 * supaya gerak harga sebelum dibeli tidak memicu pesan. Yahoo memberi 5 hari bursa terakhir, jadi sentuhan yang
 * terlewat saat laptop tidur masih tertangkap selama masih di dalam jendela itu.
 */
class RealPositionAlertService
{
    public const STATE_FILE = 'real_positions/alerts.json';

    public function __construct(private readonly YahooLiveBarsService $live) {}

    /** @return list<string> baris laporan */
    public function run(bool $dryRun = false): array
    {
        $state = json_decode((string) Storage::disk('local')->get(self::STATE_FILE), true) ?: [];
        $lines = [];

        foreach (Trade::where('is_real', true)->where('status', 'open')->orderBy('id')->get() as $trade) {
            $code = strtoupper((string) $trade->ticker);
            $label = "{$code} trade#{$trade->id}";
            $feed = $this->live->fetch($code, '5m');
            if (! $feed['ok']) {
                $lines[] = "{$label}: data harga gagal diambil, dicoba lagi pada putaran berikutnya.";

                continue;
            }

            $from = $this->checkFrom($trade);
            $bars = array_filter($feed['bars'], fn (string $at) => $at >= $from, ARRAY_FILTER_USE_KEY);
            if ($bars === []) {
                $lines[] = "{$label}: belum ada harga sesudah {$from}.";

                continue;
            }

            $lastAt = array_key_last($bars);
            $last = $bars[$lastAt]['close'];
            $lines[] = "{$label}: terakhir {$this->num($last)} ({$lastAt}) | stop {$this->num((float) $trade->stop_loss)} | target {$this->num((float) $trade->target_1)}";

            foreach (['stop' => ['low', (float) $trade->stop_loss], 'target' => ['high', (float) $trade->target_1]] as $kind => [$field, $level]) {
                // Sekali per tingkat harga: bila stop atau target diubah, pesan boleh terkirim lagi.
                if ($level <= 0 || (float) ($state[$trade->id][$kind]['level'] ?? 0) === $level) {
                    continue;
                }
                $hit = array_filter($bars, fn (array $b) => $kind === 'stop' ? $b[$field] <= $level : $b[$field] >= $level);
                if ($hit === []) {
                    continue;
                }
                if ($dryRun) {
                    $lines[] = "  -> [DRY-RUN] pesan '{$kind}' tidak dikirim.";

                    continue;
                }
                $at = array_key_first($hit);
                if ($this->send($this->message($trade, $kind, $level, $hit[$at][$field], $at, $last, $lastAt))) {
                    $state[$trade->id][$kind] = ['level' => $level, 'sent_at' => Carbon::now('Asia/Jakarta')->toDateTimeString()];
                    Storage::disk('local')->put(self::STATE_FILE, json_encode($state, JSON_PRETTY_PRINT));
                    $lines[] = "  -> pesan '{$kind}' terkirim.";
                } else {
                    $lines[] = "  -> pesan '{$kind}' GAGAL dikirim, dicoba lagi pada putaran berikutnya.";
                }
            }
        }

        return $lines;
    }

    private function checkFrom(Trade $trade): string
    {
        $entryDate = $trade->entry_date->toDateString();
        $recorded = $trade->created_at->copy()->timezone('Asia/Jakarta');

        return $recorded->toDateString() === $entryDate
            ? $recorded->toDateTimeString()
            : Carbon::parse($entryDate)->addDay()->toDateString().' 00:00:00';
    }

    private function message(Trade $trade, string $kind, float $level, float $extreme, string $at, float $last, string $lastAt): string
    {
        $shares = (int) $trade->lot_size;
        $entry = (float) $trade->entry_price;
        $net = (($level - $entry) - PlanSizingService::FEE * $entry) * $shares;
        $isStop = $kind === 'stop';

        return '<b>'.($isStop ? 'STOP TERSENTUH' : 'TARGET TERSENTUH').': '.e(strtoupper((string) $trade->ticker))." (posisi riil)</b>\n\n"
            .'<b>Beli</b>: '.$trade->entry_date->toDateString().' @ Rp'.$this->num($entry).', '.$this->num($shares / PlanSizingService::LOT)." lot\n"
            .'<b>'.($isStop ? 'Stop' : 'Target').'</b>: Rp'.$this->num($level)."\n"
            .'<b>'.($isStop ? 'Terendah' : 'Tertinggi').'</b>: Rp'.$this->num($extreme).' ('.$at.")\n"
            .'<b>Harga terakhir</b>: Rp'.$this->num($last).' ('.$lastAt.")\n"
            .'<b>Kalau terjual di '.($isStop ? 'stop' : 'target').'</b>: '.($net < 0 ? 'rugi' : 'untung').' sekitar Rp'.$this->num(round(abs($net)))." sesudah biaya\n\n"
            .'<i>Harga Yahoo tertunda sekitar 10 menit, cek di sekuritasmu. Tidak ada order yang dikirim. '
            .'Sesudah menjual, tutup trade ini di Trade Journal.</i>';
    }

    private function send(string $message): bool
    {
        $token = config('services.telegram.bot_token');
        $chatIds = array_filter((array) config('services.telegram.chat_ids'));
        if (! $token || $chatIds === []) {
            return false;
        }

        $ok = false;
        foreach ($chatIds as $chatId) {
            try {
                $ok = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage",
                    ['chat_id' => $chatId, 'text' => $message, 'parse_mode' => 'HTML'])->successful() || $ok;
            } catch (\Throwable $e) {
                // pesan galat bisa memuat URL berisi token: jangan diteruskan ke log
                logger()->warning('Gagal kirim alert posisi riil ke Telegram: '.$e::class);
            }
        }

        return $ok;
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }
}
