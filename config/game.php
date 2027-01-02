<?php

return [

    /*
     * Real parcel status inside the Valley Rush game. Off until both are set.
     *
     * company: whose parcels may be looked up. Its tracking link under DMS Sync
     * has to be on as well, because that is what keeps the parcels read.
     * origin: the one web address the game runs at, such as https://play.example.com.
     */
    'parcel_company' => env('GAME_PARCEL_COMPANY_ID'),
    'parcel_origin' => rtrim((string) env('GAME_PARCEL_ORIGIN', ''), '/') ?: null,
];
