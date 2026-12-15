<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Tests\TestCase;

class SidebarNavigationTest extends TestCase
{
    public function test_both_sidebars_preserve_grouped_links_and_role_visibility(): void
    {
        $groups = [
            'Pasar' => ['dashboard', 'news.index', 'berita-efek.index', 'market-alerts.index', 'market-intelligence.index'],
            'Saham' => ['screener.index', 'pola.index', 'skor-saham.index', 'radar-ara.index', 'jejak-dana.index', 'rapor.index', 'watchlist.index', 'analytics.index'],
            'Trading' => ['rencana-trade.index', 'uji-maju.index', 'disiplin.index', 'trades.index', 'trades.live', 'trades.radar', 'trades.radar-log', 'trades.bsjp-tracker'],
            'Riset' => ['arsip-riset.index', 'pola.index', 'backtest.index', 'evaluasi.index', 'evaluasi.sentimen'],
            'Bantuan' => ['glosarium.index'],
        ];
        foreach (['/news', '/pola', '/admin/stocks'] as $uri) {
            if ($uri === '/admin/stocks') {
                $this->actingAsAdmin();
                $groups['Admin'] = ['admin.users.index', 'admin.stocks.index'];
            } else {
                $this->actingAsUser();
            }
            $response = $this->get($uri)->assertOk()->assertSeeText('Harga tertunda');
            $document = new DOMDocument;
            $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $menus = $xpath->query('//nav[@aria-label="Navigasi utama"]');
            $this->assertCount(2, $menus);
            foreach ($menus as $menu) {
                $sections = $xpath->query('./section', $menu);
                $this->assertCount(count($groups), $sections);
                foreach ($sections as $index => $section) {
                    $name = array_keys($groups)[$index];
                    $this->assertSame($name, $section->getAttribute('aria-label'));
                    $links = $xpath->query('.//a/@href', $section);
                    $this->assertSame(array_map(fn ($route) => route($route), $groups[$name]), array_map(fn ($link) => $link->value, iterator_to_array($links)));
                    if ($name === 'Riset') {
                        $this->assertSame($uri === '/pola' ? '{ open: true }' : '{ open: false }', $section->getAttribute('x-data'));
                    }
                }
                $this->assertSame(url($uri), $xpath->evaluate('string(.//a[@aria-current="page"]/@href)', $menu));
            }
        }
    }
}
