<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Tests\TestCase;

class EvaluateDailyComboTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function file(string $content = ''): string
    {
        $this->files[] = $path = tempnam(sys_get_temp_dir(), 'pa6');
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * Satu saham likuid: ayunan di bawah 278, tiap putaran ditutup candle tembus bervolume besar lalu turun lagi.
     * IHSG naik pada putaran genap saja.
     *
     * @return array{prices: string, index: string}
     */
    private function inputs(?int $jumpAt = null): array
    {
        $prices = "ticker,date,open,high,low,close,volume\n";
        $index = "date,close\n";
        $day = 0;
        for ($round = 0; $round < 8; $round++) {
            $ohlc = [];
            for ($w = 0; $w < 3; $w++) {
                foreach ([270, 272, 274, 276, 274, 272, 270, 268] as $i => $c) {
                    $ohlc[] = [$c, $i === 3 ? 278 : $c + 1, $i === 7 ? 267 : $c - 1, $c, 200_000_000];
                }
            }
            $ohlc[] = [270, 284, 270, 282, 800_000_000];
            $ohlc[] = [282, 284, 276, 278, 200_000_000];
            $ohlc[] = [278, 279, 270, 272, 200_000_000];
            foreach ($ohlc as $k => [$o, $h, $l, $c, $v]) {
                $date = Carbon::parse('2024-01-01')->addDays($day)->toDateString();
                if ($day === $jumpAt) {
                    [$o, $h, $l, $c] = [$o * 3, $h * 3, $l * 3, $c * 3];
                }
                $prices .= "XTST,$date,$o,$h,$l,$c,$v\n";
                $level = 5000 + $day + ($k === 24 && $round % 2 === 1 ? -50 : 0);
                $index .= "$date,$level\n";
                $day++;
            }
        }

        return ['prices' => $this->file($prices), 'index' => $this->file($index)];
    }

    private function runOn(array $inputs): array
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 08:00:00', 'Asia/Jakarta'));
        $out = $this->file();
        $this->artisan('patterns:evaluate-daily', ['--prices' => $inputs['prices'], '--index' => $inputs['index'], '--out' => $out])
            ->assertSuccessful();

        return json_decode((string) file_get_contents($out), true);
    }

    public function test_buys_next_open_and_sells_on_tenth_close_with_index_filter(): void
    {
        $result = $this->runOn($this->inputs());
        $kf1 = $result['tahap']['kf1']['h10'];

        $this->assertGreaterThan(0, $kf1['n']);
        $this->assertLessThan($result['tahap']['ma20']['h10']['n'], $kf1['n']); // putaran ganjil tersaring IHSG
        // satu saham: pembandingnya dirinya sendiri pada tanggal yang sama
        $this->assertEquals(0.0, $kf1['selisih_vs_acak_pct']);
        $this->assertFalse($result['lulus']);
    }

    public function test_windows_with_impossible_jumps_are_dropped(): void
    {
        $clean = $this->runOn($this->inputs());
        $dirty = $this->runOn($this->inputs(jumpAt: 80));

        $this->assertLessThan($clean['tahap']['pemicu']['h10']['n'], $dirty['tahap']['pemicu']['h10']['n']);
    }
}
