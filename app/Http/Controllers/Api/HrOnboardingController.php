<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ProvesPin;
use App\Http\Controllers\Controller;
use App\Models\HrOnboardingLink;
use App\Models\Staff;
use App\Models\StaffForm;
use App\Services\Hr\OnboardingSetUp;
use App\Services\Hr\OnboardingSystem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Onboarding, from this side: the link to the onboarding system, making links
 * there, and deciding on the joining forms that come back.
 *
 * A form becomes a staff member only here, by a person who may add staff and
 * who gives their PIN. The lists carry names and where things stand; what
 * somebody wrote about themselves comes from `open` and `file` alone.
 */
class HrOnboardingController extends Controller
{
    use ProvesPin;

    public function __construct(private readonly OnboardingSystem $system, private readonly OnboardingSetUp $setUp) {}

    public function show(Request $request, string $companyId): JsonResponse
    {
        return response()->json($this->state($request, $companyId));
    }

    /** Make the link, or make it again with a new key. The only time the code is returned. */
    public function connect(Request $request, string $companyId): JsonResponse
    {
        $this->adminOnly($request, $companyId);
        $data = $request->validate(['site_url' => ['required', 'string', 'max:255', 'url:https']]);
        $this->provePin($request);

        $parts = parse_url($data['site_url']);
        $host = strtolower((string) ($parts['host'] ?? ''));
        // A public site by name: no address inside a network, and nobody's login in it.
        abort_if(isset($parts['user']) || ! preg_match('/^([a-z0-9-]+\.)+[a-z]{2,}$/', $host), 422,
            'Give the onboarding system\'s own web address, like https://jobs.example.com.');

        $link = HrOnboardingLink::firstOrNew(['company_id' => $companyId]);
        $link->fill([
            'site_url' => 'https://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : ''),
            'created_by' => $request->user()->id,
        ]);
        $code = $link->issue();
        $link->writeEntryLog('connected', [], $link->site_url);

        return response()->json(['code' => $code] + $this->state($request, $companyId));
    }

