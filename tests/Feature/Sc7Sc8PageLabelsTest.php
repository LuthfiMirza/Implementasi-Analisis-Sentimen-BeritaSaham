<?php

namespace Tests\Feature;

use App\Services\Analytics\BacktestService;
use App\Services\Prediction\ResearchRankingService;
use App\Support\DataSource;
use App\Support\Glossary;
use Tests\TestCase;

class Sc7Sc8PageLabelsTest extends TestCase
{
    /** trades.index & trades.radar punya perubahan lama yang belum di-commit; belum disentuh SC8. */
    private const PAGES = [
        'dashboard', 'news.index', 'berita-efek.index', 'market-alerts.index', 'market-intelligence.index',
        'screener.index', 'skor-saham.index', 'radar-ara.index', 'jejak-dana.index', 'rapor.index',
        'watchlist.index', 'analytics.index', 'rencana-trade.index', 'trades.live', 'trades.radar-log',
        'trades.bsjp-tracker', 'pola.index', 'backtest.index', 'evaluasi.index', 'evaluasi.sentimen',
    ];

    public function test_every_page_explains_itself_and_labels_its_data(): void
    {
        $stock = $this->seedStock('BBCA');
        $this->seedPriceSeries($stock, 60);
        $this->seedArticle($stock);
        $this->bindUiFakes();
        $this->actingAsUser();

        foreach (self::PAGES as $name) {
            $html = $this->get(route($name, $name === 'analytics.index' ? ['code' => 'BBCA'] : []))->assertOk()->getContent();
            $this->assertStringContainsString('Apa artinya halaman ini?', $html, $name);
            $this->assertStringContainsString('data-ui-component="data-source"', $html, $name);
            $this->assertStringContainsString('tidak ada data real-time', $html, $name);
        }
    }

    public function test_glossary_page_lists_terms_and_data_types(): void
    {
        $html = $this->actingAsUser()->get('/glosarium')->assertOk()->getContent();

        foreach (Glossary::TERMS as $t) {
            $this->assertStringContainsString(e($t['term']), $html);
        }
        foreach (DataSource::TYPES as $s) {
            $this->assertStringContainsString(e($s['label']), $html);
        }
    }

    public function test_term_tooltip_renders_definition_and_unknown_key_falls_back(): void
    {
        $html = $this->blade('<x-ui.term k="per">PER</x-ui.term>|<x-ui.term k="tidak_ada">Teks</x-ui.term>');

        $html->assertSee(Glossary::text('per'))->assertSee('role="tooltip"', false)->assertSee('Teks');
    }

    private function bindUiFakes(): void
    {
        $this->app->instance(ResearchRankingService::class, new class extends ResearchRankingService
        {
            public function __construct() {}

            public function getRanking(array $stockCodes): array
            {
                return ['available' => false, 'ranked' => [], 'message' => 'test'];
            }
        });
        $this->app->instance(BacktestService::class, new class extends BacktestService
        {
            public function __construct() {}

            public function runForStock($stock, int $lookback = 60, int $forward = 5, int $step = 5, float $threshold = 1.0, bool $includeMacroNews = true, ?bool $macroRegulatorySignal = null, int $maxWindows = 80): array
            {
                return [
                    'stock' => $stock->code,
                    'total' => 1,
                    'correct' => 1,
                    'accuracy' => 100,
                    'correlation' => 0.1,
                    'avg_return_correct' => 2.0,
                    'avg_return_wrong' => 0.0,
                    'per_pred' => [
                        'up' => ['total' => 1, 'correct' => 1, 'accuracy' => 100],
                        'flat' => ['total' => 0, 'correct' => 0, 'accuracy' => 0],
                        'down' => ['total' => 0, 'correct' => 0, 'accuracy' => 0],
                    ],
                    'results' => [[
                        'date' => '2026-04-30',
                        'prediction' => 'up',
                        'actual_direction' => 'up',
                        'actual_return' => 2.0,
                        'final_score' => 75,
                        'confidence' => 0.8,
                        'is_correct' => true,
                    ]],
                ];
            }
        });
    }
}
