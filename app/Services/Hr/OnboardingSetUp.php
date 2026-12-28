<?php

namespace App\Services\Hr;

use App\Models\HrOnboardingLink;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Sets up the onboarding system that runs beside this app: its admin's sign-in
 * and the connection, without anybody carrying a code across.
 *
 * What makes that safe is a key both apps read from the server's own disk. It
 * is made there (deploy-onboarding.sh) and is in neither repo.
 */
class OnboardingSetUp
{
    /** @return array{server: string, pages: string, was?: list<string>, key: string}|null null where no onboarding system runs beside this app */
    public function beside(): ?array
    {
        $file = (string) config('services.onboarding.set_up_file');
        $found = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($found) && isset($found['server'], $found['pages'], $found['key']) && strlen((string) $found['key']) >= 32 ? $found : null;
    }

    /** Every address its pages have had. A connection made under an old one is still to the same system. */
    public function addresses(array $beside): array
    {
        return array_values(array_unique([$beside['pages'], ...array_filter((array) ($beside['was'] ?? []), 'is_string')]));
    }

    /**
     * @return array{sign_in: string, email: string}
     *
     * @throws HttpException in words for the person who asked
     */
    public function run(array $beside, HrOnboardingLink $link, string $email, string $password): array
    {
        $body = (string) json_encode([
            'code' => $link->issue(),
            'public_url' => $beside['pages'],
            'email' => $email,
            'password' => $password,
        ]);
        $time = (string) time();

        try {
            // Straight to the server, so the password passes nobody else's.
            $answer = Http::timeout(15)->connectTimeout(5)->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/json',
                    OnboardingSystem::TIME_HEADER => $time,
                    OnboardingSystem::SIGNATURE_HEADER => OnboardingSystem::signature($beside['key'], $time, 'POST', 'api/set-up', $body),
                ])
                ->withBody($body, 'application/json')->send('POST', rtrim($beside['server'], '/').'/api/set-up');
        } catch (\Throwable $e) {
            // The class only: a client error can carry the request, and the password, with it.
            Log::warning('Onboarding could not be set up', ['error' => $e::class]);
            throw new HttpException(502, 'The onboarding system did not answer. Try again in a minute.');
        }

        if ($answer->status() === 422) {
            throw new HttpException(422, mb_substr((string) ($answer->json('message') ?: 'The onboarding system did not accept that.'), 0, 300));
        }
        if (! $answer->successful() || ! is_string($answer->json('sign_in'))) {
            Log::warning('Onboarding could not be set up', ['status' => $answer->status()]);
            throw new HttpException(502, 'The onboarding system did not accept this. It may still be updating: try again in ten minutes.');
        }

        return ['sign_in' => $answer->json('sign_in'), 'email' => $email];
    }
}
