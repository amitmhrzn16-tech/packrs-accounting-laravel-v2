<?php

namespace App\Services\Vendors\Keys;

use App\Models\CodCashout;
use App\Models\DmsPackage;
use App\Models\DmsVendorAccount;
use App\Models\ExchangeOrder;
use App\Models\Vendor;
use App\Models\VendorBill;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * What belongs to one vendor, and nothing that might be another's.
 *
 * A parcel is matched by the vendor's own DMS account. Cashouts and bills only
 * ever carried a name, so for those the name has to be this vendor's alone:
 * when two vendors go by it, money is refused and not guessed at.
 */
final class VendorScope
{
    /** @var list<string>|null */
    private ?array $names = null;

    private ?bool $shared = null;

    public function __construct(public readonly Vendor $vendor) {}

    public function parcels(): Builder
    {
        return DmsPackage::query()->where('company_id', $this->vendor->company_id)->where(fn (Builder $q) => $q
            ->whereIn('dms_vendor_account_id', $this->accounts()->select('id'))
            ->when(! $this->nameIsShared(), fn (Builder $w) => $w->orWhere(fn (Builder $n) => $this->named($n->whereNull('dms_vendor_account_id')))));
    }

    public function cashouts(): Builder
    {
        return $this->named($this->onlyMine(CodCashout::query())->where('company_id', $this->vendor->company_id));
    }

    public function bills(): Builder
    {
        return $this->named($this->onlyMine(VendorBill::query())->where('company_id', $this->vendor->company_id));
    }

    public function exchanges(): Builder
    {
        return ExchangeOrder::query()->where('company_id', $this->vendor->company_id)->where(fn (Builder $q) => $q
            ->where('vendor_id', $this->vendor->id)
            ->when(! $this->nameIsShared(), fn (Builder $w) => $w->orWhere(fn (Builder $n) => $this->named($n->whereNull('vendor_id')))));
    }

    /** Whether another vendor of this company goes by one of this vendor's names. */
    public function nameIsShared(): bool
    {
        return $this->shared ??= Vendor::where('company_id', $this->vendor->company_id)->whereKeyNot($this->vendor->id)
            ->whereIn(DB::raw('LOWER(TRIM(name))'), $this->names())->exists()
            || DmsVendorAccount::where('company_id', $this->vendor->company_id)
                ->whereNotNull('vendor_id')->where('vendor_id', '<>', $this->vendor->id)
                ->where(fn ($q) => $q->whereIn(DB::raw('LOWER(TRIM(vendor_name))'), $this->names())
                    ->orWhereIn(DB::raw('LOWER(TRIM(cashout_vendor_name))'), $this->names()))->exists();
    }

    private function onlyMine(Builder $query): Builder
    {
        if ($this->nameIsShared()) {
            throw new ConflictHttpException('Another vendor goes by the same name, so payments can\'t be told apart. Please ask Packrs to sort this out.');
        }

        return $query;
    }

    private function named(Builder $query): Builder
    {
        return $query->whereIn(DB::raw('LOWER(TRIM(vendor_name))'), $this->names());
    }

    private function accounts(): Builder
    {
        return DmsVendorAccount::query()->where('company_id', $this->vendor->company_id)->where('vendor_id', $this->vendor->id);
    }

    /** @return list<string> the vendor's name here, and what its own DMS account and its cashouts call it */
    private function names(): array
    {
        return $this->names ??= $this->accounts()->get(['vendor_name', 'cashout_vendor_name'])
            ->flatMap(fn (DmsVendorAccount $a) => [$a->vendor_name, $a->cashout_vendor_name])->push($this->vendor->name)
            ->map(fn ($name) => mb_strtolower(trim((string) $name)))->filter()->unique()->values()->all();
    }
}
