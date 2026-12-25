"use client";

import { useState, useRef, useCallback, useEffect } from "react";
import { createPortal } from "react-dom";
import {
  Paperclip,
  X,
  Upload,
  FileText,
  Image as ImageIcon,
  Loader2,
  Eye,
  Trash2,
  Plus,
} from "lucide-react";
import { convertHeicToJpeg, isHeic } from "@/lib/heic";

// ─── Types ──────────────────────────────────────────────────

export interface AttachmentRecord {
  id: string;
  entityType: string;
  entityId: string;
  url: string;
  fileName: string;
  fileSize: number;
  fileType: string;
  createdAt: string;
  createdBy?: { name: string };
}

interface MultiFileUploadProps {
  entityType: string;
  entityId: string | null; // null when creating new entry (not yet saved)
  onAttachmentsChange?: (attachments: AttachmentRecord[]) => void;
  onPendingChange?: (pending: PendingUpload[]) => void; // report pending uploads to parent
  maxFiles?: number;
  maxSizeMB?: number;
  accept?: string;
  label?: string;
  compact?: boolean; // smaller layout for table rows
}

// Pending upload before entity is created
export interface PendingUpload {
  tempId: string;
  url: string;
  fileName: string;
  fileSize: number;
  fileType: string;
}

// ─── Main Component ─────────────────────────────────────────

