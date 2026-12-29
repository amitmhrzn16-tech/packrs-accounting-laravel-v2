<?php

namespace App\Services\VendorMessages;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp through WhatChimp's older API (help.whatchimp.com, "WhatChimp APIs").
 * Its newer keys go to another address: {@see NewWhatChimp}.
 *
 * Every call is a POST so that the key stays out of web addresses and logs.
 */
class WhatChimp
{
    private const API = 'https://app.whatchimp.com/api/v1/whatsapp/';

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $phoneNumberId,
    ) {}

    /** Free text. WhatsApp takes it only within 24 hours of the vendor's last message. */
    public function text(string $phone, string $message): ?string
    {
        return $this->send($phone, ['message' => $message]);
    }

    /** An approved template, at any time. @param list<string> $variables in order, for {{1}}, {{2}}… */
    public function template(string $phone, string $name, string $language, array $variables): ?string
    {
        $fields = ['template_name' => $name, 'language_code' => $language];
        foreach (array_values($variables) as $i => $value) {
            $fields['variable'.($i + 1)] = $value;
        }

        return $this->send($phone, $fields);
    }

    /** @return array{status: string, why: string}|null what became of a message, or null when it isn't listed */
    public function status(string $phone, string $messageId): ?array
    {
        foreach ($this->call('get/conversation', ['phone_number' => '977'.$phone, 'limit' => 20])['message'] ?? [] as $row) {
            if (is_array($row) && ($row['wa_message_id'] ?? null) === $messageId) {
                return [
                    'status' => strtolower((string) ($row['message_status'] ?? '')),
                    'why' => (string) ($row['failed_reason'] ?? ''),
                ];
            }
        }

        return null;
    }

    /** @return array<string, string> template name => its state at WhatsApp, lower case */
    public function templates(): array
    {
        $rows = $this->call('template/list')['message'] ?? [];
        // One template comes back bare, several as a list.
        $rows = is_array($rows) && isset($rows['template_name']) ? [$rows] : (array) $rows;
        $found = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['template_name'])) {
                $found[(string) $row['template_name']] = strtolower((string) ($row['status'] ?? ''));
            }
        }

        return $found;
    }

    private function send(string $phone, array $fields): ?string
    {
        $id = $this->call('send', $fields + ['phone_number' => '977'.$phone])['wa_message_id'] ?? null;

        return is_scalar($id) && $id !== '' ? (string) $id : null;
    }

    /** @return array<string, mixed> */
    private function call(string $path, array $fields = []): array
    {
        try {
            $res = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(10)->timeout(25)
                ->post(self::API.$path, ['apiToken' => $this->token, 'phone_number_id' => $this->phoneNumberId] + $fields);
        } catch (ConnectionException) {
            // It may have gone out all the same, so nobody tries this one again.
            throw new MessageRefused('WhatChimp did not answer.', everybody: true);
        }

        $body = $res->json();
        if ($res->successful() && is_array($body) && (string) ($body['status'] ?? '') === '1') {
            return $body;
        }

        $why = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : 'HTTP '.$res->status();
        $why = str_replace($this->token, '[hidden]', mb_substr($why, 0, 180));
        $account = $res->status() === 401 || $res->status() === 403 || $res->serverError() || $res->status() === 429
            || preg_match('/token|api key|unauthori|limit|expired|payment|subscription|disconnected/i', $why);

        throw new MessageRefused("WhatChimp said: {$why}", everybody: (bool) $account);
    }
}
