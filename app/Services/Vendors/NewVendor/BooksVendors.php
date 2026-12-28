<?php

namespace App\Services\Vendors\NewVendor;

use App\Models\Company;
use App\Models\Vendor;
use App\Services\Dms\VendorName;

/** Accounting's own vendors, of one company. */
final class BooksVendors implements Place
{
    /** @param array{pan?: ?string, cod_days?: list<string>, bank?: array<string, ?string>} $details */
    public function __construct(private readonly Company $company, private readonly array $details = []) {}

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
        ] + $this->columns()));
    }

    /**
     * What marketing knows and the vendor here doesn't have yet. Nothing that is
     * filled in changes, a bank account least of all.
     *
     * @return bool whether something of marketing's was left out for that reason
     */
    public function fillBlanks(string $id, array $more = []): bool
    {
        $vendor = Vendor::where('company_id', $this->company->id)->findOrFail($id);
        $new = array_filter($more + $this->columns(), 'filled');
        $bank = array_filter($new, fn ($k) => str_starts_with($k, 'bank_'), ARRAY_FILTER_USE_KEY);
        // A bank account is one thing: never half of one and half of another.
        if ($bank !== [] && array_filter($vendor->only(['bank_name', 'bank_account_name', 'bank_account_number', 'bank_branch']), 'filled') !== []) {
            $new = array_diff_key($new, $bank);
        } else {
            $bank = [];
        }
        $blank = array_filter($new, fn ($k) => blank($vendor->getRawOriginal($k)), ARRAY_FILTER_USE_KEY);
        if ($blank !== []) {
            Vendor::withoutEvents(fn () => $vendor->update($blank));
        }

        return array_filter($new + $bank, fn ($value, $k) => ! array_key_exists($k, $blank) && (string) $vendor->getRawOriginal($k) !== (string) $value, ARRAY_FILTER_USE_BOTH) !== [];
    }

    /** COD days in the order and form that COD Cashout reads them: "Sunday,Wednesday". */
    private function columns(): array
    {
        $bank = $this->details['bank'] ?? [];
        $days = array_intersect(['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'], $this->details['cod_days'] ?? []);

        return ['pan_vat' => $this->details['pan'] ?? null, 'payment_days' => $days === [] ? null : implode(',', $days),
            'bank_name' => $bank['name'] ?? null, 'bank_branch' => $bank['branch'] ?? null,
            'bank_account_name' => $bank['holder'] ?? null, 'bank_account_number' => $bank['number'] ?? null];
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