export function MultiFileUpload({
  entityType,
  entityId,
  onAttachmentsChange,
  onPendingChange,
  maxFiles = 10,
  maxSizeMB = 10,
  accept = ".pdf,.jpg,.jpeg,.png,.webp,.heic,.heif",
  label = "Attachments",
  compact = false,
}: MultiFileUploadProps) {
  const [attachments, setAttachments] = useState<AttachmentRecord[]>([]);
  const [pendingUploads, setPendingUploads] = useState<PendingUpload[]>([]);
  const [uploading, setUploading] = useState(false);
  const [error, setError] = useState("");
  const [viewUrl, setViewUrl] = useState<string | null>(null);
  const inputRef = useRef<HTMLInputElement>(null);

  // Fetch existing attachments when entityId is available
  useEffect(() => {
    if (entityId) {
      fetchAttachments();
    }
  }, [entityId, entityType]);

  async function fetchAttachments() {
    if (!entityId) return;
    try {
      const res = await fetch(
        `/api/attachments?entityType=${entityType}&entityId=${entityId}`
      );
      if (res.ok) {
        const data = await res.json();
        setAttachments(data);
        onAttachmentsChange?.(data);
      }
    } catch {
      // silently fail
    }
  }

  const totalCount = attachments.length + pendingUploads.length;

  async function handleFiles(e: React.ChangeEvent<HTMLInputElement>) {
    const files = e.target.files;
    if (!files || files.length === 0) return;

    setError("");

    const remaining = maxFiles - totalCount;
    if (remaining <= 0) {
      setError(`Maximum ${maxFiles} files allowed`);
      return;
    }

    const filesToUpload = Array.from(files).slice(0, remaining);
    if (filesToUpload.length < files.length) {
      setError(`Only ${remaining} more file(s) allowed. Some were skipped.`);
    }

    setUploading(true);

    for (const rawFile of filesToUpload) {
      // iPhone HEIC → JPEG in the browser (server can't decode HEIC).
      const file = isHeic(rawFile) ? await convertHeicToJpeg(rawFile) : rawFile;
      if (file.size > maxSizeMB * 1024 * 1024) {
        setError(`"${file.name}" is too large (max ${maxSizeMB}MB). Skipped.`);
        continue;
      }

      try {
        // Upload the physical file
        const formData = new FormData();
        formData.append("file", file);
        const uploadRes = await fetch("/api/upload", {
          method: "POST",
          body: formData,
        });
        if (!uploadRes.ok) {
          const err = await uploadRes.json().catch(() => ({}));
          throw new Error(err.error || "Upload failed");
        }
        const uploadData = await uploadRes.json();

        if (entityId) {
          // Entity already exists — create attachment record immediately
          const attachRes = await fetch("/api/attachments", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
              entityType,
              entityId,
              url: uploadData.url,
              fileName: file.name,
              fileSize: file.size,
              fileType: file.type,
            }),
          });
          if (attachRes.ok) {
            const newAttachment = await attachRes.json();
            setAttachments((prev) => {
              const updated = [...prev, newAttachment];
              onAttachmentsChange?.(updated);
              return updated;
            });
          }
        } else {
          // Entity not yet created — store as pending
          const pending: PendingUpload = {
            tempId: `temp-${Date.now()}-${Math.random().toString(36).slice(2)}`,
            url: uploadData.url,
            fileName: file.name,
            fileSize: file.size,
            fileType: file.type,
          };
          setPendingUploads((prev) => {
            const updated = [...prev, pending];
            onPendingChange?.(updated);
            return updated;
          });
        }
      } catch (err: any) {
        setError(err.message || `Failed to upload ${file.name}`);
      }
    }

    setUploading(false);
    if (inputRef.current) inputRef.current.value = "";
  }

  async function handleDelete(attachmentId: string) {
    try {
      const res = await fetch(`/api/attachments?id=${attachmentId}`, {
        method: "DELETE",
      });
      if (res.ok) {
        setAttachments((prev) => {
          const updated = prev.filter((a) => a.id !== attachmentId);
          onAttachmentsChange?.(updated);
          return updated;
        });
      }
    } catch {
      setError("Failed to delete attachment");
    }
  }

  function handleDeletePending(tempId: string) {
    setPendingUploads((prev) => {
      const updated = prev.filter((p) => p.tempId !== tempId);
      onPendingChange?.(updated);
      return updated;
    });
  }

  const allItems = [
    ...attachments.map((a) => ({
      id: a.id,
      url: a.url,
      fileName: a.fileName,
      fileType: a.fileType,
      isPending: false,
    })),
    ...pendingUploads.map((p) => ({
      id: p.tempId,
      url: p.url,
      fileName: p.fileName,
      fileType: p.fileType,
      isPending: true,
    })),
  ];

  return (
    <div>
      <label className="text-sm font-medium">{label}</label>
      <div className="mt-1 space-y-2">
        {/* File list */}
        {allItems.length > 0 && (
          <div className="space-y-1">
            {allItems.map((item) => {
              const isPdf = item.url.toLowerCase().endsWith(".pdf");
              const isImage = /\.(jpg|jpeg|png|webp|gif)$/i.test(item.url);
              const Icon = isPdf ? FileText : ImageIcon;

              return (
                <div
                  key={item.id}
                  className="flex items-center gap-2 rounded-md border bg-muted/30 px-2 py-1.5 group"
                >
                  {/* Thumbnail for images */}
                  {isImage ? (
                    <img
                      src={item.url}
                      alt={item.fileName}
                      className="h-8 w-8 rounded object-cover shrink-0 border"
                    />
                  ) : (
                    <div className="h-8 w-8 rounded bg-red-50 flex items-center justify-center shrink-0 border">
                      <Icon className="h-4 w-4 text-red-500" />
                    </div>
                  )}

                  <span className="text-sm truncate flex-1" title={item.fileName}>
                    {item.fileName}
                  </span>

                  {item.isPending && (
                    <span className="text-[10px] text-amber-600 bg-amber-50 px-1.5 py-0.5 rounded">
                      Unsaved
                    </span>
                  )}

                  {/* Actions */}
                  <div className="flex items-center gap-1 shrink-0">
                    <button
                      type="button"
                      onClick={() => setViewUrl(item.url)}
                      className="tap p-1 text-blue-500 hover:text-blue-700 hover:bg-blue-50 rounded"
                      title="Preview"
                    >
                      <Eye className="h-3.5 w-3.5" />
                    </button>
                    <button
                      type="button"
                      onClick={() =>
                        item.isPending
                          ? handleDeletePending(item.id)
                          : handleDelete(item.id)
                      }
                      className="tap p-1 text-red-500 hover:text-red-700 hover:bg-red-50 rounded"
                      title="Remove"
                    >
                      <Trash2 className="h-3.5 w-3.5" />
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
        )}

        {/* Upload button */}
        {totalCount < maxFiles && (
          <label className="flex items-center gap-2 rounded-md border border-dashed px-3 py-2 cursor-pointer hover:bg-muted/30 transition-colors">
            {uploading ? (
              <Loader2 className="h-4 w-4 animate-spin text-muted-foreground" />
            ) : (
              <Plus className="h-4 w-4 text-muted-foreground" />
            )}
            <span className="text-sm text-muted-foreground">
              {uploading
                ? "Uploading..."
                : allItems.length === 0
                ? "Click to attach files (PDF, images)"
                : "Add more files"}
            </span>
            <input
              ref={inputRef}
              type="file"
              accept={accept}
              multiple
              className="hidden"
              onChange={handleFiles}
              disabled={uploading}
            />
          </label>
        )}

        {/* Counter */}
        {allItems.length > 0 && (
          <p className="text-xs text-muted-foreground">
            {allItems.length} / {maxFiles} file{maxFiles !== 1 ? "s" : ""}
          </p>
        )}

        {error && <p className="text-xs text-red-500">{error}</p>}
      </div>

      {/* Viewer modal — portal to body so it escapes Dialog overlays */}
      {viewUrl &&
        typeof document !== "undefined" &&
        createPortal(
          <AttachmentViewerModal url={viewUrl} onClose={() => setViewUrl(null)} />,
          document.body
        )}
    </div>
  );
}

// ─── Multi Attachment Badges (for table display) ────────────

interface MultiAttachmentBadgesProps {
  entityType: string;
  entityId: string;
  attachments?: AttachmentRecord[];
  /** If provided, use this instead of fetching */
  count?: number;
  small?: boolean;
}

export function MultiAttachmentBadges({
  entityType,
  entityId,
  attachments: propAttachments,
  count,
  small,
}: MultiAttachmentBadgesProps) {
  const [attachments, setAttachments] = useState<AttachmentRecord[]>(
    propAttachments || []
  );
  const [loaded, setLoaded] = useState(!!propAttachments);

  useEffect(() => {
    if (propAttachments) {
      setAttachments(propAttachments);
      setLoaded(true);
      return;
    }
    if (!entityId) return;
    fetch(`/api/attachments?entityType=${entityType}&entityId=${entityId}`)
      .then((r) => r.json())
      .then((data) => {
        setAttachments(data);
        setLoaded(true);
      })
      .catch(() => setLoaded(true));
  }, [entityType, entityId, propAttachments]);

  const displayCount = count ?? attachments.length;
  if (!loaded || displayCount === 0) return null;

  const href = attachments.length > 0 ? attachments[0].url : "#";

  return (
    <a
      href={href}
      target="_blank"
      rel="noopener noreferrer"
      onClick={(e) => {
        e.stopPropagation();
        if (attachments.length === 0) e.preventDefault();
      }}
      className={`inline-flex items-center gap-1 rounded-md border px-1.5 py-0.5 text-xs font-medium hover:bg-blue-50 hover:border-blue-300 transition-colors cursor-pointer ${
        small ? "text-[10px]" : ""
      }`}
      title={`${displayCount} attachment${displayCount !== 1 ? "s" : ""}`}
    >
      <Paperclip
        className={`${small ? "h-2.5 w-2.5" : "h-3 w-3"} text-blue-500`}
      />
      <span className="text-blue-600">{displayCount}</span>
    </a>
  );
}

// ─── Viewer Modal ───────────────────────────────────────────

function AttachmentViewerModal({
  url,
  onClose,
}: {
  url: string;
  onClose: () => void;
}) {
  const isPdf = url.toLowerCase().endsWith(".pdf");

  return (
    <div
      className="fixed inset-0 z-[60] flex items-center justify-center bg-black/70"
      onClick={onClose}
    >
      <div
        className="relative max-h-[90vh] max-w-[90vw] bg-white rounded-lg shadow-2xl overflow-hidden"
        onClick={(e) => e.stopPropagation()}
      >
        <div className="flex items-center justify-between bg-gray-100 px-4 py-2 border-b">
          <div className="flex items-center gap-2 text-sm font-medium">
            {isPdf ? (
              <FileText className="h-4 w-4 text-red-500" />
            ) : (
              <ImageIcon className="h-4 w-4 text-blue-500" />
            )}
            <span>{url.split("/").pop()}</span>
          </div>
          <div className="flex items-center gap-2">
            <a
              href={url}
              target="_blank"
              rel="noopener noreferrer"
              className="text-xs px-2 py-1 rounded bg-blue-500 text-white hover:bg-blue-600"
            >
              Open Full
            </a>
            <button aria-label="Close"
              onClick={onClose}
              className="tap rounded p-1 hover:bg-gray-200"
            >
              <X className="h-4 w-4" />
            </button>
          </div>
        </div>
        <div
          className="overflow-auto"
          style={{ maxHeight: "calc(90vh - 48px)", maxWidth: "90vw" }}
        >
          {isPdf ? (
            <iframe
              src={url}
              className="w-full"
              style={{ height: "80vh", minWidth: "600px" }}
            />
          ) : (
            <img
              src={url}
              alt="Attachment"
              className="max-w-full h-auto"
              style={{ maxHeight: "80vh" }}
            />
          )}
        </div>
      </div>
    </div>
  );
}

// ─── Helper: save pending uploads after entity creation ─────

export async function savePendingAttachments(
  entityType: string,
  entityId: string,
  pendingUploads: PendingUpload[]
): Promise<AttachmentRecord[]> {
  if (!pendingUploads || pendingUploads.length === 0) return [];

  const saved: AttachmentRecord[] = [];
  for (const pending of pendingUploads) {
    try {
      const res = await fetch("/api/attachments", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          entityType,
          entityId,
          url: pending.url,
          fileName: pending.fileName,
          fileSize: pending.fileSize,
          fileType: pending.fileType,
        }),
      });
      if (res.ok) {
        const record = await res.json();
        saved.push(record);
      }
    } catch {
      // continue saving the rest
    }
  }
  return saved;
}
