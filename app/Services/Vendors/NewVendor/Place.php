<?php

namespace App\Services\Vendors\NewVendor;

/** One of the two places a vendor is made in. */
interface Place
{
    /** @return list<array{ref: string, name: string, phone: string, email: string}> vendors with this number */
    public function withPhone(string $key): array;

    /** @return list<array{ref: string, name: string, phone: string, email: string}> vendors whose name or mail is close */
    public function like(NewVendor $v): array;

    public function add(NewVendor $v): void;
}
