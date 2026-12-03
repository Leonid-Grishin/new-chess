<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MaxMessenger
{
    protected ?string $token;
    protected string $baseUrl;
    protected ?string $groupChatId;
    protected ?string $userId;

    public function __construct()
    {
        $this->token = config('services.max.token');
        $this->baseUrl = rtrim(config('services.max.base_url'), '/');
        $this->groupChatId = config('services.max.group_chat_id');
        $this->userId = config('services.max.user_id');
    }

    public function sendMessage(string $text): bool
    {
        if (blank($this->token)) {
            return false;
        }

        $delivered = false;
        foreach (['user_id' => $this->userId, 'chat_id' => $this->groupChatId] as $destination => $id) {
            if (blank($id)) {
                continue;
            }

            if ($this->sendTo($destination, $id, $text)) {
                $delivered = true;
            }
        }

        return $delivered;
    }

    private function sendTo(string $destination, string $id, string $text): bool
    {
        try {
            $response = Http::withoutVerifying()
                ->withHeaders([
                    'Authorization' => $this->token,
                ])
                ->withQueryParameters([$destination => $id])
                ->post($this->baseUrl . '/messages', ['text' => $text]);

            if (! $response->successful()) {
                Log::error('MAX API error', [
                    'destination' => $destination,
                    'status' => $response->status(),
                ]);
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::error('MAX API exception', [
                'destination' => $destination,
                'exception_class' => $e::class,
            ]);
            return false;
        }
    }
}
