<?php

namespace Tests\Feature;

use Tests\TestCase;

/** UI1 F6: tombol mode padat di bar atas, pilihan disimpan per browser. */
class DensityToggleTest extends TestCase
{
    public function test_topbar_has_the_density_button_and_applies_the_saved_choice_early(): void
    {
        $this->actingAsUser()->get('/watchlist')->assertOk()
            ->assertSee('Ganti kepadatan tampilan')
            ->assertSeeInOrder(['keysignal_density', 'density-compact', '</head>'], false);
    }
}
