import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Coins, CalendarOff, CheckCircle2, Clock, XCircle } from 'lucide-react';
import api from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { useAuth } from '@/contexts/AuthContext';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';

interface Collection {
  id: string;
  date: string;
  total_parcels: number;
  parcel_amount: number;
  delivery_count: number;
  return_count: number;
  cash_in: number;
  fonepay_in: number;
  status: 'pending' | 'approved' | 'rejected';
  review_comment?: string | null;
  reviewed_at?: string | null;
}

interface Leave {
  id: string;
  start_date: string;
  end_date: string;
  leave_type: string;
  status: 'pending' | 'approved' | 'rejected';
}

function statusBadge(status: string) {
  if (status === 'approved') return <Badge>approved</Badge>;
  if (status === 'rejected') return <Badge variant="destructive">rejected</Badge>;
  return <Badge variant="secondary">pending</Badge>;
}

export default function RiderDashboardPage() {
  const { user } = useAuth();
  const [collections, setCollections] = useState<Collection[]>([]);
  const [leaves, setLeaves] = useState<Leave[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const [c, l] = await Promise.all([
          api.get('/rider/daily-collections', { params: { per_page: 10 } }),
          api.get('/rider/leave-requests', { params: { per_page: 10 } }),
        ]);
        if (cancelled) return;
        setCollections(c.data?.data ?? []);
        setLeaves(l.data?.data ?? []);
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  const pendingCollections = collections.filter((c) => c.status === 'pending').length;
  const approvedCollections = collections.filter((c) => c.status === 'approved').length;
  const rejectedCollections = collections.filter((c) => c.status === 'rejected').length;
  const lifetimeIn = collections
    .filter((c) => c.status === 'approved')
    .reduce((s, c) => s + Number(c.cash_in ?? 0) + Number(c.fonepay_in ?? 0), 0);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Hi {user?.name?.split(' ')[0] ?? 'Rider'}</h1>
        <p className="text-sm text-muted-foreground">
          Submit your daily collection and request leave from here.
        </p>
      </div>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
        <StatCard title="Pending submissions" value={String(pendingCollections)} icon={<Clock className="h-4 w-4 text-amber-500" />} />
        <StatCard title="Approved" value={String(approvedCollections)} icon={<CheckCircle2 className="h-4 w-4 text-emerald-500" />} />
        <StatCard title="Rejected" value={String(rejectedCollections)} icon={<XCircle className="h-4 w-4 text-red-500" />} />
        <StatCard title="Total handed in" value={formatCurrency(lifetimeIn)} icon={<Coins className="h-4 w-4 text-blue-500" />} />
      </div>

      <div className="flex gap-2">
        <Button asChild>
          <Link to="/r/collections">
            <Coins className="mr-2 h-4 w-4" /> Submit Daily Collection
          </Link>
        </Button>
        <Button asChild variant="outline">
          <Link to="/r/leaves">
            <CalendarOff className="mr-2 h-4 w-4" /> Request Leave
          </Link>
        </Button>
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Recent Collections</CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => <div key={i} className="h-10 rounded bg-muted animate-pulse" />)}
            </div>
          ) : collections.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No submissions yet.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Date</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Parcels</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cash</th>
                    <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Fonepay</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Comment</th>
                  </tr>
                </thead>
                <tbody>
                  {collections.map((c) => (
                    <tr key={c.id} className="border-b last:border-0">
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(c.date)}</td>
                      <td className="py-2 px-3 text-right">{c.total_parcels}</td>
                      <td className="py-2 px-3 text-right">{formatCurrency(Number(c.cash_in ?? 0))}</td>
                      <td className="py-2 px-3 text-right">{formatCurrency(Number(c.fonepay_in ?? 0))}</td>
                      <td className="py-2 px-3">{statusBadge(c.status)}</td>
                      <td className="py-2 px-3 text-xs text-muted-foreground">{c.review_comment || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-base">Recent Leave Requests</CardTitle>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="h-10 rounded bg-muted animate-pulse" />
          ) : leaves.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">No leave requests yet.</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b">
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">From</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">To</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Type</th>
                    <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {leaves.map((l) => (
                    <tr key={l.id} className="border-b last:border-0">
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(l.start_date)}</td>
                      <td className="py-2 px-3 text-muted-foreground">{formatDate(l.end_date)}</td>
                      <td className="py-2 px-3 capitalize">{l.leave_type}</td>
                      <td className="py-2 px-3">{statusBadge(l.status)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
