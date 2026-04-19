import { useEffect, useState } from 'react';
import { Plus, Building2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog';
import { CompanyCard } from '@/components/dashboard/CompanyCard';
import api from '@/lib/api';
import { toast } from 'sonner';

interface Company {
  id: number;
  name: string;
  currency: string;
  pan_vat?: string | null;
  total_income?: number;
  total_expense?: number;
  net_balance?: number;
  transaction_count?: number;
}

export default function CompanySwitcher() {
  const [companies, setCompanies] = useState<Company[]>([]);
  const [loading, setLoading] = useState(true);
  const [dialogOpen, setDialogOpen] = useState(false);
  const [creating, setCreating] = useState(false);

  useEffect(() => {
    fetchCompanies();
  }, []);

  async function fetchCompanies() {
    try {
      setLoading(true);
      const res = await api.get('/companies');
      const payload = res.data?.data ?? res.data;
      setCompanies(Array.isArray(payload) ? payload : []);
    } catch {
      toast.error('Failed to load companies');
    } finally {
      setLoading(false);
    }
  }

  async function handleCreateCompany(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault();
    setCreating(true);
    const formData = new FormData(e.currentTarget);

    try {
      await api.post('/companies', {
        name: formData.get('name'),
        pan_vat: formData.get('panVat') || undefined,
        currency: formData.get('currency') || 'NPR',
      });
      toast.success('Company created successfully');
      setDialogOpen(false);
      fetchCompanies();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to create company');
    } finally {
      setCreating(false);
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-bold">Master Dashboard</h1>
          <p className="text-sm text-muted-foreground">
            Select a company to view its accounting
          </p>
        </div>
        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
          <DialogTrigger asChild>
            <Button>
              <Plus className="mr-2 h-4 w-4" /> New Company
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>Create New Company</DialogTitle>
            </DialogHeader>
            <form onSubmit={handleCreateCompany} className="space-y-4">
              <div className="space-y-2">
                <Label htmlFor="name">Company Name</Label>
                <Input id="name" name="name" placeholder="e.g. Packrs Courier" required />
              </div>
              <div className="space-y-2">
                <Label htmlFor="panVat">PAN/VAT Number</Label>
                <Input id="panVat" name="panVat" placeholder="Optional" />
              </div>
              <div className="space-y-2">
                <Label htmlFor="currency">Currency</Label>
                <Input id="currency" name="currency" defaultValue="NPR" />
              </div>
              <Button type="submit" className="w-full" disabled={creating}>
                {creating ? 'Creating...' : 'Create Company'}
              </Button>
            </form>
          </DialogContent>
        </Dialog>
      </div>

      {loading ? (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {[1, 2].map((i) => (
            <div key={i} className="h-40 rounded-xl border bg-card animate-pulse" />
          ))}
        </div>
      ) : companies.length === 0 ? (
        <div className="flex flex-col items-center justify-center rounded-xl border border-dashed py-16">
          <Building2 className="h-12 w-12 text-muted-foreground/50 mb-4" />
          <h3 className="text-lg font-semibold mb-1">No companies yet</h3>
          <p className="text-sm text-muted-foreground mb-4">
            Create your first company to get started
          </p>
          <Button onClick={() => setDialogOpen(true)}>
            <Plus className="mr-2 h-4 w-4" /> Create Company
          </Button>
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {companies.map((company) => (
            <CompanyCard
              key={company.id}
              id={company.id}
              name={company.name}
              currency={company.currency}
              totalIncome={Number(company.total_income ?? 0)}
              totalExpense={Number(company.total_expense ?? 0)}
              netBalance={Number(company.net_balance ?? 0)}
              transactionCount={Number(company.transaction_count ?? 0)}
            />
          ))}
        </div>
      )}
    </div>
  );
}
