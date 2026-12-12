<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Tests\TestCase;

/** UI1 F5: halaman laporan dipecah jadi tab tanpa menghilangkan bagian mana pun. */
class LaporanTabsTest extends TestCase
{
    public function test_every_report_section_lives_inside_exactly_one_tab_panel(): void
    {
        $html = $this->actingAsUser()->get('/trades/laporan')->assertOk()->getContent();
        $doc = new DOMDocument;
        $doc->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);

        $this->assertSame(5, $xpath->query('//*[@data-tab-bar]//button')->length);
        $this->assertSame(
            ['kejujuran', 'portofolio', 'ringkasan', 'pola', 'riwayat'],
            array_map(fn ($n) => $n->getAttribute('data-tab-panel'), iterator_to_array($xpath->query('//*[@data-tab-panel]')))
        );

        // Header halaman tetap di luar tab, dan semua panel bersaudara (tidak ada bagian terjebak di dalam panel lain).
        $this->assertSame(0, $xpath->query("//*[@data-tab-panel]//*[contains(., 'Kembali ke Trade Journal')][not(.//*[@data-tab-panel])]")->length);
        $parents = array_unique(array_map(fn ($n) => $n->parentNode->getNodePath(), iterator_to_array($xpath->query('//*[@data-tab-panel]'))));
        $this->assertCount(1, $parents);
    }
}
