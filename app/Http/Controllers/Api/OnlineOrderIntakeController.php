<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OnlineOrderSetting;
use App\Services\OnlineOrders\OnlineOrderBooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where the script on the shop's Google account hands in what it read.
 *
 * It asks first ({ask: true}) and is told whether to read, and from which day.
 * While the feature is off it is told to stay quiet, and nothing is kept.
 */
class OnlineOrderIntakeController extends Controller
{
    public function __invoke(Request $request, OnlineOrderBooks $books): JsonResponse
    {
        $token = (string) $request->bearerToken();
        $setting = $token === '' ? null : OnlineOrderSetting::where('token_hash', OnlineOrderSetting::hashToken($token))->first();
        if (! $setting) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        if ($setting->mode === 'off' || ! $setting->start_from) {
            return response()->json(['read' => false]);
        }
        $everything = $setting->full_read_at === null;
        if ($request->boolean('ask')) {
            return response()->json([
                'read' => true,
                'everything' => $everything,
                'from' => $everything ? $setting->start_from->toDateString() : now()->subDays(4)->toDateString(),
            ]);
        }

        $data = $request->validate([
            'everything' => ['required', 'boolean'],
            'tabs' => ['present', 'array', 'max:24'],
            'tabs.*.name' => ['required', 'string', 'max:60'],
            'tabs.*.values' => ['required', 'array', 'min:1', 'max:5000'],
            'tabs.*.values.*' => ['array', 'max:30'],
            'mails' => ['present', 'array', 'max:20000'],
            'mails.*.from' => ['required', 'string', 'max:255'],
            'mails.*.sent_at' => ['required', 'date'],
            'mails.*.text' => ['present', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json($books->take($setting, $data['tabs'], $data['mails'], $data['everything']));
    }
}
