<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SlackNotifier
{
    public const CHANNEL_ADVANCES = 'advances';
    public const CHANNEL_GENERAL = 'general';

    public function notify(string $channel, string $title, array $fields = [], ?string $color = null): void
    {
        $url = config("services.slack.webhooks.{$channel}");
        if (! $url) {
            return;
        }

        $blocks = [];
        foreach ($fields as $label => $value) {
            if ($value === null || $value === '') continue;
            $blocks[] = "*{$label}:* {$value}";
        }

        $payload = [
            'attachments' => [[
                'color' => $color ?? ($channel === self::CHANNEL_ADVANCES ? '#facc15' : '#3b82f6'),
                'blocks' => [
                    ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => $title]],
                    [
                        'type' => 'section',
                        'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $blocks) ?: '_(no details)_'],
                    ],
                ],
            ]],
        ];

        try {
            Http::timeout(4)->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('SlackNotifier failed', [
                'channel' => $channel,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
