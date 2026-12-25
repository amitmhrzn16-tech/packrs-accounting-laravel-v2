import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import api from '@/lib/api';
import HrAnalyticsView from '@/components/hr/HrAnalyticsView';
import type { HrAnalytics } from '@/lib/hrAnalytics';
import { LoadingRows } from '@/components/ui/loading-rows';

const PERIODS = [3, 6, 12, 24];

export default function HrAnalyticsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [months, setMonths] = useState(12);
  const [data, setData] = useState<HrAnalytics | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    setLoading(true);
    setError('');
    api
      .get(`/companies/${companyId}/hr/analytics`, { params: { months } })
      .then((res) => !cancelled && setData(res.data))
      .catch((err) => {
        if (cancelled) return;
        setData(null);
        setError(err?.response?.data?.message || 'The figures could not be loaded. Try again.');
      })
      .finally(() => !cancelled && setLoading(false));
    return () => {
      cancelled = true;
    };
  }, [companyId, months]);

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-gray-900">HR Analytics</h1>
          <p className="text-sm text-gray-500">Staff, attendance, riders and hiring, month by month.</p>
        </div>
        <label className="flex items-center gap-2 text-sm text-gray-600">
          Show
          <select
            value={months}
            onChange={(e) => setMonths(Number(e.target.value))}
            className="rounded-md border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-900"
          >
            {PERIODS.map((p) => <option key={p} value={p}>{p} months</option>)}
          </select>
        </label>
      </div>
      {error && <p className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800">{error}</p>}
      {!data && loading && <LoadingRows />}
      {data && (
        <div className={loading ? 'opacity-60' : ''}>
          <HrAnalyticsView data={data} base={`/dashboard/companies/${companyId}`} />
        </div>
      )}
    </div>
  );
}
