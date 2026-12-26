<?php

namespace App\Services\Vendors\NewVendor;

use App\Models\Company;
use App\Models\Vendor;
use App\Services\Dms\VendorName;

/** Accounting's own vendors, of one company. */
final class BooksVendors implements Place
{
    public function __construct(private readonly Company $company) {}

    public function withPhone(string $key): array
    {
        return Vendor::where('company_id', $this->company->id)->where('phone_normalized', $key)
            ->get()->map($this->row(...))->all();
    }

    public function like(NewVendor $v): array
    {
        return Vendor::where('company_id', $this->company->id)->get(['id', 'name', 'phone_normalized', 'email'])
            ->filter(fn (Vendor $x) => VendorName::distance($x->name, $v->shop) <= self::slips($v->shop)
                || ($x->email && mb_strtolower($x->email) === $v->email))
            ->map($this->row(...))->values()->all();
    }

    public function add(NewVendor $v): void
    {
        // Without events: the vendor came from marketing, so it is not sent back there.
        Vendor::withoutEvents(fn () => Vendor::create([
            'company_id' => $this->company->id, 'name' => $v->shop, 'contact_person' => "{$v->firstName} {$v->lastName}",
            'phone' => $v->key(), 'phone_normalized' => $v->key(), 'email' => $v->email, 'address' => $v->address ?: null,
            'business_type' => $v->kind ?: null, 'vendor_type' => 'client', 'is_active' => true,
            // Nobody is signed in here; created_by can't be empty.
            'created_by' => $this->company->created_by_id,
        ]));
    }

    /** How many slips of the finger two names may be apart. A short name has room for one. */
    public static function slips(string $name): int
    {
        return mb_strlen(VendorName::looseKey($name)) > 7 ? 2 : 1;
    }

    private function row(Vendor $x): array
    {
        return ['ref' => (string) $x->id, 'name' => $x->name, 'phone' => (string) $x->phone_normalized, 'email' => (string) $x->email];
    }
}
