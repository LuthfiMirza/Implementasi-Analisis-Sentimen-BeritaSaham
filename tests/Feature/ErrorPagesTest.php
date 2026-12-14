<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** UI1 F6: halaman 404/500 bergaya KeySignal dan tidak bergantung pada database atau aset build. */
class ErrorPagesTest extends TestCase
{
    public function test_unknown_url_shows_the_keysignal_404_page(): void
    {
        $this->get('/tidak-ada-halaman-ini')->assertNotFound()
            ->assertSeeText('Halaman tidak ditemukan')->assertSee('KeySignal')->assertSee('href="/dashboard"', false);
    }

    public function test_server_error_shows_the_keysignal_500_page(): void
    {
        config(['app.debug' => false]);
        Route::get('/_uji-500', fn () => throw new \RuntimeException('uji'));

        $this->get('/_uji-500')->assertStatus(500)->assertSeeText('Ada gangguan di server');
    }
}
