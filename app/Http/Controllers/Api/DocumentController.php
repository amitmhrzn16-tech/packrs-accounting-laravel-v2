<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentTemplate;
use App\Models\GeneratedDocument;
use App\Models\Staff;
use App\Services\Documents\DocumentRenderer;
use App\Support\DayBoundary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Preset documents, and the ones issued from them.
 *
 * Rendering happens here rather than in the browser so that what is previewed,
 * what is saved and what is printed are the same string. Three renderers would
 * be three chances for a signed agreement to differ from the one on screen.
 */
class DocumentController extends Controller
{
    public function __construct(private readonly DocumentRenderer $renderer) {}

    /** The templates this company can use. */
    public function templates(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $templates = DocumentTemplate::usableBy($companyId)
            ->orderBy('category')
            ->orderBy('name')
            ->get()
            ->groupBy('key')
            // A company's own copy of a key wins over the shipped one.
            ->map(fn ($group) => $group->sortByDesc(fn ($t) => $t->company_id !== null)->first())
            ->values()
            ->map(fn (DocumentTemplate $t) => [
                'id' => $t->id,
                'key' => $t->key,
                'name' => $t->name,
                'category' => $t->category,
                'description' => $t->description,
                'is_draft' => $t->is_draft,
                'is_own' => $t->company_id !== null,
                'fields' => $t->fields ?? [],
                // {block => [preset name => ...]} — the screen only needs the
                // names to offer them; the bodies stay on the server.
                'presets' => collect($t->presets ?? [])
                    ->map(fn ($options) => array_keys($options))
                    ->all(),
            ]);

        return response()->json(['data' => $templates]);
    }

    /**
     * Render without saving.
     *
     * The same code path as store(), so the preview is the document and not an
     * approximation of it.
     */
    public function preview(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $this->validatePayload($request);
        $template = $this->template($companyId, $validated['template_id']);

        if (! $template) {
            return response()->json(['message' => 'That template is not available to this company.'], 404);
        }

        return response()->json([
            'body_html' => $this->renderFor($template, $validated),
            'missing' => $this->missingRequired($template, $validated['values'] ?? []),
        ]);
    }

    /** Issue the document and keep what was issued. */
    public function store(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $this->validatePayload($request);
        $template = $this->template($companyId, $validated['template_id']);

        if (! $template) {
            return response()->json(['message' => 'That template is not available to this company.'], 404);
        }

        $missing = $this->missingRequired($template, $validated['values'] ?? []);

        if ($missing !== []) {
            /*
             | Refused rather than issued with gaps.
             |
             | A preview may be half-filled — that is what a preview is for —
             | but a saved document is a record somebody will print and sign,
             | and a required field left empty there is a blank rule on a
             | contract nobody meant to leave blank.
             */
            return response()->json([
                'message' => 'Fill in '.implode(', ', array_column($missing, 'label')).' before saving.',
                'missing' => $missing,
            ], 422);
        }

        $values = $validated['values'] ?? [];
        $staff = ! empty($validated['staff_id'])
            ? Staff::where('company_id', $companyId)->find($validated['staff_id'])
            : null;

        $document = GeneratedDocument::create([
            'company_id' => $companyId,
            'template_id' => $template->id,
            'template_key' => $template->key,
            'template_name' => $template->name,
            'title' => $validated['title'] ?? $this->titleFor($template, $values),
            'staff_id' => $staff?->id,
            'subject_name' => $values['employee_name'] ?? $values['holder_name'] ?? $staff?->name,
            'values' => $values + ['_presets' => $validated['presets'] ?? []],
            'body_html' => $this->renderFor($template, $validated),
            'created_by' => $request->user()->id,
        ]);

        return response()->json($document->fresh(), 201);
    }

    /** The documents already issued. */
    public function index(Request $request, string $companyId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'template_key' => ['nullable', 'string', 'max:100'],
            'staff_id' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $rows = GeneratedDocument::where('company_id', $companyId)
            ->with('staff:id,name', 'createdByUser:id,name')
            ->when(! empty($validated['template_key']), fn ($q) => $q->where('template_key', $validated['template_key']))
            ->when(! empty($validated['staff_id']), fn ($q) => $q->where('staff_id', $validated['staff_id']))
            ->when(! empty($validated['from']), fn ($q) => $q->where('created_at', '>=', DayBoundary::day($validated['from'])))
            ->when(! empty($validated['to']), fn ($q) => $q->where('created_at', '<', DayBoundary::after($validated['to'])))
            ->when(! empty($validated['search']), fn ($q) => $q->where(fn ($w) => $w
                ->where('title', 'like', "%{$validated['search']}%")
                ->orWhere('subject_name', 'like', "%{$validated['search']}%")))
            ->orderByDesc('created_at')
            // The body is a few kilobytes each and the list never shows it.
            ->select(['id', 'company_id', 'template_key', 'template_name', 'title', 'document_no',
                'staff_id', 'subject_name', 'created_by', 'created_at'])
            ->paginate($validated['per_page'] ?? 50);

        return response()->json($rows);
    }

