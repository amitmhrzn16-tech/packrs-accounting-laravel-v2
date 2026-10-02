<?php

namespace App\Services\Sso;

use App\Exceptions\SsoException;

/**
 * Resolves DMS origin URLs for SSO (per-client validate / login-intent).
 */
class DmsUrlResolver
{
    public function validateUrl(): string
    {
        return $this->baseUrl().'/api/sso/'.rawurlencode($this->clientId()).'/validate';
    }

    public function loginIntentUrl(): string
    {
        return $this->baseUrl().'/api/sso/'.rawurlencode($this->clientId()).'/login-intent';
    }

    /**
     * DMS guest login path for this client (/sso/{client}/login).
     */
    public function guestLoginPath(): string
    {
        return '/sso/'.$this->clientId().'/login';
    }

    /**
     * Client id registered on DMS (also the user JWT audience).
     */
    public function clientId(): string
    {
        $clientId = trim((string) config('sso.client_id', 'packrs-accounting'));
        if ($clientId === '') {
            throw new SsoException('SSO client id is not configured.', 503);
        }

        return $clientId;
    }

    /**
     * Whether SSO_DMS_BASE_URL and SSO_CLIENT_ID are set.
     */
    public function isConfigured(): bool
    {
        if ($this->resolveConfiguredBaseUrl() === null) {
            return false;
        }

        return trim((string) config('sso.client_id', 'packrs-accounting')) !== '';
    }

    /**
     * DMS origin from SSO_DMS_BASE_URL.
     *
     * @throws SsoException when not configured
     */
    public function baseUrl(): string
    {
        $base = $this->resolveConfiguredBaseUrl();
        if ($base === null) {
            throw new SsoException('SSO is not configured.', 503);
        }

        return $base;
    }

    /**
     * Trimmed SSO_DMS_BASE_URL without trailing slash, or null when unset.
     */
    protected function resolveConfiguredBaseUrl(): ?string
    {
        $base = trim((string) config('sso.dms_base_url'));

        return $base !== '' ? rtrim($base, '/') : null;
    }
}
