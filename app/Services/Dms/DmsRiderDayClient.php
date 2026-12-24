<?php

namespace App\Services\Dms;

use App\Models\DmsSyncConfig;

/**
 * A client that can read some riders' day instead of everybody's, and the
 * parcels they carry that were paid for in advance.
 */
interface DmsRiderDayClient
{
    /**
     * @param  callable(string): bool  $wanted  given a rider's DMS name
     * @return array{cod: DmsPackageRecord[], prepaid: DmsPackageRecord[]}
     */
    public function fetchRiderDay(DmsSyncConfig $config, string $date, callable $wanted): array;

    /**
     * @param  callable(string): bool  $wanted
     * @return DmsPackageRecord[]
     */
    public function fetchRiderPrepaid(DmsSyncConfig $config, string $date, callable $wanted): array;
}
