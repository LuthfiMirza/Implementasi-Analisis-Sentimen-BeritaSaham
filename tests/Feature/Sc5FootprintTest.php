<?php

namespace Tests\Feature;

use App\Services\Radar\BigMoneyFootprintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Sc5FootprintTest extends TestCase
{
    use RefreshDatabase;

    private array $days = [];

    protected function setUp(): void
    {
        parent::setUp();
        $d = Carbon::parse('2026-09-01');
        while (count($this->days) < 25) {
            if (! $d->isWeekend()) {
                $this->days[] = $d->toDateString();
            }
            $d->addDay();
        }
    }

    private function bar(string $code, int $i, array $o = []): void
    {
        DB::table('idx_daily_summaries')->insert($o + [
            'stock_code' => $code, 'trade_date' => $this->days[$i], 'remarks' => '--MO1-----', 'source' => 'idx_scrape',
            'previous' => 1000, 'open' => 1000, 'high' => 1000, 'low' => 1000, 'close' => 1000,
            'volume' => 10_000_000, 'value' => 10_000_000_000, 'frequency' => 1000, 'foreign_net' => 0,
        ]);
    }

    private function codes(string $category): array
    {
        $items = app(BigMoneyFootprintService::class)->radarFor()['items'];

        return array_values(array_column(
            array_filter($items, fn ($i) => in_array($category, $i['categories'], true)),
            'code'
        ));
    }

    public function test_categories_use_share_value_streak_and_trade_size(): void
    {
        for ($i = 0; $i < 22; $i++) {
            $this->bar('BUYY', $i, $i === 21 ? ['foreign_net' => 2_000_000] : []);
            $this->bar('SELL', $i, $i === 21 ? ['foreign_net' => -2_000_000] : []);
            $this->bar('RUNN', $i, $i >= 17 ? ['foreign_net' => 10] : []);
            $this->bar('FOUR', $i, $i >= 18 ? ['foreign_net' => 10] : []);
            $this->bar('BIGG', $i, $i === 21 ? ['frequency' => 300] : []);
            $this->bar('SMAL', $i, $i === 21 ? ['foreign_net' => 900_000] : []);
        }

        $this->assertSame(['BUYY'], $this->codes('asing_beli'));
        $this->assertSame(['SELL'], $this->codes('asing_jual'));
        $this->assertSame(['RUNN'], $this->codes('beli_beruntun'));
        $this->assertSame(['BIGG'], $this->codes('transaksi_besar'));
    }

    public function test_study_enters_next_open_after_fee(): void
    {
        $this->bar('BUYY', 0, ['foreign_net' => 2_000_000]);
        $this->bar('BUYY', 1, ['open' => 1000, 'close' => 1100]);

        $c = app(BigMoneyFootprintService::class)->study()['categories']['asing_beli'];

        $this->assertSame(1, $c['events']);
        $this->assertEqualsWithDelta(9.2, $c['metrics']['r1']['value'], 0.001);
        $this->assertFalse($c['useful']['r1']);
    }

    public function test_page_renders_with_and_without_data(): void
    {
        $this->actingAsUser();
        $this->get('/jejak-dana')->assertOk()->assertSee('Apa artinya halaman ini?');

        $this->bar('BUYY', 0, ['foreign_net' => 2_000_000]);
        $this->get('/jejak-dana')->assertOk()->assertSee('BUYY');
    }
}
