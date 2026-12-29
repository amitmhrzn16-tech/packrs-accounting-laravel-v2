<?php

namespace App\Services\VendorMessages;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * WhatChimp's newer API (dashboard.whatchimp.com/developers), for the keys it
 * gives out now, which begin with wc_live_. The older address turns them away
 * as "Unauthenticated", and this one takes no older key.
 *
 * The key goes in a header, never in an address or a body.
 */
class NewWhatChimp extends WhatChimp
{
    private const API = 'https://api.whatchimp.com/v1/';

    /** What is wrong with the account and not with one message, so the next would fail the same way. */
    private const ACCOUNT = ['plan_limit', 'from_required'];

    /** @param string $from our own WhatsApp number, or empty when the key has only one */
    public function __construct(
        #[\SensitiveParameter] private readonly string $key,
        private readonly string $from = '',
    ) {}

    public static function takes(#[\SensitiveParameter] ?string $key): bool
    {
        return preg_match('/^wc_(live|test)_/', (string) $key) === 1;
    }

    public function text(string $phone, string $message): ?string
    {
        return $this->message($phone, ['text' => $message]);
    }

    public function template(string $phone, string $name, string $language, array $variables): ?string
    {
        return $this->message($phone, ['template' => [
            'name' => $name, 'language' => $language, 'values' => array_map('strval', array_values($variables)),
        ]]);
    }

    public function status(string $phone, string $messageId): ?array
    {
        // One sent with an older key has WhatsApp's own id, which this API can't look up.
        if (! str_starts_with($messageId, 'msg_')) {
            return null;
        }
        $res = $this->ask('get', 'messages/'.rawurlencode($messageId));
        if ($res->status() === 404) {
            return null;
        }
        $message = $this->answer($res);

        return [
            'status' => strtolower((string) ($message['status'] ?? '')),
            'why' => (string) (data_get($message, 'error.message') ?? ''),
        ];
    }

    public function templates(): array
    {
        $found = $elsewhere = [];
        $page = ['limit' => 100] + $this->sender();
        for ($i = 0; $i < 10; $i++) {
            $list = $this->answer($this->ask('get', 'templates', $page));
            foreach ((array) ($list['data'] ?? []) as $row) {
                $name = (string) ($row['name'] ?? '');
                $language = (string) ($row['language'] ?? '');
                $state = strtolower((string) ($row['status'] ?? ''));
                if ($language === Outbox::LANGUAGE) {
                    $found[$name] = $state;
                } else {
                    $elsewhere[$name] = "{$state} in {$language}, but it has to be in ".Outbox::LANGUAGE;
                }
            }
            if (! ($list['has_more'] ?? false) || blank($list['next_cursor'] ?? null)) {
                break;
            }
            $page['cursor'] = $list['next_cursor'];
        }

        return $found + $elsewhere;
    }

    /** @param array<string, mixed> $what */
    private function message(string $phone, array $what): ?string
    {
        $id = $this->answer($this->ask('post', 'messages', ['to' => '+977'.$phone] + $this->sender() + $what))['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @return array{from?: string} */
    private function sender(): array
    {
        return $this->from === '' ? [] : ['from' => '+977'.$this->from];
    }

    /** @param array<string, mixed> $fields */
    private function ask(string $method, string $path, array $fields = []): Response
    {
        try {
            return Http::withToken($this->key)->acceptJson()->asJson()->withoutRedirecting()->connectTimeout(10)->timeout(25)
                ->withHeaders($method === 'post' ? ['Idempotency-Key' => (string) Str::uuid()] : [])
                ->{$method}(self::API.$path, $fields);
        } catch (ConnectionException) {
            // It may have gone out all the same, so nobody tries this one again.
            throw new MessageRefused('WhatChimp did not answer.', everybody: true);
        }
    }

    /** @return array<string, mixed> */
    private function answer(Response $res): array
    {
        $body = $res->json();
        if ($res->successful() && is_array($body)) {
            return $body;
        }

        $body = is_array($body) ? $body : [];
        $said = array_filter([$body['message'] ?? null, $body['fix'] ?? null], fn ($part) => is_string($part) && $part !== '');
        $why = $said === [] ? 'HTTP '.$res->status() : implode(' ', $said);
        $why = str_replace($this->key, '[hidden]', mb_substr($why, 0, 220));

        throw new MessageRefused("WhatChimp said: {$why}", everybody: in_array($res->status(), [401, 403, 429], true)
            || $res->serverError() || in_array($body['error'] ?? null, self::ACCOUNT, true));
    }
}
