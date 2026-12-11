<?php

namespace Tests\Feature;

use App\Models\Stock;
use App\Services\MarketData\LiveMarketDataService;
use App\Services\MarketData\MarketDataProviderInterface;
use App\Services\Stocks\PriceSeriesService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// Fase DB (+ Fase DC nambah TINS/PTRO/ENRG/RAJA, Fase DU nambah INET): Signal Radar --
// /trades/radar (halaman) + /trades/radar-data (polling JSON).
// SignalRadarService::GABUNGAN/MOMENTUM/BOTTOM_REBOUND_TICKERS dipakai penuh di build() (BUMI,
// DEWA, BRPT, SMGR, ESSA, UNVR, DSSA, TINS, PTRO, ENRG, RAJA, INET -- 12 ticker unik) -- ticker yg
// TIDAK sengaja diuji di test tertentu diberi seri historis PENDEK (<25 titik) supaya di-skip
// diam-diam (guard `count($series) < 25`), tanpa perlu craft data realistis utk semua 12 ticker
// di tiap test.
class SignalRadarTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Cache historical series di-key per ticker dgn TTL 15 menit -- WAJIB di-flush supaya
        // test lain (atau run sebelumnya) tidak membocorkan seri yg di-fake test lain ke sini.
        //
        // PENTING: Cache::store('file') TIDAK ter-isolasi per environment di codebase ini (path
        // storage/framework/cache/data dipakai bareng testing & dev server) -- data hipotetis yg
        // di-fake di sini (mis. DEWA=[100x9,110]) BISA BOCOR ke halaman /trades/radar yg lagi
        // dibuka manual di browser kalau tidak di-flush lagi setelah test selesai. tearDown()
        // WAJIB ada, jangan dihapus.
        Cache::store('file')->flush();
    }

    protected function tearDown(): void
    {
        Cache::store('file')->flush();
        parent::tearDown();
    }

    /** @return array<string,Stock> */
    private function seedAllTickers(): array
    {
        $stocks = [];
        foreach (['BUMI', 'DEWA', 'BRPT', 'SMGR', 'ESSA', 'UNVR', 'DSSA', 'TINS', 'PTRO', 'ENRG', 'RAJA', 'INET'] as $code) {
            $stocks[$code] = $this->seedStock($code);
        }

        return $stocks;
    }

    /** Bangun payload JSON ala Yahoo Finance chart API dari daftar closes, tanggal berakhir KEMARIN. */
    private function fakeChartJson(array $closes): array
    {
        $end = now()->timezone('Asia/Jakarta')->subDay()->startOfDay();
        $n = count($closes);
        $timestamps = [];
        for ($i = 0; $i < $n; $i++) {
            $timestamps[] = $end->copy()->subDays($n - 1 - $i)->timestamp;
        }

        return [
            'chart' => [
                'result' => [[
                    'timestamp' => $timestamps,
                    'indicators' => ['quote' => [['close' => $closes]]],
                ]],
            ],
        ];
    }

    /** Bind LiveMarketDataService dgn provider fake yg return harga BERBEDA per kode saham. */
    private function fakeLivePrices(array $priceByCode): void
    {
        // phpunit.xml set STOCK_DATA_SOURCE=snapshot secara default (utk test lain yg baca dari
        // tabel stock_prices) -- LiveMarketDataService::quote() SENGAJA skip provider yg
        // di-inject sama sekali kalau data_source=snapshot (lihat kondisi `$dataSource ===
        // 'snapshot' ? null : $this->provider?->quote($stock)`). WAJIB override ke 'live' di
        // sini, sama seperti pola LiveQuoteApiTest, supaya provider fake di bawah ini benar2
        // dipanggil.
        config(['market.data_source' => 'live']);

        $provider = new class($priceByCode) implements MarketDataProviderInterface
        {
            public function __construct(private array $priceByCode) {}

            public function quote(Stock $stock): ?array
            {
                if (! array_key_exists($stock->code, $this->priceByCode)) {
                    return null;
                }

                $val = $this->priceByCode[$stock->code];
                if (is_array($val)) {
                    return array_merge([
                        'stock_code' => $stock->code,
                        'source' => 'fake_radar_test', 'is_live' => true, 'fetched_at' => now(),
                    ], $val);
                }

                $last = $val;

                return [
                    'stock_code' => $stock->code,
                    'open' => $last, 'high' => $last, 'low' => $last, 'close' => $last, 'last' => $last,
                    'volume' => 1000, 'change' => 0, 'change_percent' => 0,
                    'source' => 'fake_radar_test', 'is_live' => true, 'fetched_at' => now(),
                ];
            }
        };

        app()->instance(LiveMarketDataService::class, new LiveMarketDataService($provider, app(PriceSeriesService::class)));
    }

    /** Fake Http utk semua 7 ticker -- default seri pendek (di-skip), override via $overrides. */
    private function fakeHttpForAllTickers(array $overrides = []): void
    {
        $shortSeries = array_fill(0, 5, 100.0); // < 25 -> di-skip guard
        $fakes = [];
        foreach (['BUMI', 'DEWA', 'BRPT', 'SMGR', 'ESSA', 'UNVR', 'DSSA', 'TINS', 'PTRO', 'ENRG', 'RAJA', 'INET'] as $code) {
            $closes = $overrides[$code] ?? $shortSeries;
            $fakes["query2.finance.yahoo.com/v8/finance/chart/{$code}.JK*"] = Http::response($this->fakeChartJson($closes));
        }
        Http::fake($fakes);
    }

    public function test_guest_cannot_view_radar(): void
    {
        $this->get('/trades/radar')->assertRedirect('/login');
    }

    public function test_radar_page_renders_with_disclaimer(): void
    {
        $user = $this->user();
        $this->seedAllTickers();
        $this->fakeHttpForAllTickers();
        $this->fakeLivePrices(['BUMI' => 100, 'DEWA' => 100, 'BRPT' => 100, 'SMGR' => 100, 'ESSA' => 100, 'UNVR' => 100, 'DSSA' => 100]);

        $this->actingAs($user)->get('/trades/radar')
            ->assertOk()
            ->assertSee('Signal Radar')
            ->assertSee('ESTIMASI LIVE', false)
            ->assertSeeText('skor lama, bukan bukti untung')
            ->assertDontSee('WR 72')
            ->assertDontSee('PF 7')
            ->assertDontSee('Beli Penuh')
            ->assertDontSee('100% Porsi')
            ->assertDontSee('Backtest Terbukti')
            ->assertDontSee('453.83%')
            ->assertDontSee('Catat Beli Rp 20 Jt');
    }

    public function test_radar_data_gracefully_returns_empty_when_yahoo_unavailable(): void
    {
        $user = $this->user();
        $this->seedAllTickers();
        Http::fake(['query2.finance.yahoo.com/*' => Http::response('', 500)]);
        $this->fakeLivePrices(['BUMI' => 100]);

        $response = $this->actingAs($user)->getJson('/trades/radar-data');

        $response->assertOk();
        $this->assertSame([], $response->json('gabungan'));
        $this->assertSame([], $response->json('momentum'));
        $this->assertSame([], $response->json('bottom_rebound'));
    }

    public function test_gabungan_ret2d_trigger_detected_on_steep_drop(): void
    {
        $user = $this->user();
        $this->seedAllTickers();

        // SMGR: GABUNGAN-only ticker (tidak entangle ke MOMENTUM/BOTTOM_REBOUND) -- 30 hari
        // stabil di 200, lalu closing kemarin turun ke 195. Live price 180 -> ret_2d =
        // (180-195)/195... TUNGGU: ret_2d dihitung combined[-1] vs combined[-3] = live vs
        // closing DUA hari sebelum live (yaitu closing SEBELUM kemarin, bukan kemarin sendiri).
        // Series: [...200 x28, 200(H-2), 195(H-1/kemarin)], live=170.
        // combined = [...,200,195,170] -> ret_2d = (170-200)/200 = -15% (jauh lewat -5%).
        $series = array_fill(0, 28, 200.0);
        $series[] = 200.0; // H-2
        $series[] = 195.0; // H-1 (kemarin)

        $this->fakeHttpForAllTickers(['SMGR' => $series]);
        $this->fakeLivePrices(['SMGR' => 170.0]);

        $response = $this->actingAs($user)->getJson('/trades/radar-data');
        $response->assertOk();

        $smgrRows = collect($response->json('gabungan'))->firstWhere('ticker', 'SMGR');
        $this->assertNotNull($smgrRows, 'SMGR harus muncul di seksi GABUNGAN');
        $this->assertTrue($smgrRows['triggered'], 'SMGR harus triggered=true saat ret_2d jauh melewati -5%');
        $this->assertLessThanOrEqual(0, $smgrRows['ret_2d_distance_pp']);
        $this->assertLessThanOrEqual(-5.0, $smgrRows['ret_2d_pct']);
        // SMGR TIDAK termasuk DRAWDOWN_LEG_TICKERS -- dd_20d_distance_pp harus null.
        $this->assertNull($smgrRows['dd_20d_distance_pp']);
        $this->assertNull($smgrRows['quality']['action_advice']);
        $response->assertDontSee('WR 72')->assertDontSee('Beli Penuh')->assertDontSee('Eksekusi penuh');
    }

    // Fase DU: INET ditambahkan ke GABUNGAN_TICKERS (screening lanjutan pick "Paper To Billion",
    // lolos n>=20 episode + filter likuiditas Rp100M/hari -- lihat detect_signal.py). Sama pola
    // SMGR: cuma leg ret_2d yang divalidasi, TIDAK masuk DRAWDOWN_LEG_TICKERS.
    public function test_inet_gabungan_trigger_detected_and_has_no_drawdown_leg(): void
    {
        $user = $this->user();
        $this->seedAllTickers();

        $series = array_fill(0, 28, 500.0);
        $series[] = 500.0; // H-2
        $series[] = 490.0; // H-1 (kemarin)

        $this->fakeHttpForAllTickers(['INET' => $series]);
        $this->fakeLivePrices(['INET' => 420.0]); // ret_2d = (420-500)/500 = -16%

        $response = $this->actingAs($user)->getJson('/trades/radar-data');
        $response->assertOk();

        $inetRow = collect($response->json('gabungan'))->firstWhere('ticker', 'INET');
        $this->assertNotNull($inetRow, 'INET harus muncul di seksi GABUNGAN');
        $this->assertTrue($inetRow['triggered'], 'INET harus triggered=true saat ret_2d jauh melewati -5%');
        $this->assertLessThanOrEqual(-5.0, $inetRow['ret_2d_pct']);
        // INET TIDAK termasuk DRAWDOWN_LEG_TICKERS -- dd_20d_distance_pp harus null, sama spt SMGR.
        $this->assertNull($inetRow['dd_20d_distance_pp']);
    }

    public function test_momentum_rsi_trigger_detected_on_strong_uptrend(): void
    {
        $user = $this->user();
        $this->seedAllTickers();

        // DSSA: MOMENTUM-only ticker. Uptrend kuat nyaris tanpa penurunan -> RSI mendekati 100,
        // jauh di atas ambang 60.
        $series = [];
        $price = 100.0;
        for ($i = 0; $i < 40; $i++) {
            $price += 3.0; // naik terus, tidak pernah turun -> avgLoss ~0 -> RSI tinggi
            $series[] = $price;
        }

        $this->fakeHttpForAllTickers(['DSSA' => $series]);
        $this->fakeLivePrices(['DSSA' => $price + 5.0]); // lanjut naik

        $response = $this->actingAs($user)->getJson('/trades/radar-data');
        $response->assertOk();

        $dssaRow = collect($response->json('momentum'))->firstWhere('ticker', 'DSSA');
        $this->assertNotNull($dssaRow, 'DSSA harus muncul di seksi MOMENTUM');
        $this->assertTrue($dssaRow['triggered'], 'DSSA harus triggered=true saat RSI jauh di atas 60');
        $this->assertGreaterThan(60, $dssaRow['rsi14_now']);
        $this->assertLessThan(0, $dssaRow['distance_pp']);
        $this->assertNull($dssaRow['quality']['action_advice']);
    }

    public function test_bottom_rebound_detects_fresh_cross_vs_already_in_zone(): void
    {
        $user = $this->user();
        $this->seedAllTickers();

        // BUMI: 30 hari flat di 100 (bottom_10d kemarin = min 10 hari terakhir = 100 ->
        // threshold = 105), closing kemarin MASIH di bawah threshold (102) -> live price 106 =
        // CROSS BARU hari ini. Butuh total >= 25 titik (guard historicalSeries di service).
        $bumiSeries = array_fill(0, 29, 100.0);
        $bumiSeries[] = 102.0; // H-1 (kemarin), masih < threshold 105

        // DEWA: closing kemarin SUDAH di atas threshold (110 >= 105) -> live tetap tinggi (112)
        // = BUKAN sinyal baru, cuma "sudah di zona".
        $dewaSeries = array_fill(0, 29, 100.0);
        $dewaSeries[] = 110.0; // H-1, SUDAH >= threshold 105

        $this->fakeHttpForAllTickers(['BUMI' => $bumiSeries, 'DEWA' => $dewaSeries]);
        $this->fakeLivePrices(['BUMI' => 106.0, 'DEWA' => 112.0]);

        $response = $this->actingAs($user)->getJson('/trades/radar-data');
        $response->assertOk();

        $bumiRow = collect($response->json('bottom_rebound'))->firstWhere('ticker', 'BUMI');
        $dewaRow = collect($response->json('bottom_rebound'))->firstWhere('ticker', 'DEWA');

        $this->assertNotNull($bumiRow);
        $this->assertTrue($bumiRow['triggered_today'], 'BUMI harus cross baru hari ini');
        $this->assertFalse($bumiRow['already_in_zone']);

        $this->assertNotNull($dewaRow);
        $this->assertFalse($dewaRow['triggered_today'], 'DEWA TIDAK boleh dianggap sinyal baru -- sudah di zona sejak kemarin');
        $this->assertTrue($dewaRow['already_in_zone']);
    }

    public function test_tins_bottom_to_top_trigger_detected_on_oversold_and_green(): void
    {
        $user = $this->user();
        $this->seedAllTickers();

        // TINS: 30 hari drop tajam dari 300 ke 100
        $series = [];
        $price = 300.0;
        for ($i = 0; $i < 30; $i++) {
            $price -= 6.0;
            $series[] = $price;
        }

        $this->fakeHttpForAllTickers(['TINS' => $series]);
        // Live price naik di atas harga kemarin (135 > 126) & di atas open (135 > 125) -> green candle
        $this->fakeLivePrices(['TINS' => ['last' => 135.0, 'open' => 125.0, 'high' => 135.0, 'low' => 125.0]]);

        $response = $this->actingAs($user)->getJson('/trades/radar-data');
        $response->assertOk();

        $tins = $response->json('tins_bottom_to_top');
        $this->assertNotNull($tins, 'tins_bottom_to_top harus ada di response radar-data');
        $this->assertSame('TINS', $tins['ticker']);
        $this->assertSame('BOTTOM_TO_TOP', $tins['strategy']);
        $this->assertTrue($tins['triggered']);
        $this->assertSame('Kriteria pantulan terpenuhi', $tins['status']);
        $this->assertNull($tins['notes']);
        $this->assertNull($tins['quality']['action_advice']);
        $this->assertSame('A+', $tins['quality']['grade']);
        $this->assertSame(88, $tins['quality']['score']);
        $this->assertSame(100, $tins['quality']['recommended_sizing_pct']);
        $this->assertTrue($tins['is_green']);
        $this->assertEquals(round(135.0 * 0.97, 0), $tins['sl_price']);
    }

    public function test_tins_bottom_to_top_not_triggered_when_overbought(): void
    {
        $user = $this->user();
        $this->seedAllTickers();

        // TINS: 30 hari naik kencang dari 100 ke 400
        $series = [];
        $price = 100.0;
        for ($i = 0; $i < 30; $i++) {
            $price += 10.0;
            $series[] = $price;
        }

        $this->fakeHttpForAllTickers(['TINS' => $series]);
        $this->fakeLivePrices(['TINS' => 410.0]);

        $response = $this->actingAs($user)->getJson('/trades/radar-data');
        $response->assertOk();

        $tins = $response->json('tins_bottom_to_top');
        $this->assertNotNull($tins);
        $this->assertFalse($tins['triggered']);
        $this->assertSame('OVERBOUGHT · di atas ambang indikator', $tins['status']);
    }

    public function test_bsjp_momentum_section_present_in_radar_data(): void
    {
        $user = $this->user();
        $this->seedAllTickers();

        $prevDate = '2026-09-18';
        $targetDate = '2026-09-21';

        DB::table('idx_daily_summaries')->insert([
            [
                'trade_date' => $prevDate,
                'stock_code' => 'ROCK',
                'stock_name' => 'Rocket Tbk',
                'previous' => 100,
                'open' => 100,
                'high' => 100,
                'low' => 100,
                'close' => 100,
                'change' => 0,
                'pct_change' => 0,
                'volume' => 10000,
                'value' => 1000000,
                'frequency' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'trade_date' => $targetDate,
                'stock_code' => 'ROCK',
                'stock_name' => 'Rocket Tbk',
                'previous' => 100,
                'open' => 105,
                'high' => 125,
                'low' => 105,
                'close' => 125,
                'change' => 25,
                'pct_change' => 25.0,
                'volume' => 50000,
                'value' => 500000000,
                'frequency' => 100,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'trade_date' => $prevDate,
                'stock_code' => 'SWET',
                'stock_name' => 'Sweetspot Tbk',
                'previous' => 200,
                'open' => 200,
                'high' => 200,
                'low' => 200,
                'close' => 200,
                'change' => 0,
                'pct_change' => 0,
                'volume' => 20000,
                'value' => 4000000,
                'frequency' => 20,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'trade_date' => $targetDate,
                'stock_code' => 'SWET',
                'stock_name' => 'Sweetspot Tbk',
                'previous' => 200,
                'open' => 202,
                'high' => 216,
                'low' => 202,
                'close' => 214,
                'change' => 14,
                'pct_change' => 7.0,
                'volume' => 80000,
                'value' => 600000000,
                'frequency' => 150,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $response = $this->actingAs($user)->getJson('/trades/radar-data');
        $response->assertOk();

        $bsjp = $response->json('bsjp_momentum');
        $this->assertNotNull($bsjp, 'bsjp_momentum harus ada di response radar-data');
        $this->assertArrayHasKey('stage', $bsjp);
        $this->assertSame(
            $bsjp['stage'] === 'early' ? 'Radar Pantau Dini (15:00 WIB)' : 'Pemindaian akhir (15:35 WIB)',
            $bsjp['stage_label'],
        );
        $this->assertArrayHasKey('candidates', $bsjp);
        $this->assertIsArray($bsjp['candidates']);
        $this->assertCount(2, $bsjp['candidates']);

        $candidatesByTicker = collect($bsjp['candidates'])->keyBy('ticker');

        $this->assertTrue($candidatesByTicker->has('ROCK'));
        $this->assertSame('rocket', $candidatesByTicker['ROCK']['category']);
        $this->assertSame('🚀 Super Rocket', $candidatesByTicker['ROCK']['category_label']);

        $this->assertTrue($candidatesByTicker->has('SWET'));
        $this->assertSame('sweetspot', $candidatesByTicker['SWET']['category']);
        $this->assertSame('🎯 Sweetspot', $candidatesByTicker['SWET']['category_label']);
        $this->assertNull($candidatesByTicker['ROCK']['quality']['action_advice']);
        $this->assertNull($candidatesByTicker['SWET']['quality']['action_advice']);
    }

    public function test_user_can_trigger_radar_sync_endpoint(): void
    {
        $user = $this->user();

        Http::fake([
            'query2.finance.yahoo.com/*' => Http::response([
                'chart' => [
                    'result' => [
                        [
                            'meta' => ['currency' => 'IDR'],
                            'timestamp' => [1727078400, 1727164800],
                            'indicators' => [
                                'quote' => [
                                    [
                                        'open' => [100, 105],
                                        'high' => [105, 110],
                                        'low' => [98, 102],
                                        'close' => [102, 108],
                                        'volume' => [50000, 75000],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->post('/trades/radar/sync');
        $response->assertRedirect();
        $response->assertSessionHas('status');
    }
}
