<?php

namespace App\Observers;

use App\Services\Integrations\IntegrationSync;
use Illuminate\Database\Eloquent\Model;

/**
 * Pushes a syncable record out whenever it changes.
 *
 * Registered against every model in IntegrationModules rather than written per
 * model, so a new module is an entry in that table and nothing else.
 *
 * The push runs after the write has committed from this code's point of view —
 * a partner refusing the record is logged on the connection, never raised at
 * the person who pressed Save. Their job was to record a supplier, not to care
 * whether someone else's server is up.
 */
class IntegrationObserver
{
    public function __construct(private readonly IntegrationSync $sync)
    {
    }

    public function created(Model $model): void
    {
        $this->sync->push($model, 'created');
    }

    public function updated(Model $model): void
    {
        $this->sync->push($model, 'updated');
    }

    public function deleted(Model $model): void
    {
        $this->sync->push($model, 'deleted');
    }
}
