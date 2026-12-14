<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Pesan form, halaman profil, dan menu berbahasa Indonesia. */
class IndonesianMessagesTest extends TestCase
{
    public function test_validation_errors_are_in_indonesian(): void
    {
        $this->from('/register')->post('/register', [])->assertSessionHasErrors([
            'name' => 'Nama wajib diisi.',
            'email' => 'Email wajib diisi.',
            'password' => 'Kata sandi wajib diisi.',
        ]);
        $this->from('/forgot-password')->post('/forgot-password', ['email' => 'tidak-ada@example.test'])
            ->assertSessionHasErrors(['email' => 'Tidak ada akun dengan email itu.']);
    }

    public function test_profile_page_and_menu_are_in_indonesian(): void
    {
        $this->actingAsUser()->get('/profile')->assertOk()
            ->assertSeeText('Data profil')->assertSeeText('Ganti kata sandi')->assertSeeText('Hapus akun')
            ->assertSeeText('Keluar')->assertSeeText('Ciutkan')
            ->assertDontSeeText('Profile Information')->assertDontSeeText('Delete Account')->assertDontSeeText('Logout');
    }
}
