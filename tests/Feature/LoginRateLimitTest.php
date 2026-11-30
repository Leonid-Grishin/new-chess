<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LoginRateLimitTest extends TestCase
{
    private const EMAIL = 'admin@example.test';
    private const PASSWORD = 'correct-password';
    private const WRONG_PASSWORD_MESSAGE = 'Неправильный Логин или Пароль';
    private const LOCKOUT_MESSAGE = 'Слишком много попыток входа. Повторите через 60 сек.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('array', config('cache.default'));
        $this->freezeTime();

        (require database_path('migrations/2014_10_12_000000_create_users_table.php'))->up();
        User::factory()->create(['email' => self::EMAIL, 'password' => Hash::make(self::PASSWORD)]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10']);
    }

    public function test_normal_login_authenticates_and_rotates_the_session_token(): void
    {
        $token = str_repeat('a', 40);

        $this->withSession(['_token' => $token]);
        $this->login(self::EMAIL, self::PASSWORD)->assertRedirect(route('admin.index'));

        $this->assertAuthenticatedAs(User::where('email', self::EMAIL)->firstOrFail());
        $this->assertNotSame($token, session()->token());
    }

    public function test_five_failures_block_even_the_correct_password_before_authentication(): void
    {
        $attempts = 0;
        Event::listen(Attempting::class, function () use (&$attempts) {
            $attempts++;
        });

        $this->lockAccount();
        $this->login(self::EMAIL, self::PASSWORD)
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', self::LOCKOUT_MESSAGE);

        $this->assertGuest();
        $this->assertSame(5, $attempts);
    }

    public function test_the_full_lockout_minute_starts_at_the_fifth_failure(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login()->assertSessionHas('error', self::WRONG_PASSWORD_MESSAGE);
            $this->travel(10)->seconds();
        }
        $this->login()->assertSessionHas('error', self::LOCKOUT_MESSAGE);

        $this->travel(21)->seconds();
        $this->login(self::EMAIL, self::PASSWORD)
            ->assertSessionHas('error', 'Слишком много попыток входа. Повторите через 39 сек.');
        $this->assertGuest();

        $this->travel(40)->seconds();
        $this->login(self::EMAIL, self::PASSWORD)->assertRedirect(route('admin.index'));
        $this->assertAuthenticated();
    }

    public function test_successful_login_clears_previous_failures(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login()->assertSessionHas('error', self::WRONG_PASSWORD_MESSAGE);
        }
        $this->login(self::EMAIL, self::PASSWORD)->assertRedirect(route('admin.index'));
        Auth::logout();

        for ($i = 0; $i < 4; $i++) {
            $this->login()->assertSessionHas('error', self::WRONG_PASSWORD_MESSAGE);
        }
        $this->login(self::EMAIL, self::PASSWORD)->assertRedirect(route('admin.index'));
        $this->assertAuthenticated();
    }

    public function test_another_ip_can_log_in_without_unlocking_the_blocked_pair(): void
    {
        $this->lockAccount();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20']);
        $this->login(self::EMAIL, self::PASSWORD)->assertRedirect(route('admin.index'));
        $this->assertAuthenticated();
        Auth::logout();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10']);
        $this->login(self::EMAIL, self::PASSWORD)->assertSessionHas('error', self::LOCKOUT_MESSAGE);
        $this->assertGuest();
    }

    public function test_another_email_at_the_same_ip_is_not_blocked(): void
    {
        $other = User::factory()->create(['email' => 'other@example.test', 'password' => Hash::make(self::PASSWORD)]);
        $this->lockAccount();

        $this->login($other->email, self::PASSWORD)->assertRedirect(route('admin.index'));
        $this->assertAuthenticatedAs($other);
    }

    public function test_email_case_and_surrounding_whitespace_do_not_bypass_the_limit(): void
    {
        foreach ([' ADMIN@EXAMPLE.TEST ', 'Admin@example.test', 'admin@EXAMPLE.TEST', self::EMAIL] as $email) {
            $this->login($email)->assertSessionHas('error', self::WRONG_PASSWORD_MESSAGE);
        }

        $this->login()->assertSessionHas('error', self::LOCKOUT_MESSAGE);
        $this->login('ADMIN@EXAMPLE.TEST', self::PASSWORD)->assertSessionHas('error', self::LOCKOUT_MESSAGE);
        $this->assertGuest();
    }

    public function test_failures_outside_the_attempt_window_do_not_accumulate(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login()->assertSessionHas('error', self::WRONG_PASSWORD_MESSAGE);
        }
        $this->travel(61)->seconds();

        for ($i = 0; $i < 4; $i++) {
            $this->login()->assertSessionHas('error', self::WRONG_PASSWORD_MESSAGE);
        }
        $this->login(self::EMAIL, self::PASSWORD)->assertRedirect(route('admin.index'));
        $this->assertAuthenticated();
    }

    public function test_failed_login_preserves_only_the_email_and_masks_the_password_field(): void
    {
        $this->login()
            ->assertSessionHas('_old_input.email', self::EMAIL)
            ->assertSessionMissing('_old_input.password');

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('value="admin@example.test"', false)
            ->assertSee('type="password"', false)
            ->assertDontSee('wrong-password', false);
    }

    public function test_non_string_credentials_return_validation_errors(): void
    {
        $this->postJson(route('login.auth'), ['email' => [self::EMAIL], 'password' => self::PASSWORD])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->postJson(route('login.auth'), ['email' => self::EMAIL, 'password' => ['invalid']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->login(self::EMAIL, self::PASSWORD)->assertRedirect(route('admin.index'));
        $this->assertAuthenticated();
    }

    private function login(string $email = self::EMAIL, string $password = 'wrong-password'): TestResponse
    {
        return $this->from(route('login'))->post(route('login.auth'), compact('email', 'password'));
    }

    private function lockAccount(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login()->assertSessionHas('error', self::WRONG_PASSWORD_MESSAGE);
        }

        $this->login()->assertSessionHas('error', self::LOCKOUT_MESSAGE);
        $this->assertGuest();
    }
}
