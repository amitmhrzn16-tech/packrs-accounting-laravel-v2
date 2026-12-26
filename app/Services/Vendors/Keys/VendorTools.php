<?php

namespace App\Services\Vendors\Keys;

use App\Models\CodCashout;
use App\Models\DmsPackage;
use App\Models\ExchangeOrder;
use App\Models\VendorBill;
use App\Models\VendorShopOrder;
use App\Services\Vendors\VendorShopStatement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Everything a vendor can ever reach here. What isn't in this list doesn't
 * exist for a vendor's key, whatever it asks for.
 *
 * No tool shows Packrs' income, expenses, bank, staff, riders or another
 * vendor, and none of them posts anything to the books.
 */
final class VendorTools
{
    private const TZ = 'Asia/Kathmandu';

    private const PAGE = 100;

    private const LONGEST_DAYS = 93;

    public function __construct(private VendorShopStatement $statements) {}

    /** @return array<string, array{title: string, about: string, writes: bool, input: array<string, array{type: string, about: string, required?: bool}>}> */
    public static function all(): array
    {
        $days = [
            'from' => ['type' => 'string', 'about' => 'First day, as YYYY-MM-DD. A month back when left out.'],
            'to' => ['type' => 'string', 'about' => 'Last day, as YYYY-MM-DD. Today when left out.'],
            'page' => ['type' => 'integer', 'about' => 'From 1. Each page holds '.self::PAGE.'.'],
        ];

        return [
            'my_parcels' => ['title' => 'My parcels', 'about' => 'The vendor\'s parcels booked in a period, with status, COD and delivery charge.', 'writes' => false,
                'input' => $days + ['status' => ['type' => 'string', 'about' => 'Only parcels whose status begins with these words.']]],
            'find_parcel' => ['title' => 'Find a parcel', 'about' => 'One of the vendor\'s own parcels, by parcel number or by its own order number.', 'writes' => false,
                'input' => ['number' => ['type' => 'string', 'about' => 'The parcel number or the order number.', 'required' => true]]],
            'my_cod' => ['title' => 'My COD', 'about' => 'COD collected on delivered parcels in a period, and what Packrs has paid or still has to pay.', 'writes' => false,
                'input' => ['from' => $days['from'], 'to' => $days['to']]],
            'my_payments' => ['title' => 'My payments', 'about' => 'Payments already made to the vendor. With a reference, one payment and the parcels in it.', 'writes' => false,
                'input' => $days + ['reference' => ['type' => 'string', 'about' => 'One payment, by its reference or invoice number.']]],
            'my_charges' => ['title' => 'My charges', 'about' => 'Delivery bills the vendor owes because its COD did not cover them.', 'writes' => false, 'input' => []],
            'my_exchanges' => ['title' => 'My exchanges', 'about' => 'Exchanges a rider collected for the vendor and the office checked.', 'writes' => false, 'input' => $days],
            'send_orders' => ['title' => 'Send my orders', 'about' => 'The vendor\'s own order list, so a payment can name the order. It books nothing and posts nothing.', 'writes' => true,
                'input' => ['orders' => ['type' => 'array', 'about' => 'Up to 500 rows with order_serial_no, and package_number, total, cod_amount, order_date, status where known.', 'required' => true]]],
        ];
    }

    /** @return array<string, mixed> */
    public function run(string $tool, VendorScope $scope, array $input): array
    {
        return match ($tool) {
            'my_parcels' => $this->parcels($scope, $input),
            'find_parcel' => $this->parcel($scope, $input),
            'my_cod' => $this->cod($scope, $input),
            'my_payments' => $this->payments($scope, $input),
            'my_charges' => $this->charges($scope),
            'my_exchanges' => $this->exchanges($scope, $input),
            'send_orders' => $this->orders($scope, $input),
        };
    }

    private function parcels(VendorScope $scope, array $input): array
    {
        [$from, $to, $page] = $this->period($input);
        $status = $this->text($input, 'status', 60);

        return $this->pages($scope->parcels()->whereDateFrom('created_date', $from)->whereDateUpTo('created_date', $to)
            ->when($status, fn ($q) => $q->where('status', 'like', addcslashes($status, '%_\\').'%'))
            ->orderByDesc('created_date')->orderBy('package_number'), $page, fn (DmsPackage $p) => $this->oneParcel($p), $from, $to);
    }

