<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\EntryLog;
use App\Models\ExpenseVoucher;
use App\Models\Staff;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Dms\RiderDay;
use App\Services\PaymentBalanceService;
use App\Services\RiderClaimDeliveries;
use App\Services\RiderUsualExpense;
use App\Services\SlackNotifier;
use App\Support\ExpenseVoucherNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Expense vouchers: a rider asks for money, an admin approves it, and the
 * approval posts the expense.
 *
 * The two halves of this controller answer to different guards. The rider*
 * methods run on the staff guard and are scoped to the caller's own rows —
 * a rider sees their own vouchers and nobody else's. Everything else is the
 * admin side, behind the usual company access and `feature:expense_vouchers`
 * middleware.
 */
class ExpenseVoucherController extends Controller
{
    private const RELATIONS = [
        'staff:id,name,phone',
        'category:id,name',
        'creator:id,name,email',
        'approver:id,name,email',
        'verifier:id,name,email',
        'rejecter:id,name,email',
        'transaction:id,amount,date,payment_method',
    ];

    /** The most vouchers one bulk approval takes. The page has the same limit. */
    private const BATCH_LIMIT = 200;

    // ===================== Rider (staff guard) =====================

    /** Rider — the particulars their company hands out, for the request form. */
    public function riderPresets(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $company = Company::find($staff->company_id);

        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? $company->now()->toDateString();
        $presets = self::presetsOf($company);
        // Counted only when a preset is paid by the parcel.
        $parcels = collect($presets)->contains(fn ($p) => $p['per_parcel'] !== null)
            ? (new RiderDay($staff, $date))->deliveredCount() : null;

        return response()->json([
            'date' => $date,
            'parcels' => $parcels,
            'data' => array_map(fn ($p) => $p['per_parcel'] === null ? $p : ['amount' => round($p['per_parcel'] * $parcels, 2)] + $p, $presets),
        ]);
    }

    /** Rider — list own vouchers, newest first. */
    public function riderIndex(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rows = ExpenseVoucher::where('company_id', $staff->company_id)
            ->where('staff_id', $staff->id)
            ->with(self::RELATIONS)
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->paginate((int) $request->query('per_page', 20));
        self::withUsual((string) $staff->company_id, $rows->getCollection());

        return response()->json($rows);
    }