    /**
     * For the onboarding system beside this app: the admin's sign-in there and
     * the connection in one step. Done again, it sets a new password.
     */
    public function setUp(Request $request, string $companyId): JsonResponse
    {
        $this->adminOnly($request, $companyId);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:72'],
        ]);
        $beside = $this->setUp->beside();
        abort_unless($beside, 422, 'There is no onboarding system on this server. Connect it by hand.');
        // One system, one company: another company's admin must not take it over.
        abort_if(HrOnboardingLink::whereIn('site_url', $this->setUp->addresses($beside))->where('company_id', '!=', $companyId)->exists(), 422,
            'The onboarding system is connected to another company. Disconnect it there first.');
        $this->provePin($request);

        // If the other side says no, the connection stays as it was.
        $made = DB::transaction(function () use ($request, $companyId, $beside, $data) {
            $link = HrOnboardingLink::firstOrNew(['company_id' => $companyId]);
            $link->fill(['site_url' => $beside['pages'], 'created_by' => $request->user()->id]);
            $made = $this->setUp->run($beside, $link, $data['email'], $data['password']);
            $link->writeEntryLog('connected', [], $link->site_url);

            return $made;
        });

        // Ask for the totals the way every page will, so "Connected" is something seen.
        try {
            $this->system->ask($this->link($companyId), 'GET', '/summary');
        } catch (HttpException) {
            // Said on the page, from last_error.
        }

        return response()->json($made + $this->state($request, $companyId));
    }

    public function disconnect(Request $request, string $companyId): JsonResponse
    {
        $this->adminOnly($request, $companyId);
        if ($link = HrOnboardingLink::for($companyId)) {
            $link->writeEntryLog('disconnected', [], $link->site_url);
            $link->delete();
        }

        return response()->json($this->state($request, $companyId));
    }

    public function links(Request $request, string $companyId): JsonResponse
    {
        return response()->json($this->system->ask($this->link($companyId), 'GET', '/links'));
    }

    public function storeHiringLink(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate([
            'role' => ['required', 'string', 'max:50'],
            'title' => ['nullable', 'string', 'max:120'],
            'source' => ['nullable', 'string', 'max:40'],
            'campaign' => ['nullable', 'string', 'max:60'],
            'preset' => ['nullable', 'in:rider,office,warehouse'],
        ]);
        $link = $this->link($companyId);
        $made = $this->system->ask($link, 'POST', '/hiring-links', $this->given($data));
        $link->writeEntryLog('hiring_link_made', [], $data['role']);

        return response()->json($made, 201);
    }

    public function storeJoiningLink(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20'],
            'role' => ['required', 'string', 'max:50'],
            'designation' => ['nullable', 'string', 'max:100'],
            'join_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $link = $this->link($companyId);
        $made = $this->system->ask($link, 'POST', '/joining-links', $this->given($data));
        $link->writeEntryLog('joining_link_made', [], "{$data['name']}, {$data['role']}");

        return response()->json($made, 201);
    }

    /** Jobs being hired for, with who each brought and how its ad stands. */
    public function jobs(Request $request, string $companyId): JsonResponse
    {
        return response()->json($this->system->ask($this->link($companyId), 'GET', '/jobs'));
    }

    /** Post a job. Its form and link are made there, and an ad is asked for, never started. */
    public function storeJob(Request $request, string $companyId): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:60'],
            'place' => ['required', 'string', 'max:60'],
            'role' => ['nullable', 'string', 'max:50'],
            'company' => ['nullable', 'string', 'max:60'],
            'details' => ['nullable', 'string', 'max:450'],
            'last_date' => ['nullable', 'date_format:Y-m-d'],
            'preset' => ['nullable', 'in:rider,office,warehouse'],
            'wants_ad' => ['nullable', 'boolean'],
            'ad_budget' => ['nullable', 'numeric', 'min:1', 'max:100000'],
        ]);
        $link = $this->link($companyId);
        $made = $this->system->ask($link, 'POST', '/jobs', $this->given($data));
        $link->writeEntryLog('job_posted', [], "{$data['title']}, {$data['place']}");

        return response()->json($made, 201);
    }

    /** What became of a job's ad, as the marketing agent found it. */
    public function reportAd(Request $request, string $companyId, string $job): JsonResponse
    {
        abort_unless(ctype_digit($job), 404);
        $data = $request->validate([
            'state' => ['required', 'in:prepared,on,off,failed'],
            'ad_id' => ['nullable', 'string', 'regex:/^\d{5,30}$/'],
            'note' => ['nullable', 'string', 'max:300'],
            'spent' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'shown' => ['nullable', 'integer', 'min:0'],
            'clicks' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json($this->system->ask($this->link($companyId), 'POST', "/jobs/{$job}/ad", $this->given($data)));
    }

    public function forms(Request $request, string $companyId): JsonResponse
    {
        $forms = StaffForm::with('reviewer:id,name')->where('company_id', $companyId)
            ->where('status', '!=', StaffForm::RECEIVING)
            // The ones waiting first, the longest wait at the top.
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [StaffForm::PENDING])
            ->orderByRaw('CASE WHEN status = ? THEN submitted_at END', [StaffForm::PENDING])
            ->orderByDesc('reviewed_at')->limit(100)->get();

        return response()->json(['data' => $forms->map(fn (StaffForm $f) => $this->present($f))]);
    }

    /** What they wrote, for the person about to decide. */
    public function open(Request $request, string $companyId, string $id): JsonResponse
    {
        $form = $this->form($companyId, $id);
        $this->provePin($request);
        $form->writeEntryLog('form_opened');

        return response()->json([
            ...$this->present($form),
            'details' => $form->details ?? (object) [],
            'files' => collect($form->files ?? [])->map(fn ($f, $kind) => ['kind' => $kind, 'type' => $f['type']])->values(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function file(Request $request, string $companyId, string $id, string $kind): Response
    {
        $form = $this->form($companyId, $id);
        $this->provePin($request);
        $content = $form->readFile($kind);
        abort_if($content === null, 404, 'There is no such photo on this form.');

        return response($content, 200, [
            'Content-Type' => $form->files[$kind]['type'],
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** Make them an active staff member, with no login, from what they wrote. */
    public function approve(Request $request, string $companyId, string $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'position' => ['required', 'string', 'max:255'],
            'designation' => ['nullable', 'string', 'max:255'],
            'join_date' => ['required', 'date_format:Y-m-d'],
            'salary' => ['nullable', 'numeric', 'min:0'],
        ]);
        $this->form($companyId, $id);
        $this->provePin($request);

        $form = DB::transaction(function () use ($companyId, $id, $data, $request) {
            $form = $this->pending($companyId, $id);
            $wrote = $form->details ?? [];
            $take = fn (string $key, int $max) => isset($wrote[$key]) ? mb_substr(trim($wrote[$key]), 0, $max) : null;
            $email = strtolower((string) $take('email', 255));
            $email = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;

            if ($same = StaffController::findDuplicate($companyId, $take('phone', 20), $email, $data['position'])) {
                abort(422, "A {$same->position} with the same {$same->matchedOn} already exists ({$same->name}).");
            }

            $staff = Staff::create([
                'company_id' => $companyId,
                ...$data,
                'salary' => $data['salary'] ?? 0,
                'phone' => $take('phone', 20),
                'email' => $email,
                'address' => $take('address', 1000),
                'permanent_address' => $take('permanent_address', 1000),
                'citizenship_no' => $take('citizenship_no', 100),
                'bank_name' => $take('bank_name', 255),
                'bank_account' => $take('bank_account', 255),
                'emergency_contact' => mb_substr(implode(', ', array_filter([$take('guarantor_name', 200), $take('guarantor_phone', 40)])), 0, 255) ?: null,
                'is_active' => true,
                'can_login' => false,
                'created_by' => $request->user()->id,
            ]);

            $form->forceFill([
                'name' => $data['name'], 'position' => $data['position'], 'designation' => $data['designation'] ?? null,
                'join_date' => $data['join_date'], 'staff_id' => $staff->id,
            ]);

            return $this->decided($form, StaffForm::APPROVED, $request);
        });
        $this->tell($companyId);

        return response()->json($this->present($form));
    }

    /** Turned down: what they wrote and their photos are deleted. The name and the reason stay. */
    public function reject(Request $request, string $companyId, string $id): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $this->form($companyId, $id);
        $this->provePin($request);

        $form = DB::transaction(function () use ($companyId, $id, $data, $request) {
            $form = $this->pending($companyId, $id);
            $form->forceFill(['details' => null, 'files' => null, 'review_note' => $data['note'] ?? null]);

            return $this->decided($form, StaffForm::REJECTED, $request);
        });
        $form->deleteFiles();
        $this->tell($companyId);

        return response()->json($this->present($form));
    }

    private function decided(StaffForm $form, string $status, Request $request): StaffForm
    {
        $form->forceFill(['status' => $status, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
        $form->writeEntryLog($status, [], $form->name);

        return $form->load('reviewer:id,name');
    }

    /** The decision stands whether or not the other side can be told now. */
    private function tell(string $companyId): void
    {
        if ($link = HrOnboardingLink::for($companyId)) {
            $this->system->sendDecisions($link);
        }
    }

    private function form(string $companyId, string $id): StaffForm
    {
        return StaffForm::where('company_id', $companyId)->where('status', '!=', StaffForm::RECEIVING)->findOrFail($id);
    }

    private function pending(string $companyId, string $id): StaffForm
    {
        $form = StaffForm::where('company_id', $companyId)->lockForUpdate()->findOrFail($id);
        abort_unless($form->status === StaffForm::PENDING, 422, 'This form was already decided.');

        return $form;
    }

    private function link(string $companyId): HrOnboardingLink
    {
        $link = HrOnboardingLink::for($companyId);
        abort_unless($link, 422, 'The onboarding system is not connected yet. A company admin can connect it under HR, Onboarding.');

        return $link;
    }

    private function isAdmin(Request $request, string $companyId): bool
    {
        return $request->user()->isSuperAdmin() || $request->user()->companyRole($companyId) === 'company_admin';
    }

    private function adminOnly(Request $request, string $companyId): void
    {
        abort_unless($this->isAdmin($request, $companyId), 403, 'Only a company admin can change this connection.');
    }

    private function given(array $data): array
    {
        return array_filter($data, fn ($v) => $v !== null && $v !== '');
    }

    private function state(Request $request, string $companyId): array
    {
        $link = HrOnboardingLink::for($companyId);

        return [
            'connected' => $link !== null,
            'site_url' => $link?->site_url,
            'last_seen_at' => $link?->last_seen_at?->toIso8601String(),
            'last_error' => $link?->last_error,
            'waiting' => StaffForm::where('company_id', $companyId)->where('status', StaffForm::PENDING)->count(),
            'can_connect' => $this->isAdmin($request, $companyId),
            'can_set_up' => $this->isAdmin($request, $companyId) && $this->setUp->beside() !== null,
        ];
    }

    private function present(StaffForm $f): array
    {
        return [
            'id' => $f->id,
            'name' => $f->name,
            'position' => $f->position,
            'designation' => $f->designation,
            'join_date' => $f->join_date?->toDateString(),
            'status' => $f->status,
            'submitted_at' => $f->submitted_at?->toIso8601String(),
            'reviewed_at' => $f->reviewed_at?->toIso8601String(),
            'reviewed_by' => $f->reviewer?->name,
            'review_note' => $f->review_note,
            'staff_id' => $f->staff_id,
        ];
    }
}
