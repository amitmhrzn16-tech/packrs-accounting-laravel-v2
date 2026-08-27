import { ReactNode, useState } from 'react';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import {
  MoreVertical,
  CheckCircle2,
  XCircle,
  Pencil,
} from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetHeader,
  SheetTitle,
} from '@/components/ui/sheet';
import AttachmentManager from '@/components/AttachmentManager';
import AttachmentsList from '@/components/AttachmentsList';
import EntryLogDialog from '@/components/EntryLogDialog';
import { DeleteWithReasonDialog } from '@/components/DeleteWithReasonDialog';

interface Props {
  title: string;
  entryId: string | number;
  companyId?: string;
  /** Module name for /entry-logs lookup + Attachment entity_type. */
  module: string;
  /** Optional per-field summary rows displayed inside the sheet. */
  details?: Array<{ label: string; value: ReactNode }>;
  /** Current approval state — controls which action buttons render. */
  status?: string;
  /** POST endpoint path (relative to /api) for approval. Required for approve/reject buttons. */
  approveUrl?: string;
  /** POST endpoint path for reject. If undefined, the Reject button is hidden. */
  rejectUrl?: string;
  /**
   * CompanyFeature key for the approve gate — `cod_cashout`, `daily_cash`.
   * Note this is not `module` above, which names the entry-log / attachment
   * entity and is plural on some pages.
   *
   * Supply it and the buttons follow the grant the route actually enforces
   * (`feature:<key>,approve`) as well as the role. Without it the role alone
   * decides, which is what let a portal admin press Approve and collect a 403.
   */
  featureKey?: string;
  /** Called after a state change or edit so the parent can reload. */
  onChanged?: () => void;
  /** Called when Edit is clicked. Parent opens its own edit modal. */
  onEdit?: () => void;
  /** Optional extra action node rendered in the footer (e.g. Mark Paid, Record Recovery). */
  extraActions?: ReactNode;
  /**
   * Read-only attachment groups to render alongside the editable manager.
   * Used e.g. on an approved daily-cash entry to surface the rider's
   * original daily-collection submission attachments.
   */
  extraAttachments?: Array<{
    label: string;
    entityType: string;
    entityId: string | number | null | undefined;
    emptyText?: string;
  }>;
}

