<?php

namespace App\Services\Trading;

use App\Models\ChartAnnotation;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Ringkasan semua uji maju tanpa uang yang sedang berjalan. Angka hasil (rata-rata/return) sengaja
 * tidak dikembalikan sebelum syarat evaluasi di protokol masing-masing terpenuhi.
 * Target dan tanggal di bawah disalin dari docs/research/*PROTOCOL.md; jangan diubah di sini saja.
 */
class ForwardBoardService
{
    /** @return list<array<string, mixed>> */
    public function rows(User $user): array
    {
        return [
            $this->pattern('B', 'Pola B — hijau kuat', 'Naik ≥5% sehari, volume ≥1,1×, di atas rata-rata 20 hari. Beli tutup besok, jual hari ke-20, tanpa stop.'),
            $this->pattern('A', 'Pola A — jenuh jual', 'RSI ≤31 dan harga ≤86% rata-rata 20 hari. Beli tutup besok, jual hari ke-20, tanpa stop.'),
            $this->stopVariant(),
            $this->basket('FWD-R6', 'Keranjang R6', 'Keranjang momentum 10 saham dengan filter tren IHSG.'),
            $this->basket('FWD-R6A', 'Keranjang R6 + rem', 'R6 ditambah porsi 50% saat IHSG di bawah rata-rata 50 hari.'),
            $this->reversal(),
            $this->gapReversal(),
            $this->newsDip(),
            $this->manualMarks($user),
        ];
    }

    /** @return array<string, mixed> */
    private function pattern(string $code, string $name, string $rule): array
    {
        $closed = [];
        foreach ($this->log('forward_patterns') as $row) {
            if (($row['pattern'] ?? null) === $code && ($row['status'] ?? null) === 'closed') {
                $closed[$row['ticker'].'|'.$row['signal_date']] = (float) $row['net_pct'];
            }
        }
        $latest = $this->latest('forward_patterns');
        $open = collect($latest['trades'] ?? [])->where('pattern', $code)->where('status', 'open')->count();

        return $this->row($name, $rule, 'docs/research/FORWARD_PATTERNS_PROTOCOL.md', '2026-12-01', '2027-12-01',
            count($closed), 40, 'trade selesai', $open.' posisi berjalan', $latest['data_date'] ?? null,
            fn () => 'Rata-rata per trade setelah biaya: '.$this->pct($this->average($closed)));
    }

    /** @return array<string, mixed> */
    private function stopVariant(): array
    {
        $pairs = [];
        foreach ($this->log('forward_patterns_stop') as $row) {
            if (($row['status'] ?? null) === 'closed' && ($row['base_status'] ?? null) === 'closed') {
                $pairs[$row['ticker'].'|'.$row['signal_date']] = [(float) $row['net_pct'], (float) $row['base_net_pct']];
            }
        }
        $latest = $this->latest('forward_patterns_stop');
        $open = collect($latest['trades'] ?? [])->where('status', 'open')->count();

        return $this->row('B-S8 — Pola B dengan stop 8%', 'Sama seperti Pola B, ditambah jual bila harga tutup turun 8%.',
            'docs/research/FORWARD_PATTERN_B_STOP_PROTOCOL.md', '2026-12-04', '2027-12-03', count($pairs), 40,
            'pasangan selesai', $open.' posisi berjalan', $latest['data_date'] ?? null,
            fn () => 'Rata-rata setelah biaya: dengan stop '.$this->pct($this->average(array_column($pairs, 0)))
                .', tanpa stop '.$this->pct($this->average(array_column($pairs, 1))));
    }

    /** @return array<string, mixed> */
    private function basket(string $portfolio, string $name, string $rule): array
    {
        $latest = $this->latest('forward_basket');
        $p = $latest['portfolios'][$portfolio] ?? null;
        $months = max(0, min(12, (int) Carbon::parse('2026-12-01')->diffInMonths(now(), false)));
        $state = null;
        if ($p) {
            $holdings = count((array) ($p['holdings'] ?? []));
            $state = $holdings === 0 ? 'seluruhnya kas' : $holdings.' saham, eksposur '.round(((float) $p['exposure_applied']) * 100).'%';
        }

        return $this->row($name, $rule, 'docs/research/FORWARD_BASKET_PROTOCOL.md', '2026-12-01', '2027-11-30', $months, 12,
            'bulan berjalan', $state, $latest['data_date'] ?? null,
            fn () => $p ? 'Return sejak mulai '.$this->pct(((float) $p['return_since_start']) * 100)
                .', turun terdalam '.$this->pct(((float) $p['max_drawdown']) * 100) : 'Belum ada catatan.');
    }

    /** @return array<string, mixed> */
    private function reversal(): array
    {
        $days = [];
        foreach ($this->log('forward_reversal') as $row) {
            $days[$row['date']]['net'][] = (float) $row['net_pct'];
            $days[$row['date']]['mkt'] = (float) $row['universe_gross'];
        }
        $net = array_map(fn ($d) => array_sum($d['net']) / count($d['net']), $days);
        $excess = array_map(fn ($d) => array_sum($d['net']) / count($d['net']) + 0.8 - $d['mkt'], $days);
        $latest = $this->latest('forward_reversal');

        return $this->row('RB1 — Reversal bar pertama', 'Tiap hari beli 10 saham paling turun di bar 15 menit pertama (09:15), jual penutupan.',
            'docs/research/FORWARD_REVERSAL_BAR1_PROTOCOL.md', '2026-12-16', '2027-06-30', count($days), 60,
            'hari tercatat', '10 saham per hari', $latest['data_date'] ?? null,
            fn () => 'Per hari setelah biaya: '.$this->pct($this->average($net)).', selisih vs rata-rata pasar '.$this->pct($this->average($excess)));
    }

