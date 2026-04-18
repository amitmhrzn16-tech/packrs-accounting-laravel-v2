import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import { formatCurrency, formatDate } from '@/lib/utils'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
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
import { Loader2, Plus, MoreHorizontal, Edit2, Trash2, Banknote } from 'lucide-react'

interface DailyCash {
  id: number
  staff_id: number
  staff_name: string
  date: string
  category: string
  amount: number
  description: string
  status: 'pending' | 'approved' | 'rejected'
}

interface Staff {
  id: number
  name: string
}

export default function DailyCashPage() {
  const { id: companyId } = useParams<{ id: string }>()
  const [dailyCash, setDailyCash] = useState<DailyCash[]>([])
  const [staffList, setStaffList] = useState<Staff[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)

  const [filters, setFilters] = useState({
    date: '',
    staff_id: 'all',
    status: 'all',
  })

  const [formData, setFormData] = useState({
    staff_id: '',
    date: new Date().toISOString().split('T')[0],
    category: '',
    amount: '',
    description: '',
  })

  useEffect(() => {
    loadDailyCashAndStaff()
  }, [companyId, filters])

  const loadDailyCashAndStaff = async () => {
    try {
      setIsLoading(true)
      setError(null)

      const params: any = {}
      if (filters.date) params.date = filters.date
      if (filters.staff_id !== 'all') params.staff_id = filters.staff_id
      if (filters.status !== 'all') params.status = filters.status

      const [cashRes, staffRes] = await Promise.all([
        api.get(`/companies/${companyId}/daily-cash`, { params }),
        api.get(`/companies/${companyId}/staff`),
      ])

      setDailyCash(cashRes.data)
      setStaffList(staffRes.data)
    } catch (err) {
      setError('Failed to load daily cash entries. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateEntry = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!formData.staff_id || !formData.amount || !formData.category) {
      setError('Please fill in all required fields')
      return
    }

    try {
      setIsCreating(true)
      setError(null)

      if (editingId) {
        await api.put(`/companies/${companyId}/daily-cash/${editingId}`, {
          staff_id: parseInt(formData.staff_id),
          date: formData.date,
          category: formData.category,
          amount: parseFloat(formData.amount),
          description: formData.description,
        })
      } else {
        await api.post(`/companies/${companyId}/daily-cash`, {
          staff_id: parseInt(formData.staff_id),
          date: formData.date,
          category: formData.category,
          amount: parseFloat(formData.amount),
          description: formData.description,
        })
      }

      setDialogOpen(false)
      setEditingId(null)
      setFormData({
        staff_id: '',
        date: new Date().toISOString().split('T')[0],
        category: '',
        amount: '',
        description: '',
      })
      await loadDailyCashAndStaff()
    } catch (err) {
      setError('Failed to save entry. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleApprove = async (entryId: number) => {
    try {
      await api.patch(`/companies/${companyId}/daily-cash/${entryId}/approve`)
      await loadDailyCashAndStaff()
    } catch (err) {
      setError('Failed to approve entry. Please try again.')
      console.error('Error:', err)
    }
  }

  const handleReject = async (entryId: number) => {
    try {
      await api.patch(`/companies/${companyId}/daily-cash/${entryId}/reject`)
      await loadDailyCashAndStaff()
    } catch (err) {
      setError('Failed to reject entry. Please try again.')
      console.error('Error:', err)
    }
  }

  const handleDelete = async (entryId: number) => {
    if (!confirm('Are you sure you want to delete this entry?')) return

    try {
      await api.delete(`/companies/${companyId}/daily-cash/${entryId}`)
      await loadDailyCashAndStaff()
    } catch (err) {
      setError('Failed to delete entry. Please try again.')
      console.error('Error:', err)
    }
  }

  if (isLoading) {
    return (
      <div className="flex items-center justify-center min-h-screen">
        <Loader2 className="w-8 h-8 animate-spin text-blue-600" />
      </div>
    )
  }

  const totalAmount = dailyCash.reduce((sum, entry) => sum + entry.amount, 0)
  const approvedAmount = dailyCash
    .filter((e) => e.status === 'approved')
    .reduce((sum, entry) => sum + entry.amount, 0)

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-3xl font-bold text-gray-900">Daily Cash</h1>
          <p className="text-gray-600 mt-1">
            Track daily cash expenses
          </p>
        </div>
        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
          <DialogTrigger asChild>
            <Button className="gap-2">
              <Plus className="w-4 h-4" />
              Add Entry
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>
                {editingId ? 'Edit' : 'Add'} Daily Cash Entry
              </DialogTitle>
              <DialogDescription>
                Record daily cash expense
              </DialogDescription>
            </DialogHeader>

            <form onSubmit={handleCreateEntry} className="space-y-4">
              {error && (
                <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700">
                  {error}
                </div>
              )}

              <div>
                <Label htmlFor="staff">Staff Member *</Label>
                <Select
                  value={formData.staff_id}
                  onValueChange={(value) =>
                    setFormData({ ...formData, staff_id: value })
                  }
                  disabled={isCreating}
                >
                  <SelectTrigger id="staff">
                    <SelectValue placeholder="Select staff member" />
                  </SelectTrigger>
                  <SelectContent>
                    {staffList.map((member) => (
                      <SelectItem key={member.id} value={member.id.toString()}>
                        {member.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>

              <div>
                <Label htmlFor="date">Date</Label>
                <Input
                  id="date"
                  type="date"
                  value={formData.date}
                  onChange={(e) =>
                    setFormData({ ...formData, date: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="category">Category *</Label>
                <Input
                  id="category"
                  placeholder="e.g., Fuel, Maintenance"
                  value={formData.category}
                  onChange={(e) =>
                    setFormData({ ...formData, category: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="amount">Amount *</Label>
                <Input
                  id="amount"
                  type="number"
                  step="0.01"
                  placeholder="0.00"
                  value={formData.amount}
                  onChange={(e) =>
                    setFormData({ ...formData, amount: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="description">Description</Label>
                <Input
                  id="description"
                  placeholder="Additional details"
                  value={formData.description}
                  onChange={(e) =>
                    setFormData({ ...formData, description: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div className="flex gap-3 justify-end pt-4">
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => {
                    setDialogOpen(false)
                    setEditingId(null)
                    setFormData({
                      staff_id: '',
                      date: new Date().toISOString().split('T')[0],
                      category: '',
                      amount: '',
                      description: '',
                    })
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

      {/* Summary Cards */}
      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Entries</p>
          <p className="text-2xl font-bold text-gray-900 mt-2">
            {formatCurrency(totalAmount)}
          </p>
        </Card>
        <Card className="p-4">
          <p className="text-sm text-gray-600">Approved Amount</p>
          <p className="text-2xl font-bold text-green-600 mt-2">
            {formatCurrency(approvedAmount)}
          </p>
        </Card>
      </div>

      {/* Filters */}
      <Card className="p-4">
        <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
          <div>
            <Label className="text-xs mb-1">Date</Label>
            <Input
              type="date"
              value={filters.date}
              onChange={(e) =>
                setFilters({ ...filters, date: e.target.value })
              }
              className="h-8"
            />
          </div>
          <div>
            <Label className="text-xs mb-1">Staff</Label>
            <Select
              value={filters.staff_id}
              onValueChange={(value) =>
                setFilters({ ...filters, staff_id: value })
              }
            >
              <SelectTrigger className="h-8">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All Staff</SelectItem>
                {staffList.map((member) => (
                  <SelectItem key={member.id} value={member.id.toString()}>
                    {member.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div>
            <Label className="text-xs mb-1">Status</Label>
            <Select
              value={filters.status}
              onValueChange={(value) =>
                setFilters({ ...filters, status: value })
              }
            >
              <SelectTrigger className="h-8">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All Status</SelectItem>
                <SelectItem value="pending">Pending</SelectItem>
                <SelectItem value="approved">Approved</SelectItem>
                <SelectItem value="rejected">Rejected</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </div>
      </Card>

      {/* Table */}
      <Card>
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Date</TableHead>
                <TableHead>Staff</TableHead>
                <TableHead>Category</TableHead>
                <TableHead>Amount</TableHead>
                <TableHead>Description</TableHead>
                <TableHead>Status</TableHead>
                <TableHead className="text-right">Actions</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {dailyCash.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={7} className="text-center py-8">
                    <Banknote className="w-12 h-12 text-gray-300 mx-auto mb-2" />
                    <p className="text-gray-500">No entries found</p>
                  </TableCell>
                </TableRow>
              ) : (
                dailyCash.map((entry) => (
                  <TableRow key={entry.id}>
                    <TableCell className="text-sm">
                      {formatDate(entry.date)}
                    </TableCell>
                    <TableCell className="font-medium">
                      {entry.staff_name}
                    </TableCell>
                    <TableCell className="text-sm">{entry.category}</TableCell>
                    <TableCell>{formatCurrency(entry.amount)}</TableCell>
                    <TableCell className="text-sm text-gray-600">
                      {entry.description}
                    </TableCell>
                    <TableCell>
                      <Badge
                        variant={
                          entry.status === 'approved'
                            ? 'default'
                            : entry.status === 'rejected'
                              ? 'destructive'
                              : 'secondary'
                        }
                      >
                        {entry.status}
                      </Badge>
                    </TableCell>
                    <TableCell className="text-right">
                      <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                          <Button variant="ghost" size="sm">
                            <MoreHorizontal className="w-4 h-4" />
                          </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                          {entry.status === 'pending' && (
                            <>
                              <DropdownMenuItem
                                onClick={() => handleApprove(entry.id)}
                              >
                                Approve
                              </DropdownMenuItem>
                              <DropdownMenuItem
                                onClick={() => handleReject(entry.id)}
                              >
                                Reject
                              </DropdownMenuItem>
                            </>
                          )}
                          <DropdownMenuItem
                            onClick={() => {
                              setEditingId(entry.id)
                              setFormData({
                                staff_id: entry.staff_id.toString(),
                                date: entry.date,
                                category: entry.category,
                                amount: entry.amount.toString(),
                                description: entry.description,
                              })
                              setDialogOpen(true)
                            }}
                          >
                            <Edit2 className="w-4 h-4 mr-2" />
                            Edit
                          </DropdownMenuItem>
                          <DropdownMenuItem
                            onClick={() => handleDelete(entry.id)}
                            className="text-red-600"
                          >
                            <Trash2 className="w-4 h-4 mr-2" />
                            Delete
                          </DropdownMenuItem>
                        </DropdownMenuContent>
                      </DropdownMenu>
                    </TableCell>
                  </TableRow>
                ))
              )}
            </TableBody>
          </Table>
        </div>
      </Card>
    </div>
  )
}
