<?php

namespace Tests\Feature;

use App\Models\StockPrice;
use Tests\TestCase;

/** UI1 F6: angka yang bisa basi menyebut tanggal datanya. */
class DataDateLabelTest extends TestCase
{
    public function test_prediksi_page_states_the_date_of_its_price_data(): void
    {
        $stock = $this->seedStock('BBCA');
        StockPrice::factory()->create(['stock_id' => $stock->id, 'interval_type' => '1d', 'price_date' => '2026-12-09', 'close' => 9000]);

        $this->actingAsUser()->get('/analytics?code=BBCA&period=30')->assertOk()->assertSeeText('Data harian per 09/12/2026');
    }
}
