<?php

namespace Tests\Feature;

use App\Models\ChartAnnotation;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Services\Trading\PatternClassifierService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PatternClassifierTest extends TestCase
{
    private const DAY = '2026-11-02';   // Senin; tanda dipasang di hari ini

    /**
     * 40 hari bursa sebelum DAY, close datar 100 (high 104, low 96), lalu $tail menimpa close hari-hari terakhir.
     *
     * @param  list<float>  $tail
     */
    private function seedFlat(string $code, array $tail = []): Stock
    {
        $stock = $this->seedStock($code);
        $days = [];
        $d = Carbon::parse(self::DAY)->subDay();
        while (count($days) < 40) {
            if (! $d->isWeekend()) {
                array_unshift($days, $d->toDateString());
            }
            $d->subDay();
        }
        $closes = array_fill(0, 40, 100.0);
        foreach (array_values($tail) as $k => $c) {
            $closes[40 - count($tail) + $k] = $c;
        }
        foreach ($days as $k => $date) {
            $c = $closes[$k];
            StockPrice::create(['stock_id' => $stock->id, 'price_date' => $date, 'open' => $c, 'high' => $c * 1.04,
                'low' => $c * 0.96, 'close' => $c, 'volume' => 1_000_000, 'source' => 'test']);
        }

        return $stock;
    }

    private function pola(string $code, float $price): ?string
    {
        return app(PatternClassifierService::class)->classify($code, self::DAY, $price)['pola'] ?? null;
    }

    public function test_rules_on_flat_range(): void
    {
        $this->seedFlat('FLAT');

        $this->assertSame('pantul-support', $this->pola('FLAT', 97));     // dekat low 10 hari (96)
        $this->assertSame('jebol-support', $this->pola('FLAT', 90));      // > 2,5% di bawah low
        $this->assertSame('tembus-atas', $this->pola('FLAT', 105));       // di atas high 10 hari (104)
        $this->assertSame('higher-low', $this->pola('FLAT', 100));        // 4% di atas low, 4% di bawah high 5 hari
    }

    public function test_sharp_drop_and_retest(): void
    {
        $this->seedFlat('DROP', [92, 84]);   // dua hari turun ~8%
        $this->assertSame('pantul-jatuh-tajam', $this->pola('DROP', 80));

        $this->seedFlat('BRKO', [100, 112]);  // kemarin tutup di atas high 10 hari
        $this->assertSame('retest-setelah-tembus', $this->pola('BRKO', 106));
    }

    public function test_uses_only_bars_before_the_mark_date(): void
    {
        $stock = $this->seedFlat('NOLA');
        // candle hari tanda itu sendiri (dan sesudahnya) tidak boleh ikut dihitung
        StockPrice::create(['stock_id' => $stock->id, 'price_date' => self::DAY, 'open' => 100, 'high' => 150,
            'low' => 50, 'close' => 140, 'volume' => 1, 'source' => 'test']);

        $this->assertSame('pantul-support', $this->pola('NOLA', 97));
        $this->assertNull(app(PatternClassifierService::class)->classify('NOPE', self::DAY, 97));
    }

    public function test_buy_mark_gets_automatic_pattern(): void
    {
        $user = $this->user();
        $this->seedFlat('AUTO');

        $a = $this->actingAs($user)->postJson('/chart-annotations', [
            'stock_code' => 'AUTO', 'kind' => 'buy', 'timeframe' => '15m', 'bar_date' => self::DAY,
            'bar_time' => self::DAY.' 09:15:00', 'price' => 97,
        ])->assertCreated()->assertJsonPath('note', 'pantul-support')->assertJsonPath('meta.pola_auto.pola', 'pantul-support')->json();

        // user menulis pola sendiri: tidak ditimpa, saran tetap disimpan
        $this->actingAs($user)->postJson('/chart-annotations', [
            'stock_code' => 'AUTO', 'kind' => 'buy', 'timeframe' => '15m', 'bar_date' => self::DAY, 'price' => 97, 'note' => 'pola saya',
        ])->assertCreated()->assertJsonPath('note', 'pola saya')->assertJsonPath('meta.pola_auto.pola', 'pantul-support');

        // tanda digeser ke atas high: label otomatis ikut berubah
        $this->actingAs($user)->patchJson("/chart-annotations/{$a['id']}", ['price' => 105])
            ->assertOk()->assertJsonPath('note', 'tembus-atas')->assertJsonPath('meta.pola_auto.pola', 'tembus-atas');

        // setelah user mengganti labelnya, menggeser tidak menimpa lagi
        $this->actingAs($user)->patchJson("/chart-annotations/{$a['id']}", ['note' => 'manual'])->assertOk()->assertJsonPath('note', 'manual');
        $this->actingAs($user)->patchJson("/chart-annotations/{$a['id']}", ['price' => 97])
            ->assertOk()->assertJsonPath('note', 'manual')->assertJsonPath('meta.pola_auto.pola', 'pantul-support');

        // jual & catatan tidak diberi pola
        $this->actingAs($user)->postJson('/chart-annotations', [
            'stock_code' => 'AUTO', 'kind' => 'sell', 'timeframe' => '15m', 'bar_date' => self::DAY, 'price' => 97,
        ])->assertCreated()->assertJsonPath('note', null)->assertJsonPath('meta', null);
        $this->assertSame(3, ChartAnnotation::where('kind', 'buy')->orWhere('kind', 'sell')->count());
    }
}
