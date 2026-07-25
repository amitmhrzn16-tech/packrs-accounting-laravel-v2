import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Boxes, Warehouse as WarehouseIcon, ArrowLeftRight } from 'lucide-react';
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
import { Badge } from '@/components/ui/badge';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

type ItemType = 'inventory' | 'non_inventory' | 'service';

interface Item {
  id: number;
  code: string;
  name: string;
  description: string | null;
  type: ItemType;
  unit_of_measure: string | null;
  default_sales_price: string | number | null;
  default_purchase_price: string | number | null;
  reorder_level: string | number | null;
  current_stock: string | number | null;
  current_avg_cost: string | number | null;
  is_active: boolean;
}

interface Warehouse {
  id: number;
  code: string;
  name: string;
  address: string | null;
  is_default: boolean;
  is_active: boolean;
}

interface Movement {
  id: number;
  movement_date: string;
  direction: 'inbound' | 'outbound';
  qty: string | number;
  unit_cost: string | number | null;
  memo: string | null;
  item?: { id: number; code: string; name: string; unit_of_measure: string | null } | null;
  warehouse?: { id: number; code: string; name: string } | null;
}

interface ValuationLine {
  item_id: number;
  code: string;
  name: string;
  unit_of_measure: string | null;
  qty_on_hand: string;
  avg_cost: string;
  value: string;
}

interface Valuation {
  base_currency: string | null;
  lines: ValuationLine[];
  total_value: string;
}

const today = () => new Date().toISOString().split('T')[0];

const ITEM_TYPES: { value: ItemType; label: string }[] = [
  { value: 'inventory', label: 'Inventory (tracked stock)' },
  { value: 'non_inventory', label: 'Non-inventory' },
  { value: 'service', label: 'Service' },
];

function itemTypeLabel(t: string) {
  return ITEM_TYPES.find((x) => x.value === t)?.label ?? t;
}

const emptyItemForm = {
  code: '',
  name: '',
  description: '',
  type: 'inventory' as ItemType,
  unit_of_measure: '',
  default_sales_price: '',
  default_purchase_price: '',
  reorder_level: '',
  is_active: true,
};

const emptyWarehouseForm = {
  code: '',
  name: '',
  address: '',
  is_default: false,
};

const emptyAdjustForm = {
  item_id: '',
  warehouse_id: '',
  direction: 'inbound' as 'inbound' | 'outbound',
  qty: '',
  unit_cost: '',
  date: today(),
  memo: '',
  post_journal: true,
};

/**
 * Inventory — items, warehouses, stock movements and the valuation report.
 *
 * Everything here sits behind `module:inventory` on the API, so the whole page
 * 404s cleanly when the company has the module switched off. The sidebar link
 * is gated the same way and won't render in that case.
 */
