<?php

namespace App\Services\Hr;

use App\Models\HrOnboardingLink;
use App\Models\StaffForm;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Talks to the onboarding system: makes links, reads where they stand, and
 * tells it what was decided about a form.
 *
 * Every request in either direction is signed with the shared key over the
 * time, method, path and body, so one cannot be changed, sent to another
 * address or used again later.
 */
class OnboardingSystem
{
    public const TIME_HEADER = 'X-Packrs-Time';

    public const SIGNATURE_HEADER = 'X-Packrs-Signature';

    public const WINDOW_SECONDS = 300;

    private const FRESH_MINUTES = 10;

    public function __construct(private readonly OnboardingSetUp $setUp) {}

    public static function signature(string $key, string $time, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', implode("\n", [
            $time, strtoupper($method), trim($path, '/'), hash('sha256', $body),
        ]), $key);
    }

    /**
     * @return array<mixed>
     *
     * @throws HttpException in words for the person who asked
     */
    public function ask(HrOnboardingLink $link, string $method, string $path, array $data = [], int $timeout = 15): array
    {
        // The one beside this app is asked on this server. Out to its pages'
        // host and back in, the live site was refused; the set-up, which goes
        // straight, was not.
        $beside = $this->setUp->beside();
        $here = $beside && in_array(rtrim($link->site_url, '/'), $this->setUp->addresses($beside), true);
        $host = $here ? $beside['server'] : $link->site_url;
        $signed = 'api/hr-link'.$path;
        $url = rtrim($host, '/').'/'.$signed;
        $body = $method === 'GET' ? '' : (string) json_encode($data);
        $time = (string) time();

        try {
            $answer = Http::timeout($timeout)->connectTimeout(5)->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/json',
                    self::TIME_HEADER => $time,
                    self::SIGNATURE_HEADER => self::signature($link->key, $time, $method, $signed, $body),
                ])
                ->when($body !== '', fn ($http) => $http->withBody($body, 'application/json'))
                ->send($method, $url);
        } catch (\Throwable $e) {
            // The class only: a client error can carry the request with it.
            Log::warning('Onboarding system did not answer', ['link' => $link->id, 'error' => $e::class]);
            $this->failed($link, 502, 'The onboarding system did not answer. Try again in a minute.');
        }

        if ($answer->status() === 422) {
            // A question about what was asked, not a fault in the link.
            throw new HttpException(422, mb_substr((string) ($answer->json('message') ?: 'The onboarding system did not accept that.'), 0, 300));
        }
        if (! $answer->successful() || ! is_array($answer->json())) {
            Log::warning('Onboarding system refused', ['link' => $link->id, 'status' => $answer->status(), 'json' => is_array($answer->json())]);
            // Its own no is a 401. Any other refusal came from something in between.
            $this->failed($link, 502, $answer->status() === 401
                ? 'The onboarding system does not know this connection. Connect it again with a new code.'
                : "The onboarding system could not be reached (answer {$answer->status()}). Try again in a minute.");
        }

        $link->forceFill(['last_seen_at' => now(), 'last_error' => null] + ($here ? ['site_url' => $beside['pages']] : []))->save();

        return $answer->json();
    }

    /**
     * Hiring totals, read again when they are over ten minutes old. When the
     * other side is away the last ones stand, with the time they were read.
     */
    public function summary(HrOnboardingLink $link): ?array
    {
        $stale = $link->summary_at === null || $link->summary_at->lt(now()->subMinutes(self::FRESH_MINUTES));

        // Tried once in the window, so a server that is down slows one page and not every one.
        if ($stale && Cache::add(HrOnboardingLink::SUMMARY_TRIED.$link->id, true, now()->addMinutes(2))) {
            try {
                $link->forceFill([
                    'summary' => $this->clean($this->ask($link, 'GET', '/summary', timeout: 6)),
                    'summary_at' => now(),
                ])->save();
                $this->sendDecisions($link);
            } catch (HttpException) {
                // Said on the page, from last_error.
            }
        }

        return $link->summary;
    }

    /** Best effort, and again with the next reading of the totals if it does not get through. */
    public function sendDecisions(HrOnboardingLink $link): void
    {
        $waiting = StaffForm::where('company_id', $link->company_id)
            ->whereIn('status', [StaffForm::APPROVED, StaffForm::REJECTED])
            ->whereNull('decision_sent_at')->oldest('reviewed_at')->limit(10)->get();

        foreach ($waiting as $form) {
            try {
                $this->ask($link, 'POST', "/joining-links/{$form->external_id}/decision", ['decision' => $form->status], 6);
            } catch (HttpException) {
                return;
            }
            $form->forceFill(['decision_sent_at' => now()])->save();
        }
    }

    private function failed(HrOnboardingLink $link, int $status, string $why): never
    {
        $link->forceFill(['last_error' => $why])->save();

        throw new HttpException($status, $why);
    }

    /** Numbers and short names in the shape we know, whatever was sent. */
    private function clean(array $in): array
    {
        $rows = fn (string $list, string $name, array $counts) => collect(is_array($in[$list] ?? null) ? $in[$list] : [])
            ->filter(fn ($r) => is_array($r) && is_string($r[$name] ?? null))->take(24)
            ->map(fn ($r) => [$name => mb_substr($r[$name], 0, 60)]
                + collect($counts)->mapWithKeys(fn ($c) => [$c => max(0, (int) ($r[$c] ?? 0))])->all())
            ->values()->all();
        $days = $in['average_days_to_hire'] ?? null;

        return [
            'months' => $rows('months', 'month', ['applied', 'hired']),
            'stages' => $rows('stages', 'label', ['count']),
            'roles' => $rows('roles', 'name', ['applied', 'hired']),
            'sources' => $rows('sources', 'name', ['applied', 'hired']),
            'average_days_to_hire' => is_numeric($days) ? round((float) $days, 1) : null,
            'joining' => collect(is_array($in['joining'] ?? null) ? $in['joining'] : [])
                ->filter(fn ($n, $state) => is_string($state) && preg_match('/^[a-z]{1,20}$/', $state))
                ->map(fn ($n) => max(0, (int) $n))->all(),
        ];
    }
}