    private function parcel(VendorScope $scope, array $input): array
    {
        $number = $this->text($input, 'number', 191, true);
        $found = $scope->parcels()->where(fn ($q) => $q->where('package_number', $number)->orWhere('order_ref', $number))->limit(5)->get();
        // The same answer for one that doesn't exist and one that is another vendor's.
        if ($found->isEmpty()) {
            throw new NotFoundHttpException('No parcel of yours has that number.');
        }

        return ['parcels' => $found->map(fn (DmsPackage $p) => $this->oneParcel($p))->all()];
    }

    private function cod(VendorScope $scope, array $input): array
    {
        [$from, $to] = $this->period($input);
        $delivered = $scope->parcels()->delivered()->whereDateFrom('delivery_date', $from)->whereDateUpTo('delivery_date', $to);
        $cashouts = $scope->cashouts()->whereDateFrom('date', $from)->whereDateUpTo('date', $to)->whereIn('status', ['pending', 'completed'])->get();
        $sum = fn (string $status) => round((float) $cashouts->where('status', $status)->sum(fn (CodCashout $c) => $c->net_payable), 2);

        return [
            'from' => $from, 'to' => $to,
            'delivered_parcels' => (clone $delivered)->count(),
            'cod_collected' => round((float) (clone $delivered)->sum('cod_amount'), 2),
            'delivery_charges' => round((float) (clone $delivered)->sum('delivery_charge'), 2),
            'paid_to_you' => $sum('completed'),
            'being_prepared' => $sum('pending'),
            'note' => 'Payments are made some days after delivery, so these don\'t add up to the same period.',
        ];
    }

    private function payments(VendorScope $scope, array $input): array
    {
        $paid = $scope->cashouts()->where('status', 'completed');
        if ($reference = $this->text($input, 'reference', 191)) {
            $one = $paid->where(fn ($q) => $q->where('reference_no', $reference)->orWhere('invoice_no', $reference))->first();
            if (! $one) {
                throw new NotFoundHttpException('No payment of yours has that reference.');
            }

            return ['payment' => $this->statements->for($one, $scope->vendor->company_id)];
        }

        [$from, $to, $page] = $this->period($input);

        return $this->pages($paid->whereDateFrom('date', $from)->whereDateUpTo('date', $to)->orderByDesc('date')->orderBy('id'), $page, fn (CodCashout $c) => [
            'reference' => $c->reference_no ?: $c->id,
            'invoice_no' => $c->invoice_no,
            'date' => $c->date?->toDateString(),
            'cod' => round((float) $c->collection_amount, 2),
            'paid' => $c->net_payable,
            'method' => $c->payment_method,
        ], $from, $to);
    }

    private function charges(VendorScope $scope): array
    {
        $open = $scope->bills()->with(['payment', 'cashout'])->whereNull('cancelled_at')->orderBy('billed_on')->get()
            ->filter(fn (VendorBill $b) => $b->state() === 'open');

        return [
            'owed' => round((float) $open->sum('amount'), 2),
            'bills' => $open->map(fn (VendorBill $b) => ['bill_no' => $b->bill_no, 'date' => $b->billed_on?->toDateString(), 'amount' => round($b->amount, 2)])->values()->all(),
        ];
    }

    private function exchanges(VendorScope $scope, array $input): array
    {
        [$from, $to, $page] = $this->period($input);

        return $this->pages($scope->exchanges()->where('status', ExchangeOrder::STATUS_VERIFIED)
            ->whereDateFrom('created_at', $from)->whereDateUpTo('created_at', $to)->orderByDesc('created_at'), $page, fn (ExchangeOrder $e) => [
                'code' => $e->code,
                'date' => $e->created_at?->timezone(self::TZ)->toDateString(),
                'customer' => $e->customer_name,
                'phone' => $e->customer_phone,
                'reason' => $e->notes,
            ], $from, $to);
    }

