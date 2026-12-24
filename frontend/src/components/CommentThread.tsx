import { useEffect, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import { MessageSquare, X, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';

interface Comment {
  id: number;
  transaction_id: number;
  user_id: string;
  comment: string;
  created_at: string;
  user?: { id: string; name: string };
}

interface Props {
  transactionId: number | string;
  initialCount?: number;
  onCountChange?: (count: number) => void;
}

export default function CommentThread({ transactionId, initialCount = 0, onCountChange }: Props) {
  const { companyId } = useParams<{ companyId: string }>();
  const [open, setOpen] = useState(false);
  const [comments, setComments] = useState<Comment[]>([]);
  const [draft, setDraft] = useState('');
  const [loading, setLoading] = useState(false);
  const [count, setCount] = useState(initialCount);
  const panelRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    setCount(initialCount);
  }, [initialCount]);

  useEffect(() => {
    if (!open) return;
    let cancelled = false;

    const load = async () => {
      try {
        const res = await api.get(`/companies/${companyId}/transactions/${transactionId}/comments`);
        if (cancelled) return;
        const payload = res.data?.data ?? res.data;
        const list: Comment[] = Array.isArray(payload) ? payload : [];
        setComments(list.slice().reverse()); // oldest first for chat-style
        setCount(list.length);
        onCountChange?.(list.length);
      } catch {
        // ignore — dropdown will show empty or stale list
      }
    };

    load();
    const interval = setInterval(load, 5000);
    return () => {
      cancelled = true;
      clearInterval(interval);
    };
  }, [open, transactionId]);

  useEffect(() => {
    if (!open) return;
    const handler = (e: MouseEvent) => {
      if (panelRef.current && !panelRef.current.contains(e.target as Node)) {
        setOpen(false);
      }
    };
    document.addEventListener('mousedown', handler);
    return () => document.removeEventListener('mousedown', handler);
  }, [open]);

  async function submit() {
    if (!draft.trim() || loading) return;
    setLoading(true);
    const content = draft.trim();
    setDraft('');
    try {
      const res = await api.post(`/companies/${companyId}/transactions/${transactionId}/comments`, { comment: content });
      const newComment: Comment = res.data;
      setComments((prev) => {
        const next = [...prev, newComment];
        setCount(next.length);
        onCountChange?.(next.length);
        return next;
      });
    } catch (err: any) {
      setDraft(content);
      toast.error(err?.response?.data?.message || 'Failed to post comment');
    } finally {
      setLoading(false);
    }
  }

  function formatTime(iso: string) {
    try {
      return new Date(iso).toLocaleString([], {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
      });
    } catch {
      return '';
    }
  }

  return (
    <div className="relative inline-block">
      <button
        type="button"
        onClick={(e) => {
          e.stopPropagation();
          setOpen((o) => !o);
        }}
        className="tap relative p-1 text-muted-foreground hover:text-primary transition-colors"
        title="Comments"
      >
        <MessageSquare className="h-4 w-4" />
        {count > 0 && (
          <span className="absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[9px] font-bold text-primary-foreground">
            {count}
          </span>
        )}
      </button>

      {open && (
        <div
          ref={panelRef}
          className="absolute right-0 top-7 z-40 w-80 max-w-[calc(100vw-2rem)] rounded-lg border border-border bg-card shadow-xl max-sm:fixed max-sm:inset-x-4 max-sm:top-24 max-sm:w-auto"
          onClick={(e) => e.stopPropagation()}
        >
          <div className="flex items-center justify-between border-b px-3 py-2">
            <span className="text-sm font-semibold">Comments</span>
            <button
              onClick={() => setOpen(false)}
              className="tap text-muted-foreground hover:text-foreground"
              aria-label="Close"
            >
              <X className="h-4 w-4" />
            </button>
          </div>
          <div className="max-h-64 space-y-2 overflow-y-auto p-3">
            {comments.length === 0 ? (
              <div className="py-4 text-center text-xs text-muted-foreground">
                No comments yet.
              </div>
            ) : (
              comments.map((c) => (
                <div key={c.id} className="rounded-md bg-muted/50 p-2">
                  <div className="flex items-baseline justify-between gap-2">
                    <span className="text-xs font-semibold text-primary truncate">
                      {c.user?.name || 'Unknown user'}
                    </span>
                    <span className="text-[10px] text-muted-foreground shrink-0">
                      {formatTime(c.created_at)}
                    </span>
                  </div>
                  <div className="mt-1 whitespace-pre-wrap text-xs">{c.comment}</div>
                </div>
              ))
            )}
          </div>
          <div className="border-t p-2">
            <textarea
              value={draft}
              onChange={(e) => setDraft(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter' && !e.shiftKey) {
                  e.preventDefault();
                  submit();
                }
              }}
              rows={2}
              placeholder="Add a comment…"
              className="w-full resize-none rounded border border-input bg-background px-2 py-1 text-xs focus:border-primary focus:outline-none"
            />
            <div className="mt-1 flex justify-end">
              <button
                onClick={submit}
                disabled={!draft.trim() || loading}
                className="tap flex items-center gap-1 rounded bg-primary px-3 py-1 text-xs font-semibold text-primary-foreground hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {loading && <Loader2 className="h-3 w-3 animate-spin" />}
                Post
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
