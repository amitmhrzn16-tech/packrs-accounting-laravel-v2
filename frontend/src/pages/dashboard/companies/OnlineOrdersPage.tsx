import { useCallback, useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { ChevronDown, CircleHelp, Copy, Inbox, Package, RotateCcw, Truck } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { dayOf, invoiceLine, liveQuestion, many, modeLine, paidAt, refundLine, refundOf, type Invoice, type Mode, type OnlineOrders, type Payment, type Settings } from '@/lib/onlineOrders';
import { formatCurrency } from '@/lib/utils';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { StatCard } from '@/components/dashboard/StatCard';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox, type ComboboxOption } from '@/components/ui/combobox';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { LoadingRows } from '@/components/ui/loading-rows';
import { Textarea } from '@/components/ui/textarea';

const when = (iso: string) => new Date(iso).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', hour12: true });

/**
 * A shop's online sales: read from its order sheet and Fonepay mails, entered
 * in Income one by one as pending, with the COD its courier still owes beside
 * the books. Approving stays on the Income page.
 */
export default function OnlineOrdersPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, isSuperAdmin, companyRole } = useCompanyFeatures(companyId);
  const canEdit = can('online_orders', 'edit');
  const isAdmin = canEdit && (isSuperAdmin || companyRole === 'company_admin');
  const [data, setData] = useState<OnlineOrders | null>(null);
  const [busy, setBusy] = useState(false);
  const base = `/companies/${companyId}/online-orders`;

  const load = useCallback(async () => {
    try {
      setData((await api.get(base)).data);
    } catch {
      toast.error('Failed to load the online orders');
    }
  }, [base]);
  useEffect(() => { setData(null); load(); }, [load]);

  async function act(work: () => Promise<unknown>, done: string) {
    try {
      setBusy(true);
      await work();
      toast.success(done);
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'That did not work');
    } finally {
      setBusy(false);
    }
  }

  if (!data) return <LoadingRows />;
  const { settings: s, payments: p, cod, check } = data;
  const read = s.last_read_at !== null;
  const toCheck = p.nobody.count + p.likely.count + data.no_mail.count;

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Online Orders</h1>
        <p className="text-sm text-muted-foreground">
          Orders from the shop's sheet and payments from Fonepay's mails, entered in Income by themselves.
        </p>
      </div>

      <Setup settings={s} data={data} isAdmin={isAdmin} busy={busy} base={base} companyId={companyId!} act={act} onMade={load} />

      {!read ? (
        <Card><EmptyState title="Nothing has been read yet">The orders, the payments and the COD show here after the first reading.</EmptyState></Card>
      ) : (
        <>
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <StatCard title="Received online" value={formatCurrency(p.amount)} icon={<Inbox />} subtitle={`${many(p.count, 'payment')}${s.start_from ? ` since ${dayOf(s.start_from)}` : ''}`} />
            <StatCard title="Not in Income yet" value={formatCurrency(p.to_enter.amount)} icon={<RotateCcw />} subtitle={`${many(p.entered.count, 'payment')} entered${p.from_statement.count ? `, ${p.from_statement.count} came with the bank statement` : ''}`} />
            <StatCard title="COD due from the courier" value={formatCurrency(cod.owed.amount)} icon={<Truck />} subtitle={`${many(cod.owed.count, 'order')} delivered`} />
            <StatCard title="COD on the way" value={formatCurrency(cod.on_the_way.amount)} icon={<Package />} subtitle={`${many(cod.on_the_way.count, 'order')}, not delivered yet`} />
          </div>

          {data.refunds.list.length > 0 && (
            <Card>
              <CardHeader className="pb-3">
                <CardTitle className="text-base">Refunds{data.refunds.open.count > 0 && ` (${data.refunds.open.count} to settle)`}</CardTitle>
                <p className="text-sm text-muted-foreground">
                  The sheet speaks of a refund on these. Say how much goes back, and only the rest counts as a sale. This page pays nobody.
                  {data.refunds.to_pay.count > 0 && ` Still to pay back: ${formatCurrency(data.refunds.to_pay.amount)}.`}
                </p>
              </CardHeader>
              <CardContent className="divide-y">
                {data.refunds.list.map((x) => (
                  <RefundRow key={`${x.id} ${x.refund} ${x.refund_paid_on}`} payment={x} canEdit={canEdit} busy={busy}
                    onRefund={(refund) => act(() => api.put(`${base}/payments/${x.id}/refund`, { refund }), refund ? 'Refund saved' : 'Counts as a sale')}
                    onPaid={(on) => act(() => api.put(`${base}/payments/${x.id}/paid-back`, { on }), on ? 'Marked as paid back' : 'Back to unpaid')} />
                ))}
              </CardContent>
            </Card>
          )}

          <Card>
            <CardHeader className="pb-3">
              <CardTitle className="text-base">To check{toCheck > 0 && ` (${toCheck})`}</CardTitle>
              <p className="text-sm text-muted-foreground">{p.sure.count.toLocaleString('en-IN')} payments have a certain customer. These need a look.</p>
            </CardHeader>
            <CardContent className="divide-y">
              {toCheck === 0 && <p className="py-4 text-sm text-muted-foreground">Every payment has its order, and every paid order its payment.</p>}
              <Group title="Paid, and no order found" what="The money came in. Look for the order in the sheet, or check the amount there." count={p.nobody.count} amount={p.nobody.amount} open>
                {check.nobody.map((x) => (
                  <Row key={x.id} title={`"${x.remark || 'No remark'}"`} detail={paidAt(x.paid_at)} amount={x.amount} />
                ))}
              </Group>
              <Group title="The sheet says paid, and no payment came" what="Maybe paid to another account, or on a second QR that sends no mail." count={data.no_mail.count} amount={data.no_mail.amount} open>
                {check.no_mail.map((x) => (
                  <Row key={x.id} title={x.customer || 'No name'} detail={`${dayOf(x.date)}. ${x.where}`} amount={x.amount} />
                ))}
              </Group>
              <Group title="The customer is likely, not certain" what="The amount and the day agree, and the phone number doesn't show it." count={p.likely.count} amount={p.likely.amount}>
                {check.likely.map((x) => (
                  <Row key={x.id} title={x.customer || 'No name'} detail={`${paidAt(x.paid_at)}, wrote "${x.remark || 'nothing'}". ${x.where}`} amount={x.amount}
                    action={canEdit && <Button size="sm" variant="ghost" disabled={busy} onClick={() => act(() => api.post(`${base}/payments/${x.id}/right`), 'Marked as right')}>Right</Button>} />
                ))}
              </Group>
            </CardContent>
          </Card>

          <Card>
            <CardHeader className="pb-3">
              <CardTitle className="text-base">COD by the courier's invoice</CardTitle>
              <p className="text-sm text-muted-foreground">Kept beside the books. It becomes income when the courier pays, so ticking an invoice here enters nothing.</p>
            </CardHeader>
            <CardContent>
              {data.invoices.length === 0
                ? <p className="py-4 text-sm text-muted-foreground">No delivered COD yet.</p>
                : <div className="divide-y">{data.invoices.map((i) => (
                    <InvoiceRow key={i.number ?? 'none'} invoice={i} canEdit={canEdit} busy={busy}
                      onPaid={(paid) => act(() => api.put(`${base}/invoices/${i.number}`, { paid }), paid ? 'Marked as paid' : 'Back to unpaid')} />
                  ))}</div>}
            </CardContent>
          </Card>
        </>
      )}
    </div>
  );
}

