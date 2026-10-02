<?php

namespace App\Services\Sso;

use App\Exceptions\SsoException;
use Illuminate\Support\Facades\Http;

/**
 * Asks DMS to mint a short-lived login-redirect URL (Bearer: shared redirect token).
 */
class LoginIntentClient
{
    public function __construct(
        protected DmsUrlResolver $dmsUrlResolver,
    ) {}

    /**
     * @return array{intent: string, login_url: string, expires_at: int|null}
     */
    public function mint(): array
    {
        if (! $this->dmsUrlResolver->isConfigured()) {
            throw new SsoException('SSO DMS base URL is not configured.', 503);
        }

        $sharedToken = trim((string) config('sso.shared_redirect_token'));
        if ($sharedToken === '') {
            throw new SsoException('SSO shared redirect token is not configured.', 503);
        }

        $pending = Http::acceptJson()
            ->asJson()
            ->timeout(10)
            ->withToken($sharedToken);

        if (! app()->environment('production')) {
            $pending = $pending->withoutVerifying();
        }

        try {
            $response = $pending->post($this->dmsUrlResolver->loginIntentUrl());
        } catch (\Throwable) {
            throw new SsoException('Unable to start DMS login.', 502);
        }

        if (! $response->successful()) {
            throw new SsoException('Unable to start DMS login.', $response->status() >= 400 ? $response->status() : 502);
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new SsoException('Unable to start DMS login.', 502);
        }

        $loginUrl = trim((string) ($payload['login_url'] ?? ''));
        $intent = trim((string) ($payload['intent'] ?? ''));

        if ($loginUrl === '' && $intent !== '') {
            $loginUrl = $this->dmsUrlResolver->baseUrl()
                .$this->dmsUrlResolver->guestLoginPath()
                .'?'.http_build_query(['intent' => $intent]);
        }

        if ($loginUrl === '' || filter_var($loginUrl, FILTER_VALIDATE_URL) === false) {
            throw new SsoException('Unable to start DMS login.', 502);
        }

        $parts = parse_url($loginUrl);
        $dmsHost = parse_url($this->dmsUrlResolver->baseUrl(), PHP_URL_HOST);
        if (! is_array($parts) || ($parts['host'] ?? null) !== $dmsHost) {
            throw new SsoException('Unable to start DMS login.', 502);
        }

        return [
            'intent' => $intent,
            'login_url' => $loginUrl,
            'expires_at' => isset($payload['expires_at']) ? (int) $payload['expires_at'] : null,
        ];
    }
}