    /** One issued document, with the body as it was issued. */
    public function show(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $document = GeneratedDocument::where('company_id', $companyId)
            ->with('staff:id,name', 'createdByUser:id,name')
            ->findOrFail($id);

        return response()->json($document);
    }

    public function destroy(Request $request, string $companyId, string $id): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        GeneratedDocument::where('company_id', $companyId)->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted']);
    }

    /**
     * What is known about a staff member, in this template's field names.
     *
     * The payroll already holds the name, the post and the salary, and typing
     * them again is both slower and a chance to disagree with the record.
     */
    public function prefill(Request $request, string $companyId, string $staffId): JsonResponse
    {
        if (! $request->user()->hasCompanyAccess($companyId)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $staff = Staff::where('company_id', $companyId)->findOrFail($staffId);

        return response()->json([
            /*
             | Only what the payroll actually holds.
             |
             | A field the record has no answer for stays blank rather than
             | being guessed at — a wrong citizenship number on a contract is
             | worse than an empty line somebody fills in. The staff record now
             | carries the citizenship number and the permanent address, which
             | the agreement needs and nothing else did, so the whole Employee
             | block fills itself where they have been entered.
             */
            'values' => array_filter([
                'employee_name' => $staff->name,
                'designation' => $staff->position ?: $staff->designation,
                'mobile' => $staff->phone,
                'email' => $staff->email,
                'citizenship_no' => $staff->citizenship_no,
                'current_address' => $staff->address,
                'permanent_address' => $staff->permanent_address,
                'salary_gross' => $staff->salary ? (string) (int) $staff->salary : null,
                'commencement_date' => optional($staff->join_date)->toDateString(),
                // The letter templates name a holder rather than an employee.
                'staff_name' => $staff->name,
                'staff_designation' => $staff->position ?: $staff->designation,
                'holder_name' => $staff->name,
                'holder_citizenship' => $staff->citizenship_no,
            ], fn ($v) => $v !== null && $v !== ''),
            // The post, so the duties preset can follow it without a second pick.
            'suggested_presets' => array_filter(['duties' => $staff->position ?: $staff->designation]),
        ]);
    }

    private function validatePayload(Request $request): array
    {
        return $request->validate([
            'template_id' => ['required', 'string'],
            'title' => ['nullable', 'string', 'max:255'],
            'staff_id' => ['nullable', 'string'],
            'values' => ['nullable', 'array'],
            'values.*' => ['nullable', 'string', 'max:2000'],
            'presets' => ['nullable', 'array'],
            'presets.*' => ['nullable', 'string', 'max:200'],
        ]);
    }

    private function template(string $companyId, string $id): ?DocumentTemplate
    {
        return DocumentTemplate::usableBy($companyId)->find($id);
    }

    private function renderFor(DocumentTemplate $template, array $payload): string
    {
        $chosen = $payload['presets'] ?? [];
        $blocks = [];

        foreach ($template->presets ?? [] as $block => $options) {
            $name = $chosen[$block] ?? null;
            // An unmatched preset leaves its region empty rather than picking
            // one: duties from the wrong post are worse than a gap somebody
            // can see.
            $blocks[$block] = ($name !== null && isset($options[$name])) ? $options[$name] : '';
        }

        return $this->renderer->render($template->body_html, $payload['values'] ?? [], $blocks);
    }

    /** @return array<int, array{key: string, label: string}> */
    private function missingRequired(DocumentTemplate $template, array $values): array
    {
        $missing = [];

        foreach ($template->fields ?? [] as $field) {
            if (empty($field['required'])) {
                continue;
            }
            $key = $field['key'] ?? '';
            if ($key === '' || trim((string) ($values[$key] ?? '')) === '') {
                $missing[] = ['key' => $key, 'label' => $field['label'] ?? $key];
            }
        }

        return $missing;
    }

    private function titleFor(DocumentTemplate $template, array $values): string
    {
        $subject = $values['employee_name'] ?? $values['holder_name'] ?? $values['mobile_number'] ?? null;

        return $subject ? "{$template->name} — {$subject}" : $template->name;
    }
}
