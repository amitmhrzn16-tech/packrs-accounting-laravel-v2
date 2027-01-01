<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\VendorMessages\FollowUps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Follow-ups the marketing site asks for, behind MarketingSiteMiddleware. It names a
 * vendor, never a number, and one of our own texts, never words of its own.
 */
class MarketingFollowUpController extends Controller
{
    public function __construct(private readonly FollowUps $followUps) {}

    /** GET /api/marketing/follow-ups */
    public function setup(): JsonResponse
    {
        return response()->json($this->followUps->setup(app('currentCompany')));
    }

    /** POST /api/marketing/follow-ups */
    public function send(Request $request): JsonResponse
    {
        $ask = $request->validate([
            'ref' => ['required', 'uuid'],
            'vendor' => ['required', 'string', 'max:255'],
            'template' => ['required', Rule::in(array_keys(FollowUps::WORDS))],
            'agreed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:tomorrow'],
            'agreed_how' => ['required', Rule::in(FollowUps::AGREED)],
        ]);

        return response()->json($this->followUps->send(app('currentCompany'), $ask));
    }

    /** POST /api/marketing/follow-ups/results */
    public function results(Request $request): JsonResponse
    {
        $refs = $request->validate(['refs' => ['required', 'array', 'max:200'], 'refs.*' => ['uuid']])['refs'];

        return response()->json(['results' => (object) $this->followUps->results(app('currentCompany'), $refs)]);
    }
}