function Setup({ settings: s, data, isAdmin, busy, base, companyId, act, onMade }: {
  settings: Settings; data: OnlineOrders; isAdmin: boolean; busy: boolean; base: string; companyId: string;
  act: (work: () => Promise<unknown>, done: string) => Promise<void>; onMade: () => void;
}) {
  const [categories, setCategories] = useState<ComboboxOption[]>([]);
  const [methods, setMethods] = useState<ComboboxOption[]>([]);
  const [from, setFrom] = useState(s.start_from ?? s.suggested?.start_from ?? '');
  const [category, setCategory] = useState(s.category_id ?? s.suggested?.category_id ?? '');
  const [method, setMethod] = useState(s.payment_method ?? s.suggested?.payment_method ?? '');
  const [sheet, setSheet] = useState('');
  const [script, setScript] = useState<string | null>(null);
  const [changing, setChanging] = useState(false);

  useEffect(() => {
    if (!isAdmin) return;
    api.get(`/companies/${companyId}/categories`, { params: { type: 'income' } }).then((r) => {
      const list = (r.data.data ?? r.data) as { id: string; name: string; type: string }[];
      setCategories(list.filter((c) => c.type === 'income').map((c) => ({ value: c.id, label: c.name })));
    }).catch(() => {});
    api.get(`/companies/${companyId}/payment-methods`).then((r) => {
      const list = (r.data.data ?? r.data) as { key: string; label: string }[];
      setMethods(list.map((m) => ({ value: m.key, label: m.label })));
    }).catch(() => {});
  }, [companyId, isAdmin]);

  const change = (mode: Mode) => {
    if (mode === 'live' && !confirm(liveQuestion(data.payments, from))) return;
    act(() => api.put(`${base}/settings`, { mode, start_from: from || null, category_id: category || null, payment_method: method || null }),
      { off: 'Off', practice: 'Practice is on', live: 'Live' }[mode]);
  };

  async function make() {
    try {
      const res = await api.post(`${base}/script`, { sheet });
      setScript(res.data.script);
      setSheet('');
      setChanging(false);
      onMade();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'The script could not be made');
    }
  }

  return (
    <Card>
      <CardContent className="space-y-4 pt-6">
        <div className="space-y-1 text-sm">
          <p className="font-medium">{modeLine(s)}</p>
          {s.last_read_at && <p className="text-muted-foreground">Last read {when(s.last_read_at)}.</p>}
          {s.note && <p className="text-destructive">{s.note}</p>}
          {isAdmin && s.can_accept_short && (
            <Button size="sm" variant="outline" disabled={busy} onClick={() => act(() => api.post(`${base}/accept-short`), 'The next reading takes the sheet as it is')}>The sheet is right, take it</Button>
          )}
        </div>

        {isAdmin && (!s.connected || changing) && (
          <form className="space-y-2 border-t pt-4" onSubmit={(e) => { e.preventDefault(); make(); }}>
            <Label htmlFor="sheet">Step 1: the address of the order sheet</Label>
            <div className="flex flex-wrap gap-2">
              <Input id="sheet" className="min-w-0 flex-1 basis-64" placeholder="https://docs.google.com/spreadsheets/d/…" value={sheet} onChange={(e) => setSheet(e.target.value)} />
              <Button type="submit" variant="outline" disabled={!sheet.trim()}>Make the script</Button>
            </div>
            <p className="text-sm text-muted-foreground">You paste the script once in the shop's Google account. {s.connected && 'The old one stops working.'}</p>
          </form>
        )}

        {isAdmin && s.connected && (
          <div className="space-y-4 border-t pt-4">
            <div className="grid gap-4 sm:grid-cols-3">
              <div className="space-y-1">
                <Label htmlFor="from">Payments from</Label>
                <Input id="from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
              </div>
              <div className="space-y-1">
                <Label>Income category</Label>
                <Combobox value={category} placeholder="Choose" options={categories} onChange={setCategory} />
              </div>
              <div className="space-y-1">
                <Label>Payment method</Label>
                <Combobox value={method} placeholder="Choose" options={methods} onChange={setMethod} />
              </div>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              {s.mode === 'off' && <Button disabled={busy || !from} onClick={() => change('practice')}>Start practice</Button>}
              {s.mode === 'practice' && s.last_read_at && <Button disabled={busy || !from || !category || !method} onClick={() => change('live')}>Go live</Button>}
              {s.mode !== 'off' && <Button variant="outline" disabled={busy || !from} onClick={() => change(s.mode)}>Save</Button>}
              {s.mode === 'live' && <Button variant="outline" disabled={busy} onClick={() => change('practice')}>Back to practice</Button>}
              {s.mode !== 'off' && <Button variant="ghost" disabled={busy} onClick={() => change('off')}>Switch off</Button>}
              {!changing && <Button variant="ghost" onClick={() => setChanging(true)}>New script</Button>}
            </div>
          </div>
        )}
      </CardContent>

      <Dialog open={script !== null} onOpenChange={(open) => { if (!open) setScript(null); }}>
        <DialogContent>
          <DialogHeader><DialogTitle>Paste this in the shop's Google account</DialogTitle></DialogHeader>
          <ol className="list-decimal space-y-1 pl-5 text-sm">
            <li>Sign in to the Google account that gets Fonepay's mails, and open <strong>script.google.com</strong>.</li>
            <li>Press <strong>New project</strong>, clear what is there and paste the script.</li>
            <li>Choose <strong>start</strong> at the top, press <strong>Run</strong> and allow it.</li>
          </ol>
          <p className="text-sm text-muted-foreground">It is shown only once, and holds a key: don't send it to anybody. After that, press Start practice here and Run once more, or wait half an hour.</p>
          <Textarea readOnly aria-label="The script" rows={6} className="font-mono text-xs" value={script ?? ''} onFocus={(e) => e.target.select()} />
          <div className="flex justify-end gap-2">
            <Button variant="outline" onClick={() => navigator.clipboard.writeText(script ?? '').then(() => toast.success('Copied'))}><Copy className="mr-2 h-4 w-4" /> Copy</Button>
            <Button onClick={() => setScript(null)}>Done</Button>
          </div>
        </DialogContent>
      </Dialog>
    </Card>
  );
}

