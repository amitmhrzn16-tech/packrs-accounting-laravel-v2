<?php

namespace App\Services\Sso;

use App\Exceptions\SsoException;
use Illuminate\Support\Facades\Http;

/**
 * Talks to DMS POST /api/sso/{client}/validate. Does not decode the JWT locally.
 */
class DmsClient
{
    public function __construct(
        protected DmsUrlResolver $dmsUrlResolver,
    ) {}

    /**
     * @return array{
     *   email: string,
     *   username: string,
     *   full_name: string,
     *   phone: string,
     *   country_code: string,
     *   is_vendor: bool,
     *   vendor: ?array{id: string, name: string, email: string, phone: string, country_code: string, address: string, city: string, postal_code: string}
     * }
     */
    public function validateToken(string $token): array
    {
        $pending = Http::acceptJson()->asJson()->timeout(10);
        if (! app()->environment('production')) {
            $pending = $pending->withoutVerifying();
        }

        try {
            $response = $pending->post($this->dmsUrlResolver->validateUrl(), [
                'token' => $token,
            ]);

            $payload = $response->json();
            if (! is_array($payload) || ($payload['valid'] ?? false) !== true) {
                throw new SsoException('Invalid or expired SSO token.');
            }

            $responseClient = trim((string) ($payload['client'] ?? ''));
            if ($responseClient !== '' && $responseClient !== $this->dmsUrlResolver->clientId()) {
                throw new SsoException('Invalid or expired SSO token.');
            }

            $email = strtolower(trim((string) ($payload['email'] ?? '')));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new SsoException('Invalid or expired SSO token.');
            }

            $isVendor = (bool) ($payload['is_vendor'] ?? false);
            $vendor = null;
            if ($isVendor) {
                $vendor = $this->normalizeVendor($payload['vendor'] ?? null);
                if ($vendor === null) {
                    throw new SsoException('Invalid or expired SSO token.');
                }
            }

            return [
                'email' => $email,
                'username' => trim((string) ($payload['username'] ?? '')),
                'full_name' => trim((string) ($payload['full_name'] ?? '')),
                'phone' => preg_replace('/\s+/', '', trim((string) ($payload['phone'] ?? ''))) ?? '',
                'country_code' => preg_replace('/\s+/', '', trim((string) ($payload['country_code'] ?? ''))) ?? '',
                'is_vendor' => $isVendor,
                'vendor' => $vendor,
            ];
        } catch (SsoException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new SsoException('Invalid or expired SSO token.');
        }
    }

    /**
     * @return ?array{id: string, name: string, email: string, phone: string, country_code: string, address: string, city: string, postal_code: string}
     */
    protected function normalizeVendor(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $name = trim((string) ($raw['name'] ?? ''));
        if ($name === '') {
            return null;
        }

        $id = trim((string) ($raw['id'] ?? ''));

        return [
            'id' => $id,
            'name' => $name,
            'email' => strtolower(trim((string) ($raw['email'] ?? ''))),
            'phone' => preg_replace('/\s+/', '', trim((string) ($raw['phone'] ?? ''))) ?? '',
            'country_code' => preg_replace('/\s+/', '', trim((string) ($raw['country_code'] ?? ''))) ?? '',
            'address' => trim((string) ($raw['address'] ?? '')),
            'city' => trim((string) ($raw['city'] ?? '')),
            'postal_code' => trim((string) ($raw['postal_code'] ?? '')),
        ];
    }
}
