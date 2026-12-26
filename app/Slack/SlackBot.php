<?php

namespace App\Slack;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Posting to one Slack channel as a bot.
 *
 * A bot token rather than a webhook because a webhook can neither attach a
 * file nor read back what is already in the channel.
 */
class SlackBot
{
    /** What the DMS report needs, and what for. */
    public const SCOPES = [
        'chat:write' => 'post the report',
        'files:write' => 'attach the PDF',
        'channels:history' => 'see whether the Mac mini already posted it',
    ];

    private const API = 'https://slack.com/api/';

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $channel,
    ) {}

    /** @return array{team: string, user: string, scopes: ?string[]} scopes is null when Slack did not say */
    public function whoAmI(): array
    {
        $res = $this->call('auth.test', [], get: true);
        $scopes = $res->header('x-oauth-scopes');

        return [
            'team' => (string) $res->json('team'),
            'user' => (string) $res->json('user'),
            'scopes' => $scopes === '' ? null : array_map('trim', explode(',', $scopes)),
        ];
    }

    /** @param array{text: string, blocks?: list<array<string, mixed>>} $message */
    public function post(array $message): void
    {
        $this->call('chat.postMessage', $message + [
            'channel' => $this->channel,
            'unfurl_links' => false,
            'unfurl_media' => false,
        ]);
    }

    /** @return array<int, array<string, mixed>> messages since then, in Slack's order */
    public function historySince(\DateTimeInterface $since): array
    {
        $messages = [];
        $cursor = null;

        for ($page = 0; $page < 5; $page++) {
            $res = $this->call('conversations.history', array_filter([
                'channel' => $this->channel,
                'oldest' => (string) $since->getTimestamp(),
                'limit' => 100,
                'cursor' => $cursor,
            ]), get: true);

            array_push($messages, ...($res->json('messages') ?? []));
            $cursor = $res->json('response_metadata.next_cursor') ?: null;
            if ($cursor === null) {
                break;
            }
        }

        return $messages;
    }

    /** @return array<int, array<string, mixed>> a message and the replies under it */
    public function thread(string $ts): array
    {
        return $this->call('conversations.replies', ['channel' => $this->channel, 'ts' => $ts, 'limit' => 100], get: true)->json('messages') ?? [];
    }

    /** A file somebody put in the channel. Only from Slack itself, and no larger than asked for. */
    public function download(string $url, int $most): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! str_ends_with($host, '.slack.com')) {
            throw new SlackBotException('unexpected_file_url');
        }
        try {
            $res = Http::withToken($this->token)->connectTimeout(10)->timeout(60)->withoutRedirecting()->get($url);
        } catch (ConnectionException) {
            throw new SlackBotException('no_answer');
        }
        // Without the permission Slack sends its sign-in page, or on to it.
        if (! $res->successful() || str_contains(strtolower($res->header('Content-Type')), 'text/html')) {
            throw new SlackBotException('file_not_readable');
        }
        if (strlen($res->body()) > $most) {
            throw new SlackBotException('file_too_large');
        }

        return $res->body();
    }

    /** Slack's three steps: ask where to put it, put it there, share it. */
    public function upload(string $filename, string $contents, string $comment): void
    {
        $slot = $this->call('files.getUploadURLExternal', [
            'filename' => $filename,
            'length' => strlen($contents),
        ], get: true);

        $url = (string) $slot->json('upload_url');
        if (parse_url($url, PHP_URL_SCHEME) !== 'https'
            || ! str_ends_with((string) parse_url($url, PHP_URL_HOST), '.slack.com')) {
            throw new SlackBotException('unexpected_upload_url');
        }

        try {
            $sent = Http::connectTimeout(10)->timeout(60)->withoutRedirecting()
                ->withBody($contents, 'application/octet-stream')->post($url);
        } catch (ConnectionException) {
            throw new SlackBotException('no_answer');
        }
        if (! $sent->successful()) {
            throw new SlackBotException('upload_failed');
        }

        $this->call('files.completeUploadExternal', [
            'files' => [['id' => $slot->json('file_id'), 'title' => $filename]],
            'channel_id' => $this->channel,
            'initial_comment' => $comment,
        ]);
    }

    private function call(string $method, array $params, bool $get = false): Response
    {
        for ($try = 1; ; $try++) {
            try {
                $res = $get
                    ? $this->http()->get(self::API.$method, $params)
                    : $this->http()->asJson()->post(self::API.$method, $params);
            } catch (ConnectionException) {
                throw new SlackBotException('no_answer');
            }

            if ($res->status() === 429 && $try <= 3) {
                Sleep::for(min(60, max(1, (int) $res->header('Retry-After'))))->seconds();

                continue;
            }
            if ($res->json('ok') !== true) {
                throw new SlackBotException((string) ($res->json('error') ?: 'http_'.$res->status()));
            }

            return $res;
        }
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->token)->connectTimeout(10)->timeout(30);
    }
}
