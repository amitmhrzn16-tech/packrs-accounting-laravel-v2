import { useCallback, useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Truck, Wallet, Bike, TrendingUp, X } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { StatCard } from '@/components/dashboard/StatCard';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface VendorRow {
  vendor_name: string;
  entries: number;
  total_cod_payment: number;
  total_charges: number;
  net_cashout: number;
  completed_cashout: number;
  pending_cashout: number;
}

interface RiderRow {
  staff_id: string | null;
  staff_name: string;
  collected: number;
  collection_entries: number;
  cashout_entries: number;
  cod_payment_attributed: number;
  cashout_attributed: number;
}

interface Reconciliation {
  summary: {
    cod_collected: number;
    total_cod_payment: number;
    total_charges_earned: number;
    completed_cashout: number;
    pending_cashout: number;
    held_balance: number;
  };
  by_vendor: VendorRow[];
  by_rider: RiderRow[];
}

interface Profitability {
  cost_categories: { id: string; name: string }[];
  totals: {
    cod_charges: number;
    other_delivery_income: number;
    revenue: number;
    direct_costs: number;
    gross_profit: number;
    margin_pct: number | null;
  };
  series: {
    bucket: string;
    cod_charges: number;
    other_delivery_income: number;
    revenue: number;
    direct_costs: number;
    gross_profit: number;
  }[];
}

interface VehicleRow {
  vehicle_id: number;
  vehicle_name: string;
  vehicle_code: string;
  entries: number;
  total: number;
  by_category: { category: string; total: number }[];
}

const today = () => new Date().toISOString().split('T')[0];
const monthStart = () => {
  const now = new Date();
  return new Date(now.getFullYear(), now.getMonth(), 1).toISOString().split('T')[0];
};