    /** @return array<string, mixed> */
    private function gapReversal(): array
    {
        $days = [];
        $trades = [];
        foreach ($this->log('forward_gap_reversal') as $row) {
            if (($row['ticker'] ?? null) === null) {
                continue;
            }
            $days[$row['date']][] = (float) $row['net_pct'];
            $trades[] = (float) $row['net_pct'];
        }
        $net = array_map(fn ($v) => array_sum($v) / count($v), $days);
        $latest = $this->latest('forward_gap_reversal');
        $pending = count($latest['pending'] ?? []);

        return $this->row('RB2 — Gap turun ≥3%', 'Saham yang gap turun ≥3% saat buka: beli 09:15, jual penutupan hari bursa berikutnya (maks. 10 per hari).',
            'docs/research/FORWARD_GAP_REVERSAL_PROTOCOL.md', '2026-12-16', '2027-06-30', count($days), 30,
            'hari ber-trade', $pending.' posisi menunggu penutupan besok', $latest['data_date'] ?? null,
            fn () => 'Per hari setelah biaya: '.$this->pct($this->average($net)).' ('.count($trades).' trade)');
    }

    /** @return array<string, mixed> */
    private function newsDip(): array
    {
        $trades = [];
        foreach ($this->log('forward_news_dip') as $row) {
            if (isset($row['net_pct'])) {
                $trades[] = (float) $row['net_pct'];
            }
        }
        $latest = $this->latest('forward_news_dip');
        $pending = count($latest['pending'] ?? []);

        return $this->row('RB3 — Turun tajam + berita positif', 'Saham turun tajam lalu ada berita positif: beli open besok, target +5%, stop −3,5%, maksimal 10 hari.',
            'docs/research/FORWARD_NEWS_DIP_PROTOCOL.md', '2026-12-16', '2027-06-30', count($trades), 30,
            'trade selesai', $pending.' posisi menunggu', $latest['data_date'] ?? null,
            fn () => 'Per trade setelah biaya: '.$this->pct($this->average($trades)).' ('.count($trades).' trade)');
    }

    /** @return array<string, mixed> */
    private function manualMarks(User $user): array
    {
        $count = ChartAnnotation::where('user_id', $user->id)->where('kind', 'buy')->get()
            ->filter(fn (ChartAnnotation $a) => $a->isForward())->count();

        return $this->row('Tanda Beli manual', 'Tandamu di chart sejak 2 Des; jual dengan trailing stop 5% lalu 2,5% setelah +10%.',
            'docs/research/MANUAL_MARKS_TS_PROTOCOL.md', '2026-12-02', null, $count, 20, 'tanda uji maju',
            'dinilai setelah 20–30 tanda', null, fn () => 'Hasil per tanda ada di jurnal Lab Pola.');
    }

    /** @return array<string, mixed> */
    private function row(string $name, string $rule, string $protocol, string $start, ?string $deadline, int $count,
        int $target, string $unit, ?string $state, ?string $dataDate, callable $result): array
    {
        $ready = $count >= $target || ($deadline !== null && now()->toDateString() >= $deadline);

        return [
            'name' => $name,
            'rule' => $rule,
            'protocol' => $protocol,
            'start' => Carbon::parse($start),
            'deadline' => $deadline ? Carbon::parse($deadline) : null,
            'count' => $count,
            'target' => $target,
            'unit' => $unit,
            'progress' => min(100, (int) round($count / $target * 100)),
            'state' => $state,
            'data_date' => $dataDate ? Carbon::parse($dataDate) : null,
            'stale' => $dataDate !== null
                && Carbon::parse($dataDate)->diffInDays(now()->startOfDay()) > (int) config('forward_board.stale_after_days'),
            'ready' => $ready,
            'result' => $ready ? $result() : null,
        ];
    }

    /** @return iterable<array<string, mixed>> */
    private function log(string $name): iterable
    {
        $path = config('forward_board.log_dir')."/{$name}/log.jsonl";
        if (! is_file($path)) {
            return;
        }
        foreach (new \SplFileObject($path) as $line) {
            $row = json_decode((string) $line, true);
            if (is_array($row)) {
                yield $row;
            }
        }
    }

    /** @return array<string, mixed> */
    private function latest(string $name): array
    {
        $path = config('forward_board.output_dir')."/{$name}/latest.json";
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? $data : [];
    }

    /** @param array<int|string, float> $values */
    private function average(array $values): ?float
    {
        return $values === [] ? null : array_sum($values) / count($values);
    }

    private function pct(?float $value): string
    {
        return $value === null ? '—' : ($value > 0 ? '+' : '').number_format($value, 2, ',', '.').'%';
    }
}
