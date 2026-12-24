import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Plus, Pencil, Trash2, Folder, FolderTree } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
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
import { cn } from '@/lib/utils';

interface Category {
  id: number;
  name: string;
  type: 'income' | 'expense';
  parent_id?: number;
  children?: Category[];
}

type CategoryType = 'income' | 'expense';

export default function CategoriesPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [incomeCategories, setIncomeCategories] = useState<Category[]>([]);
  const [expenseCategories, setExpenseCategories] = useState<Category[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [activeTab, setActiveTab] = useState<CategoryType>('income');
  const [modalOpen, setModalOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [saving, setSaving] = useState(false);
  const [form, setForm] = useState({
    name: '',
    type: 'income' as CategoryType,
    parent_id: '',
  });
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  useEffect(() => {
    loadCategories();
  }, [companyId]);

  useEffect(() => {
    setPage(1);
  }, [activeTab, perPage]);

  async function loadCategories() {
    try {
      setIsLoading(true);
      const [incRows, expRows] = await Promise.all([
        fetchAllPages<any>(`/companies/${companyId}/categories`, { type: 'income' }),
        fetchAllPages<any>(`/companies/${companyId}/categories`, { type: 'expense' }),
      ]);
      setIncomeCategories(incRows);
      setExpenseCategories(expRows);
    } catch {
      toast.error('Failed to load categories');
    } finally {
      setIsLoading(false);
    }
  }

  function openCreate(type: CategoryType) {
    setEditingId(null);
    setForm({ name: '', type, parent_id: '' });
    setModalOpen(true);
  }

  function openEdit(cat: Category) {
    setEditingId(cat.id);
    setForm({
      name: cat.name,
      type: cat.type,
      parent_id: cat.parent_id ? String(cat.parent_id) : '',
    });
    setModalOpen(true);
  }

  async function handleSave(e: React.FormEvent) {
    e.preventDefault();
    if (!form.name.trim()) {
      toast.error('Category name is required');
      return;
    }
    try {
      setSaving(true);
      const payload: Record<string, unknown> = {
        name: form.name,
        type: form.type,
      };
      if (form.parent_id) payload.parent_id = parseInt(form.parent_id);

      if (editingId) {
        await api.put(`/companies/${companyId}/categories/${editingId}`, payload);
        toast.success('Category updated');
      } else {
        await api.post(`/companies/${companyId}/categories`, payload);
        toast.success('Category created');
        setPage(1);
      }
      setModalOpen(false);
      await loadCategories();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save category');
    } finally {
      setSaving(false);
    }
  }

  async function handleDelete(id: number) {
    if (!confirm('Delete this category?')) return;
    try {
      await api.delete(`/companies/${companyId}/categories/${id}`);
      toast.success('Category deleted');
      await loadCategories();
    } catch {
      toast.error('Failed to delete category');
    }
  }

  const activeList = activeTab === 'income' ? incomeCategories : expenseCategories;
  const pageRows = useMemo(
    () => activeList.slice((page - 1) * perPage, page * perPage),
    [activeList, page, perPage],
  );

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="text-2xl font-bold">Categories</h1>
          <p className="text-sm text-muted-foreground">
            Manage income and expense categories
          </p>
        </div>
        <Button onClick={() => openCreate(activeTab)}>
          <Plus className="mr-2 h-4 w-4" /> New Category
        </Button>
      </div>

      <div className="flex gap-2 border-b">
        {(['income', 'expense'] as const).map((tab) => (
          <button
            key={tab}
            onClick={() => setActiveTab(tab)}
            className={cn(
              'px-4 py-2.5 text-sm font-medium border-b-2 transition-colors',
              activeTab === tab
                ? 'border-primary text-primary'
                : 'border-transparent text-muted-foreground hover:text-foreground'
            )}
          >
            {tab === 'income' ? 'Income' : 'Expense'} Categories
          </button>
        ))}
      </div>

      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2 text-base">
            <FolderTree
              className={cn(
                'h-5 w-5',
                activeTab === 'income' ? 'text-emerald-500' : 'text-red-500'
              )}
            />
            {activeTab === 'income' ? 'Income' : 'Expense'} Categories
          </CardTitle>
        </CardHeader>
        <CardContent>
          {isLoading ? (
            <div className="space-y-2">
              {[1, 2, 3].map((i) => (
                <div key={i} className="h-10 rounded bg-muted animate-pulse" />
              ))}
            </div>
          ) : activeList.length === 0 ? (
            <p className="text-sm text-muted-foreground py-8 text-center">
              No {activeTab} categories yet
            </p>
          ) : (
            <>
              <CategoryTree
                items={pageRows}
                depth={0}
                onEdit={openEdit}
                onDelete={handleDelete}
              />
              <Pagination
                page={page}
                perPage={perPage}
                total={activeList.length}
                onPageChange={setPage}
                onPerPageChange={setPerPage}
              />
            </>
          )}
        </CardContent>
      </Card>

      <Dialog open={modalOpen} onOpenChange={setModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editingId ? 'Edit Category' : 'Create Category'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSave} className="space-y-4">
            <div className="space-y-2">
              <Label>Type</Label>
              <Select
                value={form.type}
                onValueChange={(v) => setForm({ ...form, type: v as CategoryType, parent_id: '' })}
              >
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="income">Income</SelectItem>
                  <SelectItem value="expense">Expense</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label htmlFor="cat-name">Category Name</Label>
              <Input
                id="cat-name"
                value={form.name}
                onChange={(e) => setForm({ ...form, name: e.target.value })}
                placeholder="e.g. Delivery Fees"
                disabled={saving}
                required
              />
            </div>
            <div className="space-y-2">
              <Label>Parent Category (optional)</Label>
              <Select
                value={form.parent_id || 'none'}
                onValueChange={(v) => setForm({ ...form, parent_id: v === 'none' ? '' : v })}
              >
                <SelectTrigger>
                  <SelectValue placeholder="No parent (top-level)" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="none">No parent (top-level)</SelectItem>
                  {(form.type === 'income' ? incomeCategories : expenseCategories).map((c) => (
                    <SelectItem key={c.id} value={String(c.id)}>
                      {c.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="flex justify-end gap-2">
              <Button
                type="button"
                variant="outline"
                onClick={() => setModalOpen(false)}
                disabled={saving}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={saving}>
                {saving ? 'Saving...' : editingId ? 'Update' : 'Create'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function CategoryTree({
  items,
  depth,
  onEdit,
  onDelete,
}: {
  items: Category[];
  depth: number;
  onEdit: (cat: Category) => void;
  onDelete: (id: number) => void;
}) {
  return (
    <ul className="space-y-1">
      {items.map((cat) => (
        <li key={cat.id}>
          <div
            className="flex items-center justify-between rounded-md px-2 py-2 hover:bg-muted/50"
            style={{ paddingLeft: `${depth * 20 + 8}px` }}
          >
            <div className="flex items-center gap-2">
              <Folder className="h-4 w-4 text-muted-foreground" />
              <span className="text-sm font-medium">{cat.name}</span>
            </div>
            <div className="flex items-center gap-1">
              <Button aria-label="Edit" size="sm" variant="ghost" onClick={() => onEdit(cat)}>
                <Pencil className="h-3.5 w-3.5" />
              </Button>
              <Button aria-label="Delete"
                size="sm"
                variant="ghost"
                className="text-red-600 hover:text-red-700"
                onClick={() => onDelete(cat.id)}
              >
                <Trash2 className="h-3.5 w-3.5" />
              </Button>
            </div>
          </div>
          {cat.children && cat.children.length > 0 && (
            <CategoryTree
              items={cat.children}
              depth={depth + 1}
              onEdit={onEdit}
              onDelete={onDelete}
            />
          )}
        </li>
      ))}
    </ul>
  );
}