    /** Rider — request money. Always lands as pending; it moves nothing yet. */
    public function riderStore(Request $request): JsonResponse
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'above_usual_reason' => ['nullable', 'string', 'max:500'],
            ...self::particularsRules(),
        ]);

        $company = Company::find($staff->company_id);
        $particulars = self::cleanParticulars($data['particulars']);
        if (empty($particulars)) {
            return response()->json(['message' => 'A voucher needs at least one particular with an amount.'], 422);
        }

        // The app already on riders' phones has no box for a reason, so there
        // the note is the reason.
        $reason = trim((string) ($data['above_usual_reason'] ?? ($request->has('above_usual_reason') ? '' : $data['notes'] ?? '')));
        $over = self::overTheLimit($staff, $company, $data['date'], $particulars);
        if ($over !== null && $reason === '') {
            return response()->json([
                'message' => "This is more than you can claim for the day: {$over}. Lower it, or write the reason and send it for an admin to approve.",
                'needs_reason' => true,
            ], 422);
        }

        $voucher = ExpenseVoucher::create([
            'company_id' => $staff->company_id,
            'staff_id' => $staff->id,
            'requested_by_staff_id' => $staff->id,
            'date' => $data['date'],
            'particulars' => $particulars,
            'amount' => ExpenseVoucher::totalOf($particulars),
            // Carried from the preset the rider picked, so the admin has a
            // category to confirm rather than one to guess. They can change it
            // at approval, and only they choose which drawer pays.
            'category_id' => self::categoryFromPresets($company, $particulars),
            'status' => 'pending',
            'notes' => $data['notes'] ?? null,
            'above_usual_reason' => $over !== null ? mb_substr($reason, 0, 500) : null,
        ]);

        ExpenseVoucherNumber::assign($voucher);
        $voucher->refresh()->load(self::RELATIONS);
        $voucher->writeEntryLog('submitted', [], 'Requested from the rider portal.');
        self::withUsual((string) $staff->company_id, [$voucher]);
        $aboveUsual = RiderUsualExpense::describe($voucher->usual_check);

        app(SlackNotifier::class)->notifyForCompanyId(
            $staff->company_id,
            SlackNotifier::MODULE_TRANSACTIONS,
            $aboveUsual
                ? 'Expense voucher above the rider\'s usual — an admin has to approve it'
                : 'Expense voucher requested — awaiting approval',
            [
                'Voucher' => $voucher->voucher_no,
                'Rider' => $staff->name,
                'Amount' => number_format((float) $voucher->amount, 2),
                'Date' => $voucher->date?->toDateString(),
                'Particulars' => $voucher->particularsLine(),
                ...($aboveUsual ? ['Above usual' => $aboveUsual] : []),
                ...($voucher->above_usual_reason ? ['Reason' => $voucher->above_usual_reason] : []),
            ],
        );

        return response()->json($voucher, 201);
    }

    /**
     * What puts a claim over the rider's limit for the day, in words, or null.
     *
     * A particular paid by the parcel may come to its rate for the parcels the
     * DMS shows delivered that day, over every claim for it. Anything else may
     * come to what the rider usually claims.
     */
    private static function overTheLimit(Staff $staff, Company $company, string $date, array $particulars): ?string
    {
        $rates = collect(self::presetsOf($company))->filter(fn ($p) => $p['per_parcel'] !== null)
            ->keyBy(fn ($p) => mb_strtolower($p['label']));
        [$byParcel, $rest] = collect($particulars)->partition(fn ($l) => $rates->has(mb_strtolower($l['label'])));
        $over = [];

        if ($byParcel->isNotEmpty()) {
            $parcels = (new RiderDay($staff, $date))->deliveredCount();
            $earlier = ExpenseVoucher::where('company_id', $company->id)->where('staff_id', $staff->id)
                ->whereDateOn('date', $date)->where('status', '!=', 'rejected')->get()
                ->flatMap(fn ($v) => $v->particulars ?? []);
            foreach ($byParcel->groupBy(fn ($l) => mb_strtolower($l['label'])) as $label => $lines) {
                $rate = $rates[$label]['per_parcel'];
                $claimed = $lines->sum('amount') + $earlier->filter(fn ($l) => mb_strtolower((string) ($l['label'] ?? '')) === $label)->sum('amount');
                if ($claimed > $rate * $parcels + 0.005) {
                    $over[] = sprintf('%s Rs %s, and %d parcel(s) at Rs %s come to Rs %s', $rates[$label]['label'],
                        number_format($claimed), $parcels, number_format($rate), number_format($rate * $parcels));
                }
            }
        }

        if ($rest->isNotEmpty()) {
            // Measured before it is saved, as the last claim of the day.
            $claim = (new ExpenseVoucher)->forceFill([
                'id' => '~', 'company_id' => $company->id, 'staff_id' => $staff->id, 'date' => $date,
                'particulars' => $rest->values()->all(), 'status' => 'pending', 'created_at' => now(),
            ]);
            if ($usual = RiderUsualExpense::describe(app(RiderUsualExpense::class)->checkOne($claim))) {
                $over[] = $usual;
            }
        }

        return $over === [] ? null : implode('; ', $over);
    }

    // ===================== Admin (user guard) =====================

    public function index(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', 'in:pending,approved,rejected'],
            'verification_status' => ['nullable', 'in:pending,verified,failed'],
            'staff_id' => ['nullable', 'string'],
            'user_id' => ['nullable', 'string'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = ExpenseVoucher::where('company_id', $companyId)->with(self::RELATIONS);

        foreach (['status', 'verification_status', 'staff_id'] as $field) {
            if (! empty($validated[$field])) {
                $query->where($field, $validated[$field]);
            }
        }

        // "Everything this person had a hand in" — raised, checked or released.
        // One filter rather than three, because the question somebody actually
        // asks is about a person and not about a column, and a voucher a rider
        // raised carries no creator at all (the rider portal records the staff
        // member, not a user), so a raised-by filter alone would answer it
        // wrongly and look like it worked.
        if (! empty($validated['user_id'])) {
            $userId = $validated['user_id'];
            $query->where(function ($q) use ($userId) {
                $q->where('created_by_id', $userId)
                    ->orWhere('verified_by', $userId)
                    ->orWhere('approved_by', $userId);
            });
        }
        if (! empty($validated['from_date'])) {
            $query->whereDateFrom('date', $validated['from_date']);
        }
        if (! empty($validated['to_date'])) {
            $query->whereDateUpTo('date', $validated['to_date']);
        }

        $rows = $query->orderByDesc('date')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 20);
        self::withUsual($companyId, $rows->getCollection());

        return response()->json($rows);
    }

    /**
     * What each rider usually claims, by kind of expense, and how often they
     * went above it. The last 90 days unless a period is asked for.
     */
    public function riderUsual(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);

        $to = $validated['to_date'] ?? now()->toDateString();
        $from = $validated['from_date']
            ?? now()->parse($to)->subDays(RiderUsualExpense::WINDOW_DAYS)->toDateString();

        return response()->json([
            'from_date' => $from,
            'to_date' => $to,
            'window_days' => RiderUsualExpense::WINDOW_DAYS,
            'min_days' => RiderUsualExpense::MIN_DAYS,
            'data' => app(RiderUsualExpense::class)->analysis($companyId, $from, $to),
        ]);
    }

    /**
     * The people who appear on this company's vouchers, for the filter.
     *
     * Derived from the vouchers rather than from the company's member list,
     * for two reasons: the member list is a super-admin endpoint and fetching
     * it here would 403 an ordinary admin and take the page down with it, and
     * a filter offering fifty names that match nothing is worse than one
     * offering the four that do.
     */
    public function people(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $ids = collect();
        foreach (['created_by_id', 'verified_by', 'approved_by'] as $column) {
            $ids = $ids->merge(
                ExpenseVoucher::where('company_id', $companyId)
                    ->whereNotNull($column)
                    ->distinct()
                    ->pluck($column)
            );
        }

        $users = User::whereIn('id', $ids->unique()->values())
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return response()->json(['data' => $users]);
    }

    public function show(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $voucher = ExpenseVoucher::where('company_id', $companyId)->with(self::RELATIONS)->findOrFail($id);
        self::withUsual($companyId, [$voucher]);

        return response()->json($voucher);
    }

    /**
     * What the rider delivered on the voucher's day and on the days before it,
     * beside what they claimed. Read before deciding a claim above usual.
     *
     * The counts are open to whoever may see the voucher. The parcels
     * themselves, with customers' addresses and COD, are Rider COD Check's, and
     * come only to somebody who may open that page.
     */
    public function deliveries(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $voucher = ExpenseVoucher::where('company_id', $companyId)->with('staff')->findOrFail($id);
        $beside = app(RiderClaimDeliveries::class)->for(
            $voucher,
            $request->user()->hasFeatureAccess($companyId, 'rider_cod_check', 'view'),
        );

        return $beside === null
            ? response()->json(['message' => 'There is no rider to compare on this voucher.'], 422)
            : response()->json($beside);
    }

    /** Admin — raise a voucher, for a rider or for themselves to approve. */
    public function store(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'staff_id' => ['nullable', 'string', Rule::exists('staff', 'id')->where('company_id', $companyId)],
            'date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'category_id' => ['nullable', 'string', Rule::exists('categories', 'id')->where('company_id', $companyId)],
            'payment_method' => ['nullable', 'string', 'max:100'],
            ...self::particularsRules(),
        ]);

        $particulars = self::cleanParticulars($data['particulars']);
        if (empty($particulars)) {
            return response()->json(['message' => 'A voucher needs at least one particular with an amount.'], 422);
        }

        $company = Company::find($companyId);

        $voucher = ExpenseVoucher::create([
            'company_id' => $companyId,
            'staff_id' => $data['staff_id'] ?? null,
            'date' => $data['date'],
            'particulars' => $particulars,
            'amount' => ExpenseVoucher::totalOf($particulars),
            'category_id' => $data['category_id'] ?? self::categoryFromPresets($company, $particulars),
            'payment_method' => $data['payment_method'] ?? null,
            'status' => 'pending',
            'notes' => $data['notes'] ?? null,
            'created_by_id' => $request->user()->id,
        ]);

        ExpenseVoucherNumber::assign($voucher);
        $voucher->refresh()->load(self::RELATIONS);

        return response()->json($voucher, 201);
    }

    /** Admin — amend a voucher while it is still a request. */
    public function update(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $voucher = ExpenseVoucher::where('company_id', $companyId)->findOrFail($id);
        if (! $voucher->isPending()) {
            return response()->json([
                'message' => 'Only a pending voucher can be edited. An approved one has already posted its expense.',
            ], 422);
        }

        $data = $request->validate([
            'staff_id' => ['sometimes', 'nullable', 'string', Rule::exists('staff', 'id')->where('company_id', $companyId)],
            'date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'category_id' => ['sometimes', 'nullable', 'string', Rule::exists('categories', 'id')->where('company_id', $companyId)],
            'payment_method' => ['sometimes', 'nullable', 'string', 'max:100'],
            'particulars' => ['sometimes', 'array', 'min:1', 'max:50'],
            'particulars.*.label' => ['required_with:particulars', 'string', 'max:255'],
            'particulars.*.amount' => ['required_with:particulars', 'numeric', 'min:0'],
        ]);

        if (array_key_exists('particulars', $data)) {
            $particulars = self::cleanParticulars($data['particulars']);
            if (empty($particulars)) {
                return response()->json(['message' => 'A voucher needs at least one particular with an amount.'], 422);
            }
            $data['particulars'] = $particulars;
            $data['amount'] = ExpenseVoucher::totalOf($particulars);
        }

        // A verification is a statement about the lines and the figure that
        // were there when it was made. Changing either retires it, so an
        // edited voucher goes back for checking rather than riding the old
        // decision to approval.
        $wasVerified = $voucher->isVerified() || $voucher->verificationFailed();
        $claimChanged = array_key_exists('particulars', $data) || array_key_exists('date', $data)
            || array_key_exists('staff_id', $data);

        $voucher->fill($data);
        if ($wasVerified && $claimChanged) {
            $voucher->resetVerification();
        }
        $voucher->save();

        if ($wasVerified && $claimChanged) {
            $voucher->writeEntryLog('verification_reset', [], 'Edited after being checked — it needs verifying again.');
        }

        return response()->json($voucher->fresh(self::RELATIONS));
    }

    /**
     * Admin — check that the claim is genuine.
     *
     * Deliberately asks for nothing but a decision. The category it books to
     * and the drawer that pays it are the approver's business and are not
     * knowable by the person who can say whether a rider really did buy the
     * fuel — so demanding them here would put an accounting question in front
     * of somebody checking a receipt.
     */
    public function verify(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $voucher = ExpenseVoucher::where('company_id', $companyId)->findOrFail($id);
        if (! $voucher->isPending()) {
            return response()->json(['message' => 'This voucher has already been decided.'], 422);
        }
        if ($voucher->isVerified()) {
            return response()->json(['message' => 'This voucher has already been verified.'], 422);
        }

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();

        $voucher->update([
            'verification_status' => ExpenseVoucher::VERIFICATION_VERIFIED,
            'verified_by' => $user->id,
            'verified_at' => now(),
            'verification_note' => $data['note'] ?? null,
        ]);

        $voucher->writeEntryLog('verified', [], $data['note'] ?? null);

        return response()->json($voucher->fresh(self::RELATIONS));
    }

    /**
     * Admin — the check did not pass.
     *
     * Not a rejection: the voucher stays an open request, so whoever raised it
     * can correct it and have it checked again. What it cannot do is reach
     * approval, which is the whole point — a failed check that could be
     * approved anyway is a note, not a control.
     *
     * A reason is required. "Failed" with no reason leaves the person who
     * raised it nothing to act on, and the next step is always theirs.
     */
    public function failVerification(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $voucher = ExpenseVoucher::where('company_id', $companyId)->findOrFail($id);
        if (! $voucher->isPending()) {
            return response()->json(['message' => 'This voucher has already been decided.'], 422);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $user = $request->user();

        $voucher->update([
            'verification_status' => ExpenseVoucher::VERIFICATION_FAILED,
            'verified_by' => $user->id,
            'verified_at' => now(),
            'verification_note' => $data['reason'],
        ]);

        $voucher->writeEntryLog('verification_failed', [], $data['reason']);

        return response()->json($voucher->fresh(self::RELATIONS));
    }

    /**
     * The voucher's own history: who did what to it, and when.
     *
     * Read from the entry log rather than a table of its own, because the log
     * already records an actor and a moment for every write and is immutable by
     * construction. Rider actions land here too — the log stores the actor's
     * name beside the id, so a staff member who is not a `users` row still
     * reads as themselves rather than as a blank.
     */
    public function log(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $voucher = ExpenseVoucher::where('company_id', $companyId)->findOrFail($id);

        $rows = EntryLog::where('company_id', $companyId)
            ->where('module', 'expense_vouchers')
            ->where('entry_id', (string) $voucher->id)
            ->orderBy('created_at')
            ->get([
                'id', 'action', 'performed_by', 'performed_by_staff_id', 'performed_by_type',
                'performed_by_name', 'notes', 'created_at', 'field_changes',
            ]);

        return response()->json(['data' => $rows]);
    }

    /**
     * Admin — approve, which is what posts the expense.
     *
     * Everything the transaction needs must be settled by now: a category to
     * book it against and the method that pays it, checked for funds like any
     * other expense. Both writes happen together, so a voucher never reads as
     * approved without the expense it claims to have posted.
     */
    public function approve(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $voucher = ExpenseVoucher::where('company_id', $companyId)->findOrFail($id);
        if (! $voucher->isPending()) {
            return response()->json(['message' => 'This voucher has already been decided.'], 422);
        }

        $user = $request->user();
        $aboveUsual = RiderUsualExpense::describe(app(RiderUsualExpense::class)->checkOne($voucher));
        if ($refusal = self::approvalRefusal($voucher, $user, $aboveUsual)) {
            return response()->json($refusal['body'], $refusal['status']);
        }

        $data = $request->validate([
            'category_id' => ['nullable', 'string', Rule::exists('categories', 'id')->where('company_id', $companyId)],
            'payment_method' => ['nullable', 'string', 'max:100'],
        ]);

        $categoryId = $data['category_id'] ?? $voucher->category_id;
        $paymentMethod = $data['payment_method'] ?? $voucher->payment_method;

        if (! $categoryId) {
            return response()->json(['message' => 'Choose the expense category this voucher books to.'], 422);
        }
        if (! $paymentMethod) {
            return response()->json(['message' => 'Choose which payment method pays this voucher.'], 422);
        }

        app(PaymentBalanceService::class)
            ->assertSufficient($companyId, $paymentMethod, (float) $voucher->amount);

        DB::transaction(function () use (&$voucher, $categoryId, $paymentMethod, $user) {
            // Read again under a lock: a bulk approval may have taken this one
            // since it was checked, and approving twice pays twice. An edit
            // since then sends it back for checking.
            $voucher = ExpenseVoucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            abort_unless($voucher->isPending(), 422, 'This voucher has already been decided.');
            abort_unless($voucher->isVerified(), 422, 'This voucher has to be verified before it can be approved.');

            self::postApproval($voucher, $categoryId, $paymentMethod, $user);
        });

        $voucher->refresh()->load(self::RELATIONS);
        self::logApproval($voucher, $aboveUsual);

        app(SlackNotifier::class)->notifyForCompanyId(
            $companyId,
            SlackNotifier::MODULE_TRANSACTIONS,
            'Expense voucher approved — expense posted',
            [
                'Voucher' => $voucher->voucher_no,
                'Staff' => optional($voucher->staff)->name,
                'Amount' => number_format((float) $voucher->amount, 2),
                'Category' => optional($voucher->category)->name,
                'Payment method' => $voucher->payment_method,
                'Particulars' => $voucher->particularsLine(),
                'Verified by' => optional($voucher->verifier)->name,
                'Approved by' => $user->name ?? $user->email,
            ],
            '#22c55e',
        );

        return response()->json($voucher);
    }

    /**
     * Admin — approve several vouchers together.
     *
     * Each one passes the same checks as an approval on its own. All of them
     * are approved or none is: if any cannot be, the reply names each one and
     * why, and nothing is posted.
     *
     * The category and payment method sent here only fill in for vouchers that
     * have none. One already on a voucher is kept.
     */
    public function batchApprove(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::BATCH_LIMIT],
            'ids.*' => ['required', 'string'],
            'category_id' => ['nullable', 'string', Rule::exists('categories', 'id')->where('company_id', $companyId)],
            'payment_method' => ['nullable', 'string', 'max:100'],
        ]);

        $user = $request->user();
        $ids = array_values(array_unique($data['ids']));

        [$vouchers, $aboveUsual, $problems] = DB::transaction(function () use ($companyId, $ids, $data, $user) {
            // Locked in one order, so two people approving overlapping
            // selections wait for each other instead of both paying.
            $vouchers = ExpenseVoucher::where('company_id', $companyId)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $aboveUsual = array_map(
                RiderUsualExpense::describe(...),
                app(RiderUsualExpense::class)->check($companyId, $vouchers),
            );

            $problems = [];
            foreach (array_diff($ids, $vouchers->modelKeys()) as $missing) {
                $problems[] = ['id' => $missing, 'voucher_no' => null, 'message' => 'This voucher no longer exists.'];
            }

            $bookings = [];
            foreach ($vouchers as $voucher) {
                $categoryId = $voucher->category_id ?: ($data['category_id'] ?? null);
                $paymentMethod = $voucher->payment_method ?: ($data['payment_method'] ?? null);

                $message = self::approvalRefusal($voucher, $user, $aboveUsual[(string) $voucher->id])['body']['message'] ?? match (true) {
                    ! $categoryId => 'Choose the expense category this voucher books to.',
                    ! $paymentMethod => 'Choose which payment method pays this voucher.',
                    default => null,
                };
                if ($message) {
                    $problems[] = ['id' => $voucher->id, 'voucher_no' => $voucher->voucher_no, 'message' => $message];
                }
                $bookings[] = [$voucher, $categoryId, $paymentMethod];
            }

            if ($problems) {
                return [$vouchers, $aboveUsual, $problems];
            }

            // Against the total each method has to pay, not one voucher at a
            // time: ten that each fit the drawer may not fit it together.
            foreach (collect($bookings)->groupBy(2) as $paymentMethod => $paidByIt) {
                app(PaymentBalanceService::class)->assertSufficient(
                    $companyId,
                    (string) $paymentMethod,
                    round($paidByIt->sum(fn ($booking) => (float) $booking[0]->amount), 2),
                );
            }

            foreach ($bookings as [$voucher, $categoryId, $paymentMethod]) {
                self::postApproval($voucher, $categoryId, $paymentMethod, $user);
            }

            return [$vouchers, $aboveUsual, []];
        });

        if ($problems) {
            $first = $problems[0];

            return response()->json([
                'message' => sprintf(
                    'Nothing was approved. %s%s%s',
                    $first['voucher_no'] ? $first['voucher_no'].': ' : '',
                    $first['message'],
                    count($problems) > 1 ? ' And '.(count($problems) - 1).' more.' : '',
                ),
                'problems' => $problems,
            ], 422);
        }

        $vouchers->load('verifier:id,name,email');
        foreach ($vouchers as $voucher) {
            self::logApproval($voucher, $aboveUsual[(string) $voucher->id]);
        }

        $total = round($vouchers->sum(fn ($voucher) => (float) $voucher->amount), 2);

        // One message for the lot, not one per voucher.
        app(SlackNotifier::class)->notifyForCompanyId(
            $companyId,
            SlackNotifier::MODULE_TRANSACTIONS,
            $vouchers->count().' expense voucher'.($vouchers->count() === 1 ? '' : 's').' approved — expenses posted',
            [
                'Total' => number_format($total, 2),
                'Vouchers' => $vouchers->take(20)->pluck('voucher_no')->implode(', ')
                    .($vouchers->count() > 20 ? ' and '.($vouchers->count() - 20).' more' : ''),
                'Approved by' => $user->name ?? $user->email,
            ],
            '#22c55e',
        );

        return response()->json([
            'approved' => $vouchers->count(),
            'total' => $total,
            'ids' => $vouchers->modelKeys(),
        ]);
    }

    /** Admin — refuse it. Nothing is posted, and the reason is kept. */
    public function reject(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $voucher = ExpenseVoucher::where('company_id', $companyId)->findOrFail($id);
        if (! $voucher->isPending()) {
            return response()->json(['message' => 'This voucher has already been decided.'], 422);
        }

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $voucher->update([
            'status' => 'rejected',
            'rejected_by' => $request->user()->id,
            'rejected_at' => now(),
            'rejection_reason' => $data['reason'] ?? null,
        ]);

        $voucher->writeEntryLog('rejected', [], $data['reason'] ?? null);

        return response()->json($voucher->fresh(self::RELATIONS));
    }

    /**
     * Admin — remove a voucher.
     *
     * An approved one is left alone: its expense is a posted transaction, and
     * deleting the paperwork while the money stays gone would leave a figure
     * in the books nobody can trace back. Delete the expense instead.
     */
    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $voucher = ExpenseVoucher::where('company_id', $companyId)->findOrFail($id);
        if ($voucher->status === 'approved') {
            return response()->json([
                'message' => 'This voucher has posted an expense. Delete that transaction first.',
            ], 422);
        }

        $voucher->deletionReason = $request->input('reason');
        $voucher->delete();

        return response()->json(['message' => 'Voucher deleted']);
    }

    // ===================== Shared =====================

    /**
     * Why this person may not approve this voucher, or null if they may.
     *
     * The chain, enforced here rather than by hiding a button: the screen can
     * be out of date, and this is the step that moves money. One approval and
     * a bulk one both ask this, so neither is a way round the other.
     *
     * @return array{status: int, body: array<string, mixed>}|null
     */
    private static function approvalRefusal(ExpenseVoucher $voucher, User $user, ?string $aboveUsual): ?array
    {
        if (! $voucher->isPending()) {
            return ['status' => 422, 'body' => ['message' => 'This voucher has already been decided.']];
        }
        if ($voucher->verificationFailed()) {
            return ['status' => 422, 'body' => [
                'message' => 'This voucher failed verification and cannot be approved. '
                    .'Correct it and have it checked again.',
                'verification_status' => $voucher->verification_status,
                'verification_note' => $voucher->verification_note,
            ]];
        }
        if (! $voucher->isVerified()) {
            return ['status' => 422, 'body' => [
                'message' => 'This voucher has to be verified before it can be approved.',
                'verification_status' => $voucher->verification_status,
            ]];
        }
        // Two people, or the chain is one person clicking twice.
        if ((string) $voucher->verified_by === (string) $user->id) {
            return ['status' => 422, 'body' => [
                'message' => 'You verified this voucher, so somebody else has to approve it.',
                'verification_status' => $voucher->verification_status,
            ]];
        }
        // More than this rider usually claims needs an admin, on top of the two
        // people. Worked out by the caller rather than read off the voucher, so
        // it holds whatever the screen, or Slack, was showing.
        if ($aboveUsual && ! $user->administers((string) $voucher->company_id)) {
            return ['status' => 403, 'body' => [
                'message' => "This is above what the rider usually claims ({$aboveUsual}), so an admin has to approve it.",
                'above_usual' => true,
            ]];
        }

        return null;
    }

    /** Post the expense and mark the voucher approved. Call inside a transaction. */
    private static function postApproval(ExpenseVoucher $voucher, string $categoryId, string $paymentMethod, User $user): void
    {
        $transaction = Transaction::create([
            'company_id' => $voucher->company_id,
            'type' => 'expense',
            'amount' => $voucher->amount,
            'category_id' => $categoryId,
            'date' => $voucher->date?->toDateString(),
            'payment_method' => $paymentMethod,
            'particulars' => $voucher->particularsLine(),
            'reference_no' => $voucher->voucher_no,
            'staff_id' => $voucher->staff_id,
            'created_by_id' => $user->id,
        ]);

        $voucher->update([
            'status' => 'approved',
            'category_id' => $categoryId,
            'payment_method' => $paymentMethod,
            'transaction_id' => $transaction->id,
            'approved_by' => $user->id,
            'approved_at' => now(),
            'rejected_by' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
        ]);
    }

    private static function logApproval(ExpenseVoucher $voucher, ?string $aboveUsual): void
    {
        $voucher->writeEntryLog('approved', [], sprintf(
            'Verified by %s. Posted as an expense.%s',
            optional($voucher->verifier)->name ?: 'somebody no longer on the system',
            $aboveUsual ? " Above usual, approved by an admin: {$aboveUsual}." : '',
        ));
    }

    /**
     * Hang each voucher's comparison with its rider's usual amounts on it, for
     * the reply only. Never save a voucher after this: it is not a column.
     *
     * @param  iterable<ExpenseVoucher>  $vouchers
     */
    private static function withUsual(string $companyId, iterable $vouchers): void
    {
        $checks = app(RiderUsualExpense::class)->check($companyId, $vouchers);

        foreach ($vouchers as $voucher) {
            $voucher->setAttribute('usual_check', $checks[(string) $voucher->id] ?? null);
        }
    }

    private static function particularsRules(): array
    {
        return [
            'particulars' => ['required', 'array', 'min:1', 'max:50'],
            'particulars.*.label' => ['required', 'string', 'max:255'],
            'particulars.*.amount' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * Keep the label and the amount and drop everything else the client sent:
     * the lines are stored as JSON, so without this a caller could park
     * arbitrary keys in a column the printed voucher reads from.
     */
    private static function cleanParticulars(array $lines): array
    {
        return array_values(array_filter(array_map(fn ($line) => [
            'label' => trim((string) ($line['label'] ?? '')),
            'amount' => round((float) ($line['amount'] ?? 0), 2),
        ], $lines), fn ($line) => $line['label'] !== '' && $line['amount'] > 0));
    }

    /** The company's configured particulars, normalised for the client. */
    public static function presetsOf(?Company $company): array
    {
        return collect($company?->voucher_particulars ?? [])
            ->map(fn ($preset) => [
                'label' => (string) ($preset['label'] ?? ''),
                'amount' => isset($preset['amount']) && $preset['amount'] !== '' ? (float) $preset['amount'] : null,
                'category_id' => $preset['category_id'] ?? null,
                // Rupees for each parcel the DMS shows delivered that day.
                'per_parcel' => isset($preset['per_parcel']) && (float) $preset['per_parcel'] > 0 ? (float) $preset['per_parcel'] : null,
            ])
            ->filter(fn ($preset) => $preset['label'] !== '')
            ->values()
            ->all();
    }

    /**
     * The category the first recognised particular books to.
     *
     * Presets are how a rider's "Fuel" becomes an expense category without
     * asking them to know the chart of accounts. Lines they typed themselves
     * match nothing and leave the category for the approver to choose.
     */
    private static function categoryFromPresets(?Company $company, array $particulars): ?string
    {
        $byLabel = collect(self::presetsOf($company))
            ->filter(fn ($preset) => filled($preset['category_id']))
            ->keyBy(fn ($preset) => mb_strtolower($preset['label']));

        foreach ($particulars as $line) {
            $match = $byLabel->get(mb_strtolower((string) ($line['label'] ?? '')));
            if ($match) {
                return $match['category_id'];
            }
        }

        return null;
    }
}
