<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Paper forward test RB3: saham yang turun tajam lalu ada berita positif (protokol terkunci:
 * docs/research/FORWARD_NEWS_DIP_PROTOCOL.md). PAPER saja: tidak menyentuh trades/order/Telegram.
 * Baris log ditulis setelah posisi selesai (TP/SL/hari ke-10); idempotent per (tanggal sinyal, ticker); append-only.
 */
class RunForwardNewsDipCommand extends Command
{
    public const START = '2026-12-16';
    public const FEE = 0.8;
    public const TP = 5.0;
    public const SL = 3.5;
    public const HOLD = 10;
    public const Z5 = -1.5;
    public const MIN_VALUE = 2_000_000_000;
    public const LOCKOUT_DAYS = 14;

    protected $signature = 'research:forward-news-dip {--dry-run : Hitung & tampilkan saja, jangan tulis log} {--from= : Hanya untuk --dry-run: mulai dari tanggal ini (uji coba mundur)}';

    protected $description = 'Paper forward test RB3: turun tajam + berita positif, beli open besok, TP +5% / SL -3,5% / maks 10 hari';

    public function handle(): int
    {
        $from = (string) ($this->option('from') ?: self::START);
        if ($from !== self::START && ! $this->option('dry-run')) {
            $this->error('--from hanya boleh bersama --dry-run (protokol terkunci mulai '.self::START.').');

            return self::FAILURE;
        }

        $logPath = storage_path('app/forward_news_dip/log.jsonl');
        $done = [];
        if (is_file($logPath)) {
            foreach (file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
                $r = json_decode($l, true);
                if (is_array($r) && isset($r['date'], $r['ticker'])) {
                    $done[$r['date'].'|'.$r['ticker']] = true;
                }
            }
        }

        $newsIds = DB::table('news_articles')->whereNotNull('stock_id')->distinct()->pluck('stock_id')->all();
        $rows = DB::table('stock_prices as sp')->join('stocks as s', 's.id', '=', 'sp.stock_id')
            ->whereIn('sp.stock_id', $newsIds)->where('sp.interval_type', '1d')->where('sp.source', '!=', 'seed')
            ->where('sp.price_date', '>=', date('Y-m-d', strtotime($from.' -130 days')))
            ->where('sp.volume', '>', 0)->orderBy('s.code')->orderBy('sp.price_date')
            ->get(['s.code', 'sp.price_date', 'sp.open', 'sp.high', 'sp.low', 'sp.close', 'sp.volume']);

        $series = [];   // code => ['d'=>[], 'o'=>[], 'h'=>[], 'l'=>[], 'c'=>[], 'v'=>[]]
        $count = [];
        foreach ($rows as $r) {
            $d = substr((string) $r->price_date, 0, 10);
            $s = &$series[$r->code];
            foreach (['d' => $d, 'o' => (float) $r->open, 'h' => (float) $r->high, 'l' => (float) $r->low, 'c' => (float) $r->close, 'v' => (float) $r->volume] as $k => $v) {
                $s[$k][] = $v;
            }
            unset($s);
            $count[$d] = ($count[$d] ?? 0) + 1;
        }
        $dates = array_keys(array_filter($count, fn ($n) => $n >= 50));
        sort($dates);

        // Berita positif per saham: kode => [tanggal => jumlah]
        $pos = [];
        $codes = DB::table('stocks')->whereIn('id', $newsIds)->pluck('code', 'id');
        foreach (DB::table('news_articles')->where('sentiment_label', 'positive')->whereNotNull('stock_id')
            ->where('published_at', '>=', date('Y-m-d', strtotime($from.' -5 days')))
            ->get(['stock_id', 'published_at']) as $n) {
            $c = $codes[$n->stock_id] ?? null;
            if ($c) {
                $dd = substr((string) $n->published_at, 0, 10);
                $pos[$c][$dd] = ($pos[$c][$dd] ?? 0) + 1;
            }
        }

        $last = [];     // ticker => tanggal sinyal terakhir (jeda 14 hari)
        $resolved = [];
        $pending = [];
        foreach ($dates as $D) {
            if ($D < $from) {
                continue;
            }
            foreach ($series as $code => $s) {
                $i = array_search($D, $s['d'], true);
                if ($i === false || $i < 61) {
                    continue;
                }
                if (! $this->isSignal($s, $i, $pos[$code] ?? [], $D)) {
                    continue;
                }
                if (isset($last[$code]) && (strtotime($D) - strtotime($last[$code])) / 86400 < self::LOCKOUT_DAYS) {
                    continue;
                }
                $last[$code] = $D;
                $res = $this->simulate($s, $i);
                $row = ['ticker' => $code, 'date' => $D, 'z5' => round($this->z5($s, $i), 3), 'news_pos' => ($pos[$code][$D] ?? 0) + ($pos[$code][date('Y-m-d', strtotime($D.' -1 day'))] ?? 0)];
                if ($res === null) {
                    $pending[] = $row + ['status' => $this->entryOpen($s, $i)];

                    continue;
                }
                $resolved[] = $row + $res + ['universe_net' => $this->universeNet($series, $D)];
            }
        }

        foreach ($resolved as $r) {
            $this->info("{$r['date']} {$r['ticker']}: {$r['reason']} net {$r['net_pct']}% (pasar {$r['universe_net']}%)");
        }
        $this->info(count($resolved).' selesai, '.count($pending).' menunggu.');

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        File::ensureDirectoryExists(dirname($logPath));
        foreach ($resolved as $r) {
            if (! isset($done[$r['date'].'|'.$r['ticker']])) {
                file_put_contents($logPath, json_encode($r, JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
            }
        }
        File::ensureDirectoryExists(base_path('output/forward_news_dip'));
        file_put_contents(base_path('output/forward_news_dip/latest.json'), json_encode([
            'data_date' => end($dates) ?: null, 'generated_at' => now()->toIso8601String(), 'pending' => $pending,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    private function entryOpen(array $s, int $i): string
    {
        return isset($s['o'][$i + 1]) ? 'posisi terbuka' : 'menunggu open besok';
    }

    /** Turun tajam: z5 <= -1.5 (return 5 bar dibagi std 60 return sebelumnya x sqrt 5) + likuid + >=1 berita positif hari D atau D-1. */
    private function isSignal(array $s, int $i, array $pos, string $D): bool
    {
        $z = $this->z5($s, $i);
        if (is_nan($z) || $z > self::Z5) {
            return false;
        }
        $vals = [];
        for ($k = $i - 60; $k < $i; $k++) {
            $vals[] = $s['c'][$k] * $s['v'][$k];
        }
        sort($vals);
        $median = ($vals[29] + $vals[30]) / 2;
        if ($median < self::MIN_VALUE) {
            return false;
        }

        return ($pos[$D] ?? 0) + ($pos[date('Y-m-d', strtotime($D.' -1 day'))] ?? 0) >= 1;
    }

    private function z5(array $s, int $i): float
    {
        $r = [];
        for ($k = $i - 60; $k < $i; $k++) {
            $r[] = $s['c'][$k] / $s['c'][$k - 1] - 1;
        }
        $m = array_sum($r) / 60;
        $var = array_sum(array_map(fn ($x) => ($x - $m) ** 2, $r)) / 59;
        $sd = sqrt($var);
        if ($sd <= 0) {
            return NAN;
        }

        return ($s['c'][$i] / $s['c'][$i - 5] - 1) / ($sd * sqrt(5));
    }

    /** @return array<string,mixed>|null null bila belum selesai (open besok belum ada atau 10 bar belum lengkap tanpa TP/SL) */
    private function simulate(array $s, int $i): ?array
    {
        if (! isset($s['o'][$i + 1])) {
            return null;
        }
        $e = $s['o'][$i + 1];
        $up = $e * (1 + self::TP / 100);
        $dn = $e * (1 - self::SL / 100);
        $end = $i + self::HOLD;
        for ($j = $i + 1; $j <= $end; $j++) {
            if (! isset($s['c'][$j])) {
                return null;
            }
            if ($s['l'][$j] <= $dn) {     // konservatif: bila satu bar kena dua-duanya, stop dianggap kena lebih dulu
                return $this->result($e, $s['d'][$j], 'stop', -self::SL);
            }
            if ($s['h'][$j] >= $up) {
                return $this->result($e, $s['d'][$j], 'target', self::TP);
            }
        }

        return $this->result($e, $s['d'][$end], 'hari-10', ($s['c'][$end] / $e - 1) * 100);
    }

    /** @return array<string,mixed> */
    private function result(float $entry, string $exitDate, string $reason, float $gross): array
    {
        return ['entry' => $entry, 'exit_date' => $exitDate, 'reason' => $reason, 'gross_pct' => round($gross, 3), 'net_pct' => round($gross - self::FEE, 3)];
    }

    /** Pembanding: rata-rata net semua saham likuid (punya berita) yang dibeli open D+1 dengan aturan keluar yang sama. */
    private array $uniCache = [];

    private function universeNet(array $series, string $D): float
    {
        if (isset($this->uniCache[$D])) {
            return $this->uniCache[$D];
        }
        $nets = [];
        foreach ($series as $s) {
            $i = array_search($D, $s['d'], true);
            if ($i === false || $i < 61) {
                continue;
            }
            $vals = [];
            for ($k = $i - 60; $k < $i; $k++) {
                $vals[] = $s['c'][$k] * $s['v'][$k];
            }
            sort($vals);
            if (($vals[29] + $vals[30]) / 2 < self::MIN_VALUE) {
                continue;
            }
            $r = $this->simulate($s, $i);
            if ($r !== null) {
                $nets[] = $r['net_pct'];
            }
        }

        return $this->uniCache[$D] = $nets ? round(array_sum($nets) / count($nets), 3) : 0.0;
    }
}