    private function orders(VendorScope $scope, array $input): array
    {
        $rows = Validator::make($input, [
            'orders' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'orders.*.order_serial_no' => ['required', 'string', 'max:191'],
            'orders.*.package_number' => ['nullable', 'string', 'max:191'],
            'orders.*.order_type' => ['nullable', 'string', 'max:50'],
            'orders.*.status' => ['nullable', 'string', 'max:50'],
            'orders.*.payment_method' => ['nullable', 'string', 'max:50'],
            'orders.*.payment_status' => ['nullable', 'string', 'max:50'],
            'orders.*.order_date' => ['nullable', 'date'],
            'orders.*.subtotal' => ['nullable', 'numeric'],
            'orders.*.discount' => ['nullable', 'numeric'],
            'orders.*.tax' => ['nullable', 'numeric'],
            'orders.*.shipping_charge' => ['nullable', 'numeric'],
            'orders.*.total' => ['nullable', 'numeric'],
            'orders.*.cod_amount' => ['nullable', 'numeric'],
            'orders.*.customer_name' => ['nullable', 'string', 'max:255'],
            'orders.*.customer_phone' => ['nullable', 'string', 'max:40'],
        ])->validate()['orders'];

        // A number that is not this vendor's own parcel is kept on its order, but never written on that parcel.
        $mine = $scope->parcels()->whereIn('package_number', array_values(array_filter(array_column($rows, 'package_number'))))
            ->pluck('package_number')->all();

        $linked = 0;
        foreach ($rows as $row) {
            $order = VendorShopOrder::updateOrCreate(
                ['company_id' => $scope->vendor->company_id, 'vendor_id' => $scope->vendor->id, 'order_serial_no' => $row['order_serial_no']],
                // Only what was sent, so a short row doesn't empty what an earlier one said.
                ['raw' => $row, 'source' => 'vendor_key']
                    + (isset($row['order_date']) ? ['order_date' => CarbonImmutable::parse($row['order_date'])->toDateString()] : [])
                    + array_filter($row, fn ($value) => $value !== null),
            );
            $linked += in_array($order->package_number, $mine, true) ? $order->linkPackage() : 0;
        }

        return ['received' => count($rows), 'parcels_linked' => $linked];
    }

    private function oneParcel(DmsPackage $p): array
    {
        return [
            'number' => $p->package_number,
            'order' => $p->order_ref,
            'status' => $p->status,
            'booked_on' => $p->created_date?->toDateString(),
            'delivered_on' => $p->delivery_date?->toDateString(),
            'customer' => $p->customer_name,
            'phone' => $p->customer_phone,
            'address' => $p->customer_address,
            'cod' => round((float) $p->cod_amount, 2),
            'delivery_charge' => round((float) $p->delivery_charge, 2),
        ];
    }

    private function pages($query, int $page, callable $shape, string $from, string $to): array
    {
        $rows = $query->paginate(self::PAGE, ['*'], 'page', $page);

        return ['from' => $from, 'to' => $to, 'total' => $rows->total(), 'page' => $rows->currentPage(), 'pages' => $rows->lastPage(),
            'rows' => array_map($shape, $rows->items())];
    }

    /** @return array{0: string, 1: string, 2: int} */
    private function period(array $input): array
    {
        $ok = Validator::make($input, [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ])->validate();
        $to = CarbonImmutable::parse($ok['to'] ?? CarbonImmutable::now(self::TZ)->toDateString());
        $from = isset($ok['from']) ? CarbonImmutable::parse($ok['from']) : $to->subDays(31);
        if ($from->diffInDays($to) > self::LONGEST_DAYS) {
            throw new \InvalidArgumentException('Please ask for three months or less at a time.');
        }

        return [$from->toDateString(), $to->toDateString(), (int) ($ok['page'] ?? 1)];
    }

    private function text(array $input, string $field, int $longest, bool $required = false): ?string
    {
        $value = Validator::make($input, [$field => [$required ? 'required' : 'nullable', 'string', "max:{$longest}"]])->validate()[$field] ?? null;

        return $value === null || trim($value) === '' ? null : trim($value);
    }
}