function Group({ title, what, count, amount, open = false, children }: { title: string; what: string; count: number; amount: number; open?: boolean; children: React.ReactNode }) {
  if (count === 0) return null;
  return (
    <details open={open && count <= 25} className="group py-3 first:pt-0">
      <summary className="flex cursor-pointer list-none items-start justify-between gap-3">
        <span className="flex min-w-0 items-start gap-2">
          <CircleHelp className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" aria-hidden="true" />
          <span className="min-w-0">
            <span className="block text-sm font-medium">{title}</span>
            <span className="block text-sm text-muted-foreground">{what}</span>
          </span>
        </span>
        <span className="flex shrink-0 items-center gap-2 text-right text-sm tabular-nums">
          <span><span className="block font-medium">{formatCurrency(amount)}</span><span className="block text-xs text-muted-foreground">{count}</span></span>
          <ChevronDown className="h-4 w-4 transition-transform group-open:rotate-180" />
        </span>
      </summary>
      <div className="mt-2 divide-y sm:pl-6">{children}</div>
    </details>
  );
}

function Row({ title, detail, amount, action }: { title: string; detail: string; amount: number; action?: React.ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3 py-2 text-sm">
      <div className="min-w-0">
        <p className="break-words">{title}</p>
        <p className="break-words text-xs text-muted-foreground">{detail}</p>
      </div>
      <div className="flex shrink-0 items-center gap-2"><span className="tabular-nums">{formatCurrency(amount)}</span>{action}</div>
    </div>
  );
}

