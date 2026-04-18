<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use Illuminate\Http\Request;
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
            'file' => 'required|file|mimes:jpeg,png,jpg,pdf|max:10240', // 10MB max
            'entity_type' => 'nullable|string',
            'entity_id' => 'nullable|integer',
        ]);

        $file = $validated['file'];
        $fileName = time() . '_' . $file->getClientOriginalName();

        $path = $file->storeAs('uploads', $fileName, 'public');

        $attachment = Attachment::create([
            'file_path' => $path,
            'file_name' => $file->getClientOriginalName(),
            'file_size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
            'entity_type' => $validated['entity_type'] ?? null,
            'entity_id' => $validated['entity_id'] ?? null,
            'uploaded_by' => auth()->id(),
        ]);

        return response()->json([
            'attachment' => $attachment,
            'url' => Storage::url($path),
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

        $attachments = $query->orderBy('created_at', 'desc')
            ->with('uploadedByUser')
            ->paginate(50);

        return response()->json($attachments);
    }
}
