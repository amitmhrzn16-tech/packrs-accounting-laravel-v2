import { useEffect, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import { MessageCircle, X, Send, Loader2, Users } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';

interface ChatMessage {
  id: number;
  sender_id: string;
  company_id?: string;
  message: string;
  created_at: string;
  sender?: { id: string; name: string };
}

export default function ChatWidget() {
  const { companyId } = useParams<{ companyId?: string }>();
  const [open, setOpen] = useState(false);
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [draft, setDraft] = useState('');
  const [loading, setLoading] = useState(false);
  const [sending, setSending] = useState(false);
  const scrollRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!companyId || !open) return;
    let cancelled = false;
    async function load() {
      try {
        const res = await api.get(`/chat/channel/${companyId}`);
        if (cancelled) return;
        const payload = res.data?.data ?? res.data;
        setMessages(Array.isArray(payload) ? payload : []);
      } catch {
        // silently ignore — chat is optional
      } finally {
        setLoading(false);
      }
    }
    setLoading(true);
    load();
    const interval = setInterval(load, 5000);
    return () => {
      cancelled = true;
      clearInterval(interval);
    };
  }, [companyId, open]);

  useEffect(() => {
    if (open && scrollRef.current) {
      scrollRef.current.scrollTop = scrollRef.current.scrollHeight;
    }
  }, [messages, open]);

  async function submit() {
    if (!companyId || !draft.trim() || sending) return;
    const body = draft.trim();
    setDraft('');
    try {
      setSending(true);
      const res = await api.post(`/chat/channel/${companyId}`, {
        message: body,
      });
      setMessages((prev) => [...prev, res.data]);
    } catch (err: any) {
      setDraft(body);
      toast.error(err?.response?.data?.message || 'Failed to send');
    } finally {
      setSending(false);
    }
  }

  function formatTime(iso: string) {
    try {
      return new Date(iso).toLocaleString([], {
        hour: '2-digit',
        minute: '2-digit',
      });
    } catch {
      return '';
    }
  }

  if (!companyId) return null;

  return (
    <>
      <button
        onClick={() => setOpen((o) => !o)}
        className="fixed bottom-6 right-6 z-40 flex h-14 w-14 items-center justify-center rounded-full bg-primary text-primary-foreground shadow-lg hover:opacity-90 transition"
        title="Company chat"
      >
        {open ? <X className="h-6 w-6" /> : <MessageCircle className="h-6 w-6" />}
      </button>

      {open && (
        <div className="fixed bottom-24 right-6 z-40 w-96 max-w-[calc(100vw-3rem)] flex flex-col rounded-lg border border-border bg-card shadow-2xl">
          <div className="flex items-center justify-between border-b px-4 py-3">
            <div className="flex items-center gap-2">
              <Users className="h-4 w-4 text-primary" />
              <span className="text-sm font-semibold">Company Chat</span>
            </div>
            <button aria-label="Close"
              onClick={() => setOpen(false)}
              className="tap text-muted-foreground hover:text-foreground"
            >
              <X className="h-4 w-4" />
            </button>
          </div>

          <div
            ref={scrollRef}
            className="h-80 overflow-y-auto space-y-3 px-4 py-3"
          >
            {loading && messages.length === 0 ? (
              <div className="flex items-center justify-center h-full">
                <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
              </div>
            ) : messages.length === 0 ? (
              <p className="flex items-center justify-center h-full text-sm text-muted-foreground">
                No messages yet. Say hi!
              </p>
            ) : (
              messages.map((m) => (
                <div key={m.id} className="flex flex-col">
                  <div className="flex items-baseline gap-2">
                    <span className="text-xs font-semibold text-primary truncate">
                      {m.sender?.name ?? 'Unknown'}
                    </span>
                    <span className="text-[10px] text-muted-foreground">{formatTime(m.created_at)}</span>
                  </div>
                  <p className="text-sm whitespace-pre-wrap break-words mt-0.5">{m.message}</p>
                </div>
              ))
            )}
          </div>

          <div className="border-t p-2">
            <div className="flex gap-2">
              <textarea
                value={draft}
                onChange={(e) => setDraft(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    submit();
                  }
                }}
                rows={1}
                placeholder="Type a message…"
                className="flex-1 resize-none rounded border border-input bg-background px-2 py-1 text-sm focus:border-primary focus:outline-none max-h-24"
              />
              <button
                onClick={submit}
                disabled={!draft.trim() || sending}
                className="flex items-center justify-center rounded bg-primary px-3 text-primary-foreground hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {sending ? <Loader2 className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
              </button>
            </div>
          </div>
        </div>
      )}
    </>
  );
}
