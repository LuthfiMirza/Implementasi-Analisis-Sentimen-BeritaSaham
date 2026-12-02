<?php

namespace Tests\Feature;

use App\Services\MarketData\MarketStatusService;
use Tests\TestCase;

class MarketStatusTest extends TestCase
{
    /** @return array{0: list<string>, 1: list<float>} */
    private function series(array $segments): array
    {
        $closes = [];
        foreach ($segments as [$from, $to, $n]) {
            for ($i = 0; $i < $n; $i++) {
                $closes[] = $from + ($to - $from) * $i / max(1, $n - 1);
            }
        }
        $dates = [];
        for ($i = 0; $i < count($closes); $i++) {
            $dates[] = date('Y-m-d', strtotime('2026-01-01 +'.$i.' day'));
        }

        return [$dates, $closes];
    }

    public function test_status_follows_the_trend_filter(): void
    {
        $svc = app(MarketStatusService::class);

        [$d, $c] = $this->series([[7000, 5400, 220], [5400, 5300, 20]]);          // turun lama, di bawah MA50
        $weak = $svc->fromSeries($d, $c);
        $this->assertSame('PASAR LEMAH', $weak['status']);
        $this->assertSame('rose', $weak['severity']);
        $this->assertFalse($weak['trend_on']);

        [$d, $c] = $this->series([[7000, 5400, 220], [5400, 6200, 30]]);          // pantul kuat, MA50 masih < MA200
        $rec = $svc->fromSeries($d, $c);
        $this->assertSame('PEMULIHAN BELUM TERKONFIRMASI', $rec['status']);

        [$d, $c] = $this->series([[4000, 6500, 230], [6500, 6600, 20]]);          // naik lama
        $up = $svc->fromSeries($d, $c);
        $this->assertSame('TREN NAIK', $up['status']);
        $this->assertSame('emerald', $up['severity']);
        $this->assertTrue($up['trend_on']);

        [$d, $c] = $this->series([[4000, 6500, 230], [6500, 6000, 20]]);          // koreksi di tren naik
        $this->assertSame('KOREKSI DALAM TREN NAIK', $svc->fromSeries($d, $c)['status']);

        $this->assertFalse($svc->fromSeries(['2026-01-01'], [5000.0])['available']);
    }

    public function test_dashboard_and_market_intelligence_show_computed_status_not_fixed_text(): void
    {
        $user = $this->user();
        $this->seedStock('BBCA');

        $dash = $this->actingAs($user)->get('/dashboard')->assertOk();
        $dash->assertDontSee('5.273,87')->assertDontSee('REBOUND TERKONFIRMASI')->assertSee('STATUS:');

        $this->actingAs($user)->get('/market-intelligence')->assertOk()
            ->assertDontSee('5.273,87')->assertDontSee('REBOUND TERKONFIRMASI (TIER 2)')->assertSee('Filter tren');
    }
}
