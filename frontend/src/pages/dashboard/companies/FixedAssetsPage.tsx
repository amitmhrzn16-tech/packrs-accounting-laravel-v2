import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Box, Tag, ArrowDownToLine } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { useDeleteWithReason } from '@/hooks/use-delete-with-reason';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Pagination } from '@/components/dashboard/Pagination';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface Category {
  id: number;
  name: string;
  default_useful_life_months: number;
  default_method: 'straight_line' | 'declining_balance';
}

interface Asset {
  id: number;
  code: string;
  name: string;
  category_id: number | null;
  category?: Category | null;
  acquisition_date: string;
  acquisition_cost: string | number;
  salvage_value: string | number;
  useful_life_months: number;
  method: 'straight_line' | 'declining_balance';
  in_service_date: string | null;
  current_book_value: string | number;
  accumulated_depreciation: string | number;
  disposed_at: string | null;
  disposal_proceeds: string | number | null;
}

const today = () => new Date().toISOString().split('T')[0];

const emptyAssetForm = {
  code: '',
  name: '',
  category_id: '',
  acquisition_date: today(),
  acquisition_cost: '',
  salvage_value: '0',
  useful_life_months: '60',
  method: 'straight_line' as 'straight_line' | 'declining_balance',
  in_service_date: '',
};

const emptyCategoryForm = {
  name: '',
  default_useful_life_months: '60',
  default_method: 'straight_line' as 'straight_line' | 'declining_balance',
};

const emptyDisposeForm = {
  disposal_date: today(),
  proceeds: '0',
};

function methodLabel(m: string) {
  return m === 'declining_balance' ? 'Declining balance' : 'Straight line';
}

