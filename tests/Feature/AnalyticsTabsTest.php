<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Tests\TestCase;

/** UI1 F5: halaman Prediksi dipecah jadi tab; ringkasan atas dan kolom kanan tetap selalu tampil. */
class AnalyticsTabsTest extends TestCase
{
    public function test_prediksi_page_has_three_tabs_and_keeps_the_header_and_sidebar_outside_them(): void
    {
        $this->seedStock('BBCA');
        $html = $this->actingAsUser()->get('/analytics?code=BBCA&period=30')->assertOk()->getContent();
        $doc = new DOMDocument;
        $doc->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);

        $this->assertSame(
            ['harga', 'prediksi', 'sentimen'],
            array_map(fn ($n) => $n->getAttribute('data-tab-panel'), iterator_to_array($xpath->query('//*[@data-tab-panel]')))
        );
        $this->assertSame(3, $xpath->query('//*[@data-tab-bar]//button')->length);
        $this->assertSame(0, $xpath->query("//*[@data-tab-panel]//*[@id='priceSentimentChart']")->length, 'grafik utama harus di luar tab');
        $this->assertSame(0, $xpath->query("//*[@data-tab-panel]//*[contains(text(), 'Analytics & Prediksi')]")->length, 'judul halaman harus di luar tab');
        $parents = array_unique(array_map(fn ($n) => $n->parentNode->getNodePath(), iterator_to_array($xpath->query('//*[@data-tab-panel]'))));
        $this->assertCount(1, $parents);
    }
}