export default function LogisticsReportsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [startDate, setStartDate] = useState(monthStart());
  const [endDate, setEndDate] = useState(today());
  const [period, setPeriod] = useState<'daily' | 'weekly' | 'monthly'>('daily');
  const [isLoading, setIsLoading] = useState(true);
  const [recon, setRecon] = useState<Reconciliation | null>(null);
  const [profit, setProfit] = useState<Profitability | null>(null);
  const [vehicles, setVehicles] = useState<{ total: number; vehicles: VehicleRow[] } | null>(null);

  const loadData = useCallback(async () => {
    if (!startDate || !endDate) return;
    try {
      setIsLoading(true);
      const params = { start_date: startDate, end_date: endDate };
      const [reconRes, profitRes, vehicleRes] = await Promise.allSettled([
        api.get(`/companies/${companyId}/reports/cod-reconciliation`, { params }),
        api.get(`/companies/${companyId}/reports/delivery-profitability`, {
          params: { ...params, period },
        }),
        api.get(`/companies/${companyId}/reports/vehicle-costs`, { params }),
      ]);
      setRecon(reconRes.status === 'fulfilled' ? reconRes.value.data : null);
      setProfit(profitRes.status === 'fulfilled' ? profitRes.value.data : null);
      setVehicles(vehicleRes.status === 'fulfilled' ? vehicleRes.value.data : null);
      if (reconRes.status === 'rejected' && profitRes.status === 'rejected') {
        toast.error('Failed to load logistics reports');
      }
    } finally {
      setIsLoading(false);
    }
  }, [companyId, startDate, endDate, period]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const presets = [
    {
      label: 'This month',
      apply: () => {
        setStartDate(monthStart());
        setEndDate(today());
      },
    },
    {
      label: 'Last 30 days',
      apply: () => {
        const d = new Date();
        d.setDate(d.getDate() - 30);
        setStartDate(d.toISOString().split('T')[0]);
        setEndDate(today());
      },
    },
    {
      label: 'Last 90 days',
      apply: () => {
        const d = new Date();
        d.setDate(d.getDate() - 90);
        setStartDate(d.toISOString().split('T')[0]);
        setEndDate(today());
      },
    },
  ];

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold">Logistics Reports</h1>
        <p className="text-sm text-muted-foreground">
          COD reconciliation, delivery profitability, and vehicle running costs
        </p>
      </div>

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 py-4">
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">From date</Label>
            <Input
              type="date"
              value={startDate}
              max={endDate || undefined}
              onChange={(e) => setStartDate(e.target.value)}
              className="w-40"
            />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">To date</Label>
            <Input
              type="date"
              value={endDate}
              min={startDate || undefined}
              onChange={(e) => setEndDate(e.target.value)}
              className="w-40"
            />
          </div>
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Group by</Label>
            <Select value={period} onValueChange={(v) => setPeriod(v as typeof period)}>
              <SelectTrigger className="w-32"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="daily">Daily</SelectItem>
                <SelectItem value="weekly">Weekly</SelectItem>
                <SelectItem value="monthly">Monthly</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div className="flex items-center gap-2">
            {presets.map((p) => (
              <Button key={p.label} type="button" variant="outline" size="sm" onClick={p.apply}>
                {p.label}
              </Button>
            ))}
          </div>
        </CardContent>
      </Card>

      {isLoading ? (
        <div className="space-y-2">
          {[1, 2, 3].map((i) => <div key={i} className="h-24 rounded bg-muted animate-pulse" />)}
        </div>
      ) : (
        <>
          {/* === COD Reconciliation === */}
          {recon && (
            <>
              <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-4">
                <StatCard title="COD Collected" value={formatCurrency(recon.summary.cod_collected)} icon={<Wallet className="h-4 w-4 text-blue-500" />} />
                <StatCard title="COD Payment Due" value={formatCurrency(recon.summary.total_cod_payment)} icon={<Truck className="h-4 w-4 text-indigo-500" />} />
                <StatCard title="Charges Earned" value={formatCurrency(recon.summary.total_charges_earned)} icon={<TrendingUp className="h-4 w-4 text-emerald-500" />} />
                <StatCard title="Cashed Out" value={formatCurrency(recon.summary.completed_cashout)} icon={<Truck className="h-4 w-4 text-emerald-500" />} />
                <StatCard title="Pending Cashout" value={formatCurrency(recon.summary.pending_cashout)} icon={<Truck className="h-4 w-4 text-orange-500" />} />
                <StatCard title="Held Balance" value={formatCurrency(recon.summary.held_balance)} icon={<Wallet className="h-4 w-4 text-purple-500" />} />
              </div>

              <Card>
                <CardHeader>
                  <CardTitle className="flex items-center gap-2 text-base">
                    <Truck className="h-4 w-4" /> COD Reconciliation by Vendor
                  </CardTitle>
                </CardHeader>
                <CardContent>
                  {recon.by_vendor.length === 0 ? (
                    <p className="py-6 text-center text-sm text-muted-foreground">
                      No COD cashouts in this period
                    </p>
                  ) : (
                    <div className="overflow-x-auto">
                      <table className="w-full text-sm">
                        <thead>
                          <tr className="border-b">
                            <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Vendor</th>
                            <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Entries</th>
                            <th className="py-2 px-3 text-right font-semibold text-muted-foreground">COD Payment</th>
                            <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Charges</th>
                            <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cashed Out</th>
                            <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Pending</th>
                          </tr>
                        </thead>
                        <tbody>
                          {recon.by_vendor.map((v) => (
                            <tr key={v.vendor_name} className="border-b last:border-0 hover:bg-muted/40">
                              <td className="py-2.5 px-3 font-medium">{v.vendor_name}</td>
                              <td className="py-2.5 px-3 text-right">{v.entries}</td>
                              <td className="py-2.5 px-3 text-right">{formatCurrency(v.total_cod_payment)}</td>
                              <td className="py-2.5 px-3 text-right text-emerald-700">{formatCurrency(v.total_charges)}</td>
                              <td className="py-2.5 px-3 text-right">{formatCurrency(v.completed_cashout)}</td>
                              <td className="py-2.5 px-3 text-right text-orange-600">{formatCurrency(v.pending_cashout)}</td>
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
                  <CardTitle className="flex items-center gap-2 text-base">
                    <Bike className="h-4 w-4" /> Rider Collections vs Cashouts
                  </CardTitle>
                </CardHeader>
                <CardContent>
                  {recon.by_rider.length === 0 ? (
                    <p className="py-6 text-center text-sm text-muted-foreground">
                      No rider collections or rider-attributed cashouts in this period
                    </p>
                  ) : (
                    <div className="overflow-x-auto">
                      <table className="w-full text-sm">
                        <thead>
                          <tr className="border-b">
                            <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Rider</th>
                            <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Collected</th>
                            <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Collection Entries</th>
                            <th className="py-2 px-3 text-right font-semibold text-muted-foreground">COD Attributed</th>
                            <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cashouts Attributed</th>
                          </tr>
                        </thead>
                        <tbody>
                          {recon.by_rider.map((r) => (
                            <tr key={r.staff_id ?? 'unassigned'} className="border-b last:border-0 hover:bg-muted/40">
                              <td className="py-2.5 px-3 font-medium">{r.staff_name}</td>
                              <td className="py-2.5 px-3 text-right">{formatCurrency(r.collected)}</td>
                              <td className="py-2.5 px-3 text-right">{r.collection_entries}</td>
                              <td className="py-2.5 px-3 text-right">{formatCurrency(r.cod_payment_attributed)}</td>
                              <td className="py-2.5 px-3 text-right">{formatCurrency(r.cashout_attributed)}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </CardContent>
              </Card>
            </>
          )}

          {/* === Delivery Profitability === */}
          {profit && (
            <Card>
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                  <TrendingUp className="h-4 w-4" /> Delivery Profitability
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-4">
                <div className="grid grid-cols-2 md:grid-cols-5 gap-3 text-sm">
                  {[
                    { label: 'COD Charges', value: formatCurrency(profit.totals.cod_charges) },
                    { label: 'Other Delivery Income', value: formatCurrency(profit.totals.other_delivery_income) },
                    { label: 'Revenue', value: formatCurrency(profit.totals.revenue) },
                    { label: 'Direct Costs', value: formatCurrency(profit.totals.direct_costs) },
                    {
                      label: 'Gross Profit',
                      value: `${formatCurrency(profit.totals.gross_profit)}${
                        profit.totals.margin_pct != null ? ` (${profit.totals.margin_pct}%)` : ''
                      }`,
                    },
                  ].map((c) => (
                    <div key={c.label} className="rounded-md border p-3">
                      <p className="text-xs text-muted-foreground">{c.label}</p>
                      <p className="mt-1 text-base font-semibold">{c.value}</p>
                    </div>
                  ))}
                </div>

                {profit.cost_categories.length > 0 && (
                  <div className="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                    <span>Cost categories counted:</span>
                    {profit.cost_categories.map((c) => (
                      <Badge key={c.id} variant="outline">{c.name}</Badge>
                    ))}
                  </div>
                )}

                {profit.series.length > 0 && (
                  <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b">
                          <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Period</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Revenue</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Direct Costs</th>
                          <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Gross Profit</th>
                        </tr>
                      </thead>
                      <tbody>
                        {profit.series.map((s) => (
                          <tr key={s.bucket} className="border-b last:border-0 hover:bg-muted/40">
                            <td className="py-2.5 px-3">{s.bucket}</td>
                            <td className="py-2.5 px-3 text-right">{formatCurrency(s.revenue)}</td>
                            <td className="py-2.5 px-3 text-right text-orange-600">{formatCurrency(s.direct_costs)}</td>
                            <td className={`py-2.5 px-3 text-right font-medium ${s.gross_profit >= 0 ? 'text-emerald-700' : 'text-red-600'}`}>
                              {formatCurrency(s.gross_profit)}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </CardContent>
            </Card>
          )}

          {/* === Vehicle running costs === */}
          {vehicles && (
            <Card>
              <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                  <Bike className="h-4 w-4" /> Vehicle Running Costs
                  <span className="ml-auto text-sm font-semibold">{formatCurrency(vehicles.total)}</span>
                </CardTitle>
              </CardHeader>
              <CardContent>
                {vehicles.vehicles.length === 0 ? (
                  <p className="py-6 text-center text-sm text-muted-foreground">
                    No vehicle-tagged expenses in this period. Tag expense entries with a
                    vehicle (from Assets) to see running costs here.
                  </p>
                ) : (
                  <div className="space-y-3">
                    {vehicles.vehicles.map((v) => (
                      <div key={v.vehicle_id} className="rounded-lg border p-3">
                        <div className="flex items-start justify-between gap-3">
                          <div>
                            <p className="font-medium">{v.vehicle_name}</p>
                            <p className="text-xs text-muted-foreground">
                              {v.vehicle_code} · {v.entries} {v.entries === 1 ? 'entry' : 'entries'}
                            </p>
                          </div>
                          <p className="shrink-0 font-semibold tabular-nums">{formatCurrency(v.total)}</p>
                        </div>
                        <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
                          {v.by_category.map((c) => (
                            <span key={c.category}>
                              {c.category}: {formatCurrency(c.total)}
                            </span>
                          ))}
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </CardContent>
            </Card>
          )}

          {!recon && !profit && !vehicles && (
            <div className="flex flex-col items-center py-10 text-center">
              <X className="h-10 w-10 text-muted-foreground/40 mb-2" />
              <p className="text-sm text-muted-foreground">Reports could not be loaded</p>
            </div>
          )}
        </>
      )}
    </div>
  );
}
