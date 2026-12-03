<?php

namespace Tests\Feature;

use App\Services\MaxMessenger;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MaxMessengerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.max' => [
            'token' => 'fake-bot-token',
            'base_url' => 'https://max.example.test',
            'user_id' => '123',
            'group_chat_id' => '-456',
        ]]);
        Http::preventStrayRequests();
    }

    public function test_dispatches_the_same_notification_to_each_configured_destination(): void
    {
        Http::fake(['max.example.test/*' => Http::response()]);

        $this->assertTrue((new MaxMessenger())->sendMessage('Test notification'));

        Http::assertSentCount(2);
        foreach (['user_id=123', 'chat_id=-456'] as $query) {
            Http::assertSent(fn (Request $request) => $request->method() === 'POST'
                && $request->url() === 'https://max.example.test/messages?'.$query
                && $request->hasHeader('Authorization', 'fake-bot-token')
                && $request->data() === ['text' => 'Test notification']);
        }
    }

    public function test_group_delivery_is_optional_and_can_be_the_only_destination(): void
    {
        Http::fake(['max.example.test/*' => Http::response()]);

        config(['services.max.group_chat_id' => '']);
        $this->assertTrue((new MaxMessenger())->sendMessage('Direct only'));

        config(['services.max.user_id' => null, 'services.max.group_chat_id' => '-456']);
        $this->assertTrue((new MaxMessenger())->sendMessage('Group only'));

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://max.example.test/messages?user_id=123');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://max.example.test/messages?chat_id=-456');
    }

    public function test_a_failed_direct_delivery_does_not_prevent_group_delivery(): void
    {
        Http::fake([
            '*?user_id=123' => Http::failedConnection(),
            '*?chat_id=-456' => Http::response(),
        ]);

        $this->assertTrue((new MaxMessenger())->sendMessage('Test notification'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://max.example.test/messages?chat_id=-456');
    }

    public function test_reports_failure_when_neither_destination_accepts_the_message(): void
    {
        Http::fake(['max.example.test/*' => Http::response([], 403)]);

        $this->assertFalse((new MaxMessenger())->sendMessage('Test notification'));
        Http::assertSentCount(2);
    }
}
