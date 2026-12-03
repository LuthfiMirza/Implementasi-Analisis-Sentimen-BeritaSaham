<?php

namespace App\Services\Trading;

use App\Models\ChartAnnotation;
use App\Models\Trade;
use App\Services\MarketData\YahooLiveBarsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Peringatan Telegram intraday untuk tanda Beli UJI MAJU, mengikuti aturan jual TERKUNCI
 * (ChartTrailingStopService::LOCKED_RULE) pada arsip + bar Yahoo berjalan (tertunda sekitar 10 menit).
 *
 * Hanya memberi tahu: tidak menutup trade, tidak mengirim order, tidak menulis ke tabel harga. Penutupan trade
 * paper tetap dilakukan ForwardMarkTradeSyncService dari data arsip.
 *
 * Tiap tanda mendapat paling banyak dua pesan: trailing dirapatkan, dan titik jual tercapai. Catatan terkirim
 * ada di storage (disk local); diulang dari nol bila tandanya digeser.
 */
class ForwardMarkAlertService
{
    public const STATE_FILE = 'forward_marks/alerts.json';

    public function __construct(
        private readonly ChartTrailingStopService $trailing,
        private readonly YahooLiveBarsService $live,
    ) {}

    /** @return list<string> baris laporan */
    public function run(bool $dryRun = false): array
    {
        $state = json_decode((string) Storage::disk('local')->get(self::STATE_FILE), true) ?: [];
        $lines = [];
        $L = ChartTrailingStopService::LOCKED_RULE;
        $today = Carbon::now('Asia/Jakarta')->toDateString();

        $marks = ChartAnnotation::where('kind', 'buy')->whereDate('bar_date', '>', ChartTrailingStopService::LOCK_DATE)
            ->orderBy('id')->get()->filter(fn (ChartAnnotation $a) => $a->isForward());

        foreach ($marks as $a) {
            $label = "{$a->stock_code} tanda#{$a->id}";
            $date = $a->bar_date->format('Y-m-d');
            $time = $a->bar_time?->format('Y-m-d H:i:s');
            $price = (float) $a->price;
            $sig = "{$date}|{$time}|{$price}";
            $sent = ($state[$a->id]['sig'] ?? null) === $sig ? $state[$a->id] : ['sig' => $sig];
            $trade = Trade::where('strategy_label', ForwardMarkTradeSyncService::LABEL)
                ->where('notes', 'like', '%[tanda#'.$a->id.']%')->first();
            $closedEarlier = $trade && $trade->status !== 'open' && $trade->exit_date?->toDateString() < $today;

            if (isset($sent['exit']) || $closedEarlier) {
                continue;
            }

            $feeds = ['5m' => $this->live->fetch($a->stock_code, '5m'), '15m' => $this->live->fetch($a->stock_code, '15m')];
            $sim = $this->trailing->withLiveBars($a->stock_code, array_map(fn (array $f) => $f['bars'], $feeds))
                ->simulate($a->stock_code, $date, $time, $price, $L['pct'], $L['trigger'], $L['tight_after'], $L['tight_pct']);

            if ($sim === null) {
                $lines[] = "{$label}: belum ada data harga, dilewati.";

                continue;
            }

            $liveNote = $feeds['5m']['ok'] ? '' : ' [data live gagal diambil, hanya arsip]';
            $exit = $sim['exit'];
            $lines[] = sprintf('%s: beli %s (%s) | puncak %s | %s%s', $label, $this->num($price), $date, $this->num($sim['peak']['price']),
                $exit ? 'titik jual '.$this->num($exit['price']).' pada '.$exit['time']
                    : 'terakhir '.$this->num($sim['last']['price']).' ('.$sim['last']['time'].'), level jual '.$this->num((float) $sim['stop_now']),
                $liveNote);

            $kind = null;
            if ($exit) {
                $kind = 'exit';
                $message = $this->exitMessage($a, $sim);
            } elseif (($sim['tiered']['since'] ?? null) !== null && ! isset($sent['tight'])) {
                $kind = 'tight';
                $message = $this->tightMessage($a, $sim);
            }

            if ($kind === null) {
                continue;
            }
            if ($dryRun) {
                $lines[] = "  -> [DRY-RUN] pesan '{$kind}' tidak dikirim.";

                continue;
            }
            if ($this->send($message)) {
                $sent[$kind] = Carbon::now('Asia/Jakarta')->toDateTimeString();
                $state[$a->id] = $sent;
                Storage::disk('local')->put(self::STATE_FILE, json_encode($state, JSON_PRETTY_PRINT));
                $lines[] = "  -> pesan '{$kind}' terkirim.";
            } else {
                $lines[] = "  -> pesan '{$kind}' GAGAL dikirim, dicoba lagi pada putaran berikutnya.";
            }
        }

        return $lines;
    }

    /** @param array<string, mixed> $sim */
    private function exitMessage(ChartAnnotation $a, array $sim): string
    {
        $exit = $sim['exit'];

        return "\u{1F534} <b>TITIK JUAL TERCAPAI: {$a->stock_code} (tanda manual)</b>\n\n"
            .'<b>Beli</b>: '.$a->bar_date->format('Y-m-d').' @ Rp'.$this->num((float) $a->price)."\n"
            .'<b>Puncak</b>: Rp'.$this->num($sim['peak']['price']).' ('.$sim['peak']['time'].")\n"
            .'<b>Harga jual menurut aturan</b>: Rp'.$this->num($exit['price']).' ('.$exit['time'].')'.($exit['gap'] ? ' -- dibuka di bawah level' : '')."\n"
            .'<b>Hasil</b>: '.sprintf('%+.2f%%', $exit['pct'])." sebelum biaya\n\n"
            .$this->footer();
    }

    /** @param array<string, mixed> $sim */
    private function tightMessage(ChartAnnotation $a, array $sim): string
    {
        $L = ChartTrailingStopService::LOCKED_RULE;

        return "\u{1F512} <b>TRAILING DIRAPATKAN: {$a->stock_code} (tanda manual)</b>\n\n"
            .'Puncak sudah naik minimal '.$this->num($L['tight_after']).'% dari harga beli Rp'.$this->num((float) $a->price)
            .', jarak jual sekarang '.str_replace('.', ',', (string) $L['tight_pct'])."% dari puncak.\n\n"
            .'<b>Puncak</b>: Rp'.$this->num($sim['peak']['price']).' ('.$sim['peak']['time'].")\n"
            .'<b>Level jual</b>: Rp'.$this->num((float) $sim['stop_now'])."\n\n"
            .$this->footer();
    }

    private function footer(): string
    {
        return '<i>Aturan terkunci: trailing 5%, jadi 2,5% setelah +10%. Harga Yahoo tertunda sekitar 10 menit, jadi harga di broker '
            .'bisa sudah berbeda. Tidak ada order yang dikirim; trade paper di /trades ditutup sore dari data arsip.</i>';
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
                logger()->warning('Gagal kirim alert tanda manual ke Telegram: '.$e::class);
            }
        }

        return $ok;
    }

    private function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }
}
