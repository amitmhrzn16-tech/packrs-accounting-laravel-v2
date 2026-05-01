<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class UploadController extends Controller
{
    /**
     * Handle file upload
     * Store in storage/app/public/uploads, return URL
     */
    public function upload(Request $request)
    {
        $validated = $request->validate([
            'file' => 'required|file|mimes:jpeg,jpg,png,gif,webp,heic,heif,pdf|max:10240', // 10MB max
            'entity_type' => 'nullable|string|max:100',
            'entity_id' => 'nullable|string|max:100',
        ]);

        $file = $request->file('file');
        $fileName = time() . '_' . $file->getClientOriginalName();
        $path = $file->storeAs('uploads', $fileName, 'public');

        // Riders authenticate via the staff guard, which doesn't satisfy
        // `auth:sanctum` and whose IDs aren't in the users table — so route
        // the FK accordingly.
        $user = Auth::guard('web')->user() ?? Auth::user();
        $staff = Auth::guard('staff')->user();

        $attachment = Attachment::create([
            'entity_type' => $validated['entity_type'] ?? null,
            'entity_id' => $validated['entity_id'] ?? null,
            'url' => Storage::url($path),
            'file_name' => $file->getClientOriginalName(),
            'file_size' => $file->getSize(),
            'file_type' => $file->getMimeType(),
            'created_by_id' => $user?->id,
            'created_by_staff_id' => $user ? null : ($staff?->id),
        ]);

        return response()->json([
            'attachment' => $attachment,
            'url' => $attachment->url,
        ], 201);
    }

    /**
     * List attachments filtered by entity_type and entity_id
     */
    public function attachments(Request $request)
    {
        $query = Attachment::query();

        if ($request->has('entity_type')) {
            $query->where('entity_type', $request->entity_type);
        }

        if ($request->has('entity_id')) {
            $query->where('entity_id', $request->entity_id);
        }

        $attachments = $query->orderBy('created_at', 'desc')->paginate(50);

        return response()->json($attachments);
    }

    /**
     * Delete an attachment by id.
     */
    public function destroy(Request $request, $id)
    {
        $attachment = Attachment::findOrFail($id);

        if ($attachment->url) {
            $relative = ltrim(str_replace('/storage/', '', $attachment->url), '/');
            Storage::disk('public')->delete($relative);
        }

        $attachment->delete();

        return response()->json(['message' => 'Attachment deleted']);
    }
}
