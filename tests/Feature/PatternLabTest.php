<?php

namespace Tests\Feature;

use App\Models\ChartAnnotation;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Services\Trading\PatternRadarService;
use App\Services\Trading\PatternScreenerService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PatternLabTest extends TestCase
{
    /** Harga berayun 100 <-> 120 (gergaji), likuid. */
    private function seedSwingStock(string $code, float $volume = 2_000_000_000): Stock
    {
        $stock = $this->seedStock($code);
        $d = now('Asia/Jakarta')->startOfDay()->subDays(130);
        $i = 0;
        while ($d->lte(now('Asia/Jakarta'))) {
            if (! $d->isWeekend()) {
                $c = 100 + 20 * abs((($i % 10) - 5) / 5);   // 120 -> 100 -> 120 tiap 10 hari
                StockPrice::create(['stock_id' => $stock->id, 'price_date' => $d->toDateString(), 'open' => $c, 'high' => $c * 1.03,
                    'low' => $c * 0.97, 'close' => $c, 'volume' => $volume, 'source' => 'test']);
                $i++;
            }
            $d->addDay();
        }

        return $stock;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_guest_is_redirected(): void
    {
        $this->get('/pola')->assertRedirect('/login');
    }

    public function test_screener_metrics_detect_swings(): void
    {
        $this->seedSwingStock('SWNG');
        $this->seedSwingStock('THIN', 1000);   // tidak likuid

        $rows = collect(app(PatternScreenerService::class)->compute())->keyBy('kode');

        $this->assertTrue($rows['SWNG']['lolos']);
        $this->assertFalse($rows['THIN']['lolos']);
        $this->assertGreaterThanOrEqual(8, $rows['SWNG']['ayunan']);
        $this->assertEqualsWithDelta(6.0, $rows['SWNG']['range_harian'], 1.0);
        $this->assertLessThan(0.2, $rows['SWNG']['efisiensi']);
        $this->assertSame('SWNG', array_values(array_filter(app(PatternScreenerService::class)->compute(), fn ($r) => $r['lolos']))[0]['kode']);
    }

    public function test_index_lists_stocks_and_journal(): void
    {
        $user = $this->user();
        $this->seedSwingStock('SWNG');
        ChartAnnotation::create(['user_id' => $user->id, 'stock_code' => 'SWNG', 'kind' => 'buy', 'timeframe' => '1d',
            'bar_date' => now('Asia/Jakarta')->subDays(20)->toDateString(), 'price' => 101, 'note' => 'koreksi-dalam-rentang']);

        $this->actingAs($user)->get('/pola')->assertOk()
            ->assertSee('Lab Pola')->assertSee('SWNG')->assertSee('koreksi-dalam-rentang')->assertSee('Uji maju');
    }

    public function test_show_page_and_chart_data_without_trade(): void
    {
        $user = $this->user();
        $this->seedSwingStock('SWNG');

        $this->actingAs($user)->get('/pola/swng')->assertOk()->assertSee('stockMode: true', false)->assertSee('SWNG');
        $this->actingAs($user)->get('/pola/NOPE')->assertNotFound();

        $json = $this->actingAs($user)->getJson('/pola/SWNG/chart-data?tf=1d')->assertOk()->json();
        $this->assertTrue($json['stock_mode']);
        $this->assertNull($json['levels']);
        $this->assertNull($json['trade']['entry_date']);
        $this->assertGreaterThan(60, count($json['candles']));
        $this->assertEmpty(array_filter($json['markers'], fn ($m) => str_starts_with((string) $m['text'], 'BUY')));
    }

    /** Datar 100 (volume 1 miliar) lalu hari ke-(n-$ago) turun 10% bervolume 4×, lalu bertahan di atas low hari itu. */
    private function seedCrashStock(string $code, int $ago): Stock
    {
        $stock = $this->seedStock($code);
        $days = [];
        $d = now('Asia/Jakarta')->startOfDay();
        while (count($days) < 100) {
            if (! $d->isWeekend()) {
                array_unshift($days, $d->toDateString());
            }
            $d->subDay();
        }
        $n = count($days);
        foreach ($days as $i => $date) {
            $c = 100.0;
            $v = 1_000_000_000.0;
            $low = 98.0;
            if ($i === $n - 1 - $ago) {
                $c = 90.0;
                $v = 4_000_000_000.0;
                $low = 88.0;
            } elseif ($i > $n - 1 - $ago) {
                $c = 91.0;
                $low = 89.0;
            }
            StockPrice::create(['stock_id' => $stock->id, 'price_date' => $date, 'open' => $c, 'high' => $c * 1.02,
                'low' => $low, 'close' => $c, 'volume' => $v, 'source' => 'test']);
        }

        return $stock;
    }

    public function test_radar_lists_recent_crash_and_holding_base(): void
    {
        $this->seedCrashStock('NEWC', 1);    // jatuh kemarin
        $this->seedCrashStock('BASE', 10);   // dasar bertahan 10 hari
        $this->seedSwingStock('QUIT');       // tidak ada jatuh tajam

        $r = app(PatternRadarService::class)->compute();
        $baru = collect($r['baru'])->keyBy('kode');
        $dasar = collect($r['dasar'])->keyBy('kode');

        $this->assertTrue($baru->has('NEWC'));
        $this->assertSame(1, $baru['NEWC']['hari_lalu']);
        $this->assertEqualsWithDelta(-10.0, $baru['NEWC']['turun'], 0.1);
        $this->assertEqualsWithDelta(4.0, $baru['NEWC']['vol_x'], 0.1);
        $this->assertSame(88.0, $baru['NEWC']['support']);
        $this->assertFalse($baru['NEWC']['masih_turun']);
        $this->assertSame(88.0, $baru['NEWC']['antrean']);   // floor_tick(88 * 1,01) = 88 (tick 1)
        $this->assertTrue($dasar->has('BASE'));
        $this->assertNull($baru->get('BASE'));
        $this->assertFalse($baru->has('QUIT') || $dasar->has('QUIT'));
    }

    public function test_index_shows_radar_with_honest_warning(): void
    {
        $user = $this->user();
        $this->seedCrashStock('NEWC', 1);
        $this->seedSwingStock('SWNG');

        $this->actingAs($user)->get('/pola')->assertOk()->assertSee('Radar hari ini')->assertSee('NEWC')
            ->assertSee('bukan sinyal beli', false)->assertSee('gagal')->assertSee('Posisi harga terakhir');
    }
}
