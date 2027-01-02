<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ParcelTrackingLink;
use App\Models\TrackedParcel;
use App\Services\Dms\Tracking\ParcelStep;
use App\Services\VendorMessages\EveningCount;
use App\Support\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Where one real parcel is, for its own customer, inside the Valley Rush game.
 *
 * A player's browser asks, so nothing here trusts the caller. The proof is the
 * parcel number together with the full mobile number on it. Every other question
 * gets one and the same answer, so the two can't be guessed one at a time.
 *
 * The answer is the step, the DMS's word for it and the dates. Never the shop, a
 * name, an address, a phone or money. It only reads, and the game keeps nothing.
 */
class GameParcelController extends Controller
{
    /** Wrong answers allowed in an hour from one address. */
    private const MISSES = 8;

    /** And for one parcel, from everywhere together: more, so a stranger can't easily lock its customer out. */
    private const PARCEL_MISSES = 25;

    /** A delivered parcel is news for this long, as on the website. */
    private const DELIVERED_DAYS = 14;

    /** Seconds until asking again can bring anything new. */
    private const AGAIN = 45;

    public function find(Request $request, EveningCount $evening): JsonResponse
    {
        $origin = config('game.parcel_origin');
        $link = filled(config('game.parcel_company')) && $origin !== null
            ? ParcelTrackingLink::where('company_id', config('game.parcel_company'))->where('enabled', true)->first()
            : null;
        if (! $link || $request->headers->get('Origin') !== $origin) {
            return $this->answer(['found' => false], 404);
        }

        $number = $this->number($request->input('parcel'));
        $phone = is_scalar($request->input('phone')) ? PhoneNormalizer::canonical((string) $request->input('phone')) : null;
        $keys = [
            'game-parcel:ip:'.$request->ip() => self::MISSES,
            'game-parcel:no:'.hash('sha256', $link->company_id.'|'.$number) => self::PARCEL_MISSES,
        ];
        foreach ($keys as $key => $most) {
            if (RateLimiter::tooManyAttempts($key, $most)) {
                return $this->answer(['found' => false, 'wait' => true], 429);
            }
        }

        $parcel = $number === null || $phone === null ? null
            : TrackedParcel::where('company_id', $link->company_id)
                ->where('package_number', $number)->where('phone', $phone)->first();
        $said = $parcel ? $this->said($parcel, $evening->ncm($link->company_id, [$number])[$number]['status'] ?? null) : null;
        if ($said === null) {
            foreach (array_keys($keys) as $key) {
                RateLimiter::hit($key, 3600);
            }

            return $this->answer(['found' => false], 404);
        }

        return $this->answer(['found' => true] + $said + [
            'read_at' => $link->read_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'again' => self::AGAIN,
        ]);
    }

    /** As printed on the parcel, with or without a # in front. */
    private function number(mixed $typed): ?string
    {
        $number = is_scalar($typed) ? ltrim(trim((string) $typed), '#') : '';

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9\/_-]{1,62}$/', $number) ? $number : null;
    }

    /** Named one by one: nothing added to the table later can end up here by accident. */
    private function said(TrackedParcel $p, ?string $ncm): ?array
    {
        $step = ParcelStep::of($p->status);
        // The DMS often stays at In Transit after a hand-over, while the partner knows more.
        if ($ncm !== null && in_array($step, ['picked_up', 'at_office', 'on_the_way', 'with_us'], true)) {
            $step = ParcelStep::fromNcm($ncm) ?? $step;
        }
        $journey = collect($p->journey ?? [])
            ->map(fn (array $s) => ['step' => (string) ($s['step'] ?? 'with_us'), 'on' => substr((string) ($s['at'] ?? ''), 0, 10) ?: null])
            ->values();
        $done = $journey->firstWhere('step', ParcelStep::DELIVERED)['on'] ?? $p->since?->format('Y-m-d') ?? $p->changed_on?->format('Y-m-d');
        if ($step === ParcelStep::DELIVERED && $done !== null && $done < now()->subDays(self::DELIVERED_DAYS)->format('Y-m-d')) {
            return null;
        }

        return [
            'step' => $step,
            'status' => ParcelStep::words($p->status),
            'since' => $p->since?->format('Y-m-d'),
            'booked_on' => $p->booked_on?->format('Y-m-d'),
            'journey' => $journey->all(),
        ];
    }

    private function answer(array $body, int $status = 200): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow', 'Vary' => 'Origin'];
        if (config('game.parcel_origin')) {
            $headers['Access-Control-Allow-Origin'] = config('game.parcel_origin');
        }

        return response()->json($body, $status, $headers);
    }
}
