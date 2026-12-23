<?php

namespace App\Services\VendorMessages;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** SMS through Aakash (aakashsms.com/documentation). */
class AakashSms
{
    /** One SMS holds this many plain letters. A longer text costs two. */
    public const LETTERS = 160;

    private const API = 'https://sms.aakashsms.com/sms/';

    public function __construct(#[\SensitiveParameter] private readonly string $token) {}

    public function send(string $phone, string $text): ?string
    {
        $data = $this->call('v3/send', ['to' => $phone, 'text' => $text])['data'] ?? [];
        $row = $data['valid'][0] ?? null;

        if (! is_array($row) || ($row['status'] ?? '') === 'aborted') {
            throw new MessageRefused('Aakash did not take this number.');
        }

        return isset($row['id']) ? 'aakash-'.$row['id'] : null;
    }

    /** SMS left on the account. */
    public function credit(): int
    {
        return (int) ($this->call('v1/credit')['available_credit'] ?? 0);
    }

    /** @return array<string, mixed> */
    private function call(string $path, array $fields = []): array
    {
        try {
            $res = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(10)->timeout(25)
                ->post(self::API.$path, ['auth_token' => $this->token] + $fields);
        } catch (ConnectionException) {
            throw new MessageRefused('Aakash did not answer.', everybody: true);
        }

        $body = $res->json();
        if (! $res->successful() || ! is_array($body) || ! empty($body['error'])) {
            $why = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : 'HTTP '.$res->status();

            throw new MessageRefused(
                'Aakash said: '.str_replace($this->token, '[hidden]', mb_substr($why, 0, 180)),
                everybody: true,
            );
        }

        return $body;
    }
}
