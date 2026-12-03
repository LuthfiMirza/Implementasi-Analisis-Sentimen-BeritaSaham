<?php

namespace Tests\Feature;

use App\Services\Trading\ChartPatternDetector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChartPatternDetectorTest extends TestCase
{
    private function detector(): ChartPatternDetector
    {
        return new ChartPatternDetector;
    }

    /** @param list<array{0: float, 1: float, 2: float, 3: float}> $ohlc */
    private function bars(array $ohlc, string $start = '2026-12-01 09:00:00'): array
    {
        return array_map(function (int $i, array $c) use ($start) {
            $t = Carbon::parse($start, 'UTC')->addMinutes(15 * $i);

            return ['time' => $t->timestamp, 'raw_time' => $t->toDateTimeString(), 'raw_date' => $t->toDateString(),
                'open' => $c[0], 'high' => $c[1], 'low' => $c[2], 'close' => $c[3], 'volume' => 1000];
        }, array_keys($ohlc), $ohlc);
    }

    /** Naik pelan 6 candle sempit, candle ke-7 hijau, candle ke-8 merah menelannya. */
    private function engulfing(): array
    {
        $ohlc = [];
        foreach ([260, 262, 264, 266, 268, 270] as $c) {
            $ohlc[] = [$c - 2, $c, $c - 2, $c];
        }
        $ohlc[] = [270, 274, 270, 274];
        $ohlc[] = [274, 276, 264, 266];

        return $this->bars($ohlc);
    }

    /** Harga bolak-balik: puncak 278 setiap 8 candle, lembah 268. */
    private function ranging(int $waves = 4): array
    {
        $ohlc = [];
        for ($w = 0; $w < $waves; $w++) {
            foreach ([270, 272, 274, 276, 274, 272, 270, 268] as $i => $c) {
                $ohlc[] = [$c, $i === 3 ? 278 : $c + 1, $i === 7 ? 267 : $c - 1, $c];
            }
        }

        return $this->bars($ohlc);
    }

    public function test_bearish_engulfing_is_detected(): void
    {
        $bars = $this->engulfing();

        $this->assertSame('bear_engulfing', $this->detector()->candlePattern($bars, 7));
    }

    public function test_narrow_candles_get_no_label(): void
    {
        $bars = $this->engulfing();
        $bars[7] = array_merge($bars[7], ['open' => 274, 'high' => 274, 'low' => 268, 'close' => 268]); // 6 poin < 4 fraksi (8)

        $this->assertNull($this->detector()->candlePattern($bars, 7));
    }

    public function test_forming_and_off_grid_bars_are_not_read(): void
    {
        $bars = $this->engulfing(); // candle terakhir mulai 10:45
        $snapshot = array_merge($bars[0], ['raw_time' => '2026-12-01 09:07:02']);

        $during = $this->detector()->closedBars([$snapshot, ...$bars], '15m', Carbon::parse('2026-12-01 11:05:00', 'Asia/Jakarta'));
        $after = $this->detector()->closedBars($bars, '15m', Carbon::parse('2026-12-01 11:11:00', 'Asia/Jakarta'));

        $this->assertCount(7, $during);
        $this->assertCount(8, $after);
    }

    public function test_today_daily_bar_waits_for_the_close(): void
    {
        $bar = ['time' => '2026-12-01', 'raw_date' => '2026-12-01', 'open' => 1, 'high' => 1, 'low' => 1, 'close' => 1];

        $this->assertCount(0, $this->detector()->closedBars([$bar], '1d', Carbon::parse('2026-12-01 15:00:00', 'Asia/Jakarta')));
        $this->assertCount(1, $this->detector()->closedBars([$bar], '1d', Carbon::parse('2026-12-01 16:30:00', 'Asia/Jakarta')));
        $this->assertCount(0, $this->detector()->closedBars([$bar], '1w', Carbon::parse('2026-12-03 17:00:00', 'Asia/Jakarta')));
    }

    public function test_levels_and_breakout_use_only_earlier_candles(): void
    {
        $bars = $this->ranging();
        $result = $this->detector()->detect($bars, '15m', Carbon::parse('2026-12-02 00:00:00', 'Asia/Jakarta'));

        $this->assertSame(278.0, $result['resistance']['price']);
        $this->assertSame(267.0, $result['support']['price']);
        $this->assertGreaterThanOrEqual(3, $result['resistance']['touches']);
        $this->assertSame(0, $result['resistance']['closes_beyond']);

        $broken = [...$bars, ...$this->bars([[270, 284, 270, 282]], '2026-12-01 17:00:00')];
        $events = $this->detector()->events($broken);
        $up = array_values(array_filter($events, fn ($e) => $e['code'] === 'break_up'));

        $this->assertCount(1, $up);
        $this->assertSame(count($broken) - 1, $up[0]['i']);
        $this->assertSame(278.0, $up[0]['level']);
        // kejadian lama tidak berubah setelah candle baru datang
        $this->assertSame($this->detector()->events($bars), array_values(array_filter($events, fn ($e) => $e['i'] < count($bars))));
    }

    public function test_support_far_above_price_is_not_drawn(): void
    {
        // setelah rentang 267-278, harga jatuh jauh ke bawah: lembah lama tidak lagi disebut support
        $bars = [...$this->ranging(), ...$this->bars([[250, 252, 238, 240], [240, 241, 236, 238]], '2026-12-01 17:00:00')];

        $levels = $this->detector()->levelsAt($bars, count($bars), $this->detector()->pivots($bars));

        $this->assertNull($levels['support']);
        $this->assertSame(278.0, $levels['resistance']['price']);
    }

    public function test_evaluate_command_compares_labels_with_random_entries(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 08:00:00', 'Asia/Jakarta'));
        $this->seedStock('XTST');
        $day = Carbon::parse('2026-12-01');
        for ($d = 0; $d < 9; $d++) {
            // tiga ayunan di rentang, satu candle tembus, satu candle lanjutan (untuk harga beli)
            $ohlc = [...array_map(fn ($b) => [$b['open'], $b['high'], $b['low'], $b['close']], $this->ranging(3)), [270, 284, 270, 282], [282, 284, 280, 282]];
            foreach ($this->bars($ohlc, $day->copy()->addDays($d)->toDateString().' 09:00:00') as $b) {
                DB::table('intraday_prices')->insert(['stock_code' => 'XTST', 'interval' => '15m', 'bar_time' => $b['raw_time'],
                    'open' => $b['open'], 'high' => $b['high'], 'low' => $b['low'], 'close' => $b['close'], 'volume' => 10_000_000,
                    'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $out = tempnam(sys_get_temp_dir(), 'pa1');

        $this->artisan('patterns:evaluate', ['--out' => $out])->assertSuccessful();

        $result = json_decode((string) file_get_contents($out), true);
        $this->assertSame(1, $result['saham']);
        $this->assertSame(4, $result['hari']); // 5 hari pertama hanya dipakai untuk menilai likuiditas
        // hanya satu saham, jadi pembandingnya dirinya sendiri: selisih nol
        foreach ($result['pola'] as $row) {
            $this->assertEquals(0.0, $row['h4']['selisih_vs_acak_pct']);
        }
        unlink($out);
        Carbon::setTestNow();
    }

    public function test_chart_data_carries_patterns(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'Asia/Jakarta'));
        $this->seedStock('XTST');
        foreach ($this->ranging() as $b) {
            DB::table('intraday_prices')->insert(['stock_code' => 'XTST', 'interval' => '15m', 'bar_time' => $b['raw_time'],
                'open' => $b['open'], 'high' => $b['high'], 'low' => $b['low'], 'close' => $b['close'], 'volume' => 1000,
                'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAsUser()->getJson(route('pola.chart-data', 'XTST').'?tf=15m')
            ->assertOk()
            ->assertJsonPath('patterns.resistance.price', 278)
            ->assertJsonPath('patterns.closed_bars', 32);

        $this->actingAsUser()->get(route('pola.show', 'XTST'))->assertOk()->assertSee('togglePatterns()', false);
        Carbon::setTestNow();
    }
}
