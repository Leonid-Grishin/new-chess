<?php

namespace Tests\Feature;

use App\Models\Request as SiteRequest;
use App\Services\MaxMessenger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RequestRateLimitTest extends TestCase
{
    private const IP = '192.0.2.10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('array', config('cache.default'));
        (require database_path('migrations/2025_01_01_000000_restore_site_tables.php'))->up();
        Http::preventStrayRequests();
        $this->freezeTime();
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);
    }

    public function test_five_valid_submissions_share_one_limit_across_forms_and_the_sixth_has_no_side_effects(): void
    {
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->times(5)->andReturn(true);
        foreach (['Главная > форма заявки', 'Школа > главный экран', 'Лагерь > главный экран', 'Заказать книгу', 'Главная > Цены'] as $source) {
            $this->postJson(route('api.request'), ['place' => $source] + $this->payload())->assertOk()->assertJson(['success' => 'Заявка отправлена']);
        }
        $before = SiteRequest::all()->toJson();
        $this->postJson(route('api.request'), $this->payload())->assertStatus(429)->assertHeader('Retry-After', '60')
            ->assertExactJson(['rateLimitError' => 'Слишком много заявок. Повторите отправку через 60 сек.', 'retryAfter' => 60]);
        $this->postJson(route('api.request'), ['name' => 'Different name', 'phone' => '+79001112233'] + $this->payload())
            ->assertStatus(429);
        $this->assertSame($before, SiteRequest::all()->toJson());
        $this->assertSame(5, SiteRequest::count());
    }

    public function test_other_ipv4_and_ipv6_addresses_have_independent_limits_and_forwarded_headers_do_not_bypass_it(): void
    {
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->times(7)->andReturn(true);
        $this->fillWindow();
        $this->withHeaders(['X-Forwarded-For' => '192.0.2.99'])->postJson(route('api.request'), $this->payload())->assertStatus(429);
        foreach (['192.0.2.11', '2001:db8::1'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson(route('api.request'), $this->payload())->assertOk()->assertJsonStructure(['success']);
        }
        $this->withServerVariables(['REMOTE_ADDR' => self::IP])->postJson(route('api.request'), $this->payload())->assertStatus(429);
        $this->assertSame(7, SiteRequest::count());
    }

    public function test_window_expires_after_one_minute_and_blocked_attempts_do_not_extend_it(): void
    {
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->times(6)->andReturn(true);
        $this->fillWindow();
        $this->travel(30)->seconds();
        $this->postJson(route('api.request'), $this->payload())->assertStatus(429)->assertHeader('Retry-After', '30')->assertJson(['retryAfter' => 30]);
        $this->travel(29)->seconds();
        $this->postJson(route('api.request'), $this->payload())->assertStatus(429)->assertHeader('Retry-After', '1')->assertJson(['retryAfter' => 1]);
        $this->travel(1)->seconds();
        $this->postJson(route('api.request'), $this->payload())->assertOk()->assertJsonStructure(['success']);
        $this->assertSame(6, SiteRequest::count());
    }

    public function test_validation_errors_and_honeypot_submissions_do_not_consume_slots_and_bots_still_get_success_after_the_limit(): void
    {
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->times(5)->andReturn(true);
        foreach (range(1, 10) as $i) {
            $this->postJson(route('api.request'), ['phone' => 'invalid'] + $this->payload())->assertOk()->assertJsonStructure(['error', 'phone']);
            $this->postJson(route('api.request'), ['website' => 'spam'])->assertOk()->assertExactJson(['success' => 'Заявка отправлена']);
        }
        $this->assertSame(0, SiteRequest::count());
        $this->fillWindow();
        $this->postJson(route('api.request'), $this->payload())->assertStatus(429);
        $this->postJson(route('api.request'), ['website' => 'spam'])->assertOk()->assertExactJson(['success' => 'Заявка отправлена']);
        $this->assertSame(5, SiteRequest::count());
    }

    public function test_saved_requests_consume_slots_even_when_notification_delivery_fails(): void
    {
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->times(5)->andReturn(false);
        foreach (range(1, 5) as $i) {
            $this->postJson(route('api.request'), $this->payload())->assertOk()->assertJsonStructure(['maxError']);
        }
        $this->postJson(route('api.request'), $this->payload())->assertStatus(429);
        $this->assertSame(5, SiteRequest::count());
    }

    public function test_a_busy_admission_lock_rejects_without_saving_or_sending_and_releasing_it_allows_a_submission(): void
    {
        $this->travelBack();
        $this->mock(MaxMessenger::class)->shouldReceive('sendMessage')->once()->andReturn(true);
        $lock = Cache::store(config('cache.limiter'))->lock('request-submit:'.hash('sha256', self::IP).':lock', 30);
        $this->assertTrue($lock->get());
        try {
            $this->postJson(route('api.request'), $this->payload())->assertStatus(429)->assertHeader('Retry-After', '1');
            $this->assertSame(0, SiteRequest::count());
        } finally {
            $lock->release();
        }
        $this->postJson(route('api.request'), $this->payload())->assertOk()->assertJsonStructure(['success']);
        $this->assertSame(1, SiteRequest::count());
    }

    private function fillWindow(): void
    {
        foreach (range(1, 5) as $i) {
            $this->postJson(route('api.request'), $this->payload())->assertOk()->assertJsonStructure(['success']);
        }
    }

    private function payload(): array
    {
        return ['name' => 'Test request', 'phone' => '+79000000000', 'agreement' => '1', 'place' => 'Главная > форма заявки'];
    }
}
