<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HrOnboardingLink;
use App\Models\StaffForm;
use finfo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Where the onboarding system hands over a finished joining form.
 *
 * The photos come first, one request each, and the form last, which is what
 * puts it in front of a person. Nothing here makes a staff member. Each call
 * can be repeated: the other side deletes its copy only after a yes, and sends
 * again when it did not hear one.
 */
class OnboardingInboxController extends Controller
{
    private const MAX_FILE_BYTES = 6 * 1024 * 1024;

    private const MAX_FILES = 12;

    private const TYPES = [
        'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf',
    ];

    public function file(Request $request, string $connection, string $externalId, string $kind): JsonResponse
    {
        $body = $request->getContent();
        // By what is in it, never by what it says it is.
        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($body);

        abort_if($body === '' || strlen($body) > self::MAX_FILE_BYTES, 422, 'The file is empty or too big.');
        abort_unless(in_array($type, self::TYPES, true), 422, 'Only photos and PDFs are taken.');

        return DB::transaction(function () use ($request, $externalId, $kind, $body, $type) {
            $form = $this->form($request, $externalId);

            if ($form->status === StaffForm::RECEIVING) {
                $files = $form->files ?? [];
                abort_if(! isset($files[$kind]) && count($files) >= self::MAX_FILES, 422, 'Too many files.');
                abort_unless($form->putFile($kind, $body), 500, 'The file could not be kept.');
                $files[$kind] = ['type' => $type];
                $form->forceFill(['files' => $files])->save();
            }

            return response()->json(['ok' => true]);
        });
    }

    public function store(Request $request, string $connection, string $externalId): JsonResponse
    {
        $data = $request->validate([
            'role' => ['nullable', 'string', 'max:50'],
            'designation' => ['nullable', 'string', 'max:255'],
            'join_date' => ['nullable', 'date_format:Y-m-d'],
            'submitted_at' => ['nullable', 'date'],
            'files' => ['present', 'array', 'max:'.self::MAX_FILES],
            'files.*' => ['string', 'max:40'],
            'form' => ['required', 'array:'.implode(',', $this->keys($request)), 'max:40'],
            'form.full_name' => ['required', 'string', 'max:255'],
            'form.*' => ['nullable', 'string', 'max:1000'],
        ]);

        return DB::transaction(function () use ($request, $externalId, $data) {
            $form = $this->form($request, $externalId);

            if ($form->status === StaffForm::RECEIVING) {
                abort_if(array_diff($data['files'], array_keys($form->files ?? [])), 422, 'Not every photo has arrived.');

                $form->fill([
                    'name' => trim($data['form']['full_name']),
                    'position' => $data['role'] ?? null,
                    'designation' => $data['designation'] ?? null,
                    'join_date' => $data['join_date'] ?? null,
                    'submitted_at' => isset($data['submitted_at'])
                        ? Carbon::parse($data['submitted_at'])->setTimezone(config('app.timezone')) : now(),
                    'details' => array_filter($data['form'], fn ($v) => $v !== null && $v !== ''),
                    'status' => StaffForm::PENDING,
                ])->save();
                $form->writeEntryLog('form_received');
            }

            return response()->json(['ok' => true]);
        });
    }

    /** Names of fields and nothing else, so a list inside a list is never read. */
    private function keys(Request $request): array
    {
        return array_values(array_filter(
            array_keys((array) $request->input('form')),
            fn ($k) => is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k),
        )) ?: ['full_name'];
    }

    private function form(Request $request, string $externalId): StaffForm
    {
        /** @var HrOnboardingLink $link */
        $link = $request->attributes->get('hr_onboarding_link');
        $row = ['company_id' => $link->company_id, 'external_id' => $externalId];
        StaffForm::firstOrCreate($row, ['status' => StaffForm::RECEIVING]);

        return StaffForm::where($row)->lockForUpdate()->firstOrFail();
    }
}
