import { useEffect, useState } from 'react';
import { Paperclip, File as FileIcon, Image as ImageIcon, ExternalLink, Loader2 } from 'lucide-react';
import api from '@/lib/api';
import { useViewableFile } from '@/hooks/use-viewable-file';

interface Attachment {
  id: number;
  url: string;
  file_name: string;
  file_size?: number;
  file_type?: string;
}

/**
 * One row. Split out of the list so it can hold the conversion state a HEIC
 * needs — hooks can't be called inside a .map().
 */
function AttachmentRow({ f }: { f: Attachment }) {
  const isImage = (f.file_type ?? '').startsWith('image/');
  const { url, converting, failed } = useViewableFile(f.url, f.file_type, f.file_name);

  return (
    <li className="flex items-center gap-2 px-2 py-1.5 text-xs">
      {converting ? (
        <Loader2 className="h-4 w-4 shrink-0 animate-spin text-blue-500" />
      ) : isImage ? (
        <ImageIcon className="h-4 w-4 shrink-0 text-blue-500" />
      ) : (
        <FileIcon className="h-4 w-4 shrink-0 text-muted-foreground" />
      )}
      <a
        href={url}
        target="_blank"
        rel="noopener noreferrer"
        className="truncate flex-1 hover:text-primary"
        title={failed ? "This iPhone photo couldn't be converted — it will download instead" : f.file_name}
      >
        {f.file_name}
        {converting && <span className="ml-1 text-muted-foreground">converting…</span>}
      </a>
      {f.file_size != null && (
        <span className="shrink-0 text-[10px] text-muted-foreground">
          {Math.round(Number(f.file_size) / 1024)} KB
        </span>
      )}
      <a
        href={url}
        target="_blank"
        rel="noopener noreferrer"
        className="text-muted-foreground hover:text-primary"
        title="Open"
      >
        <ExternalLink className="h-3.5 w-3.5" />
      </a>
    </li>
  );
}

interface Props {
  entityType: string;
  entityId: string | number | null | undefined;
  emptyText?: string;
  className?: string;
}

/**
 * Read-only attachment viewer — used by approval/review screens to show
 * what the submitter attached without exposing upload/delete controls.
 */
export default function AttachmentsList({ entityType, entityId, emptyText, className }: Props) {
  const [items, setItems] = useState<Attachment[]>([]);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (entityId == null || entityId === '') {
      setItems([]);
      return;
    }
    let cancelled = false;
    (async () => {
      try {
        setLoading(true);
        const res = await api.get('/attachments', {
          params: { entity_type: entityType, entity_id: entityId },
          _skipAuthRedirect: true,
        } as any);
        if (cancelled) return;
        const payload = res.data?.data ?? res.data;
        setItems(Array.isArray(payload) ? payload : []);
      } catch {
        if (!cancelled) setItems([]);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [entityType, entityId]);

  if (loading) {
    return (
      <div className={className}>
        <div className="flex items-center gap-2 text-xs text-muted-foreground">
          <Loader2 className="h-3.5 w-3.5 animate-spin" /> Loading attachments…
        </div>
      </div>
    );
  }

  if (items.length === 0) {
    if (!emptyText) return null;
    return (
      <div className={className}>
        <p className="text-xs text-muted-foreground">{emptyText}</p>
      </div>
    );
  }

  return (
    <div className={className}>
      <div className="mb-1.5 flex items-center gap-1 text-xs font-medium text-muted-foreground">
        <Paperclip className="h-3.5 w-3.5" />
        Attachments ({items.length})
      </div>
      <ul className="divide-y rounded-md border">
        {items.map((f) => <AttachmentRow key={f.id} f={f} />)}
      </ul>
    </div>
  );
}
