import { useEffect, useRef, useState } from 'react';
import { Paperclip, Upload, Loader2, File as FileIcon, Image as ImageIcon, X } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { convertHeicToJpeg, isHeic, IMAGE_UPLOAD_ACCEPT } from '@/lib/heic';
import { useViewableFile } from '@/hooks/use-viewable-file';

interface Attachment {
  id: number;
  entity_type?: string;
  entity_id?: string;
  url: string;
  file_name: string;
  file_size?: number;
  file_type?: string;
  created_at?: string;
}

interface Props {
  entityType: string;
  entityId: string | number;
  /** Compact badge/icon instead of full UI. Useful inside table rows. */
  compact?: boolean;
}

export default function AttachmentManager({ entityType, entityId, compact }: Props) {
  const [files, setFiles] = useState<Attachment[]>([]);
  const [uploading, setUploading] = useState(false);
  const [open, setOpen] = useState(false);
  const inputRef = useRef<HTMLInputElement>(null);
  const panelRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    load();
  }, [entityType, entityId]);

  useEffect(() => {
    if (!open) return;
    const handler = (e: MouseEvent) => {
      if (panelRef.current && !panelRef.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', handler);
    return () => document.removeEventListener('mousedown', handler);
  }, [open]);

  async function load() {
    try {
      const res = await api.get('/attachments', {
        params: { entity_type: entityType, entity_id: entityId },
      });
      const payload = res.data?.data ?? res.data;
      setFiles(Array.isArray(payload) ? payload : []);
    } catch {
      // silent
    }
  }

  async function handlePick(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    if (!file) return;
    await upload(file);
    e.target.value = '';
  }

  async function upload(rawFile: File) {
    try {
      setUploading(true);
      const file = isHeic(rawFile) ? await convertHeicToJpeg(rawFile) : rawFile;
      const formData = new FormData();
      formData.append('file', file);
      formData.append('entity_type', entityType);
      formData.append('entity_id', String(entityId));
      await api.post('/upload', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
      toast.success('File uploaded');
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Upload failed');
    } finally {
      setUploading(false);
    }
  }

  if (compact) {
    return (
      <div className="relative inline-block">
        <button
          type="button"
          onClick={(e) => {
            e.stopPropagation();
            setOpen((o) => !o);
          }}
          className="relative p-3 text-muted-foreground hover:text-primary transition-colors sm:p-1"
          title={`${files.length} file${files.length === 1 ? '' : 's'}`}
        >
          <Paperclip className="h-4 w-4" />
          {files.length > 0 && (
            <span className="absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[9px] font-bold text-primary-foreground">
              {files.length}
            </span>
          )}
        </button>
        {open && (
          <div
            ref={panelRef}
            className="fixed inset-x-4 bottom-4 z-40 rounded-lg border bg-card shadow-lg sm:absolute sm:inset-x-auto sm:bottom-auto sm:right-0 sm:top-7 sm:w-72"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b px-3 py-2">
              <span className="text-sm font-semibold">Attachments</span>
              <button aria-label="Close"
                onClick={() => setOpen(false)}
                className="tap text-muted-foreground hover:text-foreground"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
            <FileList files={files} />
            <div className="border-t p-2">
              <input
                ref={inputRef}
                type="file"
                accept={IMAGE_UPLOAD_ACCEPT}
                onChange={handlePick}
                disabled={uploading}
                className="hidden"
              />
              <button
                onClick={() => inputRef.current?.click()}
                disabled={uploading}
                className="tap flex w-full items-center justify-center gap-2 rounded-md bg-primary px-3 py-2 text-xs font-semibold text-primary-foreground hover:opacity-90 disabled:opacity-50"
              >
                {uploading ? (
                  <Loader2 className="h-3.5 w-3.5 animate-spin" />
                ) : (
                  <Upload className="h-3.5 w-3.5" />
                )}
                {uploading ? 'Uploading...' : 'Attach file'}
              </button>
            </div>
          </div>
        )}
      </div>
    );
  }

  return (
    <div className="space-y-2">
      <div className="flex items-center justify-between">
        <span className="text-sm font-medium flex items-center gap-1">
          <Paperclip className="h-4 w-4" /> Attachments
          {files.length > 0 && (
            <span className="text-xs text-muted-foreground">({files.length})</span>
          )}
        </span>
        <input
          ref={inputRef}
          type="file"
          accept={IMAGE_UPLOAD_ACCEPT}
          onChange={handlePick}
          disabled={uploading}
          className="hidden"
        />
        <button
          type="button"
          onClick={() => inputRef.current?.click()}
          disabled={uploading}
          className="tap flex items-center gap-1 rounded-md border px-2 py-1 text-xs hover:bg-muted/50 disabled:opacity-50"
        >
          {uploading ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Upload className="h-3.5 w-3.5" />}
          {uploading ? 'Uploading...' : 'Attach'}
        </button>
      </div>
      <FileList files={files} />
    </div>
  );
}

/**
 * One attached file. Split out so it can hold the decode state a stored HEIC
 * needs — hooks can't be called inside a .map().
 */
function ManagedFileRow({ f }: { f: Attachment }) {
  const isImage = (f.file_type ?? '').startsWith('image/');
  const { url, converting, failed } = useViewableFile(f.url, f.file_type, f.file_name);

  return (
    <li className="p-2">
      <a
        href={url}
        target="_blank"
        rel="noopener noreferrer"
        className="flex items-center gap-2 text-sm hover:text-primary"
        title={failed ? "This iPhone photo couldn't be converted — it will download instead" : undefined}
      >
        {converting ? (
          <Loader2 className="h-4 w-4 shrink-0 animate-spin text-blue-500" />
        ) : isImage ? (
          <ImageIcon className="h-4 w-4 shrink-0 text-blue-500" />
        ) : (
          <FileIcon className="h-4 w-4 shrink-0 text-muted-foreground" />
        )}
        <span className="truncate">{f.file_name}</span>
        {converting && <span className="shrink-0 text-xs text-muted-foreground">converting…</span>}
        {f.file_size ? (
          <span className="ml-auto shrink-0 text-[10px] text-muted-foreground">
            {Math.round(f.file_size / 1024)} KB
          </span>
        ) : null}
      </a>
    </li>
  );
}

function FileList({ files }: { files: Attachment[] }) {
  if (files.length === 0) {
    return (
      <div className="p-3 text-center text-xs text-muted-foreground">
        No attachments yet.
      </div>
    );
  }
  return (
    <ul className="max-h-48 overflow-y-auto divide-y">
      {files.map((f) => <ManagedFileRow key={f.id} f={f} />)}
    </ul>
  );
}
