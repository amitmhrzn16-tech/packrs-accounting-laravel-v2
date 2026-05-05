import { useCallback, useState } from 'react';
import { DeleteWithReasonDialog } from '@/components/DeleteWithReasonDialog';

interface RequestArgs {
  /** Item id passed to the executor. */
  id: string | number;
  /** Optional human label, e.g. "Vendor Acme" — used in the dialog title. */
  label?: string;
  /** Override the dialog title for this prompt. */
  title?: string;
  /** Override the dialog description for this prompt. */
  description?: string;
  /** Override the confirm button label. */
  confirmLabel?: string;
}

/**
 * Pattern:
 *   const { confirmDelete, dialog } = useDeleteWithReason(async (id, reason) => {
 *     await api.delete(`/foo/${id}`, { data: { reason } });
 *     await reload();
 *   });
 *   ...
 *   <Button onClick={() => confirmDelete({ id: row.id, label: row.name })}>Delete</Button>
 *   {dialog}
 *
 * Replaces `if (!confirm('Delete this?')) return; await api.delete(...)` while
 * letting the user (and the audit log) capture *why* the row was removed.
 */
export function useDeleteWithReason(
  executor: (id: string | number, reason: string) => Promise<void> | void,
) {
  const [pending, setPending] = useState<RequestArgs | null>(null);

  const confirmDelete = useCallback((args: RequestArgs) => {
    setPending(args);
  }, []);

  const close = useCallback(() => setPending(null), []);

  const onConfirm = useCallback(
    async (reason: string) => {
      if (!pending) return;
      try {
        await executor(pending.id, reason);
      } finally {
        setPending(null);
      }
    },
    [pending, executor],
  );

  const dialog = (
    <DeleteWithReasonDialog
      open={pending !== null}
      onOpenChange={(open) => {
        if (!open) close();
      }}
      onConfirm={onConfirm}
      title={
        pending?.title ??
        (pending?.label ? `Delete "${pending.label}"?` : 'Delete this entry?')
      }
      description={pending?.description}
      confirmLabel={pending?.confirmLabel ?? 'Delete'}
    />
  );

  return { confirmDelete, dialog, isOpen: pending !== null };
}
