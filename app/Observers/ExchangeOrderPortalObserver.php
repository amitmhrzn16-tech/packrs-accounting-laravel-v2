<?php

namespace App\Observers;

use App\Models\ExchangeOrder;
use App\Services\Vendors\ExchangeOrderMirror;

/**
 * Keeps a vendor portal's copy of an exchange order in step with the courier's.
 *
 * Verification is the trigger that matters: an exchange appears on the shop's
 * side when somebody at the courier signs it off, and disappears again if that
 * sign-off is withdrawn.
 */
class ExchangeOrderPortalObserver
{
    public function saved(ExchangeOrder $order): void
    {
        app(ExchangeOrderMirror::class)->reflect($order);
    }

    public function deleted(ExchangeOrder $order): void
    {
        // Cleared by reflecting a row that no longer counts as verified.
        $order->verified_at = null;
        app(ExchangeOrderMirror::class)->reflect($order);
    }
}
