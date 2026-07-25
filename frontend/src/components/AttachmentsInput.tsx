import { useEffect, useRef, useState } from 'react';
import { Paperclip, Upload, Loader2, File as FileIcon, Image as ImageIcon, X, ExternalLink } from 'lucide-react';
import { toast } from 'sonner';
import api, { resolveFileUrl } from '@/lib/api';

interface Attachment {
  id: number;
  url: string;
  file_name: string;
  file_size?: number;
  file_type?: string;
}

interface Props {
  entityType: string;
  entityId?: string | number | null;
  pendingFiles: File[];
  onPendingChange: (files: File[]) => void;
}

const ACCEPT = '.pdf,.heic,.heif,image/*';

/**
 * iPhones hand over HEIC/HEIF, which browsers can't display and the server
 * (GD, no libheif) can't convert. Convert to JPEG in the browser before upload
 * so every stored image is viewable everywhere. The heic2any WASM is imported
 * lazily so it only loads when someone actually attaches a HEIC.
 */
async function normaliseHeic(file: File): Promise<File> {
  const isHeic =
    /image\/hei[cf]/i.test(file.type) || /\.hei[cf]$/i.test(file.name);
  if (!isHeic) return file;
  try {
    const heic2any = (await import('heic2any')).default;
    const out = await heic2any({ blob: file, toType: 'image/jpeg', quality: 0.9 });
    const blob = Array.isArray(out) ? out[0] : out;
    const newName = file.name.replace(/\.hei[cf]$/i, '.jpg') || 'image.jpg';
    return new File([blob], newName, { type: 'image/jpeg', lastModified: Date.now() });
  } catch {
    // Conversion failed — keep the original so the attachment isn't lost.
    toast.error(`Couldn't convert ${file.name} to JPEG; attaching original`);
    return file;
  }
}

export default function AttachmentsInput({ entityType, entityId, pendingFiles, onPendingChange }: Props) {
  const [existing, setExisting] = useState<Attachment[]>([]);
  const [deletingId, setDeletingId] = useState<number | null>(null);
  const [converting, setConverting] = useState(false);
  const inputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    if (entityId == null || entityId === '') {
      setExisting([]);
      return;
    }
    loadExisting();
  }, [entityType, entityId]);

  async function loadExisting() {
    try {
      const res = await api.get('/attachments', {
        params: { entity_type: entityType, entity_id: entityId },
      });
      const payload = res.data?.data ?? res.data;
      setExisting(Array.isArray(payload) ? payload : []);
    } catch {
      /* silent */
    }
  }

  async function handlePick(e: React.ChangeEvent<HTMLInputElement>) {
    const picked = Array.from(e.target.files ?? []);
    e.target.value = '';
    if (picked.length === 0) return;
    const hasHeic = picked.some((f) => /image\/hei[cf]/i.test(f.type) || /\.hei[cf]$/i.test(f.name));
    if (hasHeic) setConverting(true);
    try {
      const normalised = await Promise.all(picked.map(normaliseHeic));
      onPendingChange([...pendingFiles, ...normalised]);
    } finally {
      setConverting(false);
    }
  }

  function removePending(idx: number) {
    onPendingChange(pendingFiles.filter((_, i) => i !== idx));
  }

  async function removeExisting(id: number) {
    if (!confirm('Remove this attachment?')) return;
    try {
      setDeletingId(id);
      await api.delete(`/attachments/${id}`);
      setExisting((prev) => prev.filter((f) => f.id !== id));
      toast.success('Attachment removed');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to remove');
    } finally {
      setDeletingId(null);
    }
  }

  const hasAny = existing.length > 0 || pendingFiles.length > 0;

  return (
    <div className="space-y-2">
      <div className="flex items-center justify-between">
        <span className="text-sm font-medium flex items-center gap-1">
          <Paperclip className="h-4 w-4" /> Attachments
          {hasAny && (
            <span className="text-xs text-muted-foreground">
              ({existing.length + pendingFiles.length})
            </span>
          )}
        </span>
        <input
          ref={inputRef}
          type="file"
          accept={ACCEPT}
          multiple
          onChange={handlePick}
          className="hidden"
        />
        <button
          type="button"
          onClick={() => inputRef.current?.click()}
          disabled={converting}
          className="flex items-center gap-1 rounded-md border px-2 py-1 text-xs hover:bg-muted/50 disabled:opacity-50"
        >
          {converting ? (
            <>
              <Loader2 className="h-3.5 w-3.5 animate-spin" /> Converting…
            </>
          ) : (
            <>
              <Upload className="h-3.5 w-3.5" /> Attach file
            </>
          )}
        </button>
      </div>

      {!hasAny && (
        <p className="text-xs text-muted-foreground">No attachments yet.</p>
      )}

      {existing.length > 0 && (
        <ul className="divide-y rounded-md border">
          {existing.map((f) => {
            const isImage = (f.file_type ?? '').startsWith('image/');
            return (
              <li key={f.id} className="flex items-center gap-2 px-2 py-1.5 text-sm">
                {isImage ? (
                  <ImageIcon className="h-4 w-4 shrink-0 text-blue-500" />
                ) : (
                  <FileIcon className="h-4 w-4 shrink-0 text-muted-foreground" />
                )}
                <a
                  href={resolveFileUrl(f.url)}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="truncate flex-1 hover:text-primary"
                >
                  {f.file_name}
                </a>
                <a
                  href={resolveFileUrl(f.url)}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="text-muted-foreground hover:text-primary"
                  title="Open"
                >
                  <ExternalLink className="h-3.5 w-3.5" />
                </a>
                <button
                  type="button"
                  onClick={() => removeExisting(f.id)}
                  disabled={deletingId === f.id}
                  className="text-muted-foreground hover:text-red-600 disabled:opacity-50"
                  title="Remove"
                >
                  {deletingId === f.id ? (
                    <Loader2 className="h-3.5 w-3.5 animate-spin" />
                  ) : (
                    <X className="h-3.5 w-3.5" />
                  )}
                </button>
              </li>
            );
          })}
        </ul>
      )}

      {pendingFiles.length > 0 && (
        <ul className="divide-y rounded-md border border-dashed bg-muted/30">
          {pendingFiles.map((f, i) => (
            <li key={i} className="flex items-center gap-2 px-2 py-1.5 text-sm">
              {f.type.startsWith('image/') ? (
                <ImageIcon className="h-4 w-4 shrink-0 text-blue-500" />
              ) : (
                <FileIcon className="h-4 w-4 shrink-0 text-muted-foreground" />
              )}
              <span className="truncate flex-1">{f.name}</span>
              <span className="shrink-0 text-[10px] text-muted-foreground">
                {Math.round(f.size / 1024)} KB
              </span>
              <span className="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-700">
                Pending
              </span>
              <button
                type="button"
                onClick={() => removePending(i)}
                className="text-muted-foreground hover:text-red-600"
                title="Remove"
              >
                <X className="h-3.5 w-3.5" />
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

export async function uploadPendingAttachments(
  entityType: string,
  entityId: string | number,
  files: File[],
): Promise<void> {
  if (files.length === 0) return;
  for (const file of files) {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('entity_type', entityType);
    fd.append('entity_id', String(entityId));
    await api.post('/upload', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
  }
}
