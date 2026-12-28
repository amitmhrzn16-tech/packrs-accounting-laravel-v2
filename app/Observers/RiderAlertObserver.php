<?php

namespace App\Observers;

use App\Models\DailyCollection;
use App\Models\Pickup;
use App\Services\Riders\RiderAlerts;

/** Tells riders about their pickups and reviews. A failed alert never stops the save it is about. */
class RiderAlertObserver
{
    public function __construct(private readonly RiderAlerts $alerts) {}

    public function saved(Pickup|DailyCollection $model): void
    {
        rescue(fn () => $model instanceof Pickup ? $this->alerts->pickup($model) : $this->alerts->reviewed($model));
    }
}
