import { useEffect, useState } from 'react';
import { Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

interface Props {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Submit handler — receives the user-entered reason (may be empty). */
  onConfirm: (reason: string) => Promise<void> | void;
  title?: string;
  description?: string;
  /** Verb on the confirm button — defaults to "Delete". Use "Reject" etc. */
  confirmLabel?: string;
  /** Tone of the confirm button — destructive by default. */
  destructive?: boolean;
}

/**
 * Drop-in replacement for `if (!confirm('Delete this?')) return; await api.delete(...)`.
 * Asks the user for an optional "why" reason and passes it through to the
 * caller, which forwards it to the backend so the action lands in the
 * Deleted Entries audit log.
 */
export function DeleteWithReasonDialog({
  open,
  onOpenChange,
  onConfirm,
  title = 'Delete this entry?',
  description = 'This will remove the entry from active views. Leave a brief reason so admins can review later.',
  confirmLabel = 'Delete',
  destructive = true,
}: Props) {
  const [reason, setReason] = useState('');
  const [submitting, setSubmitting] = useState(false);

  // Reset on open so reused instances don't carry stale text.
  useEffect(() => {
    if (open) setReason('');
  }, [open]);

  async function handleConfirm() {
    try {
      setSubmitting(true);
      await onConfirm(reason.trim());
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            {destructive && <Trash2 className="h-5 w-5 text-red-600" />}
            {title}
          </DialogTitle>
        </DialogHeader>
        <div className="space-y-4">
          <p className="text-sm text-muted-foreground">{description}</p>
          <div className="space-y-2">
            <Label htmlFor="dwr-reason">
              Reason <span className="text-muted-foreground">(optional)</span>
            </Label>
            <Textarea
              id="dwr-reason"
              rows={3}
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              placeholder="e.g. duplicate entry, wrong amount, customer cancelled..."
              autoFocus
            />
          </div>
          <div className="flex justify-end gap-2">
            <Button
              type="button"
              variant="outline"
              onClick={() => onOpenChange(false)}
              disabled={submitting}
            >
              Cancel
            </Button>
            <Button
              type="button"
              variant={destructive ? 'destructive' : 'default'}
              onClick={handleConfirm}
              disabled={submitting}
            >
              {submitting ? 'Saving…' : confirmLabel}
            </Button>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  );
}
