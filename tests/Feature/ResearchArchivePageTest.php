<?php

namespace Tests\Feature;

use Tests\TestCase;

/** UI1 R2: Arsip Temuan Riset. */
class ResearchArchivePageTest extends TestCase
{
    public function test_lists_all_findings_with_verdicts_and_sources(): void
    {
        $count = count(config('research_findings'));

        $this->actingAs($this->user())->get('/arsip-riset')->assertOk()
            ->assertSeeText('Arsip Temuan Riset')
            ->assertSeeText("dari {$count} temuan")
            ->assertSeeText('Titik termurah dan termahal harian')
            ->assertSeeText('Gagal')
            ->assertSeeText('Uji maju berjalan')
            ->assertSeeText('quant/research_od1/LAPORAN.md')
            ->assertDontSeeText('Beli Penuh')
            ->assertSee('type="search"', false);
    }

    public function test_requires_login(): void
    {
        $this->get('/arsip-riset')->assertRedirect('/login');
    }
}
