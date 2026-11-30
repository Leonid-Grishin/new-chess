<?php

namespace Tests\Feature;

use App\Models\Request as SiteRequest;
use App\Services\MaxMessenger;
use Illuminate\Support\Facades\Http;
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

    private function payload(): array
    {
        return ['name' => 'Test request', 'phone' => '+79000000000', 'agreement' => '1', 'place' => 'Главная > форма заявки'];
    }
}
