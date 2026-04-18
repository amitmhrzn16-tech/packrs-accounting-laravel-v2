import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import { Badge } from '@/components/ui/badge'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Loader2, Plus, MoreHorizontal, Edit2, Trash2, FolderOpen } from 'lucide-react'

interface Category {
  id: number
  name: string
  type: 'income' | 'expense'
  parent_id?: number
  children?: Category[]
}

export default function CategoriesPage() {
  const { id: companyId } = useParams<{ id: string }>()
  const [incomeCategories, setIncomeCategories] = useState<Category[]>([])
  const [expenseCategories, setExpenseCategories] = useState<Category[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)

  const [formData, setFormData] = useState({
    name: '',
    type: 'income',
    parent_id: '',
  })

  useEffect(() => {
    loadCategories()
  }, [companyId])

  const loadCategories = async () => {
    try {
      setIsLoading(true)
      setError(null)

      const [incomeRes, expenseRes] = await Promise.all([
        api.get(`/companies/${companyId}/categories?type=income`),
        api.get(`/companies/${companyId}/categories?type=expense`),
      ])

      setIncomeCategories(incomeRes.data)
      setExpenseCategories(expenseRes.data)
    } catch (err) {
      setError('Failed to load categories. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateCategory = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!formData.name.trim()) {
      setError('Category name is required')
      return
    }

    try {
      setIsCreating(true)
      setError(null)

      const payload: any = {
        name: formData.name,
        type: formData.type,
      }
      if (formData.parent_id) {
        payload.parent_id = parseInt(formData.parent_id)
      }

      if (editingId) {
        await api.put(
          `/companies/${companyId}/categories/${editingId}`,
          payload
        )
      } else {
        await api.post(`/companies/${companyId}/categories`, payload)
      }

      setDialogOpen(false)
      setEditingId(null)
      setFormData({ name: '', type: 'income', parent_id: '' })
      await loadCategories()
    } catch (err) {
      setError('Failed to save category. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (categoryId: number) => {
    if (!confirm('Are you sure you want to delete this category?')) return

    try {
      await api.delete(`/companies/${companyId}/categories/${categoryId}`)
      await loadCategories()
    } catch (err) {
      setError('Failed to delete category. Please try again.')
      console.error('Error:', err)
    }
  }

  const renderCategoryTree = (categories: Category[], level = 0) => {
    return (
      <div className="space-y-1">
        {categories.map((category) => (
          <div key={category.id}>
            <div
              className="flex items-center justify-between p-3 hover:bg-gray-50 rounded-lg"
              style={{ paddingLeft: `${level * 24 + 12}px` }}
            >
              <div className="flex items-center gap-2">
                {level > 0 && (
                  <div className="w-0.5 h-6 border-l border-gray-300 -ml-2" />
                )}
                <span className="text-sm font-medium text-gray-900">
                  {category.name}
                </span>
              </div>
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button variant="ghost" size="sm">
                    <MoreHorizontal className="w-4 h-4" />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  <DropdownMenuItem
                    onClick={() => {
                      setEditingId(category.id)
                      setFormData({
                        name: category.name,
                        type: category.type,
                        parent_id: category.parent_id?.toString() || '',
                      })
                      setDialogOpen(true)
                    }}
                  >
                    <Edit2 className="w-4 h-4 mr-2" />
                    Edit
                  </DropdownMenuItem>
                  <DropdownMenuItem
                    onClick={() => handleDelete(category.id)}
                    className="text-red-600"
                  >
                    <Trash2 className="w-4 h-4 mr-2" />
                    Delete
                  </DropdownMenuItem>
                </DropdownMenuContent>
              </DropdownMenu>
            </div>
            {category.children && category.children.length > 0 && (
              <div>
                {renderCategoryTree(category.children, level + 1)}
              </div>
            )}
          </div>
        ))}
      </div>
    )
  }

  if (isLoading) {
    return (
      <div className="flex items-center justify-center min-h-screen">
        <Loader2 className="w-8 h-8 animate-spin text-blue-600" />
      </div>
    )
  }

  const categories = formData.type === 'income' ? incomeCategories : expenseCategories

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-3xl font-bold text-gray-900">Categories</h1>
          <p className="text-gray-600 mt-1">
            Manage income and expense categories
          </p>
        </div>
        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
          <DialogTrigger asChild>
            <Button className="gap-2">
              <Plus className="w-4 h-4" />
              New Category
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>
                {editingId ? 'Edit' : 'Create'} Category
              </DialogTitle>
              <DialogDescription>
                Add a new category for organizing transactions
              </DialogDescription>
            </DialogHeader>

            <form onSubmit={handleCreateCategory} className="space-y-4">
              {error && (
                <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700">
                  {error}
                </div>
              )}

              <div>
                <Label htmlFor="type">Type</Label>
                <Select
                  value={formData.type}
                  onValueChange={(value) =>
                    setFormData({
                      ...formData,
                      type: value as 'income' | 'expense',
                      parent_id: '',
                    })
                  }
                  disabled={isCreating}
                >
                  <SelectTrigger id="type">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="income">Income</SelectItem>
                    <SelectItem value="expense">Expense</SelectItem>
                  </SelectContent>
                </Select>
              </div>

              <div>
                <Label htmlFor="name">Category Name *</Label>
                <Input
                  id="name"
                  placeholder="e.g., Delivery Fees"
                  value={formData.name}
                  onChange={(e) =>
                    setFormData({ ...formData, name: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="parent">Parent Category (Optional)</Label>
                <Select
                  value={formData.parent_id}
                  onValueChange={(value) =>
                    setFormData({ ...formData, parent_id: value })
                  }
                  disabled={isCreating}
                >
                  <SelectTrigger id="parent">
                    <SelectValue placeholder="No parent (top-level)" />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="">No parent (top-level)</SelectItem>
                    {categories.map((cat) => (
                      <SelectItem
                        key={cat.id}
                        value={cat.id.toString()}
                      >
                        {cat.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>

              <div className="flex gap-3 justify-end pt-4">
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => {
                    setDialogOpen(false)
                    setEditingId(null)
                    setFormData({ name: '', type: 'income', parent_id: '' })
                  }}
                  disabled={isCreating}
                >
                  Cancel
                </Button>
                <Button type="submit" disabled={isCreating}>
                  {isCreating ? (
                    <>
                      <Loader2 className="w-4 h-4 mr-2 animate-spin" />
                      Saving...
                    </>
                  ) : (
                    'Save'
                  )}
                </Button>
              </div>
            </form>
          </DialogContent>
        </Dialog>
      </div>

      {error && !dialogOpen && (
        <div className="p-4 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700">
          {error}
        </div>
      )}

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Income Categories */}
        <Card className="p-6">
          <div className="flex items-center gap-2 mb-6">
            <FolderOpen className="w-5 h-5 text-green-600" />
            <h2 className="text-lg font-semibold text-gray-900">
              Income Categories
            </h2>
          </div>

          {incomeCategories.length === 0 ? (
            <p className="text-center py-8 text-gray-500">
              No income categories yet
            </p>
          ) : (
            renderCategoryTree(incomeCategories)
          )}
        </Card>

        {/* Expense Categories */}
        <Card className="p-6">
          <div className="flex items-center gap-2 mb-6">
            <FolderOpen className="w-5 h-5 text-red-600" />
            <h2 className="text-lg font-semibold text-gray-900">
              Expense Categories
            </h2>
          </div>

          {expenseCategories.length === 0 ? (
            <p className="text-center py-8 text-gray-500">
              No expense categories yet
            </p>
          ) : (
            renderCategoryTree(expenseCategories)
          )}
        </Card>
      </div>
    </div>
  )
}