function RefundRow({ payment: p, canEdit, busy, onRefund, onPaid }: {
  payment: Payment; canEdit: boolean; busy: boolean; onRefund: (refund: number) => void; onPaid: (on: string | null) => void;
}) {
  const [text, setText] = useState(p.refund_hint ? String(p.refund_hint) : '');
  const [on, setOn] = useState(new Date().toLocaleDateString('en-CA'));
  const open = p.refund === null;
  const save = () => {
    const refund = refundOf(text, p.amount);
    if (typeof refund === 'string') toast.error(refund);
    else onRefund(refund);
  };

  return (
    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3 text-sm">
      <div className="min-w-0 flex-1 basis-64">
        <p className="break-words font-medium">{p.customer || 'No name'}</p>
        <p className="break-words text-xs text-muted-foreground">{p.goods}</p>
        <p className="break-words text-xs text-muted-foreground">Paid {formatCurrency(p.amount)}, {paidAt(p.paid_at)}{p.where && `. ${p.where}`}</p>
        {!open && <p className="break-words">{refundLine(p)}</p>}
      </div>
      {canEdit && (open ? (
        <form className="flex flex-wrap items-center gap-2" onSubmit={(e) => { e.preventDefault(); save(); }}>
          <Input aria-label={`Refund to ${p.customer || 'the customer'}`} inputMode="decimal" className="w-28" placeholder="Goes back" value={text} onChange={(e) => setText(e.target.value)} />
          <Button type="submit" size="sm" variant="outline" disabled={busy}>Save</Button>
          <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => setText(String(p.amount))}>All of it</Button>
          <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => onRefund(0)}>No refund</Button>
        </form>
      ) : p.refund_paid_on ? (
        <Button size="sm" variant="ghost" disabled={busy} onClick={() => onPaid(null)}>Undo</Button>
      ) : (
        <form className="flex flex-wrap items-center gap-2" onSubmit={(e) => { e.preventDefault(); onPaid(on); }}>
          <Input type="date" aria-label={`Day ${p.customer || 'the customer'} got it back`} className="w-36" value={on} onChange={(e) => setOn(e.target.value)} />
          <Button type="submit" size="sm" variant="outline" disabled={busy || !on}>It was paid back</Button>
          <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => onRefund(0)}>No refund</Button>
        </form>
      ))}
    </div>
  );
}

function InvoiceRow({ invoice: i, canEdit, busy, onPaid }: { invoice: Invoice; canEdit: boolean; busy: boolean; onPaid: (paid: boolean) => void }) {
  return (
    <div className="flex items-center justify-between gap-3 py-2.5 text-sm">
      <div className="min-w-0">
        <p className="font-medium">{i.number ? `Invoice ${i.number}` : 'Delivered, not on an invoice yet'}</p>
        <p className="text-xs text-muted-foreground">{invoiceLine(i)}</p>
      </div>
      <div className="flex shrink-0 flex-wrap items-center justify-end gap-x-3 gap-y-1">
        <span className="font-medium tabular-nums">{formatCurrency(i.cod)}</span>
        <Badge>{i.paid ? 'paid' : 'due'}</Badge>
        {canEdit && i.number && i.paid_by !== 'cashout' && (
          <Button size="sm" variant="ghost" disabled={busy} onClick={() => onPaid(!i.paid)}>{i.paid ? 'Undo' : 'It was paid'}</Button>
        )}
      </div>
    </div>
  );
}
