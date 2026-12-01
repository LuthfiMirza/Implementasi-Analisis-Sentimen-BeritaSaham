<?php

namespace Tests\Feature;

use App\Models\ChartAnnotation;
use Tests\TestCase;

class ChartAnnotationTest extends TestCase
{
    public function test_guest_cannot_access_annotations(): void
    {
        $this->getJson('/chart-annotations?code=BUMI')->assertUnauthorized();
        $this->postJson('/chart-annotations', [])->assertUnauthorized();
    }

    public function test_user_can_create_list_and_delete_own_annotations(): void
    {
        $user = $this->user();
        $this->seedStock('BUMI');

        $this->actingAs($user)->postJson('/chart-annotations', [
            'stock_code' => 'bumi', 'kind' => 'buy', 'timeframe' => '1d', 'bar_date' => '2026-11-06', 'price' => 113,
        ])->assertCreated()->assertJsonPath('kind', 'buy')->assertJsonPath('bar_date', '2026-11-06')
            ->assertJsonStructure(['created_at']);

        $this->actingAs($user)->postJson('/chart-annotations', [
            'stock_code' => 'BUMI', 'kind' => 'sell', 'timeframe' => '15m', 'bar_date' => '2026-11-27',
            'bar_time' => '2026-11-27 15:45:00', 'price' => 141, 'note' => 'jenuh beli',
        ])->assertCreated()->assertJsonPath('bar_time', '2026-11-27 15:45:00');

        $list = $this->actingAs($user)->getJson('/chart-annotations?code=BUMI')->assertOk()->json();
        $this->assertCount(2, $list['annotations']);
        $this->assertSame('buy', $list['annotations'][0]['kind']);

        $id = $list['annotations'][0]['id'];
        $this->actingAs($user)->deleteJson("/chart-annotations/{$id}")->assertOk();
        $this->assertSame(1, ChartAnnotation::count());
    }

    public function test_position_stores_and_updates_meta(): void
    {
        $user = $this->user();
        $this->seedStock('BUMI');

        $id = $this->actingAs($user)->postJson('/chart-annotations', [
            'stock_code' => 'BUMI', 'kind' => 'position', 'timeframe' => '1d', 'bar_date' => '2026-11-04', 'price' => 120,
            'meta' => ['tp' => 126, 'sl' => 116, 'end_date' => '2026-12-02', 'trail_pct' => 5],
        ])->assertCreated()->assertJsonPath('meta.tp', 126)->assertJsonPath('meta.trail_pct', 5)->json('id');

        $this->actingAs($user)->patchJson("/chart-annotations/{$id}", [
            'price' => 121, 'meta' => ['tp' => 135, 'sl' => 117, 'end_date' => '2026-12-10', 'trail_pct' => 3],
        ])->assertOk()->assertJsonPath('meta.tp', 135)->assertJsonPath('meta.trail_pct', 3);

        // geser kotak ke tanggal lain
        $this->actingAs($user)->patchJson("/chart-annotations/{$id}", ['bar_date' => '2026-11-06', 'bar_time' => null])
            ->assertOk()->assertJsonPath('bar_date', '2026-11-06');

        $a = ChartAnnotation::findOrFail($id);
        $this->assertEqualsWithDelta(121.0, $a->price, 0.01);
        $this->assertSame('2026-12-10', $a->meta['end_date']);

        // trailing di luar 0–50% ditolak
        $this->actingAs($user)->patchJson("/chart-annotations/{$id}", ['meta' => ['tp' => 135, 'sl' => 117, 'trail_pct' => 80]])
            ->assertUnprocessable();

        // tanda biasa tidak menyimpan meta
        $this->actingAs($user)->postJson('/chart-annotations', [
            'stock_code' => 'BUMI', 'kind' => 'buy', 'timeframe' => '1d', 'bar_date' => '2026-11-04', 'price' => 120,
            'meta' => ['tp' => 1],
        ])->assertCreated()->assertJsonPath('meta', null);
    }

    public function test_validation_and_ownership(): void
    {
        $owner = $this->user();
        $other = $this->user();

        $this->actingAs($owner)->postJson('/chart-annotations', [
            'stock_code' => 'BUMI', 'kind' => 'short', 'timeframe' => '3d', 'bar_date' => 'x', 'price' => -1,
        ])->assertUnprocessable()->assertJsonValidationErrors(['kind', 'timeframe', 'bar_date', 'price']);

        $a = ChartAnnotation::create(['user_id' => $owner->id, 'stock_code' => 'BUMI', 'kind' => 'buy',
            'timeframe' => '1d', 'bar_date' => '2026-11-06', 'price' => 113]);

        $this->actingAs($other)->deleteJson("/chart-annotations/{$a->id}")->assertForbidden();
        $this->actingAs($other)->getJson('/chart-annotations?code=BUMI')->assertOk()->assertJsonCount(0, 'annotations');
    }
}
