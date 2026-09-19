<?php

namespace App\Rules;

use App\Support\OutboundUrl;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A URL this server may be asked to call: `url` plus the checks in
 * App\Support\OutboundUrl, which keep a webhook field from being pointed at the
 * host's own network.
 *
 * Pair it with `url` rather than replacing it — this rule speaks about where
 * the URL leads, not whether it is well-formed.
 */
class CallableUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $reason = OutboundUrl::reasonItIsUnsafe($value);

        if ($reason !== null) {
            $fail($reason);
        }
    }
}
