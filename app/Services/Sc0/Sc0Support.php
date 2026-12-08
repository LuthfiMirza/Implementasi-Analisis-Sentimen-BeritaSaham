<?php

namespace App\Services\Sc0;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * Pembantu bersama command SC0. Semua method di sini hanya MEMBACA database.
 */
class Sc0Support
{
    public const SOURCE = 'sc0_backfill';

    /** Sumber yang tidak boleh ikut hitungan bar/verifikasi. */
    public const EXCLUDED_SOURCES = ['seed', 'command'];

    /**
     * Kode unik dari idx_daily_summaries beserta nama & saham beredar terbaru.
     *
     * @return array<string, array{code:string,name:?string,listed_shares:?int}>
     */
    public static function idxCodes(): array
    {
        $rows = DB::table('idx_daily_summaries as d')
            ->joinSub(
                DB::table('idx_daily_summaries')->selectRaw('stock_code, MAX(trade_date) as md')->groupBy('stock_code'),
                'm',
                fn ($j) => $j->on('d.stock_code', '=', 'm.stock_code')->on('d.trade_date', '=', 'm.md')
            )
            ->orderBy('d.stock_code')
            ->get(['d.stock_code', 'd.stock_name', 'd.listed_shares']);

        $out = [];
        foreach ($rows as $r) {
            $code = strtoupper(trim((string) $r->stock_code));
            if ($code === '') {
                continue;
            }
            $out[$code] = [
                'code' => $code,
                'name' => $r->stock_name !== null ? trim((string) $r->stock_name) : null,
                'listed_shares' => $r->listed_shares !== null ? (int) $r->listed_shares : null,
            ];
        }

        return $out;
    }

    /**
     * Tanggal harga yang sudah ada per kode (semua sumber), untuk dilewati saat backfill.
     *
     * @return array<string, array<string, true>> kode => [tanggal => true]
     */
    public static function existingDates(string $code = ''): array
    {
        $q = DB::table('stock_prices as p')->join('stocks as s', 's.id', '=', 'p.stock_id');
        $q->selectRaw('s.code as code, DATE(p.price_date) as d')->distinct();

        $out = [];
        foreach ($q->get() as $r) {
            $out[strtoupper($r->code)][substr((string) $r->d, 0, 10)] = true;
        }

        return $out;
    }

    /**
     * Tanggal bar "nyata" per kode (tanpa seed/command), untuk hitung jumlah bar.
     *
     * @return array<string, array<string, true>>
     */
    public static function realBarDates(): array
    {
        $q = DB::table('stock_prices as p')->join('stocks as s', 's.id', '=', 'p.stock_id')
            ->where(function ($w) {
                $w->whereNull('p.source')->orWhereNotIn('p.source', self::EXCLUDED_SOURCES);
            })
            ->selectRaw('s.code as code, DATE(p.price_date) as d')->distinct();

        $out = [];
        foreach ($q->get() as $r) {
            $out[strtoupper($r->code)][substr((string) $r->d, 0, 10)] = true;
        }

        return $out;
    }

    /** @return array<string, int> kode => id stocks */
    public static function stockIds(): array
    {
        return DB::table('stocks')->pluck('id', 'code')->mapWithKeys(fn ($id, $c) => [strtoupper($c) => (int) $id])->all();
    }

    public static function stocksHasListedShares(): bool
    {
        return Schema::hasColumn('stocks', 'listed_shares');
    }

    /**
     * Jalankan skrip pengambil harga. Mengembalikan [exitCode, output].
     *
     * @param  list<string>  $codes
     * @return array{0:int,1:string}
     */
    public static function runFetcher(string $python, string $script, array $codes, string $outFile, float $years, int $timeout): array
    {
        $dir = dirname($outFile);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $codesFile = $outFile.'.codes';
        file_put_contents($codesFile, implode("\n", $codes)."\n");

        $p = new Process([$python, $script, '--codes-file', $codesFile, '--out', $outFile, '--years', (string) $years]);
        $p->setTimeout($timeout);
        $p->run();
        @unlink($codesFile);

        return [$p->getExitCode() ?? 1, trim($p->getOutput().$p->getErrorOutput())];
    }

    /**
     * Baca cache JSONL hasil fetcher.
     *
     * @return array<string, array<string, array<string, mixed>>> kode => [tanggal => baris]
     */
    public static function readCache(string $file): array
    {
        $out = [];
        $fh = @fopen($file, 'r');
        if (! $fh) {
            return $out;
        }
        while (($line = fgets($fh)) !== false) {
            $row = json_decode(trim($line), true);
            if (! is_array($row) || empty($row['code']) || empty($row['date']) || ! isset($row['close'])) {
                continue;
            }
            $out[strtoupper($row['code'])][$row['date']] = $row;
        }
        fclose($fh);

        return $out;
    }

    /** @return array<string, string> */
    public static function readFailed(string $file): array
    {
        $f = $file.'.failed';
        if (! is_file($f)) {
            return [];
        }

        return json_decode((string) file_get_contents($f), true) ?: [];
    }

    /**
     * Baca split per kode dari <cache>.splits.json (ditulis skrip python).
     *
     * @return array<string, list<array{date:string,ratio:float}>>
     */
    public static function readSplits(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }
        $raw = json_decode((string) file_get_contents($file), true);
        if (! is_array($raw)) {
            return [];
        }
        unset($raw['_errors']);
        $out = [];
        foreach ($raw as $code => $items) {
            foreach ((array) $items as $it) {
                if (isset($it['date'], $it['ratio']) && (float) $it['ratio'] > 0) {
                    $out[strtoupper((string) $code)][] = ['date' => (string) $it['date'], 'ratio' => (float) $it['ratio']];
                }
            }
        }

        return $out;
    }

    /**
     * Faktor pembagi untuk menyesuaikan close mentah (IDX) pada $date ke basis "disesuaikan split":
     * hasil kali ratio semua split yang tanggalnya SETELAH $date. close_adj = close_mentah / faktor.
     * Split pada tanggal yang sama dengan $date tidak ikut (harga hari itu sudah memakai harga baru).
     *
     * @param  list<array{date:string,ratio:float}>  $splits
     */
    public static function splitFactor(array $splits, string $date): float
    {
        $f = 1.0;
        foreach ($splits as $s) {
            if ($s['date'] > $date) {
                $f *= $s['ratio'];
            }
        }

        return $f;
    }

    public static function quarantinePath(): string
    {
        return storage_path('app/sc0/quarantine.json');
    }

    /**
     * Daftar karantina; null bila file belum ada (verify belum pernah dijalankan).
     *
     * @return array<string, mixed>|null kode => detail
     */
    public static function readQuarantine(?string $file = null): ?array
    {
        $file ??= self::quarantinePath();
        if (! is_file($file)) {
            return null;
        }
        $raw = json_decode((string) file_get_contents($file), true);
        if (! is_array($raw) || ! isset($raw['codes']) || ! is_array($raw['codes'])) {
            return null;
        }

        return array_change_key_case($raw['codes'], CASE_UPPER);
    }

    /** @param list<int|float> $v */
    public static function median(array $v): float
    {
        if ($v === []) {
            return 0.0;
        }
        sort($v);
        $n = count($v);
        $m = intdiv($n, 2);

        return $n % 2 ? (float) $v[$m] : ($v[$m - 1] + $v[$m]) / 2;
    }
}