export default function EntryActionsSheet({
  title,
  entryId,
  companyId,
  module,
  details = [],
  status,
  approveUrl,
  rejectUrl,
  featureKey,
  onChanged,
  onEdit,
  extraActions,
  extraAttachments,
}: Props) {
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [rejectOpen, setRejectOpen] = useState(false);
  // The role in this company, not the global one: a vendor's portal login is
  // `viewer` everywhere else and the admin of the books being approved.
  const { canApproveHere, can, modules } = useCompanyFeatures(companyId);
  const roleCanApprove = canApproveHere();
  // Both gates, in the order the server applies them. The role says who may
  // approve here; the per-module grant says what they were actually given, and
  // a company_admin can be deliberately narrowed — a vendor portal withholds
  // COD Cashout approvals precisely this way. Drawing the buttons off the role
  // alone made that withholding invisible until the 403 came back.
  const grantCanApprove = !featureKey || can(featureKey, 'approve');
  const canApprove = roleCanApprove && grantCanApprove;
  // Grants still in flight: say nothing rather than flash the wrong reason.
  const reasonKnown = modules !== null;

  async function approve() {
    if (!approveUrl) return;
    try {
      setBusy(true);
      await api.post(approveUrl);
      toast.success('Approved');
      setOpen(false);
      onChanged?.();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to approve');
    } finally {
      setBusy(false);
    }
  }

  async function reject(reason: string) {
    if (!rejectUrl) return;
    try {
      setBusy(true);
      await api.post(rejectUrl, { reason: reason || null });
      toast.success('Rejected');
      setRejectOpen(false);
      setOpen(false);
      onChanged?.();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to reject');
    } finally {
      setBusy(false);
    }
  }

  const statusLower = (status ?? 'pending').toLowerCase();
  const isApproved = statusLower === 'approved' || statusLower === 'completed' || statusLower === 'paid';
  const isRejected = statusLower === 'rejected' || statusLower === 'cancelled';

  return (
    <>
      <Button
        size="sm"
        variant="ghost"
        onClick={() => setOpen(true)}
        title="Actions"
      >
        <MoreVertical className="h-4 w-4" />
      </Button>

      <Sheet open={open} onOpenChange={setOpen}>
        <SheetContent side="right" className="overflow-y-auto">
          <SheetHeader>
            <SheetTitle>{title}</SheetTitle>
            <SheetDescription>
              Review details, attach files, view history, and approve or reject.
            </SheetDescription>
          </SheetHeader>

          {/* Status */}
          <div className="flex items-center gap-2 border-b pb-3">
            <span className="text-sm text-muted-foreground">Status</span>
            <Badge
              variant={
                isApproved ? 'default' : isRejected ? 'destructive' : 'secondary'
              }
            >
              {status ?? 'pending'}
            </Badge>
          </div>

          {/* Summary details */}
          {details.length > 0 && (
            <div className="space-y-2">
              <p className="text-xs font-semibold uppercase text-muted-foreground">Details</p>
              <div className="rounded-md border divide-y">
                {details.map((d, i) => (
                  <div key={i} className="flex items-start justify-between gap-3 px-3 py-2 text-sm">
                    <span className="text-muted-foreground">{d.label}</span>
                    <span className="text-right font-medium break-words max-w-[60%]">
                      {d.value ?? '—'}
                    </span>
                  </div>
                ))}
              </div>
            </div>
          )}

          {/* Attachments */}
          <div className="space-y-2">
            <AttachmentManager entityType={module} entityId={entryId} />
          </div>

          {extraAttachments && extraAttachments.length > 0 && (
            <div className="space-y-3">
              {extraAttachments.map((att, i) => (
                att.entityId == null || att.entityId === '' ? null : (
                  <div key={i} className="space-y-1.5">
                    <p className="text-xs font-semibold uppercase text-muted-foreground">
                      {att.label}
                    </p>
                    <AttachmentsList
                      entityType={att.entityType}
                      entityId={att.entityId}
                      emptyText={att.emptyText}
                    />
                  </div>
                )
              ))}
            </div>
          )}

          {/* History trigger */}
          <div className="flex items-center gap-2">
            <span className="text-sm font-medium">Change history</span>
            <EntryLogDialog module={module} entryId={entryId} companyId={companyId} />
          </div>

          {/* Approve / Reject / Edit / Extra */}
          <div className="mt-auto space-y-2 border-t pt-4">
            {onEdit && (
              <Button
                type="button"
                variant="outline"
                className="w-full"
                onClick={() => {
                  setOpen(false);
                  onEdit();
                }}
              >
                <Pencil className="mr-2 h-4 w-4" /> Edit
              </Button>
            )}

            {extraActions}

            {canApprove && approveUrl && !isApproved && (
              <Button
                type="button"
                className="w-full"
                onClick={approve}
                disabled={busy}
              >
                <CheckCircle2 className="mr-2 h-4 w-4" /> Approve
              </Button>
            )}

            {canApprove && rejectUrl && !isRejected && (
              <Button
                type="button"
                variant="outline"
                className="w-full text-red-600 hover:text-red-700"
                onClick={() => setRejectOpen(true)}
                disabled={busy}
              >
                <XCircle className="mr-2 h-4 w-4" /> Reject
              </Button>
            )}

            {!canApprove && reasonKnown && (
              <p className="text-center text-xs text-muted-foreground">
                {roleCanApprove
                  ? 'You do not have the Approve permission for this module.'
                  : 'Only admins or accountants can approve entries.'}
              </p>
            )}
          </div>
        </SheetContent>
      </Sheet>

      <DeleteWithReasonDialog
        open={rejectOpen}
        onOpenChange={setRejectOpen}
        onConfirm={reject}
        title={`Reject "${title}"?`}
        description="The entry stays in the audit log. Provide a brief reason so the submitter knows what to fix."
        confirmLabel="Reject"
        destructive={false}
      />
    </>
  );
}
