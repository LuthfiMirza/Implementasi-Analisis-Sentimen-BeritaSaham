<?php

namespace Tests\Feature;

use App\Services\Trading\ChartPatternDetector;
use App\Services\Trading\ChartPatternGuide;
use App\Services\Trading\ChartShapeDetector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChartShapeDetectorTest extends TestCase
{
    private function detector(): ChartShapeDetector
    {
        return app(ChartShapeDetector::class);
    }

    /** Deret harga tutup menjadi candle: open = tutup sebelumnya, ekor 1 poin. */
    private function bars(array $closes): array
    {
        $bars = [];
        $prev = $closes[0];
        foreach ($closes as $i => $c) {
            $t = Carbon::parse('2026-12-01 09:00:00', 'UTC')->addMinutes(15 * $i);
            $bars[] = ['time' => $t->timestamp, 'raw_time' => $t->toDateTimeString(), 'raw_date' => $t->toDateString(),
                'open' => $prev, 'high' => max($prev, $c) + 1, 'low' => min($prev, $c) - 1, 'close' => $c, 'volume' => 1000];
            $prev = $c;
        }

        return $bars;
    }

    private function flat(int $n, int $price = 300): array
    {
        return array_map(fn ($i) => $price + ($i % 2) * 2, range(0, $n - 1));
    }

    /** Naik ke puncak 340, turun ke 320, naik ke 340 lagi, lalu turun menembus 320. */
    private function doubleTop(): array
    {
        return [...$this->flat(24), 306, 314, 322, 330, 340, 332, 326, 320, 326, 332, 340, 334, 328, 324, 322, 312, 306];
    }

    private function find(array $shapes, string $code): array
    {
        return array_values(array_filter($shapes, fn ($s) => $s['code'] === $code));
    }

    public function test_double_top_is_confirmed_only_when_neckline_breaks(): void
    {
        $closes = $this->doubleTop();
        $full = $this->find($this->detector()->shapes($this->bars($closes)), 'double_top');
        $before = $this->find($this->detector()->shapes($this->bars(array_slice($closes, 0, -2))), 'double_top');

        $this->assertCount(1, $full);
        $this->assertSame('sah', $full[0]['status']);
        $this->assertSame(319, (int) $full[0]['level']);
        $this->assertSame(count($closes) - 2, $full[0]['known']); // candle 312
        $this->assertSame('terbentuk', $before[0]['status']);
    }

    public function test_double_bottom_is_the_mirror(): void
    {
        $closes = array_map(fn ($c) => 640 - $c, $this->doubleTop());
        $found = $this->find($this->detector()->shapes($this->bars($closes)), 'double_bottom');

        $this->assertSame('sah', $found[0]['status']);
        $this->assertSame(321, (int) $found[0]['level']);
        $this->assertGreaterThan(0, $found[0]['lines'][0][0][1]); // harga garis kembali positif
    }

    public function test_ascending_triangle_breaking_up(): void
    {
        $closes = [...$this->flat(24), 310, 320, 330, 340, 332, 324, 316, 310, 318, 326, 334, 340, 336, 332, 328, 322, 328, 334, 338, 346, 350];
        $found = $this->find($this->detector()->shapes($this->bars($closes)), 'triangle_up');

        $this->assertNotEmpty($found);
        $this->assertSame('atap rata', $found[0]['kind']);
        $this->assertSame(341, (int) $found[0]['level']);
    }

    public function test_bull_flag_breaking_up(): void
    {
        $closes = [...$this->flat(30), 310, 320, 330, 340, 350, 348, 346, 344, 343, 342, 352, 356];
        $found = $this->find($this->detector()->shapes($this->bars($closes)), 'bull_flag');

        $this->assertCount(1, $found);
        $this->assertSame('sah', $found[0]['status']);
        $this->assertSame(40, $found[0]['known']); // candle 352
    }

    public function test_confirmed_shapes_never_depend_on_later_candles(): void
    {
        mt_srand(20261203);
        $price = 1000;
        $closes = [];
        for ($i = 0; $i < 700; $i++) {
            $price = max(600, $price + 5 * mt_rand(-4, 4) + (mt_rand(0, 40) === 0 ? 5 * mt_rand(-20, 20) : 0));
            $closes[] = $price;
        }
        $bars = $this->bars($closes);
        $all = $this->detector()->events($bars);
        $this->assertGreaterThan(5, count($all));
        $key = fn (array $e) => $e['i'].'|'.$e['code'].'|'.round((float) $e['level'], 4);

        foreach ([150, 233, 377, 512, 640] as $length) {
            $prefix = $this->detector()->events(array_slice($bars, 0, $length));
            $expected = array_filter($all, fn ($e) => $e['i'] < $length);

            $this->assertSame(array_values(array_map($key, $expected)), array_values(array_map($key, $prefix)), "potongan $length");
        }
    }

    public function test_forming_shape_says_what_it_waits_for_and_when_it_is_void(): void
    {
        $bars = $this->bars(array_slice($this->doubleTop(), 0, -2));
        $top = $this->find($this->detector()->detect($bars, '15m', Carbon::parse('2026-12-05 08:00:00', 'Asia/Jakarta')), 'double_top')[0];

        $this->assertSame('DUA PUNCAK ?', $top['short']);
        $this->assertSame([['dir' => 'below', 'price' => 319.0]], $top['triggers']);
        $this->assertSame('jadi bila candle ditutup di bawah 319', $top['note']);
        $this->assertStringStartsWith('Batal bila candle ditutup di atas ', $top['cancel']);

        $mirror = $this->bars(array_map(fn ($c) => 640 - $c, array_slice($this->doubleTop(), 0, -2)));
        $bottom = $this->find($this->detector()->detect($mirror, '15m', Carbon::parse('2026-12-05 08:00:00', 'Asia/Jakarta')), 'double_bottom')[0];

        $this->assertSame([['dir' => 'above', 'price' => 321.0]], $bottom['triggers']);
        $this->assertStringStartsWith('Batal bila candle ditutup di bawah ', $bottom['cancel']);
    }

    public function test_every_label_has_a_plain_explanation(): void
    {
        $guide = ChartPatternGuide::all()['entries'];

        foreach (array_keys(ChartPatternDetector::PATTERNS + ChartShapeDetector::NAMES) as $code) {
            $this->assertNotEmpty($guide[$code]['meaning'] ?? '', $code);
            $this->assertSame($code === 'triangle', $guide[$code]['test'] === null, $code);
        }
    }

    public function test_chart_data_carries_shapes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'Asia/Jakarta'));
        $this->seedStock('XTST');
        foreach ($this->bars($this->doubleTop()) as $b) {
            DB::table('intraday_prices')->insert(['stock_code' => 'XTST', 'interval' => '15m', 'bar_time' => $b['raw_time'],
                'open' => $b['open'], 'high' => $b['high'], 'low' => $b['low'], 'close' => $b['close'], 'volume' => 1000,
                'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        }

        $json = $this->actingAsUser()->getJson(route('pola.chart-data', 'XTST').'?tf=15m')->assertOk()->json();
        $top = $this->find($json['shapes'], 'double_top');

        $this->assertSame('DUA PUNCAK', $top[0]['short']);
        $this->assertCount(2, $top[0]['lines']);
        $this->actingAsUser()->get(route('pola.show', 'XTST'))->assertOk()->assertSee('toggleShapes()', false)
            ->assertSee('Hitung sebelum beli')->assertSee('BELUM JADI')->assertSee('patternGuide', false);
        Carbon::setTestNow();
    }
}