export default function InventoryPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const canAdd = can('inventory', 'add');
  const canEdit = can('inventory', 'edit');
  const canDelete = can('inventory', 'delete');

  const [items, setItems] = useState<Item[]>([]);
  const [warehouses, setWarehouses] = useState<Warehouse[]>([]);
  const [movements, setMovements] = useState<Movement[]>([]);
  const [valuation, setValuation] = useState<Valuation | null>(null);
  const [isLoading, setIsLoading] = useState(true);

  const [search, setSearch] = useState('');
  const [typeFilter, setTypeFilter] = useState<'all' | ItemType>('all');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  const [itemModalOpen, setItemModalOpen] = useState(false);
  const [editingItemId, setEditingItemId] = useState<number | null>(null);
  const [itemForm, setItemForm] = useState(emptyItemForm);
  const [itemSaving, setItemSaving] = useState(false);

  const [warehouseModalOpen, setWarehouseModalOpen] = useState(false);
  const [warehouseForm, setWarehouseForm] = useState(emptyWarehouseForm);
  const [warehouseSaving, setWarehouseSaving] = useState(false);

  const [adjustModalOpen, setAdjustModalOpen] = useState(false);
  const [adjustForm, setAdjustForm] = useState(emptyAdjustForm);
  const [adjusting, setAdjusting] = useState(false);

  useEffect(() => {
    if (featuresLoading) return;
    loadData();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, featuresLoading]);

  useEffect(() => {
    setPage(1);
  }, [perPage, search, typeFilter]);

  async function loadData() {
    try {
      setIsLoading(true);
      const [itemRows, warehouseRows, movementRows, val] = await Promise.all([
        fetchAllPages<Item>(`/companies/${companyId}/items`),
        api
          .get(`/companies/${companyId}/warehouses`)
          .then((r) => (Array.isArray(r.data) ? r.data : (r.data?.data ?? [])))
          .catch(() => [] as Warehouse[]),
        fetchAllPages<Movement>(`/companies/${companyId}/stock-movements`).catch(
          () => [] as Movement[],
        ),
        api
          .get(`/companies/${companyId}/reports/stock-valuation`)
          .then((r) => r.data as Valuation)
          .catch(() => null),
      ]);
      setItems(itemRows);
      setWarehouses(warehouseRows);
      setMovements(movementRows);
      setValuation(val);
    } catch {
      toast.error('Failed to load inventory');
    } finally {
      setIsLoading(false);
    }
  }

  const filteredItems = useMemo(() => {
    const q = search.trim().toLowerCase();
    return items.filter((i) => {
      if (typeFilter !== 'all' && i.type !== typeFilter) return false;
      if (!q) return true;
      return i.code.toLowerCase().includes(q) || i.name.toLowerCase().includes(q);
    });
  }, [items, search, typeFilter]);

  const pageRows = useMemo(
    () => filteredItems.slice((page - 1) * perPage, page * perPage),
    [filteredItems, page, perPage],
  );

  // Only `inventory`-type items carry stock; the others would skew the count.
  const stockSummary = useMemo(() => {
    const tracked = items.filter((i) => i.type === 'inventory' && i.is_active);
    const belowReorder = tracked.filter(
      (i) =>
        i.reorder_level != null &&
        Number(i.reorder_level) > 0 &&
        Number(i.current_stock ?? 0) < Number(i.reorder_level),
    );
    return { tracked: tracked.length, belowReorder };
  }, [items]);

  function openCreateItem() {
    setEditingItemId(null);
    setItemForm(emptyItemForm);
    setItemModalOpen(true);
  }

  function openEditItem(i: Item) {
    setEditingItemId(i.id);
    setItemForm({
      code: i.code,
      name: i.name,
      description: i.description ?? '',
      type: i.type,
      unit_of_measure: i.unit_of_measure ?? '',
      default_sales_price: i.default_sales_price != null ? String(i.default_sales_price) : '',
      default_purchase_price:
        i.default_purchase_price != null ? String(i.default_purchase_price) : '',
      reorder_level: i.reorder_level != null ? String(i.reorder_level) : '',
      is_active: i.is_active,
    });
    setItemModalOpen(true);
  }

  async function handleSaveItem(e: React.FormEvent) {
    e.preventDefault();
    if (!itemForm.code.trim() || !itemForm.name.trim()) {
      toast.error('Code and name are required');
      return;
    }
    try {
      setItemSaving(true);
      const payload: Record<string, unknown> = {
        code: itemForm.code.trim(),
        name: itemForm.name.trim(),
        description: itemForm.description.trim() || null,
        type: itemForm.type,
        unit_of_measure: itemForm.unit_of_measure.trim() || null,
        default_sales_price: itemForm.default_sales_price
          ? parseFloat(itemForm.default_sales_price)
          : null,
        default_purchase_price: itemForm.default_purchase_price
          ? parseFloat(itemForm.default_purchase_price)
          : null,
        reorder_level: itemForm.reorder_level ? parseFloat(itemForm.reorder_level) : null,
        is_active: itemForm.is_active,
      };
      if (editingItemId) {
        await api.put(`/companies/${companyId}/items/${editingItemId}`, payload);
        toast.success('Item updated');
      } else {
        await api.post(`/companies/${companyId}/items`, payload);
        toast.success('Item created');
        setPage(1);
      }
      setItemModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save item');
    } finally {
      setItemSaving(false);
    }
  }

  // The API refuses to delete an item that has movements and tells you to
  // deactivate instead — surface that message rather than a generic failure.
  const { confirmDelete: confirmDeleteItem, dialog: deleteItemDialog } = useDeleteWithReason(
    async (id, reason) => {
      try {
        await api.delete(`/companies/${companyId}/items/${id}`, { data: { reason } });
        toast.success('Item deleted');
        await loadData();
      } catch (err: any) {
        toast.error(
          err?.response?.data?.error ||
            err?.response?.data?.message ||
            'Failed to delete item',
        );
      }
    },
  );

  async function handleSaveWarehouse(e: React.FormEvent) {
    e.preventDefault();
    if (!warehouseForm.code.trim() || !warehouseForm.name.trim()) {
      toast.error('Code and name are required');
      return;
    }
    try {
      setWarehouseSaving(true);
      await api.post(`/companies/${companyId}/warehouses`, {
        code: warehouseForm.code.trim(),
        name: warehouseForm.name.trim(),
        address: warehouseForm.address.trim() || null,
        is_default: warehouseForm.is_default,
      });
      toast.success('Warehouse created');
      setWarehouseModalOpen(false);
      setWarehouseForm(emptyWarehouseForm);
      await loadData();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save warehouse');
    } finally {
      setWarehouseSaving(false);
    }
  }

  function openAdjust(itemId?: number) {
    setAdjustForm({
      ...emptyAdjustForm,
      date: today(),
      item_id: itemId ? String(itemId) : '',
      warehouse_id: warehouses.find((w) => w.is_default)?.id
        ? String(warehouses.find((w) => w.is_default)!.id)
        : '',
    });
    setAdjustModalOpen(true);
  }

  async function handleAdjust(e: React.FormEvent) {
    e.preventDefault();
    if (!adjustForm.item_id || !adjustForm.qty) {
      toast.error('Item and quantity are required');
      return;
    }
    // unit_cost is required_if:direction,inbound on the API.
    if (adjustForm.direction === 'inbound' && !adjustForm.unit_cost) {
      toast.error('Unit cost is required for an inbound adjustment');
      return;
    }
    try {
      setAdjusting(true);
      await api.post(`/companies/${companyId}/stock-adjustments`, {
        item_id: Number(adjustForm.item_id),
        warehouse_id: adjustForm.warehouse_id ? Number(adjustForm.warehouse_id) : null,
        direction: adjustForm.direction,
        qty: parseFloat(adjustForm.qty),
        unit_cost: adjustForm.unit_cost ? parseFloat(adjustForm.unit_cost) : 0,
        date: adjustForm.date,
        memo: adjustForm.memo.trim() || null,
        post_journal: adjustForm.post_journal,
      });
      toast.success('Stock adjusted');
      setAdjustModalOpen(false);
      await loadData();
    } catch (err: any) {
      toast.error(
        err?.response?.data?.error || err?.response?.data?.message || 'Failed to adjust stock',
      );
    } finally {
      setAdjusting(false);
    }
  }

  const trackedItems = items.filter((i) => i.type === 'inventory' && i.is_active);

  if (isLoading) {
    return <p className="p-4 text-sm text-muted-foreground">Loading inventory…</p>;
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h1 className="flex items-center gap-2 text-xl font-semibold">
            <Boxes className="h-5 w-5" /> Inventory
          </h1>
          <p className="text-sm text-muted-foreground">
            {items.length} item{items.length === 1 ? '' : 's'} · {stockSummary.tracked} stock-tracked
            {valuation && (
              <> · {formatCurrency(Number(valuation.total_value || 0))} on hand</>
            )}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          {canAdd && trackedItems.length > 0 && (
            <Button variant="outline" onClick={() => openAdjust()}>
              <ArrowLeftRight className="mr-1.5 h-4 w-4" /> Stock adjustment
            </Button>
          )}
          {canAdd && (
            <Button onClick={openCreateItem}>
              <Plus className="mr-1.5 h-4 w-4" /> New item
            </Button>
          )}
        </div>
      </div>

      {stockSummary.belowReorder.length > 0 && (
        <Card className="border-amber-500/40 bg-amber-500/5">
          <CardContent className="py-3 text-sm">
            <span className="font-medium">
              {stockSummary.belowReorder.length} item
              {stockSummary.belowReorder.length === 1 ? '' : 's'} below reorder level:
            </span>{' '}
            <span className="text-muted-foreground">
              {stockSummary.belowReorder
                .slice(0, 6)
                .map((i) => i.code)
                .join(', ')}
              {stockSummary.belowReorder.length > 6 && ` +${stockSummary.belowReorder.length - 6} more`}
            </span>
          </CardContent>
        </Card>
      )}

      <Tabs defaultValue="items">
        <TabsList>
          <TabsTrigger value="items">Items</TabsTrigger>
          <TabsTrigger value="warehouses">Warehouses</TabsTrigger>
          <TabsTrigger value="movements">Movements</TabsTrigger>
          <TabsTrigger value="valuation">Valuation</TabsTrigger>
        </TabsList>

        {/* ---------------------------------------------------------- Items */}
        <TabsContent value="items">
          <Card>
            <CardHeader className="gap-2">
              <div className="flex flex-wrap items-center gap-2">
                <Input
                  placeholder="Search code or name…"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  className="max-w-xs"
                />
                <Select value={typeFilter} onValueChange={(v) => setTypeFilter(v as any)}>
                  <SelectTrigger className="w-52">
                    <SelectValue placeholder="All types" />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">All types</SelectItem>
                    {ITEM_TYPES.map((t) => (
                      <SelectItem key={t.value} value={t.value}>
                        {t.label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            </CardHeader>
            <CardContent>
              {filteredItems.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">
                  {items.length === 0
                    ? 'No items yet. Create one to start tracking stock.'
                    : 'No items match this filter.'}
                </p>
              ) : (
                <>
                  <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                      <thead>
                        <tr className="border-b">
                          <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Code</th>
                          <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Name</th>
                          <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Type</th>
                          <th className="px-3 py-2 text-left font-semibold text-muted-foreground">UoM</th>
                          <th className="px-3 py-2 text-right font-semibold text-muted-foreground">On hand</th>
                          <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Avg cost</th>
                          <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Actions</th>
                        </tr>
                      </thead>
                      <tbody>
                        {pageRows.map((i) => (
                          <tr key={i.id} className="border-b last:border-0 hover:bg-muted/40">
                            <td className="px-3 py-2 font-medium">{i.code}</td>
                            <td className="px-3 py-2">
                              {i.name}
                              {!i.is_active && (
                                <Badge variant="secondary" className="ml-2">
                                  Inactive
                                </Badge>
                              )}
                            </td>
                            <td className="px-3 py-2 text-muted-foreground">
                              {itemTypeLabel(i.type)}
                            </td>
                            <td className="px-3 py-2 text-muted-foreground">
                              {i.unit_of_measure ?? '—'}
                            </td>
                            <td className="px-3 py-2 text-right tabular-nums">
                              {i.type === 'inventory' ? Number(i.current_stock ?? 0).toFixed(2) : '—'}
                            </td>
                            <td className="px-3 py-2 text-right tabular-nums">
                              {i.type === 'inventory'
                                ? formatCurrency(Number(i.current_avg_cost ?? 0))
                                : '—'}
                            </td>
                            <td className="px-3 py-2">
                              <div className="flex justify-end gap-1">
                                {canAdd && i.type === 'inventory' && (
                                  <Button
                                    size="sm"
                                    variant="ghost"
                                    title="Adjust stock"
                                    onClick={() => openAdjust(i.id)}
                                  >
                                    <ArrowLeftRight className="h-4 w-4" />
                                  </Button>
                                )}
                                {canEdit && (
                                  <Button
                                    size="sm"
                                    variant="ghost"
                                    title="Edit"
                                    onClick={() => openEditItem(i)}
                                  >
                                    <Pencil className="h-4 w-4" />
                                  </Button>
                                )}
                                {canDelete && (
                                  <Button
                                    size="sm"
                                    variant="ghost"
                                    title="Delete"
                                    onClick={() => confirmDeleteItem({ id: i.id, label: i.name })}
                                  >
                                    <Trash2 className="h-4 w-4" />
                                  </Button>
                                )}
                              </div>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  <Pagination
                    page={page}
                    perPage={perPage}
                    total={filteredItems.length}
                    onPageChange={setPage}
                    onPerPageChange={setPerPage}
                  />
                </>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        {/* ---------------------------------------------------- Warehouses */}
        <TabsContent value="warehouses">
          <Card>
            <CardHeader className="flex-row items-center justify-between space-y-0">
              <CardTitle className="flex items-center gap-2 text-base">
                <WarehouseIcon className="h-4 w-4" /> Warehouses
              </CardTitle>
              {canAdd && (
                <Button size="sm" onClick={() => setWarehouseModalOpen(true)}>
                  <Plus className="mr-1.5 h-4 w-4" /> New warehouse
                </Button>
              )}
            </CardHeader>
            <CardContent>
              {warehouses.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">
                  No warehouses yet. Stock adjustments can still be made without one.
                </p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b">
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Code</th>
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Name</th>
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Address</th>
                      </tr>
                    </thead>
                    <tbody>
                      {warehouses.map((w) => (
                        <tr key={w.id} className="border-b last:border-0">
                          <td className="px-3 py-2 font-medium">{w.code}</td>
                          <td className="px-3 py-2">
                            {w.name}
                            {w.is_default && (
                              <Badge variant="secondary" className="ml-2">
                                Default
                              </Badge>
                            )}
                            {!w.is_active && (
                              <Badge variant="secondary" className="ml-2">
                                Inactive
                              </Badge>
                            )}
                          </td>
                          <td className="px-3 py-2 text-muted-foreground">{w.address ?? '—'}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        {/* ----------------------------------------------------- Movements */}
        <TabsContent value="movements">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Stock movements</CardTitle>
            </CardHeader>
            <CardContent>
              {movements.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">
                  No stock movements recorded yet.
                </p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b">
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Date</th>
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Item</th>
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Warehouse</th>
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Direction</th>
                        <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Qty</th>
                        <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Unit cost</th>
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Memo</th>
                      </tr>
                    </thead>
                    <tbody>
                      {movements.map((m) => (
                        <tr key={m.id} className="border-b last:border-0">
                          <td className="px-3 py-2 text-muted-foreground">
                            {formatDate(m.movement_date)}
                          </td>
                          <td className="px-3 py-2">
                            {m.item ? `${m.item.code} · ${m.item.name}` : '—'}
                          </td>
                          <td className="px-3 py-2 text-muted-foreground">
                            {m.warehouse ? m.warehouse.name : '—'}
                          </td>
                          <td className="px-3 py-2">
                            <Badge variant={m.direction === 'inbound' ? 'default' : 'secondary'}>
                              {m.direction === 'inbound' ? 'In' : 'Out'}
                            </Badge>
                          </td>
                          <td className="px-3 py-2 text-right tabular-nums">
                            {Number(m.qty ?? 0).toFixed(2)}
                          </td>
                          <td className="px-3 py-2 text-right tabular-nums">
                            {m.unit_cost != null ? formatCurrency(Number(m.unit_cost)) : '—'}
                          </td>
                          <td className="px-3 py-2 text-muted-foreground">{m.memo ?? '—'}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        {/* ----------------------------------------------------- Valuation */}
        <TabsContent value="valuation">
          <Card>
            <CardHeader>
              <CardTitle className="text-base">Stock valuation</CardTitle>
              <p className="text-sm text-muted-foreground">
                Active inventory-type items at weighted average cost.
              </p>
            </CardHeader>
            <CardContent>
              {!valuation || valuation.lines.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">
                  Nothing to value yet.
                </p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b">
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Code</th>
                        <th className="px-3 py-2 text-left font-semibold text-muted-foreground">Item</th>
                        <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Qty on hand</th>
                        <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Avg cost</th>
                        <th className="px-3 py-2 text-right font-semibold text-muted-foreground">Value</th>
                      </tr>
                    </thead>
                    <tbody>
                      {valuation.lines.map((l) => (
                        <tr key={l.item_id} className="border-b last:border-0">
                          <td className="px-3 py-2 font-medium">{l.code}</td>
                          <td className="px-3 py-2">
                            {l.name}
                            {l.unit_of_measure && (
                              <span className="ml-1 text-xs text-muted-foreground">
                                ({l.unit_of_measure})
                              </span>
                            )}
                          </td>
                          <td className="px-3 py-2 text-right tabular-nums">
                            {Number(l.qty_on_hand).toFixed(2)}
                          </td>
                          <td className="px-3 py-2 text-right tabular-nums">
                            {formatCurrency(Number(l.avg_cost))}
                          </td>
                          <td className="px-3 py-2 text-right tabular-nums">
                            {formatCurrency(Number(l.value))}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                    <tfoot>
                      <tr className="border-t font-semibold">
                        <td className="px-3 py-2" colSpan={4}>
                          Total
                        </td>
                        <td className="px-3 py-2 text-right tabular-nums">
                          {formatCurrency(Number(valuation.total_value || 0))}
                        </td>
                      </tr>
                    </tfoot>
                  </table>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>

      {/* ------------------------------------------------------ Item modal */}
      <Dialog open={itemModalOpen} onOpenChange={setItemModalOpen}>
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>{editingItemId ? 'Edit item' : 'New item'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSaveItem} className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <div>
                <Label htmlFor="item-code">Code *</Label>
                <Input
                  id="item-code"
                  value={itemForm.code}
                  onChange={(e) => setItemForm({ ...itemForm, code: e.target.value })}
                  required
                />
              </div>
              <div>
                <Label htmlFor="item-uom">Unit of measure</Label>
                <Input
                  id="item-uom"
                  placeholder="pcs, kg, box…"
                  value={itemForm.unit_of_measure}
                  onChange={(e) => setItemForm({ ...itemForm, unit_of_measure: e.target.value })}
                />
              </div>
            </div>
            <div>
              <Label htmlFor="item-name">Name *</Label>
              <Input
                id="item-name"
                value={itemForm.name}
                onChange={(e) => setItemForm({ ...itemForm, name: e.target.value })}
                required
              />
            </div>
            <div>
              <Label htmlFor="item-type">Type</Label>
              <Select
                value={itemForm.type}
                onValueChange={(v) => setItemForm({ ...itemForm, type: v as ItemType })}
              >
                <SelectTrigger id="item-type">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {ITEM_TYPES.map((t) => (
                    <SelectItem key={t.value} value={t.value}>
                      {t.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <p className="mt-1 text-xs text-muted-foreground">
                Only <strong>Inventory</strong> items track stock levels and appear in the valuation.
              </p>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div>
                <Label htmlFor="item-sales">Default sales price</Label>
                <Input
                  id="item-sales"
                  type="number"
                  step="0.01"
                  min="0"
                  value={itemForm.default_sales_price}
                  onChange={(e) =>
                    setItemForm({ ...itemForm, default_sales_price: e.target.value })
                  }
                />
              </div>
              <div>
                <Label htmlFor="item-purchase">Default purchase price</Label>
                <Input
                  id="item-purchase"
                  type="number"
                  step="0.01"
                  min="0"
                  value={itemForm.default_purchase_price}
                  onChange={(e) =>
                    setItemForm({ ...itemForm, default_purchase_price: e.target.value })
                  }
                />
              </div>
            </div>
            {itemForm.type === 'inventory' && (
              <div>
                <Label htmlFor="item-reorder">Reorder level</Label>
                <Input
                  id="item-reorder"
                  type="number"
                  step="0.01"
                  min="0"
                  value={itemForm.reorder_level}
                  onChange={(e) => setItemForm({ ...itemForm, reorder_level: e.target.value })}
                />
                <p className="mt-1 text-xs text-muted-foreground">
                  Items below this level are flagged at the top of the page.
                </p>
              </div>
            )}
            <div>
              <Label htmlFor="item-desc">Description</Label>
              <Input
                id="item-desc"
                value={itemForm.description}
                onChange={(e) => setItemForm({ ...itemForm, description: e.target.value })}
              />
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                className="h-4 w-4"
                checked={itemForm.is_active}
                onChange={(e) => setItemForm({ ...itemForm, is_active: e.target.checked })}
              />
              Active
            </label>
            <div className="flex justify-end gap-2 pt-2">
              <Button type="button" variant="outline" onClick={() => setItemModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={itemSaving}>
                {itemSaving ? 'Saving…' : editingItemId ? 'Save changes' : 'Create item'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      {/* ------------------------------------------------- Warehouse modal */}
      <Dialog open={warehouseModalOpen} onOpenChange={setWarehouseModalOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>New warehouse</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSaveWarehouse} className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <div>
                <Label htmlFor="wh-code">Code *</Label>
                <Input
                  id="wh-code"
                  value={warehouseForm.code}
                  onChange={(e) => setWarehouseForm({ ...warehouseForm, code: e.target.value })}
                  required
                />
              </div>
              <div>
                <Label htmlFor="wh-name">Name *</Label>
                <Input
                  id="wh-name"
                  value={warehouseForm.name}
                  onChange={(e) => setWarehouseForm({ ...warehouseForm, name: e.target.value })}
                  required
                />
              </div>
            </div>
            <div>
              <Label htmlFor="wh-address">Address</Label>
              <Input
                id="wh-address"
                value={warehouseForm.address}
                onChange={(e) => setWarehouseForm({ ...warehouseForm, address: e.target.value })}
              />
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                className="h-4 w-4"
                checked={warehouseForm.is_default}
                onChange={(e) =>
                  setWarehouseForm({ ...warehouseForm, is_default: e.target.checked })
                }
              />
              Default warehouse
            </label>
            <div className="flex justify-end gap-2 pt-2">
              <Button type="button" variant="outline" onClick={() => setWarehouseModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={warehouseSaving}>
                {warehouseSaving ? 'Saving…' : 'Create warehouse'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      {/* ------------------------------------------------ Adjustment modal */}
      <Dialog open={adjustModalOpen} onOpenChange={setAdjustModalOpen}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Stock adjustment</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleAdjust} className="space-y-3">
            <div>
              <Label htmlFor="adj-item">Item *</Label>
              <Select
                value={adjustForm.item_id}
                onValueChange={(v) => setAdjustForm({ ...adjustForm, item_id: v })}
              >
                <SelectTrigger id="adj-item">
                  <SelectValue placeholder="Pick an item" />
                </SelectTrigger>
                <SelectContent>
                  {trackedItems.map((i) => (
                    <SelectItem key={i.id} value={String(i.id)}>
                      {i.code} · {i.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            {warehouses.length > 0 && (
              <div>
                <Label htmlFor="adj-wh">Warehouse</Label>
                <Select
                  value={adjustForm.warehouse_id}
                  onValueChange={(v) => setAdjustForm({ ...adjustForm, warehouse_id: v })}
                >
                  <SelectTrigger id="adj-wh">
                    <SelectValue placeholder="None" />
                  </SelectTrigger>
                  <SelectContent>
                    {warehouses.map((w) => (
                      <SelectItem key={w.id} value={String(w.id)}>
                        {w.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            )}
            <div className="grid grid-cols-2 gap-3">
              <div>
                <Label htmlFor="adj-dir">Direction</Label>
                <Select
                  value={adjustForm.direction}
                  onValueChange={(v) =>
                    setAdjustForm({ ...adjustForm, direction: v as 'inbound' | 'outbound' })
                  }
                >
                  <SelectTrigger id="adj-dir">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="inbound">Inbound (stock in)</SelectItem>
                    <SelectItem value="outbound">Outbound (stock out)</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div>
                <Label htmlFor="adj-date">Date</Label>
                <Input
                  id="adj-date"
                  type="date"
                  value={adjustForm.date}
                  onChange={(e) => setAdjustForm({ ...adjustForm, date: e.target.value })}
                  required
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div>
                <Label htmlFor="adj-qty">Quantity *</Label>
                <Input
                  id="adj-qty"
                  type="number"
                  step="0.0001"
                  min="0.0001"
                  value={adjustForm.qty}
                  onChange={(e) => setAdjustForm({ ...adjustForm, qty: e.target.value })}
                  required
                />
              </div>
              {adjustForm.direction === 'inbound' && (
                <div>
                  <Label htmlFor="adj-cost">Unit cost *</Label>
                  <Input
                    id="adj-cost"
                    type="number"
                    step="0.01"
                    min="0"
                    value={adjustForm.unit_cost}
                    onChange={(e) => setAdjustForm({ ...adjustForm, unit_cost: e.target.value })}
                    required
                  />
                </div>
              )}
            </div>
            <div>
              <Label htmlFor="adj-memo">Memo</Label>
              <Input
                id="adj-memo"
                value={adjustForm.memo}
                onChange={(e) => setAdjustForm({ ...adjustForm, memo: e.target.value })}
              />
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                className="h-4 w-4"
                checked={adjustForm.post_journal}
                onChange={(e) => setAdjustForm({ ...adjustForm, post_journal: e.target.checked })}
              />
              Post a journal entry to the ledger
            </label>
            <div className="flex justify-end gap-2 pt-2">
              <Button type="button" variant="outline" onClick={() => setAdjustModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={adjusting}>
                {adjusting ? 'Saving…' : 'Adjust stock'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      {deleteItemDialog}
    </div>
  );
}
