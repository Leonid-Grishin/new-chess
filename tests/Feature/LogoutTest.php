<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class LogoutTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('array', config('session.driver'));

        (require database_path('migrations/2014_10_12_000000_create_users_table.php'))->up();
        (require database_path('migrations/2026_11_30_000000_create_site_settings_table.php'))->up();
        $this->user = User::factory()->create();
        $this->withoutVite();

        // Exercise real CSRF checks, which Laravel normally skips during tests.
        $this->app->instance('env', 'local');
    }

    public function test_admin_layout_contains_a_post_logout_form_with_a_csrf_token(): void
    {
        $token = str_repeat('a', 40);
        $this->actingAs($this->user)->withSession(['_token' => $token]);

        $this->get(route('admin.index'))->assertOk()
            ->assertSee('method="POST" action="'.route('logout').'"', false)
            ->assertSee('name="_token" value="'.$token.'"', false)
            ->assertSee('type="submit">Выйти</button>', false)
            ->assertDontSee('href="'.route('logout').'"', false);
    }

    public function test_get_and_head_cannot_log_out_an_authenticated_admin(): void
    {
        $this->actingAs($this->user)->withSession(['session_marker' => 'preserve']);

        foreach (['GET', 'HEAD'] as $method) {
            $response = $this->call($method, route('logout'));

            $this->assertContains($response->status(), [404, 405]);
            $this->assertAuthenticatedAs($this->user);
            $this->assertSame('preserve', session('session_marker'));
        }
    }

    public function test_missing_or_invalid_csrf_tokens_cannot_log_out_an_admin(): void
    {
        $token = str_repeat('a', 40);
        $this->actingAs($this->user)->withSession(['_token' => $token, 'session_marker' => 'preserve']);

        foreach ([[], ['_token' => str_repeat('b', 40)]] as $payload) {
            $this->postJson(route('logout'), $payload)->assertStatus(419);

            $this->assertAuthenticatedAs($this->user);
            $this->assertSame('preserve', session('session_marker'));
            $this->assertSame($token, session()->token());
        }
    }

    public function test_valid_post_logs_out_clears_session_and_rotates_id_and_token(): void
    {
        $token = str_repeat('a', 40);
        $this->actingAs($this->user)->withSession(['_token' => $token, 'session_marker' => 'clear']);
        $oldSessionId = session()->getId();

        $this->post(route('logout'), ['_token' => $token])->assertRedirect(route('index'));

        $this->assertGuest();
        $this->assertNull(session('session_marker'));
        $this->assertNotSame($oldSessionId, session()->getId());
        $this->assertNotSame($token, session()->token());
        $this->assertNotEmpty(session()->token());
        $this->getJson(route('admin.index'))->assertNotFound();

        // A form opened before logout cannot reuse the previous session token.
        $this->postJson(route('logout'), ['_token' => $token])->assertStatus(419);
    }

    public function test_a_guest_cannot_use_the_authenticated_logout_endpoint(): void
    {
        $token = str_repeat('a', 40);
        $this->withSession(['_token' => $token, 'session_marker' => 'preserve']);

        $this->post(route('logout'), ['_token' => $token])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame('preserve', session('session_marker'));
    }
}
