<?php

namespace Tests\Feature;

use App\Services\Radar\AraRadarService;
use App\Services\Rapor\RaporCollectorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Sc4AraRadarTest extends TestCase
{
    use RefreshDatabase;

    private array $days = [];

    protected function setUp(): void
    {
        parent::setUp();
        $d = Carbon::parse('2026-09-01');
        while (count($this->days) < 30) {
            if (! $d->isWeekend()) {
                $this->days[] = $d->toDateString();
            }
            $d->addDay();
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bar(string $code, int $i, array $o = []): void
    {
        $o += ['previous' => 100, 'open' => 100, 'high' => 100, 'low' => 100, 'close' => 100, 'volume' => 1000, 'value' => 2_000_000_000, 'board' => '1'];
        $board = $o['board'];
        unset($o['board']);
        DB::table('idx_daily_summaries')->insert($o + [
            'stock_code' => $code, 'trade_date' => $this->days[$i], 'remarks' => "--MO{$board}-----", 'source' => 'idx_scrape',
        ]);
    }

    private function codes(array $radar, string $category): array
    {
        return array_values(array_map(
            fn ($i) => $i['code'],
            array_filter($radar['items'], fn ($i) => in_array($category, $i['categories'], true))
        ));
    }

    public function test_ara_price_follows_band_and_tick(): void
    {
        $this->assertSame(135, AraRadarService::araPrice(100));
        $this->assertSame(270, AraRadarService::araPrice(200));
        $this->assertSame(630, AraRadarService::araPrice(505));
        $this->assertSame(6250, AraRadarService::araPrice(5000));
        $this->assertSame(6025, AraRadarService::araPrice(5025));
        $this->assertSame(404, AraRadarService::araPrice(324));
    }

    public function test_radar_categories_and_universe_filters(): void
    {
        for ($i = 0; $i < 22; $i++) {
            $this->bar('VOLX', $i, $i === 21 ? ['volume' => 3000] : []);
        }
        $this->bar('ARAA', 20, ['close' => 135]);
        $this->bar('ARAA', 21, ['previous' => 135, 'close' => 182]);
        $this->bar('NEAR', 21, ['close' => 125]);
        $this->bar('ACCL', 21, ['close' => 135, 'board' => '3']);
        $this->bar('THIN', 21, ['close' => 135, 'value' => 500_000_000]);

        $radar = app(AraRadarService::class)->radarFor();

        $this->assertSame($this->days[21], $radar['date']);
        $this->assertSame(['ARAA'], $this->codes($radar, 'ara'));
        $this->assertSame(['ARAA'], $this->codes($radar, 'beruntun'));
        $this->assertSame(['NEAR'], $this->codes($radar, 'dekat_ara'));
        $this->assertSame(['VOLX'], $this->codes($radar, 'volume'));
        $this->assertNotContains('ACCL', array_column($radar['items'], 'code'));
        $this->assertNotContains('THIN', array_column($radar['items'], 'code'));
    }

    public function test_radar_for_a_past_date_ignores_later_data(): void
    {
        $this->bar('ARAA', 0, ['close' => 135]);
        $before = app(AraRadarService::class)->radarFor($this->days[0]);
        $this->bar('ARAA', 1, ['previous' => 135, 'close' => 100]);

        $this->assertSame($before, app(AraRadarService::class)->radarFor($this->days[0]));
    }

    public function test_study_measures_next_day_entry_with_fee_and_skips_locked(): void
    {
        $this->bar('ARAA', 0, ['close' => 135]);
        $this->bar('ARAA', 1, ['previous' => 135, 'open' => 140, 'high' => 140, 'low' => 126, 'close' => 126]);
        $this->bar('LOCK', 0, ['close' => 135]);
        $this->bar('LOCK', 1, ['previous' => 135, 'open' => 182, 'high' => 182, 'low' => 182, 'close' => 182]);

        $c = app(AraRadarService::class)->study()['categories']['ara'];

        $this->assertSame(2, $c['events']);
        $this->assertSame(50.0, $c['locked_pct']);
        $this->assertSame(50.0, $c['metrics']['close_ara']['value']);
        $this->assertSame(1, $c['metrics']['r1']['n']);
        $this->assertEqualsWithDelta(-10.8, $c['metrics']['r1']['value'], 0.001);
        $this->assertFalse($c['more_ara']);
        $this->assertFalse($c['useful']['r1']);
    }

    public function test_rapor_collects_only_latest_day_and_flags_late_records(): void
    {
        $this->bar('OLDA', 0, ['close' => 135]);
        $this->bar('ARAA', 1, ['close' => 135]);

        Carbon::setTestNow(Carbon::parse($this->days[1].' 19:00:00', 'Asia/Jakarta'));
        $picks = array_values(array_filter(
            app(RaporCollectorService::class)->collect(['forward_basket_path' => '/none', 'forward_patterns_path' => '/none'])['candidates'],
            fn ($p) => str_starts_with($p['source'], 'radar_')
        ));
        $this->assertSame(['ARAA'], array_column($picks, 'ticker'));
        $this->assertSame('forward', $picks[0]['verification_status']);

        Carbon::setTestNow(Carbon::parse($this->days[3].' 19:00:00', 'Asia/Jakarta'));
        $late = app(RaporCollectorService::class)->collect(['forward_basket_path' => '/none', 'forward_patterns_path' => '/none']);
        $this->assertSame(1, $late['summary_by_source']['radar_ara']['unverified']);
    }

    public function test_page_renders_with_and_without_data(): void
    {
        $this->actingAsUser();
        $this->get('/radar-ara')->assertOk()->assertSee('Apa artinya halaman ini?');

        $this->bar('ARAA', 0, ['close' => 135]);
        $this->get('/radar-ara')->assertOk()->assertSee('ARAA');
    }
}
