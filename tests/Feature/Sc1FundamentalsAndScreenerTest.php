<?php

namespace Tests\Feature;

use App\Console\Commands\Sc1FundamentalsCommand;
use App\Models\IdxDailySummary;
use App\Models\Stock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Sc1FundamentalsAndScreenerTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/sc1_test_'.uniqid();
        mkdir($this->tmp, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
        parent::tearDown();
    }

    /**
     * Skrip pengambil palsu (PHP) yang meniru kontrak argv scripts/sc1_fetch_fundamentals.py.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function fakeFetcher(array $rows): string
    {
        $path = $this->tmp.'/fake_sc1.php';
        file_put_contents($path, '<?php
$o = getopt("", ["codes-file:", "out:", "workers:", "resume"]);
$rows = '.var_export($rows, true).';
$fh = fopen($o["out"], "w");
foreach ($rows as $r) { fwrite($fh, json_encode($r)."\n"); }
fclose($fh);
echo "total=".count($rows);');

        return $path;
    }

    private function seedIdx(string $code, string $date, float $close, int $shares = 1_000_000_000, float $value = 25_000_000_000, float $pctChange = 1.5): void
    {
        IdxDailySummary::create([
            'trade_date' => $date,
            'stock_code' => $code,
            'stock_name' => "{$code} Tbk.",
            'close' => $close,
            'pct_change' => $pctChange,
            'volume' => 10_000_000,
            'value' => $value,
            'listed_shares' => $shares,
        ]);
    }

    public function test_sc1_fundamentals_default_dry_run_does_not_write_to_database(): void
    {
        Stock::factory()->create([
            'code' => 'BBCA',
            'is_active' => true,
            'per' => 99.0,
        ]);
        $this->seedIdx('BBCA', '2026-12-08', 6000);

        $script = $this->fakeFetcher([
            [
                'code' => 'BBCA',
                'sector' => 'Keuangan',
                'financial_currency' => 'IDR',
                'fx_rate' => 1.0,
                'financial_report_date' => '2026-09-30',
                'fetched_at' => '2026-12-08',
                'source' => 'yfinance',
                'per' => 12.5,
                'pbv' => 2.6,
                'roe' => 21.2,
                'roa' => 3.7,
                'der' => null,
                'npm' => 53.3,
                'eps' => 480.0,
                'book_value_per_share' => 2300.0,
                'dividend_yield' => 5.9,
                'flags' => [],
            ],
        ]);
        $cache = $this->tmp.'/cache.jsonl';

        $this->artisan("stocks:sc1-fundamentals --python=php --script={$script} --cache={$cache}")
            ->expectsOutputToContain('[DRY-RUN]')
            ->assertSuccessful();

        $this->assertFileExists($cache);
        // Nilai lama 99.0 tidak tersentuh di DB saat dry-run
        $this->assertEquals(99.0, Stock::where('code', 'BBCA')->value('per'));
        $this->assertNull(Stock::where('code', 'BBCA')->value('fundamentals_source'));
    }

    public function test_sc1_fundamentals_write_overwrites_missing_with_null_preserves_is_active_and_recomputes_idx_ratios(): void
    {
        // Saham lama punya angka lawas (pbv=4.5, der=1.2) yang sekarang tidak tersedia (NULL) -> wajib jadi NULL, bukan dipertahankan.
        Stock::factory()->create([
            'code' => 'BBCA',
            'is_active' => true,
            'pbv' => 4.5,
            'per' => 18.0,
            'der' => 1.2,
            'sector' => 'Perbankan Lama',
        ]);
        // Saham baru dari SC0 nonaktif (is_active=false) + laporan USD -> is_active wajib tetap false.
        Stock::factory()->create([
            'code' => 'ADRO',
            'is_active' => false,
            'pbv' => 14000.0,
        ]);

        $this->seedIdx('BBCA', '2026-12-08', 6000);
        $this->seedIdx('ADRO', '2026-12-08', 2500);

        $script = $this->fakeFetcher([
            [
                'code' => 'BBCA',
                'sector' => 'Keuangan',
                'financial_currency' => 'IDR',
                'fx_rate' => 1.0,
                'financial_report_date' => '2026-09-30',
                'fetched_at' => '2026-12-08',
                'per' => 13.0,
                'pbv' => 2.7,
                'roe' => 21.0,
                'roa' => 3.7,
                'der' => null, // tidak tersedia -> harus jadi NULL di DB
                'npm' => 52.0,
                'eps' => 500.0, // close IDX 6000 / 500 = PER 12.0
                'book_value_per_share' => 2000.0, // close IDX 6000 / 2000 = PBV 3.0
                'dividend_yield' => 5.5,
                'flags' => [],
            ],
            [
                'code' => 'ADRO',
                'sector' => 'Energi',
                'financial_currency' => 'USD',
                'fx_rate' => 18375.0,
                'financial_report_date' => '2026-09-30',
                'fetched_at' => '2026-12-08',
                'per' => 6.5,
                'pbv' => 0.8,
                'roe' => 14.2,
                'roa' => 7.4,
                'der' => 0.33,
                'npm' => 27.3,
                'eps' => 500.0, // 2500 / 500 = 5.0
                'book_value_per_share' => 3125.0, // 2500 / 3125 = 0.8
                'dividend_yield' => 9.2,
                'flags' => ['non_idr_currency:USD', 'fx_converted:USDIDR=X@18375.0'],
            ],
        ]);
        $cache = $this->tmp.'/cache.jsonl';

        $this->artisan("stocks:sc1-fundamentals --python=php --script={$script} --cache={$cache} --write")
            ->assertSuccessful();

        $bbca = Stock::where('code', 'BBCA')->firstOrFail();
        $this->assertTrue((bool) $bbca->is_active);
        $this->assertSame('Perbankan Lama', $bbca->sector);
        $this->assertSame('Keuangan', $bbca->screener_sector);
        $this->assertNull($bbca->der);
        $this->assertEqualsWithDelta(12.0, (float) $bbca->per, 0.001);
        $this->assertEqualsWithDelta(3.0, (float) $bbca->pbv, 0.001);
        $this->assertSame(Sc1FundamentalsCommand::SOURCE, $bbca->fundamentals_source);
        $this->assertSame('2026-09-30', $bbca->financial_report_date?->toDateString());
        $this->assertSame('IDR', $bbca->financial_currency);

        $adro = Stock::where('code', 'ADRO')->firstOrFail();
        $this->assertFalse((bool) $adro->is_active);
        $this->assertSame('USD', $adro->financial_currency);
        $this->assertEqualsWithDelta(18375.0, (float) $adro->fundamentals_fx_rate, 0.01);
        $this->assertEqualsWithDelta(0.8, (float) $adro->pbv, 0.001);
        $this->assertStringContainsString('non_idr_currency:USD', (string) $adro->fundamentals_flags);
    }

    public function test_sc1_fundamentals_hides_eps_per_roe_when_they_contradict_each_other(): void
    {
        Stock::factory()->create(['code' => 'ENRG']);
        $this->seedIdx('ENRG', '2026-12-08', 500);
        // EPS -207 / BVPS 455 = -45,6% sedangkan ROE +13,2% -> tidak bisa dipercaya.
        $script = $this->fakeFetcher([[
            'code' => 'ENRG', 'financial_currency' => 'USD', 'fetched_at' => '2026-12-08',
            'eps' => -207.7, 'book_value_per_share' => 455.9, 'roe' => 13.2, 'flags' => [],
        ]]);

        $this->artisan("stocks:sc1-fundamentals --python=php --script={$script} --cache={$this->tmp}/cache.jsonl --write")
            ->assertSuccessful();

        $s = Stock::where('code', 'ENRG')->firstOrFail();
        $this->assertNull($s->eps);
        $this->assertNull($s->per);
        $this->assertNull($s->roe);
        $this->assertStringContainsString('eps_roe_inconsistent', (string) $s->fundamentals_flags);
    }

    public function test_screener_requires_authentication(): void
    {
        $this->get('/screener')->assertRedirect('/login');
    }

    public function test_screener_displays_freshness_disclaimer_filters_presets_sorting_and_null_exclusions(): void
    {
        $this->actingAsUser();

        // Saham A: value + utang rendah + likuid (nonaktif pun tetap muncul di screener dengan harga IDX)
        Stock::factory()->create([
            'code' => 'VALA',
            'company_name' => 'Value Alpha Tbk.',
            'is_active' => false,
            'screener_sector' => 'Energi',
            'per' => 6.0,
            'pbv' => 0.8,
            'roe' => 18.0,
            'roa' => 9.0,
            'der' => 0.3,
            'npm' => 22.0,
            'dividend_yield' => 7.5,
            'fundamentals_updated_at' => '2026-12-08',
            'financial_report_date' => '2026-09-30',
            'financial_currency' => 'USD',
        ]);
        // Saham B: mahal (PER tinggi)
        Stock::factory()->create([
            'code' => 'HIPE',
            'company_name' => 'High Price Tbk.',
            'is_active' => true,
            'screener_sector' => 'Teknologi',
            'per' => 45.0,
            'pbv' => 5.0,
            'roe' => 12.0,
            'roa' => 6.0,
            'der' => 0.4,
            'npm' => 15.0,
            'dividend_yield' => 0.5,
            'fundamentals_updated_at' => '2026-12-08',
        ]);
        // Saham C: data PER kosong (rugi / NULL) -> tidak boleh lolos filter PER dan harus terhitung di excluded_null_count
        Stock::factory()->create([
            'code' => 'LOSS',
            'company_name' => 'Merugi Tbk.',
            'is_active' => false,
            'screener_sector' => 'Energi',
            'per' => null,
            'pbv' => 0.7,
            'roe' => -15.0,
            'roa' => -5.0,
            'der' => 1.8,
            'npm' => -10.0,
            'dividend_yield' => null,
            'fundamentals_updated_at' => '2026-12-08',
        ]);

        // Close 2.000 x 5.000.000.000 lembar = Market cap Rp10 Triliun (10.000 Miliar)
        $this->seedIdx('VALA', '2026-12-07', 2000, 5_000_000_000, 20_000_000_000);
        // Baris live Yahoo (sesi berjalan) tidak boleh dipakai sebagai harga IDX.
        $this->seedIdx('VALA', '2026-12-08', 9999, 0, 1);
        IdxDailySummary::query()->where('close', 9999)->update(['source' => 'yahoo_live_sync']);
        $this->seedIdx('HIPE', '2026-12-07', 1000, 2_000_000_000, 2_000_000_000);
        $this->seedIdx('LOSS', '2026-12-07', 500, 1_000_000_000, 1_000_000_000);

        // 1. Tampilan dasar: kesegaran data IDX & Yahoo, kotak Apa artinya?, market cap dari IDX, tanpa saran beli
        $resp = $this->get('/screener')->assertOk();
        $resp->assertSeeText('Harga per tanggal 07 Dec 2026 (IDX)')
            ->assertSeeText('Fundamental diambil tanggal 08 Dec 2026 (Yahoo)')
            ->assertSeeText('Apa artinya halaman ini?')
            ->assertSeeText('bukan saran beli atau jual')
            ->assertSeeText('VALA')
            ->assertSeeText('Rp10,00 T');

        // 2. Filter PER <= 15: VALA lolos, HIPE gugur karena PER 45, LOSS gugur karena NULL (dan dilaporkan 1 saham data kosong)
        $filtered = $this->get('/screener?per_max=15')->assertOk();
        $filtered->assertSeeText('VALA')
            ->assertDontSeeText('High Price Tbk.')
            ->assertDontSeeText('Merugi Tbk.')
            ->assertSeeText('1 saham tidak lolos karena data kosong');

        // 3. Preset Value (PER<=12, PBV<=1.5, ROE>=10)
        $presetResp = $this->get('/screener?preset=value')->assertOk();
        $presetResp->assertSeeText('VALA')
            ->assertDontSeeText('High Price Tbk.')
            ->assertDontSeeText('Merugi Tbk.');

        // 4. Filter Market Cap >= 5.000 Miliar (Rp5 T) & Likuiditas >= 10 Miliar (preset likuid)
        $liqResp = $this->get('/screener?preset=likuid')->assertOk();
        $liqResp->assertSeeText('VALA')
            ->assertDontSeeText('High Price Tbk.');

        // 5. Urutan sort PER desc: HIPE muncul sebelum VALA, dan LOSS (PER NULL) tetap di bawah
        $sorted = $this->get('/screener?sort=per&dir=desc')->assertOk()->getContent();
        $posHipe = strpos($sorted, 'High Price Tbk.');
        $posVala = strpos($sorted, 'Value Alpha Tbk.');
        $posLoss = strpos($sorted, 'Merugi Tbk.');
        $this->assertNotFalse($posHipe);
        $this->assertNotFalse($posVala);
        $this->assertNotFalse($posLoss);
        $this->assertLessThan($posVala, $posHipe);
        $this->assertLessThan($posLoss, $posVala);
    }

    public function test_screener_does_not_error_when_sc1_columns_are_not_migrated_yet(): void
    {
        $this->actingAsUser();

        Schema::table('stocks', function (Blueprint $table) {
            $table->dropColumn([
                'roa',
                'npm',
                'fundamentals_source',
                'financial_report_date',
                'financial_currency',
                'fundamentals_fx_rate',
                'fundamentals_flags',
            ]);
        });

        DB::table('stocks')->insert([
            'code' => 'BBCA',
            'company_name' => 'Bank Central Asia Tbk.',
            'exchange' => 'IDX',
            'is_active' => true,
            'per' => 12.4,
            'pbv' => 2.6,
            'roe' => 21.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->seedIdx('BBCA', '2026-12-08', 6050, 122_000_000_000, 480_000_000_000);

        $this->get('/screener')
            ->assertOk()
            ->assertSeeText('BBCA')
            ->assertSeeText('belum aktif di database ini');
    }
}
