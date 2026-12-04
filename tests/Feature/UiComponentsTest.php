<?php

namespace Tests\Feature;

use App\Models\Trade;
use App\Services\MarketData\MarketStatusService;
use App\Support\IndonesianNumber;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class UiComponentsTest extends TestCase
{
    public function test_price_change_renders_indonesian_format_and_idx_colors(): void
    {
        $upHtml = Blade::render('<x-ui.price-change :value="1.5" :decimals="1" />');
        $this->assertStringContainsString('+1,5%', $upHtml);
        $this->assertStringContainsString('text-ui-up', $upHtml);
        $this->assertStringContainsString('tabular-nums', $upHtml);
        $this->assertStringContainsString('text-right', $upHtml);
        $this->assertStringContainsString('data-direction="up"', $upHtml);

        $downHtml = Blade::render('<x-ui.price-change :value="-2" :decimals="0" />');
        $this->assertStringContainsString('−2%', $downHtml);
        $this->assertStringContainsString('text-ui-down', $downHtml);
        $this->assertStringContainsString('data-direction="down"', $downHtml);

        $flatHtml = Blade::render('<x-ui.price-change :value="0" :decimals="0" />');
        $this->assertStringContainsString('>0%<', $flatHtml);
        $this->assertStringContainsString('text-ui-neutral', $flatHtml);
        $this->assertStringContainsString('data-direction="neutral"', $flatHtml);
        $this->assertStringNotContainsString('+0%', $flatHtml);
        $this->assertStringNotContainsString('−0%', $flatHtml);

        $thousandsHtml = Blade::render('<x-ui.price-change :value="1234.5" :decimals="1" suffix="" :signed="false" />');
        $this->assertStringContainsString('>1.234,5<', $thousandsHtml);
        $this->assertStringContainsString('text-ui-up', $thousandsHtml);

        $nullHtml = Blade::render('<x-ui.price-change :value="null" />');
        $this->assertStringContainsString('>—<', $nullHtml);
        $this->assertStringContainsString('text-ui-neutral', $nullHtml);
    }

    public function test_indonesian_number_helper_handles_rounding_and_trim_zeros(): void
    {
        $this->assertSame('1.234,5', IndonesianNumber::format(1234.5, 1));
        $this->assertSame('1.234,5', IndonesianNumber::format(1234.50, 2, trimZeros: true));
        $this->assertSame('1.234', IndonesianNumber::format(1234.0, 2, trimZeros: true));
        $this->assertSame('+1,5%', IndonesianNumber::signedChange(1.5, 2, trimZeros: true));
        $this->assertSame('−2%', IndonesianNumber::signedChange(-2.0, 2, trimZeros: true));
        $this->assertSame('0%', IndonesianNumber::signedChange(-0.001, 2, trimZeros: true));
        $this->assertSame('neutral', IndonesianNumber::direction(-0.001, 2));
    }

    public function test_badge_renders_all_variants(): void
    {
        $cases = [
            'naik' => 'text-ui-up',
            'turun' => 'text-ui-down',
            'netral' => 'text-ui-neutral',
            'peringatan' => 'text-ui-warn',
            'paper' => 'text-ui-paper',
            'info' => 'text-ui-info',
        ];

        foreach ($cases as $variant => $expectedClass) {
            $html = Blade::render('<x-ui.badge :variant="$v">Label</x-ui.badge>', ['v' => $variant]);
            $this->assertStringContainsString('data-ui-component="badge"', $html);
            $this->assertStringContainsString("data-ui-variant=\"{$variant}\"", $html);
            $this->assertStringContainsString($expectedClass, $html);
            $this->assertStringContainsString('Label', $html);
        }
    }

    public function test_card_stat_table_empty_state_and_section_header_render(): void
    {
        $cardHtml = Blade::render('<x-ui.card tone="info" padding="p-5">Isi kartu</x-ui.card>');
        $this->assertStringContainsString('data-ui-component="card"', $cardHtml);
        $this->assertStringContainsString('glass-card', $cardHtml);
        $this->assertStringContainsString('border-ui-info/30', $cardHtml);
        $this->assertStringContainsString('Isi kartu', $cardHtml);

        $statHtml = Blade::render('<x-ui.stat label="Total PnL" value="+Rp1.500.000" hint="3 trade" tone="up" />');
        $this->assertStringContainsString('data-ui-component="stat"', $statHtml);
        $this->assertStringContainsString('Total PnL', $statHtml);
        $this->assertStringContainsString('+Rp1.500.000', $statHtml);
        $this->assertStringContainsString('text-ui-up', $statHtml);
        $this->assertStringContainsString('tabular-nums', $statHtml);

        $tableHtml = Blade::render(<<<'BLADE'
            <x-ui.table>
                <x-slot:head>
                    <tr>
                        <th class="text-left">Saham</th>
                        <th data-numeric>Harga</th>
                    </tr>
                </x-slot:head>
                <tr>
                    <td>BBCA</td>
                    <td data-numeric>9.150</td>
                </tr>
            </x-ui.table>
        BLADE);
        $this->assertStringContainsString('data-ui-component="table"', $tableHtml);
        $this->assertStringContainsString('sticky top-0', $tableHtml);
        $this->assertStringContainsString('data-numeric', $tableHtml);
        $this->assertStringContainsString('tabular-nums', $tableHtml);
        $this->assertStringContainsString('BBCA', $tableHtml);
        $this->assertStringContainsString('9.150', $tableHtml);

        $emptyHtml = Blade::render('<x-ui.empty-state card title="Kosong" description="Belum ada data" />');
        $this->assertStringContainsString('data-ui-component="empty-state"', $emptyHtml);
        $this->assertStringContainsString('Kosong', $emptyHtml);
        $this->assertStringContainsString('Belum ada data', $emptyHtml);

        $headerHtml = Blade::render(<<<'BLADE'
            <x-ui.section-header kicker="Ringkasan" title="Trade Journal" subtitle="Catatan harian" tag="h1">
                <x-slot:actions><button type="button">Aksi</button></x-slot:actions>
            </x-ui.section-header>
        BLADE);
        $this->assertStringContainsString('data-ui-component="section-header"', $headerHtml);
        $this->assertStringContainsString('<h1', $headerHtml);
        $this->assertStringContainsString('Ringkasan', $headerHtml);
        $this->assertStringContainsString('Trade Journal', $headerHtml);
        $this->assertStringContainsString('Catatan harian', $headerHtml);
        $this->assertStringContainsString('Aksi', $headerHtml);
    }

    public function test_dashboard_and_trade_journal_use_ui_components_and_follow_color_and_icon_rules(): void
    {
        $user = $this->user();
        $bbca = $this->seedStock('BBCA', ['company_name' => 'Bank Central Asia Tbk', 'sector' => 'Keuangan']);
        $this->seedPriceSeries($bbca, 5);

        $this->app->instance(MarketStatusService::class, new class extends MarketStatusService
        {
            public function __construct() {}

            public function status(): array
            {
                return [
                    'available' => true,
                    'status' => 'TREN NAIK',
                    'severity' => 'emerald',
                    'headline' => 'Tren naik',
                    'description' => 'Status otomatis.',
                    'tanggal' => '2026-12-04',
                    'close' => 7000.0,
                    'change_pct' => 0.0,
                    'vs_ma20' => 1.5,
                    'vs_ma50' => -2.0,
                    'rsi14' => 50.0,
                    'sumber' => 'test',
                    'breadth' => null,
                ];
            }
        });

        $dash = $this->actingAs($user)->get('/dashboard?code=BBCA')->assertOk();
        $dashHtml = $dash->getContent();
        $this->assertStringContainsString('data-ui-component="card"', $dashHtml);
        $this->assertStringContainsString('data-ui-component="stat"', $dashHtml);
        $this->assertStringContainsString('data-ui-component="badge"', $dashHtml);
        $this->assertStringContainsString('data-ui-component="section-header"', $dashHtml);
        $this->assertStringContainsString('data-ui-component="price-change"', $dashHtml);
        $this->assertStringContainsString('data-direction="neutral"', $dashHtml);
        $this->assertStringContainsString('>0,00%<', $dashHtml);
        $this->assertStringContainsString('data-direction="up"', $dashHtml);
        $this->assertStringContainsString('data-direction="down"', $dashHtml);
        $this->assertStringContainsString("newsRefresh('BBCA')", $dashHtml);

        Trade::factory()->create([
            'user_id' => $user->id,
            'stock_id' => $bbca->id,
            'ticker' => 'BBCA',
            'strategy_label' => 'gabungan',
            'status' => 'open',
            'is_real' => true,
            'entry_date' => '2026-12-04',
            'trade_date' => '2026-12-04',
            'entry_price' => 9000,
            'stop_loss' => 8600,
            'target_1' => 9800,
            'lot_size' => 1000,
            'position_value' => 9_000_000,
            'signal_quality' => 'A',
        ]);

        $trades = $this->actingAs($user)->get('/trades')->assertOk();
        $tradesHtml = $trades->getContent();
        $this->assertStringContainsString('data-ui-component="card"', $tradesHtml);
        $this->assertStringContainsString('data-ui-component="stat"', $tradesHtml);
        $this->assertStringContainsString('data-ui-component="section-header"', $tradesHtml);
        // Badge RIIL memakai varian info (bukan naik/hijau), dan emoji Lihat Chart sudah diganti Heroicon.
        $this->assertMatchesRegularExpression('/data-ui-component="badge"\s+data-ui-variant="info"[^>]*>RIIL<\/span>/', $tradesHtml);
        $this->assertStringNotContainsString('📈', $tradesHtml);
        $this->assertStringContainsString('Lihat Chart', $tradesHtml);
        $this->assertStringContainsString('tradePosition(9000, 1000,', $tradesHtml);
    }
}
