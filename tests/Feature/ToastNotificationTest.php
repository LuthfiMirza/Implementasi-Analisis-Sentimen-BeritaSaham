<?php

namespace Tests\Feature;

use Tests\TestCase;

/** UI1 F6: satu tempat notifikasi untuk semua halaman app. */
class ToastNotificationTest extends TestCase
{
    public function test_success_and_error_flashes_show_once_in_the_toast(): void
    {
        $this->actingAsUser();
        $this->seedStock('BBCA');
        $html = $this->withSession(['status' => 'BBCA ditambahkan ke watchlist.'])->get('/watchlist')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'BBCA ditambahkan ke watchlist.'));
        $this->assertStringContainsString('data-toast="success"', $html);

        $this->withSession(['error' => 'Gagal menyimpan.'])->get('/dashboard')->assertOk()
            ->assertSee('data-toast="error"', false)->assertSeeText('Gagal menyimpan.');
    }

    public function test_internal_status_keys_are_not_shown_as_toast(): void
    {
        $this->actingAsUser();
        $this->withSession(['status' => 'profile-updated'])->get('/profile')->assertOk()->assertDontSee('data-toast=', false);
    }
}
