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
        ])->assertCreated()->assertJsonPath('kind', 'buy')->assertJsonPath('bar_date', '2026-11-06');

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
