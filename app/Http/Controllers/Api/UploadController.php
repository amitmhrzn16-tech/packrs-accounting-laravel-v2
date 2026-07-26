<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class UploadController extends Controller
{
    /**
     * Handle file upload.
     *
     * Files are stored on the PRIVATE `local` disk (never the world-readable
     * /storage symlink) and served later through short-lived signed URLs. The
     * owning company is derived from the attached entity so the attachment can
     * be tenant-scoped on read/delete.
     */
    public function upload(Request $request)
    {
        $validated = $request->validate([
            'file' => 'required|file|mimes:jpeg,jpg,png,gif,webp,heic,heif,pdf|max:10240', // 10MB max
            'entity_type' => 'nullable|string|max:100',
            'entity_id' => 'nullable|string|max:100',
        ]);

        [$user, $staff] = $this->resolveActor();

        $companyId = $this->resolveEntityCompany($validated['entity_type'] ?? null, $validated['entity_id'] ?? null);

        // A rider (staff) belongs to exactly one company. Stamp it whenever the
        // entity lookup can't resolve a company (e.g. an entity table without a
        // company_id column, or a legacy entity_type) — otherwise the attachment
        // has company_id = null and admins, who can only reach a staff-created
        // attachment via its company, get a 403 and can't load it.
        if (! $companyId && $staff) {
            $companyId = $staff->company_id;
        }

        // A user uploading against a known company must belong to it; this stops
        // one tenant attaching files onto another tenant's records.
        if ($companyId && $user && ! $user->hasCompanyAccess($companyId) && $user->role !== 'super_admin') {
            throw new AccessDeniedHttpException('You do not have access to this company.');
        }

        $file = $request->file('file');
        // Hash the bytes before storing so the attachments library can collapse
        // the same image attached to several entries into one thumbnail.
        $contentHash = @hash_file('sha256', $file->getRealPath()) ?: null;
        // Never trust the client filename for the stored path — random name,
        // extension derived from the validated upload.
        $storedName = Str::uuid() . '.' . strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $path = $file->storeAs('attachments', $storedName, 'local');

        $attachment = Attachment::create([
            'entity_type' => $validated['entity_type'] ?? null,
            'entity_id' => $validated['entity_id'] ?? null,
            'company_id' => $companyId,
            'disk' => 'local',
            'path' => $path,
            'url' => null,
            'file_name' => $file->getClientOriginalName(),
            'file_size' => $file->getSize(),
            'file_type' => $file->getMimeType(),
            'content_hash' => $contentHash,
            'created_by_id' => $user?->id,
            'created_by_staff_id' => $user ? null : ($staff?->id),
        ]);

        return response()->json([
            'attachment' => $this->present($attachment),
            'url' => $attachment->resolveDownloadUrl(),
        ], 201);
    }

    /**
     * List attachments for an entity, scoped to what the caller may see.
     */
    public function attachments(Request $request)
    {
        [$user, $staff] = $this->resolveActor();

        $query = Attachment::query();

        if ($request->has('entity_type')) {
            $query->where('entity_type', $request->entity_type);
        }

        if ($request->has('entity_id')) {
            $query->where('entity_id', $request->entity_id);
        }

        $this->scopeToCaller($query, $user, $staff);

        $attachments = $query->orderBy('created_at', 'desc')->paginate(50);
        $attachments->getCollection()->transform(fn (Attachment $a) => $this->present($a));

        return response()->json($attachments);
    }

    /**
     * Delete an attachment — only if the caller may access it.
     */
    public function destroy(Request $request, $id)
    {
        [$user, $staff] = $this->resolveActor();

        $attachment = Attachment::findOrFail($id);

        if (! $this->canAccess($attachment, $user, $staff)) {
            throw new AccessDeniedHttpException('You do not have access to this attachment.');
        }

        if ($attachment->disk && $attachment->path) {
            Storage::disk($attachment->disk)->delete($attachment->path);
        } elseif ($attachment->url) {
            // Legacy public-disk row.
            $relative = ltrim(str_replace('/storage/', '', $attachment->url), '/');
            Storage::disk('public')->delete($relative);
        }

        $attachment->delete();

        return response()->json(['message' => 'Attachment deleted']);
    }

    /**
     * Stream a private-disk attachment. Reached only via a signed URL (the
     * `signed` middleware validates the signature, which is the capability),
     * so no session/token is required — this works when the browser opens the
     * link in a new tab, including the APK's token-auth mode. Legacy rows that
     * still live on the public disk redirect to their stored URL.
     */
    public function download(Request $request, Attachment $attachment)
    {
        if ($attachment->disk && $attachment->path) {
            $disk = Storage::disk($attachment->disk);

            // Serve from the absolute path via BinaryFileResponse: it reads the
            // REAL file size (no Content-Length mismatch — a stale file_size vs
            // the bytes on disk was 500ing), supports Range requests for the
            // browser's PDF viewer, and never streams a null handle. A
            // missing/unreadable file is a clean 404, not a 500.
            $absolute = null;
            try {
                $absolute = $disk->path($attachment->path);
            } catch (\Throwable $e) {
                $absolute = null;
            }

            if (! $absolute || ! is_file($absolute) || ! is_readable($absolute)) {
                Log::warning('Attachment file missing or unreadable', [
                    'id' => $attachment->id,
                    'disk' => $attachment->disk,
                    'path' => $attachment->path,
                ]);
                abort(404);
            }

            // Sanitise the display name to ASCII with no quotes/path separators
            // so the Content-Disposition header can't throw or be malformed.
            $name = basename(str_replace('\\', '/', (string) $attachment->file_name));
            $name = trim(str_replace(['"', "\r", "\n"], '', (string) preg_replace('/[^\x20-\x7E]/', '_', $name)));
            $name = $name !== '' ? $name : 'attachment';

            return response()->file($absolute, [
                'Content-Type' => $attachment->file_type ?: 'application/octet-stream',
                'Content-Disposition' => 'inline; filename="' . $name . '"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        if ($attachment->url) {
            return redirect($attachment->url);
        }

        abort(404);
    }

    /**
     * Resolve the authenticated actor: a User (admin/accountant/viewer) or a
     * Staff member (rider) — never both.
     */
    private function resolveActor(): array
    {
        $user = Auth::guard('web')->user() ?? (Auth::user() instanceof User ? Auth::user() : null);
        $staff = Auth::guard('staff')->user();

        return [$user instanceof User ? $user : null, $staff instanceof Staff ? $staff : null];
    }

    /**
     * Derive the owning company_id from the attached entity's own record.
     * Generic and injection-safe: the entity_type must look like a table name
     * and actually be a table with a company_id column.
     */
    /** entity_type strings that don't match their backing table name. */
    private const ENTITY_TABLE_ALIASES = [
        'daily_cash' => 'daily_cash_payments',
    ];

    private function resolveEntityCompany(?string $entityType, ?string $entityId): ?string
    {
        if (! $entityType || ! $entityId || ! preg_match('/^[a-z][a-z0-9_]*$/', $entityType)) {
            return null;
        }

        $table = self::ENTITY_TABLE_ALIASES[$entityType] ?? $entityType;

        try {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'company_id')) {
                return null;
            }

            return DB::table($table)->where('id', $entityId)->value('company_id');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Restrict a listing query to attachments the caller may see.
     */
    private function scopeToCaller($query, ?User $user, ?Staff $staff): void
    {
        if ($user && $user->role === 'super_admin') {
            return; // full visibility
        }

        if ($user) {
            $companyIds = $user->companyUsers()->pluck('company_id');
            $query->where(function ($q) use ($companyIds, $user) {
                $q->whereIn('company_id', $companyIds)
                    ->orWhere('created_by_id', $user->id);
            });

            return;
        }

        if ($staff) {
            $query->where('created_by_staff_id', $staff->id);

            return;
        }

        // No authenticated actor — return nothing.
        $query->whereRaw('1 = 0');
    }

    /**
     * Whether the caller may act on a single attachment.
     */
    private function canAccess(Attachment $attachment, ?User $user, ?Staff $staff): bool
    {
        if ($user && $user->role === 'super_admin') {
            return true;
        }

        if ($user) {
            if ($attachment->created_by_id === $user->id) {
                return true;
            }

            return $attachment->company_id !== null
                && $user->hasCompanyAccess($attachment->company_id);
        }

        if ($staff) {
            return $attachment->created_by_staff_id === $staff->id;
        }

        return false;
    }

    /**
     * Shape an attachment for the API, injecting a fresh signed download URL.
     */
    private function present(Attachment $attachment): array
    {
        return array_merge($attachment->toArray(), [
            'url' => $attachment->resolveDownloadUrl(),
        ]);
    }
}
