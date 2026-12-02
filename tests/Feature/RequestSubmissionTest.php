<?php

namespace Tests\Feature;

use App\Models\Request as SiteRequest;
use App\Services\MaxMessenger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class RequestSubmissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        (require database_path('migrations/2025_01_01_000000_restore_site_tables.php'))->up();
        (require database_path('migrations/2026_11_30_000000_create_site_settings_table.php'))->up();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    public function test_get_and_head_do_not_save_requests_or_send_notifications(): void
    {
        $this->mock(MaxMessenger::class)->shouldNotReceive('sendMessage');
        $url = route('api.request').'?'.http_build_query($this->payload());

        foreach (['GET', 'HEAD'] as $method) {
            $response = $this->call($method, $url, [], [], [], ['HTTP_ACCEPT' => 'application/json']);

            $this->assertContains($response->status(), [404, 405]);
            $this->assertSame(0, SiteRequest::count());
        }
    }

    public function test_post_without_a_csrf_token_does_not_save_or_notify(): void
    {
        // Laravel normally skips CSRF checks in tests; exercise the actual middleware here.
        $this->app->instance('env', 'local');
        $this->mock(MaxMessenger::class)->shouldNotReceive('sendMessage');

        $this->postJson(route('api.request'), $this->payload())->assertStatus(419);

        $this->assertSame(0, SiteRequest::count());
    }

    public function test_post_with_a_valid_csrf_token_saves_and_notifies(): void
    {
        $this->app->instance('env', 'local');
        $token = str_repeat('a', 40);
        $payload = $this->payload();
        $this->mock(MaxMessenger::class)
            ->shouldReceive('sendMessage')->once()
            ->withArgs(fn (string $text) => str_contains($text, $payload['name']) && str_contains($text, $payload['phone']) && str_contains($text, $payload['place']))
            ->andReturn(true);

        $this->withSession(['_token' => $token])
            ->postJson(route('api.request'), array_merge($payload, ['_token' => $token]))
            ->assertOk()
            ->assertJson(['success' => 'Заявка отправлена']);

        $this->assertSame(1, SiteRequest::count());
        $this->assertDatabaseHas('requests', ['name' => $payload['name'], 'phone' => $payload['phone'], 'agreement' => 1]);
    }

    public function test_invalid_post_still_returns_field_errors_without_saving(): void
    {
        $this->mock(MaxMessenger::class)->shouldNotReceive('sendMessage');

        $this->postJson(route('api.request'), ['name' => 'Test request'])
            ->assertJsonStructure(['error', 'phone', 'agreement']);

        $this->assertSame(0, SiteRequest::count());
    }

    public function test_invalid_types_and_lengths_return_field_errors_without_saving_or_notifying(): void
    {
        $this->mock(MaxMessenger::class)->shouldNotReceive('sendMessage');

        foreach ([
            ['name', ['unexpected']],
            ['name', 123],
            ['name', str_repeat('Я', 46)],
            ['phone', ['+79000000000']],
            ['phone', 79000000000],
            ['phone', str_repeat('1', 46)],
            ['phone', 'not a phone'],
            ['place', ['unexpected']],
            ['place', 123],
            ['place', str_repeat('Я', 256)],
            ['agreement', ['1']],
            ['agreement', false],
        ] as [$field, $value]) {
            $this->postJson(route('api.request'), array_replace($this->payload(), [$field => $value]))
                ->assertOk()->assertJsonStructure(['error', $field]);

            $this->assertSame(0, SiteRequest::count());
        }
    }

    public function test_boundary_lengths_and_formatted_phones_are_accepted(): void
    {
        $name = str_repeat('Я', 45);
        $place = str_repeat('Я', 255);
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->twice()
            ->withArgs(fn (string $text) => str_contains($text, $name) && str_contains($text, $place))
            ->andReturn(true);

        foreach (['+79000000000', '+7 (900) 000-00-00'] as $phone) {
            $this->postJson(route('api.request'), array_replace($this->payload(), [
                'name' => $name, 'phone' => $phone, 'place' => $place,
                'id' => 999999, 'created_at' => '2000-01-01 00:00:00',
            ]))->assertExactJson(['success' => 'Заявка отправлена']);

            $this->assertDatabaseHas('requests', ['name' => $name, 'phone' => $phone, 'agreement' => 1]);
        }

        $this->assertSame(2, SiteRequest::count());
        $this->assertDatabaseMissing('requests', ['id' => 999999]);
        $this->assertDatabaseMissing('requests', ['created_at' => '2000-01-01 00:00:00']);
    }

    public function test_optional_source_can_be_missing_or_empty(): void
    {
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->times(3)
            ->withArgs(fn (string $text) => str_contains($text, 'Источник: -'))->andReturn(true);
        $payload = $this->payload();
        unset($payload['place']);

        foreach ([$payload, array_merge($payload, ['place' => null]), array_merge($payload, ['place' => ''])] as $input) {
            $this->postJson(route('api.request'), $input)->assertExactJson(['success' => 'Заявка отправлена']);
        }

        $this->assertSame(3, SiteRequest::count());
    }

    public function test_accepted_agreement_values_are_saved_as_a_boolean(): void
    {
        $values = ['1', 1, true, 'true', 'yes', 'on'];
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->times(count($values))->andReturn(true);

        foreach ($values as $index => $agreement) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($index + 1)]);
            $this->postJson(route('api.request'), array_replace($this->payload(), ['agreement' => $agreement]))
                ->assertExactJson(['success' => 'Заявка отправлена']);
        }

        $this->assertSame(count($values), SiteRequest::where('agreement', 1)->count());
    }

    public function test_database_errors_are_logged_without_leaking_details_in_the_response(): void
    {
        Log::spy();
        $this->mock(MaxMessenger::class)->shouldNotReceive('sendMessage');
        DB::unprepared("CREATE TRIGGER reject_test_request BEFORE INSERT ON requests BEGIN SELECT RAISE(FAIL, 'SQLSTATE internal_database_details'); END");

        $this->postJson(route('api.request'), $this->payload())->assertOk()
            ->assertExactJson(['baseError' => 'Не удалось сохранить заявку. Попробуйте позже или позвоните нам.']);

        $this->assertSame(0, SiteRequest::count());
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) =>
            $message === 'Ошибка сохранения заявки'
            && str_contains($context['exception']->getMessage(), 'internal_database_details')
        );
    }

    public function test_notification_exceptions_are_logged_without_leaking_details_in_the_response(): void
    {
        Log::spy();
        $exception = new \RuntimeException('private_notification_details');
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->once()->andThrow($exception);

        $this->postJson(route('api.request'), $this->payload())->assertOk()
            ->assertExactJson(['maxError' => 'Не удалось отправить уведомление о заявке. Позвоните нам.']);

        $this->assertSame(1, SiteRequest::count());
        Log::shouldHaveReceived('error')->once()->with('Ошибка отправки уведомления о заявке', ['exception' => $exception]);
    }

    public function test_notification_failure_keeps_the_saved_request_and_returns_a_public_message(): void
    {
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->once()->andReturn(false);

        $this->postJson(route('api.request'), $this->payload())->assertOk()
            ->assertExactJson(['maxError' => 'Не удалось отправить уведомление о заявке. Позвоните нам.']);

        $this->assertSame(1, SiteRequest::count());
    }

    public function test_filled_honeypot_returns_success_without_saving_or_notifying(): void
    {
        $this->app->instance('env', 'local');
        $token = str_repeat('a', 40);
        $this->mock(MaxMessenger::class)->shouldNotReceive('sendMessage');
        SiteRequest::create(['name' => 'Existing request', 'phone' => '+79000000000', 'agreement' => true]);
        $before = SiteRequest::all()->toJson();

        foreach (['https://spam.example.test', '0', ['spam'], false] as $website) {
            $this->withSession(['_token' => $token])
                ->postJson(route('api.request'), array_merge($this->payload(), ['_token' => $token, 'website' => $website]))
                ->assertOk()->assertExactJson(['success' => 'Заявка отправлена']);

            $this->assertSame($before, SiteRequest::all()->toJson());
        }

        // The trap also hides validation errors for an otherwise invalid bot submission.
        $this->withSession(['_token' => $token])
            ->postJson(route('api.request'), ['_token' => $token, 'website' => 'spam'])
            ->assertOk()->assertExactJson(['success' => 'Заявка отправлена']);
        $this->assertSame($before, SiteRequest::all()->toJson());
    }

    public function test_empty_honeypot_allows_normal_submissions(): void
    {
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->times(3)->andReturn(true);

        foreach (['', null, '   '] as $website) {
            $this->postJson(route('api.request'), array_merge($this->payload(), ['website' => $website]))
                ->assertOk()->assertExactJson(['success' => 'Заявка отправлена']);
        }

        $this->assertSame(3, SiteRequest::count());
    }

    public function test_unchecked_agreement_does_not_save_or_notify(): void
    {
        $this->mock(MaxMessenger::class)->shouldNotReceive('sendMessage');
        $payload = $this->payload();
        unset($payload['agreement']);

        $this->postJson(route('api.request'), array_merge($payload, ['website' => '']))
            ->assertOk()->assertJsonStructure(['error', 'agreement']);

        $this->assertSame(0, SiteRequest::count());
    }

    private function payload(): array
    {
        return ['name' => 'Test request', 'phone' => '+79000000000', 'agreement' => '1', 'place' => 'Главная > форма заявки'];
    }
}
