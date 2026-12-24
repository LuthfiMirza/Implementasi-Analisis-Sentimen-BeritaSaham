<?php

namespace Tests\Unit;

use App\Models\Stock;
use App\Services\News\StockKeywordMapper;
use Tests\TestCase;

class StockKeywordMapperStrictTest extends TestCase
{
    private function hits(string $code, string $name, string $text): array
    {
        $stock = new Stock(['code' => $code, 'company_name' => $name, 'is_active' => false]);

        return (new StockKeywordMapper())->directHits($stock, $text);
    }

    public function test_full_company_name_and_curated_alias_match(): void
    {
        $this->assertNotEmpty($this->hits('MYOR', 'Mayora Indah Tbk.', 'Laba Mayora Indah naik'));
        $this->assertNotEmpty($this->hits('PGAS', 'Perusahaan Gas Negara (Persero) Tbk.', 'PGN injeksi biomethane'));
        $this->assertNotEmpty($this->hits('MEDC', 'Medco Energi Internasional Tbk.', 'Emiten (MEDC) raih pinjaman'));
    }

    public function test_generic_name_prefix_does_not_match(): void
    {
        // Awalan 3 kata "Bank Pembangunan Daerah" tidak boleh menautkan bank daerah lain.
        $this->assertSame([], $this->hits('BJTM', 'Bank Pembangunan Daerah Jawa Timur Tbk.', 'Bank Pembangunan Daerah Jawa Barat rilis laporan'));
    }

    public function test_bare_ticker_without_market_context_does_not_match(): void
    {
        $this->assertSame([], $this->hits('BIKE', 'Bhineka Inovasi Ketahanan Energi Tbk.', 'Ia naik BIKE ke kantor'));
        $this->assertNotEmpty($this->hits('BIKE', 'Bhineka Inovasi Ketahanan Energi Tbk.', 'Saham BIKE naik 10%'));
    }

    public function test_active_stocks_keep_the_old_matching(): void
    {
        $stock = new Stock(['code' => 'BBCA', 'company_name' => 'Bank Central Asia Tbk.', 'is_active' => true]);
        $this->assertNotEmpty((new StockKeywordMapper())->directHits($stock, 'Bank BCA umumkan dividen'));
    }

    public function test_codes_that_are_common_words_require_uppercase(): void
    {
        $stock = new Stock(['code' => 'PADA', 'company_name' => 'Personel Alih Daya Tbk.', 'is_active' => true]);
        $mapper = new StockKeywordMapper();

        $this->assertSame([], $mapper->directHits($stock, 'Prospek pasar kripto pada 2027'));
        $this->assertNotEmpty($mapper->directHits($stock, 'Saham PADA naik 10%'));
        $this->assertNotEmpty($mapper->directHits($stock, 'Personel Alih Daya bagikan dividen'));
    }
}