export default function FixedAssetsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const canAdd = can('fixed_assets', 'add');
  const canEdit = can('fixed_assets', 'edit');
  const canDelete = can('fixed_assets', 'delete');

  const [assets, setAssets] = useState<Asset[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  const [assetModalOpen, setAssetModalOpen] = useState(false);
  const [editingAssetId, setEditingAssetId] = useState<number | null>(null);
  const [assetForm, setAssetForm] = useState(emptyAssetForm);
  const [assetSaving, setAssetSaving] = useState(false);

  const [categoryModalOpen, setCategoryModalOpen] = useState(false);
  const [editingCategoryId, setEditingCategoryId] = useState<number | null>(null);
  const [categoryForm, setCategoryForm] = useState(emptyCategoryForm);
  const [categorySaving, setCategorySaving] = useState(false);

  const [categoriesPanelOpen, setCategoriesPanelOpen] = useState(false);

  const [disposeModalOpen, setDisposeModalOpen] = useState(false);
  const [disposingAssetId, setDisposingAssetId] = useState<number | null>(null);
  const [disposeForm, setDisposeForm] = useState(emptyDisposeForm);
  const [disposing, setDisposing] = useState(false);

  useEffect(() => {
    if (featuresLoading) return;
    loadData();
  }, [companyId, featuresLoading]);

  useEffect(() => {
    setPage(1);
  }, [perPage]);

  const pageRows = useMemo(
    () => assets.slice((page - 1) * perPage, page * perPage),
    [assets, page, perPage],
  );

  const totals = useMemo(() => {
    let cost = 0;
    let book = 0;
    let depr = 0;
    for (const a of assets) {
      cost += Number(a.acquisition_cost || 0);
      book += Number(a.current_book_value || 0);
      depr += Number(a.accumulated_depreciation || 0);
    }
    return { cost, book, depr };
  }, [assets]);

  async function loadData() {
    try {
      setIsLoading(true);
      const [assetRows, catRows] = await Promise.all([
        fetchAllPages<Asset>(`/companies/${companyId}/fixed-assets`),
        api
          .get(`/companies/${companyId}/fixed-asset-categories`)
          .then((r) => (Array.isArray(r.data) ? r.data : r.data?.data ?? []))
          .catch(() => [] as Category[]),
      ]);
      setAssets(assetRows);
      setCategories(catRows);
    } catch {
      toast.error('Failed to load assets');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreateAsset() {
    setEditingAssetId(null);
    setAssetForm({ ...emptyAssetForm, acquisition_date: today() });
    setAssetModalOpen(true);
  }

  function openEditAsset(a: Asset) {
    setEditingAssetId(a.id);
    setAssetForm({
      code: a.code,
      name: a.name,
      category_id: a.category_id ? String(a.category_id) : '',
      acquisition_date: a.acquisition_date?.split('T')[0] ?? today(),
      acquisition_cost: String(a.acquisition_cost ?? ''),
      salvage_value: String(a.salvage_value ?? '0'),
      useful_life_months: String(a.useful_life_months ?? 60),
      method: a.method ?? 'straight_line',
      in_service_date: a.in_service_date ? a.in_service_date.split('T')[0] : '',
    });
    setAssetModalOpen(true);
  }

  async function handleSaveAsset(e: React.FormEvent) {
    e.preventDefault();
    if (!assetForm.code || !assetForm.name || !assetForm.acquisition_cost || !assetForm.useful_life_months) {
      toast.error('Code, name, acquisition cost, and useful life are required');
      return;
    }
    try {
      setAssetSaving(true);
      const payload: Record<string, unknown> = {
        code: assetForm.code,
        name: assetForm.name,
        category_id: assetForm.category_id ? Number(assetForm.category_id) : null,
        acquisition_date: assetForm.acquisition_date,
        acquisition_cost: parseFloat(assetForm.acquisition_cost),
        salvage_value: parseFloat(assetForm.salvage_value || '0'),
        useful_life_months: parseInt(assetForm.useful_life_months, 10),
        method: assetForm.method,
        in_service_date: assetForm.in_service_date || null,
      };
      if (editingAssetId) {
        await api.put(`/companies/${companyId}/fixed-assets/${editingAssetId}`, payload);
        toast.success('Asset updated');
      } else {
        await api.post(`/companies/${companyId}/fixed-assets`, payload);
        toast.success('Asset created');
        setPage(1);
      }
      setAssetModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save asset');
    } finally {
      setAssetSaving(false);
    }
  }

  const { confirmDelete: confirmDeleteAsset, dialog: deleteAssetDialog } = useDeleteWithReason(
    async (id, reason) => {
      try {
        await api.delete(`/companies/${companyId}/fixed-assets/${id}`, { data: { reason } });
        toast.success('Deleted');
        await loadData();
      } catch (err: any) {
        toast.error(err?.response?.data?.message || 'Failed to delete');
      }
    },
  );

  function openCreateCategory() {
    setEditingCategoryId(null);
    setCategoryForm(emptyCategoryForm);
    setCategoryModalOpen(true);
  }

  function openEditCategory(c: Category) {
    setEditingCategoryId(c.id);
    setCategoryForm({
      name: c.name,
      default_useful_life_months: String(c.default_useful_life_months ?? 60),
      default_method: c.default_method ?? 'straight_line',
    });
    setCategoryModalOpen(true);
  }

  async function handleSaveCategory(e: React.FormEvent) {
    e.preventDefault();
    if (!categoryForm.name) {
      toast.error('Category name is required');
      return;
    }
    try {
      setCategorySaving(true);
      const payload = {
        name: categoryForm.name,
        default_useful_life_months: parseInt(categoryForm.default_useful_life_months, 10) || 60,
        default_method: categoryForm.default_method,
      };
      let saved: Category;
      if (editingCategoryId) {
        const res = await api.put(
          `/companies/${companyId}/fixed-asset-categories/${editingCategoryId}`,
          payload,
        );
        saved = res.data?.data ?? res.data;
        toast.success('Category updated');
        setCategories((prev) => prev.map((c) => (c.id === saved.id ? saved : c)));
      } else {
        const res = await api.post(`/companies/${companyId}/fixed-asset-categories`, payload);
        saved = res.data?.data ?? res.data;
        toast.success('Category created');
        setCategories((prev) => [...prev, saved].sort((a, b) => a.name.localeCompare(b.name)));
        // Auto-fill into the asset form if it's open with no category yet.
        if (assetModalOpen && !assetForm.category_id) {
          setAssetForm((f) => ({
            ...f,
            category_id: String(saved.id),
            useful_life_months: String(saved.default_useful_life_months ?? f.useful_life_months),
            method: saved.default_method ?? f.method,
          }));
        }
      }
      setCategoryModalOpen(false);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save category');
    } finally {
      setCategorySaving(false);
    }
  }

  const { confirmDelete: confirmDeleteCategory, dialog: deleteCategoryDialog } = useDeleteWithReason(
    async (id, reason) => {
      try {
        await api.delete(`/companies/${companyId}/fixed-asset-categories/${id}`, { data: { reason } });
        toast.success('Deleted');
        setCategories((prev) => prev.filter((c) => c.id !== Number(id)));
      } catch (err: any) {
        toast.error(err?.response?.data?.message || 'Failed to delete category');
      }
    },
  );

  function openDispose(a: Asset) {
    setDisposingAssetId(a.id);
    setDisposeForm({ ...emptyDisposeForm, disposal_date: today() });
    setDisposeModalOpen(true);
  }

  async function handleDispose(e: React.FormEvent) {
    e.preventDefault();
    if (!disposingAssetId) return;
    try {
      setDisposing(true);
      await api.post(`/companies/${companyId}/fixed-assets/${disposingAssetId}/dispose`, {
        disposal_date: disposeForm.disposal_date,
        proceeds: parseFloat(disposeForm.proceeds || '0'),
      });
      toast.success('Asset disposed');
      setDisposeModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.error || err?.response?.data?.message || 'Failed to dispose');
    } finally {
      setDisposing(false);
    }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Assets</h1>
          <p className="text-sm text-muted-foreground">
            Fixed assets — track acquisition, depreciation, and disposal.
          </p>
        </div>
        <div className="flex items-center gap-2">
          <Button
            variant="outline"
            onClick={() => setCategoriesPanelOpen((v) => !v)}
            title="Manage categories"
          >
            <Tag className="mr-2 h-4 w-4" /> Categories
          </Button>
          {canAdd && (
            <Button onClick={openCreateAsset}>
              <Plus className="mr-2 h-4 w-4" /> New Asset
            </Button>
          )}
        </div>
      </div>

      <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
        <Card>
          <CardHeader>
            <CardTitle className="text-sm font-medium text-muted-foreground">
              Acquisition cost
            </CardTitle>
          </CardHeader>
          <CardContent>
            <p className="text-2xl font-bold tabular-nums">{formatCurrency(totals.cost)}</p>
          </CardContent>
        </Card>
        <Card>
          <CardHeader>
            <CardTitle className="text-sm font-medium text-muted-foreground">
              Accumulated depreciation
            </CardTitle>
          </CardHeader>
          <CardContent>
            <p className="text-2xl font-bold tabular-nums text-red-600">
              {formatCurrency(totals.depr)}
            </p>
          </CardContent>
        </Card>
        <Card>
          <CardHeader>
            <CardTitle className="text-sm font-medium text-muted-foreground">
              Current book value
            </CardTitle>
          </CardHeader>
          <CardContent>
            <p className="text-2xl font-bold tabular-nums text-emerald-600">
              {formatCurrency(totals.book)}
            </p>
          </CardContent>
        </Card>
      </div>

      {categoriesPanelOpen && (
        <Card>
          <CardHeader className="flex-row items-center justify-between">
            <CardTitle className="text-base">Asset Categories</CardTitle>
            {canAdd && (
              <Button size="sm" onClick={openCreateCategory}>
                <Plus className="mr-2 h-3.5 w-3.5" /> New Category
              </Button>
            )}
          </CardHeader>
          <CardContent>
            {categories.length === 0 ? (
              <p className="py-4 text-center text-sm text-muted-foreground">
                No categories yet. Add one to group assets and pre-fill defaults.
              </p>
            ) : (
              <>
                <div className="overflow-x-auto hidden sm:block">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b">
                        <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Name</th>
                        <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Default method</th>
                        <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Default life (months)</th>
                        <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      {categories.map((c) => (
                        <tr key={c.id} className="border-b last:border-0 hover:bg-muted/40">
                          <td className="py-2 px-3 font-medium">{c.name}</td>
                          <td className="py-2 px-3 text-muted-foreground">{methodLabel(c.default_method)}</td>
                          <td className="py-2 px-3 text-right tabular-nums">{c.default_useful_life_months}</td>
                          <td className="py-2 px-3 text-right">
                            <div className="flex justify-end gap-1">
                              {canEdit && (
                                <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEditCategory(c)}>
                                  <Pencil className="h-3.5 w-3.5" />
                                </Button>
                              )}
                              {canDelete && (
                                <Button aria-label="Delete"
                                  size="sm"
                                  variant="ghost"
                                  className="text-red-600 hover:text-red-700"
                                  onClick={() => confirmDeleteCategory({ id: c.id, label: c.name })}
                                >
                                  <Trash2 className="h-3.5 w-3.5" />
                                </Button>
                              )}
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <div className="space-y-3 sm:hidden">
                  {categories.map((c) => (
                    <div key={c.id} className="rounded-lg border bg-card p-3">
                      <div className="flex items-start justify-between gap-3">
                        <div className="min-w-0">
                          <p className="break-words font-medium">{c.name}</p>
                          <p className="text-xs text-muted-foreground">
                            {methodLabel(c.default_method)}
                          </p>
                        </div>
                        <p className="shrink-0 text-right font-semibold tabular-nums">
                          {c.default_useful_life_months} mo
                        </p>
                      </div>
                      <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                        <span>Default method: {methodLabel(c.default_method)}</span>
                        <span>Default life: {c.default_useful_life_months} months</span>
                      </div>
                      {(canEdit || canDelete) && (
                        <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                          {canEdit && (
                            <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEditCategory(c)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                          )}
                          {canDelete && (
                            <Button aria-label="Delete"
                              size="sm"
                              variant="ghost"
                              className="text-red-600 hover:text-red-700"
                              onClick={() => confirmDeleteCategory({ id: c.id, label: c.name })}
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </Button>
                          )}
                        </div>
                      )}
                    </div>
                  ))}
                </div>
              </>
            )}
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <Box className="h-4 w-4" /> Asset Register
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-12 rounded bg-muted animate-pulse" />
              ))}
            </div>
          ) : assets.length === 0 ? (
            <p className="py-8 text-center text-sm text-muted-foreground">
              No assets yet. {canAdd ? 'Click "New Asset" to add your first one.' : ''}
            </p>
          ) : (
            <>
              <div className="overflow-x-auto hidden sm:block">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="border-b">
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Code</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Name</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Category</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Acquired</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Cost</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Depreciated</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Book value</th>
                      <th className="py-2 px-3 text-left font-semibold text-muted-foreground">Status</th>
                      <th className="py-2 px-3 text-right font-semibold text-muted-foreground">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {pageRows.map((a) => (
                      <tr key={a.id} className="border-b last:border-0 hover:bg-muted/40">
                        <td className="py-3 px-3 font-mono text-xs">{a.code}</td>
                        <td className="py-3 px-3 font-medium">{a.name}</td>
                        <td className="py-3 px-3 text-muted-foreground">{a.category?.name ?? '—'}</td>
                        <td className="py-3 px-3 text-muted-foreground">{formatDate(a.acquisition_date)}</td>
                        <td className="py-3 px-3 text-right tabular-nums">
                          {formatCurrency(Number(a.acquisition_cost))}
                        </td>
                        <td className="py-3 px-3 text-right tabular-nums text-red-600">
                          {formatCurrency(Number(a.accumulated_depreciation))}
                        </td>
                        <td className="py-3 px-3 text-right font-semibold tabular-nums text-emerald-600">
                          {formatCurrency(Number(a.current_book_value))}
                        </td>
                        <td className="py-3 px-3">
                          {a.disposed_at ? (
                            <span className="inline-flex rounded bg-zinc-100 px-2 py-0.5 text-xs text-zinc-700">
                              Disposed
                            </span>
                          ) : (
                            <span className="inline-flex rounded bg-emerald-50 px-2 py-0.5 text-xs text-emerald-700">
                              Active
                            </span>
                          )}
                        </td>
                        <td className="py-3 px-3 text-right">
                          <div className="flex justify-end gap-1">
                            {canEdit && !a.disposed_at && (
                              <>
                                <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEditAsset(a)}>
                                  <Pencil className="h-3.5 w-3.5" />
                                </Button>
                                <Button
                                  size="sm"
                                  variant="ghost"
                                  title="Dispose"
                                  onClick={() => openDispose(a)}
                                >
                                  <ArrowDownToLine className="h-3.5 w-3.5" />
                                </Button>
                              </>
                            )}
                            {canDelete && (
                              <Button aria-label="Delete"
                                size="sm"
                                variant="ghost"
                                className="text-red-600 hover:text-red-700"
                                onClick={() => confirmDeleteAsset({ id: a.id, label: `${a.code} — ${a.name}` })}
                              >
                                <Trash2 className="h-3.5 w-3.5" />
                              </Button>
                            )}
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="space-y-3 sm:hidden">
                {pageRows.map((a) => (
                  <div key={a.id} className="rounded-lg border bg-card p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="break-words font-medium">{a.name}</p>
                        <p className="font-mono text-xs text-muted-foreground">{a.code}</p>
                      </div>
                      <p className="shrink-0 text-right font-semibold tabular-nums text-emerald-600">
                        {formatCurrency(Number(a.current_book_value))}
                      </p>
                    </div>
                    <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                      <span>Category: {a.category?.name ?? '—'}</span>
                      <span>Acquired: {formatDate(a.acquisition_date)}</span>
                      <span>Cost: {formatCurrency(Number(a.acquisition_cost))}</span>
                      <span className="text-red-600">
                        Depreciated: {formatCurrency(Number(a.accumulated_depreciation))}
                      </span>
                      <span>
                        Status:{' '}
                        {a.disposed_at ? (
                          <span className="inline-flex rounded bg-zinc-100 px-2 py-0.5 text-xs text-zinc-700">
                            Disposed
                          </span>
                        ) : (
                          <span className="inline-flex rounded bg-emerald-50 px-2 py-0.5 text-xs text-emerald-700">
                            Active
                          </span>
                        )}
                      </span>
                    </div>
                    {(canDelete || (canEdit && !a.disposed_at)) && (
                      <div className="mt-2 flex items-center justify-end gap-1 border-t pt-2">
                        {canEdit && !a.disposed_at && (
                          <>
                            <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => openEditAsset(a)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </Button>
                            <Button
                              size="sm"
                              variant="ghost"
                              title="Dispose"
                              onClick={() => openDispose(a)}
                            >
                              <ArrowDownToLine className="h-3.5 w-3.5" />
                            </Button>
                          </>
                        )}
                        {canDelete && (
                          <Button aria-label="Delete"
                            size="sm"
                            variant="ghost"
                            className="text-red-600 hover:text-red-700"
                            onClick={() => confirmDeleteAsset({ id: a.id, label: `${a.code} — ${a.name}` })}
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </Button>
                        )}
                      </div>
                    )}
                  </div>
                ))}
              </div>
              <Pagination
                page={page}
                perPage={perPage}
                total={assets.length}
                onPageChange={setPage}
                onPerPageChange={setPerPage}
              />
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={assetModalOpen} onOpenChange={setAssetModalOpen}>
        <DialogContent className="max-w-2xl">
          <DialogHeader>
            <DialogTitle>{editingAssetId ? 'Edit Asset' : 'New Asset'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSaveAsset} className="space-y-4">
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Code</Label>
                <Input
                  value={assetForm.code}
                  onChange={(e) => setAssetForm({ ...assetForm, code: e.target.value })}
                  placeholder="FA-001"
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Name</Label>
                <Input
                  value={assetForm.name}
                  onChange={(e) => setAssetForm({ ...assetForm, name: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <Label>Category</Label>
                {canAdd && (
                  <button
                    type="button"
                    onClick={openCreateCategory}
                    className="tap-text text-xs font-medium text-primary hover:underline"
                  >
                    + New Category
                  </button>
                )}
              </div>
              <Select
                value={assetForm.category_id || 'none'}
                onValueChange={(v) => {
                  if (v === 'none') {
                    setAssetForm({ ...assetForm, category_id: '' });
                    return;
                  }
                  const cat = categories.find((c) => String(c.id) === v);
                  setAssetForm({
                    ...assetForm,
                    category_id: v,
                    useful_life_months: cat
                      ? String(cat.default_useful_life_months)
                      : assetForm.useful_life_months,
                    method: cat ? cat.default_method : assetForm.method,
                  });
                }}
              >
                <SelectTrigger>
                  <SelectValue placeholder="Uncategorised" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="none">Uncategorised</SelectItem>
                  {categories.map((c) => (
                    <SelectItem key={c.id} value={String(c.id)}>
                      {c.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Acquisition date</Label>
                <Input
                  type="date"
                  value={assetForm.acquisition_date}
                  onChange={(e) => setAssetForm({ ...assetForm, acquisition_date: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>In-service date (optional)</Label>
                <Input
                  type="date"
                  value={assetForm.in_service_date}
                  onChange={(e) => setAssetForm({ ...assetForm, in_service_date: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Acquisition cost</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={assetForm.acquisition_cost}
                  onChange={(e) => setAssetForm({ ...assetForm, acquisition_cost: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Salvage value</Label>
                <Input
                  type="number"
                  step="0.01"
                  min="0"
                  value={assetForm.salvage_value}
                  onChange={(e) => setAssetForm({ ...assetForm, salvage_value: e.target.value })}
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Useful life (months)</Label>
                <Input
                  type="number"
                  min="1"
                  max="1200"
                  value={assetForm.useful_life_months}
                  onChange={(e) => setAssetForm({ ...assetForm, useful_life_months: e.target.value })}
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Depreciation method</Label>
                <Select
                  value={assetForm.method}
                  onValueChange={(v) =>
                    setAssetForm({ ...assetForm, method: v as 'straight_line' | 'declining_balance' })
                  }
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="straight_line">Straight line</SelectItem>
                    <SelectItem value="declining_balance">Declining balance</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setAssetModalOpen(false)}
                disabled={assetSaving}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={assetSaving}>
                {assetSaving ? 'Saving...' : editingAssetId ? 'Update' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={categoryModalOpen} onOpenChange={setCategoryModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editingCategoryId ? 'Edit Category' : 'New Category'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSaveCategory} className="space-y-4">
            <div className="space-y-2">
              <Label>Name</Label>
              <Input
                value={categoryForm.name}
                onChange={(e) => setCategoryForm({ ...categoryForm, name: e.target.value })}
                placeholder="Vehicles, Furniture, Equipment…"
                required
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-2">
                <Label>Default useful life (months)</Label>
                <Input
                  type="number"
                  min="1"
                  max="1200"
                  value={categoryForm.default_useful_life_months}
                  onChange={(e) =>
                    setCategoryForm({ ...categoryForm, default_useful_life_months: e.target.value })
                  }
                  required
                />
              </div>
              <div className="space-y-2">
                <Label>Default method</Label>
                <Select
                  value={categoryForm.default_method}
                  onValueChange={(v) =>
                    setCategoryForm({
                      ...categoryForm,
                      default_method: v as 'straight_line' | 'declining_balance',
                    })
                  }
                >
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="straight_line">Straight line</SelectItem>
                    <SelectItem value="declining_balance">Declining balance</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setCategoryModalOpen(false)}
                disabled={categorySaving}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={categorySaving}>
                {categorySaving ? 'Saving...' : editingCategoryId ? 'Update' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={disposeModalOpen} onOpenChange={setDisposeModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Dispose Asset</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleDispose} className="space-y-4">
            <div className="space-y-2">
              <Label>Disposal date</Label>
              <Input
                type="date"
                value={disposeForm.disposal_date}
                onChange={(e) => setDisposeForm({ ...disposeForm, disposal_date: e.target.value })}
                required
              />
            </div>
            <div className="space-y-2">
              <Label>Proceeds</Label>
              <Input
                type="number"
                step="0.01"
                min="0"
                value={disposeForm.proceeds}
                onChange={(e) => setDisposeForm({ ...disposeForm, proceeds: e.target.value })}
                required
              />
              <p className="text-xs text-muted-foreground">
                Cash received on disposal. Use 0 for write-offs.
              </p>
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setDisposeModalOpen(false)}
                disabled={disposing}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={disposing}>
                {disposing ? 'Saving...' : 'Dispose'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
      {deleteAssetDialog}
      {deleteCategoryDialog}
    </div>
  );
}
