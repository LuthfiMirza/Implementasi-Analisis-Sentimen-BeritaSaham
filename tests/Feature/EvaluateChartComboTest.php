<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EvaluateChartComboTest extends TestCase
{
    /**
     * Sembilan hari: harga bolak-balik di bawah 278, lalu satu candle menembusnya dengan volume besar.
     * IHSG naik di hari genap dan turun di hari ganjil.
     */
    private function seedDays(): void
    {
        $this->seedStock('XTST');
        for ($d = 0; $d < 9; $d++) {
            $ohlc = [];
            for ($w = 0; $w < 3; $w++) {
                foreach ([270, 272, 274, 276, 274, 272, 270, 268] as $i => $c) {
                    $ohlc[] = [$c, $i === 3 ? 278 : $c + 1, $i === 7 ? 267 : $c - 1, $c, 10_000_000];
                }
            }
            $ohlc[] = [270, 284, 270, 282, 40_000_000]; // tembus, volume 4x
            $ohlc[] = [282, 288, 280, 286, 10_000_000];
            $index = 5000 + ($d % 2 === 0 ? 10 : -10) * ($d + 1);
            $day = Carbon::parse('2026-11-23 09:00:00', 'UTC')->addDays($d);
            foreach ($ohlc as $k => [$o, $h, $l, $c, $v]) {
                $time = $day->copy()->addMinutes(15 * $k)->toDateTimeString();
                foreach ([['XTST', $o, $h, $l, $c, $v], ['COMPOSITE', $index, $index, $index, $index, 0]] as [$code, $a, $b, $e, $f, $g]) {
                    DB::table('intraday_prices')->insert(['stock_code' => $code, 'interval' => '15m', 'bar_time' => $time,
                        'open' => $a, 'high' => $b, 'low' => $e, 'close' => $f, 'volume' => $g,
                        'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function test_each_stage_only_narrows_and_index_filter_uses_previous_close(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 08:00:00', 'Asia/Jakarta'));
        $this->seedDays();
        $out = tempnam(sys_get_temp_dir(), 'pa5');

        $this->artisan('patterns:evaluate-combo', ['--out' => $out])->assertSuccessful();

        $result = json_decode((string) file_get_contents($out), true);
        $stages = $result['tahap'];
        $this->assertSame(1, $result['saham']); // IHSG tidak dihitung sebagai saham
        $this->assertGreaterThan(0, $stages['kf1']['n']);
        $this->assertGreaterThanOrEqual($stages['volume']['n'], $stages['pemicu']['n']);
        $this->assertGreaterThanOrEqual($stages['ma20']['n'], $stages['volume']['n']);
        // hari ganjil IHSG di bawah penutupan kemarin, jadi sebagian sinyal tersaring
        $this->assertLessThan($stages['ma20']['n'], $stages['kf1']['n']);
        $this->assertFalse($result['lulus']); // n jauh di bawah 100
        unlink($out);
        Carbon::setTestNow();
    }

    public function test_to_option_cuts_later_days(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 08:00:00', 'Asia/Jakarta'));
        $this->seedDays();
        $out = tempnam(sys_get_temp_dir(), 'pa5');

        $this->artisan('patterns:evaluate-combo', ['--out' => $out, '--to' => '2026-11-29'])->assertSuccessful();

        $result = json_decode((string) file_get_contents($out), true);
        $this->assertSame('2026-11-29', $result['periode'][1]);
        unlink($out);
        Carbon::setTestNow();
    }
}
