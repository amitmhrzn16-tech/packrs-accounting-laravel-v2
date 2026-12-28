import { useNavigate } from 'react-router-dom';
import { Bell } from 'lucide-react';
import { ago, badge, type RiderAlert } from '@/lib/riderAlerts';
import { cn } from '@/lib/utils';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

export function AlertBell({ unread, onClick }: { unread: number; onClick: () => void }) {
  const count = badge(unread);
  return (
    <button
      type="button"
      onClick={onClick}
      className="relative flex h-11 w-11 shrink-0 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
      aria-label={count ? `Alerts, ${unread} not read` : 'Alerts'}
    >
      <Bell className="h-5 w-5" />
      {count && (
        <span className="absolute right-1 top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-red-600 px-1 text-[11px] font-semibold leading-none text-white">
          {count}
        </span>
      )}
    </button>
  );
}

interface ListProps {
  open: boolean;
  alerts: RiderAlert[];
  onClose: () => void;
}

export function AlertList({ open, alerts, onClose }: ListProps) {
  const navigate = useNavigate();
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-h-[85svh] w-[calc(100%-2rem)] overflow-y-auto rounded-lg">
        <DialogHeader className="pr-8 text-left">
          <DialogTitle>Alerts</DialogTitle>
          <DialogDescription>
            {alerts.length === 0 ? 'Nothing yet. New pickups and answers from the office show here.' : 'The last 30 days, newest first.'}
          </DialogDescription>
        </DialogHeader>
        {alerts.length > 0 && (
          <ul className="divide-y">
            {alerts.map((a) => (
              <li key={a.id}>
                <button
                  type="button"
                  className="block w-full whitespace-normal py-3 text-left hover:bg-muted"
                  onClick={() => {
                    onClose();
                    if (a.link) navigate(a.link);
                  }}
                >
                  <span className="flex items-baseline justify-between gap-3">
                    <span className={cn('text-sm', a.read_at ? 'font-medium' : 'font-semibold text-primary')}>{a.title}</span>
                    <span className="shrink-0 text-xs text-muted-foreground">{ago(a.created_at)}</span>
                  </span>
                  <span className="block break-words text-sm text-muted-foreground">{a.body}</span>
                </button>
              </li>
            ))}
          </ul>
        )}
      </DialogContent>
    </Dialog>
  );
}
