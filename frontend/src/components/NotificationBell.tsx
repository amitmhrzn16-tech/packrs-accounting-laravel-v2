import { useEffect, useRef, useState } from 'react';
import { Bell, X } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';

interface CommentNotification {
  id: number;
  transaction_id: number;
  user_id: string;
  user_name?: string;
  comment: string;
  created_at: string;
  txn_type?: string;
  txn_amount?: number;
  txn_particulars?: string | null;
  txn_date?: string;
  company_id?: string;
  company_name?: string;
}

const STORAGE_KEY = 'packrs:last-seen-comment';

export default function NotificationBell() {
  const navigate = useNavigate();
  const [open, setOpen] = useState(false);
  const [all, setAll] = useState<CommentNotification[]>([]);
  const [unreadCount, setUnreadCount] = useState(0);
  const [lastSeen, setLastSeen] = useState('');
  const panelRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    try {
      setLastSeen(localStorage.getItem(STORAGE_KEY) || '');
    } catch {
      // ignore
    }
  }, []);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const res = await api.get('/notifications/comments');
        if (cancelled) return;
        const list: CommentNotification[] = res.data?.notifications ?? [];
        setAll(list);
        const seen = localStorage.getItem(STORAGE_KEY) || '';
        const unread = seen
          ? list.filter((n) => new Date(n.created_at) > new Date(seen)).length
          : list.length;
        setUnreadCount(unread);
      } catch {
        // silently ignore — notifications optional
      }
    }
    load();
    const interval = setInterval(load, 30_000);
    return () => {
      cancelled = true;
      clearInterval(interval);
    };
  }, []);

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

  function markAllRead() {
    const latest = all[0]?.created_at || new Date().toISOString();
    try {
      localStorage.setItem(STORAGE_KEY, latest);
      setLastSeen(latest);
      setUnreadCount(0);
    } catch {
      // ignore
    }
  }

  function goToTransaction(n: CommentNotification) {
    if (!n.company_id) return;
    navigate(`/dashboard/companies/${n.company_id}/transactions`);
    setOpen(false);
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
    <div className="relative">
      <button
        type="button"
        onClick={() => {
          setOpen((o) => !o);
          if (!open) markAllRead();
        }}
        className="tap relative rounded-md p-2 text-muted-foreground hover:bg-accent hover:text-foreground transition-colors"
        title="Notifications"
      >
        <Bell className="h-5 w-5" />
        {unreadCount > 0 && (
          <span className="absolute -top-0.5 -right-0.5 flex h-5 min-w-5 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white">
            {unreadCount > 99 ? '99+' : unreadCount}
          </span>
        )}
      </button>

      {open && (
        <div
          ref={panelRef}
          className="absolute right-0 top-11 z-40 w-96 rounded-lg border border-border bg-card shadow-xl"
        >
          <div className="flex items-center justify-between border-b px-4 py-3">
            <span className="text-sm font-semibold">Notifications</span>
            <button aria-label="Close"
              onClick={() => setOpen(false)}
              className="tap text-muted-foreground hover:text-foreground"
            >
              <X className="h-4 w-4" />
            </button>
          </div>
          <div className="max-h-96 overflow-y-auto">
            {all.length === 0 ? (
              <div className="py-8 text-center text-sm text-muted-foreground">
                No recent activity
              </div>
            ) : (
              <ul className="divide-y">
                {all.map((n) => {
                  const isNew = lastSeen && new Date(n.created_at) > new Date(lastSeen);
                  return (
                    <li
                      key={n.id}
                      onClick={() => goToTransaction(n)}
                      className={`cursor-pointer px-4 py-3 hover:bg-muted/50 ${
                        isNew ? 'bg-blue-50/40' : ''
                      }`}
                    >
                      <div className="flex items-baseline justify-between gap-2">
                        <span className="text-xs font-semibold text-primary truncate">
                          {n.user_name ?? 'Unknown'}
                        </span>
                        <span className="shrink-0 text-[10px] text-muted-foreground">
                          {formatTime(n.created_at)}
                        </span>
                      </div>
                      <p className="mt-1 line-clamp-2 text-sm">{n.comment}</p>
                      <div className="mt-1 flex items-center gap-2 text-[11px] text-muted-foreground">
                        {n.company_name && <span>{n.company_name}</span>}
                        {n.txn_particulars && (
                          <>
                            <span>·</span>
                            <span className="truncate">{n.txn_particulars}</span>
                          </>
                        )}
                        {typeof n.txn_amount === 'number' && (
                          <>
                            <span>·</span>
                            <span
                              className={
                                n.txn_type === 'income' ? 'text-emerald-600' : 'text-red-600'
                              }
                            >
                              {formatCurrency(Number(n.txn_amount))}
                            </span>
                          </>
                        )}
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
