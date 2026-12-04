<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertOk()->assertSeeText('KeySignal')->assertDontSee('M305.8 81.125');
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->followingRedirects()->from('/login')->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertSeeText('Email atau kata sandi salah.');

        $this->assertGuest();
    }

    public function test_throttled_login_displays_wait_time_in_indonesian(): void
    {
        $this->freezeTime();
        $credentials = ['email' => 'contoh@example.test', 'password' => 'salah'];

        foreach (range(1, 5) as $attempt) {
            $this->from('/login')->post('/login', $credentials)->assertSessionHasErrors(['email' => 'Email atau kata sandi salah.']);
        }

        $this->followingRedirects()->from('/login')->post('/login', $credentials)
            ->assertSeeText('Terlalu banyak percobaan masuk. Coba lagi dalam 60 detik.');
        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }
}
