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
import { Loader2, Plus, MoreHorizontal, Edit2, Trash2, Wallet } from 'lucide-react'

interface Salary {
  id: number
  staff_id: number
  staff_name: string
  month: string
  base_salary: number
  bonus: number
  deductions: number
  net_salary: number
  status: 'pending' | 'paid'
  paid_date?: string
}

interface Staff {
  id: number
  name: string
  salary: number
}

export default function SalaryPage() {
  const { id: companyId } = useParams<{ id: string }>()
  const [salaries, setSalaries] = useState<Salary[]>([])
  const [staffList, setStaffList] = useState<Staff[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)

  const [filters, setFilters] = useState({
    month: new Date().toISOString().slice(0, 7),
    staff_id: 'all',
  })

  const [formData, setFormData] = useState({
    staff_id: '',
    month: new Date().toISOString().slice(0, 7),
    base_salary: '',
    bonus: '0',
    deductions: '0',
  })

  useEffect(() => {
    loadSalariesAndStaff()
  }, [companyId, filters])

  const loadSalariesAndStaff = async () => {
    try {
      setIsLoading(true)
      setError(null)

      const params: any = {}
      if (filters.month) params.month = filters.month
      if (filters.staff_id !== 'all') params.staff_id = filters.staff_id

      const [salaryRes, staffRes] = await Promise.all([
        api.get(`/companies/${companyId}/salary`, { params }),
        api.get(`/companies/${companyId}/staff`),
      ])

      setSalaries(salaryRes.data)
      setStaffList(staffRes.data)
    } catch (err) {
      setError('Failed to load salary data. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateSalary = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!formData.staff_id || !formData.month || !formData.base_salary) {
      setError('Please fill in all required fields')
      return
    }

    try {
      setIsCreating(true)
      setError(null)

      const payload = {
        staff_id: parseInt(formData.staff_id),
        month: formData.month,
        base_salary: parseFloat(formData.base_salary),
        bonus: parseFloat(formData.bonus) || 0,
        deductions: parseFloat(formData.deductions) || 0,
      }

      if (editingId) {
        await api.put(
          `/companies/${companyId}/salary/${editingId}`,
          payload
        )
      } else {
        await api.post(`/companies/${companyId}/salary`, payload)
      }

      setDialogOpen(false)
      setEditingId(null)
      setFormData({
        staff_id: '',
        month: new Date().toISOString().slice(0, 7),
        base_salary: '',
        bonus: '0',
        deductions: '0',
      })
      await loadSalariesAndStaff()
    } catch (err) {
      setError('Failed to save salary. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (salaryId: number) => {
    if (!confirm('Are you sure you want to delete this salary entry?')) return

    try {
      await api.delete(`/companies/${companyId}/salary/${salaryId}`)
      await loadSalariesAndStaff()
    } catch (err) {
      setError('Failed to delete salary. Please try again.')
      console.error('Error:', err)
    }
  }

  const handleMarkAsPaid = async (salaryId: number) => {
    try {
      await api.patch(`/companies/${companyId}/salary/${salaryId}/mark-paid`)
      await loadSalariesAndStaff()
    } catch (err) {
      setError('Failed to update salary status. Please try again.')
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

  const totalBaseSalary = salaries.reduce((sum, s) => sum + s.base_salary, 0)
  const totalBonus = salaries.reduce((sum, s) => sum + s.bonus, 0)
  const totalDeductions = salaries.reduce((sum, s) => sum + s.deductions, 0)
  const totalNetSalary = salaries.reduce((sum, s) => sum + s.net_salary, 0)

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-3xl font-bold text-gray-900">Salary</h1>
          <p className="text-gray-600 mt-1">
            Manage salary payments and deductions
          </p>
        </div>
        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
          <DialogTrigger asChild>
            <Button className="gap-2">
              <Plus className="w-4 h-4" />
              Add Salary
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>
                {editingId ? 'Edit' : 'Create'} Salary Entry
              </DialogTitle>
              <DialogDescription>
                Add a salary entry for a staff member
              </DialogDescription>
            </DialogHeader>

            <form onSubmit={handleCreateSalary} className="space-y-4">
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
                <Label htmlFor="month">Month *</Label>
                <Input
                  id="month"
                  type="month"
                  value={formData.month}
                  onChange={(e) =>
                    setFormData({ ...formData, month: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="base_salary">Base Salary *</Label>
                <Input
                  id="base_salary"
                  type="number"
                  step="0.01"
                  placeholder="0.00"
                  value={formData.base_salary}
                  onChange={(e) =>
                    setFormData({ ...formData, base_salary: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="bonus">Bonus</Label>
                <Input
                  id="bonus"
                  type="number"
                  step="0.01"
                  placeholder="0.00"
                  value={formData.bonus}
                  onChange={(e) =>
                    setFormData({ ...formData, bonus: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="deductions">Deductions</Label>
                <Input
                  id="deductions"
                  type="number"
                  step="0.01"
                  placeholder="0.00"
                  value={formData.deductions}
                  onChange={(e) =>
                    setFormData({ ...formData, deductions: e.target.value })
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
                      month: new Date().toISOString().slice(0, 7),
                      base_salary: '',
                      bonus: '0',
                      deductions: '0',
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
      <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Base Salary</p>
          <p className="text-2xl font-bold text-gray-900 mt-2">
            {formatCurrency(totalBaseSalary)}
          </p>
        </Card>
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Bonus</p>
          <p className="text-2xl font-bold text-green-600 mt-2">
            +{formatCurrency(totalBonus)}
          </p>
        </Card>
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Deductions</p>
          <p className="text-2xl font-bold text-red-600 mt-2">
            -{formatCurrency(totalDeductions)}
          </p>
        </Card>
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Net Salary</p>
          <p className="text-2xl font-bold text-blue-600 mt-2">
            {formatCurrency(totalNetSalary)}
          </p>
        </Card>
      </div>

      {/* Filters */}
      <Card className="p-4">
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <Label className="text-xs mb-1">Month</Label>
            <Input
              type="month"
              value={filters.month}
              onChange={(e) =>
                setFilters({ ...filters, month: e.target.value })
              }
              className="h-8"
            />
          </div>
          <div>
            <Label className="text-xs mb-1">Staff Member</Label>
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
        </div>
      </Card>

      {/* Salaries Table */}
      <Card>
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Staff</TableHead>
                <TableHead>Month</TableHead>
                <TableHead>Base Salary</TableHead>
                <TableHead>Bonus</TableHead>
                <TableHead>Deductions</TableHead>
                <TableHead>Net Salary</TableHead>
                <TableHead>Status</TableHead>
                <TableHead className="text-right">Actions</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {salaries.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={8} className="text-center py-8">
                    <Wallet className="w-12 h-12 text-gray-300 mx-auto mb-2" />
                    <p className="text-gray-500">No salary entries found</p>
                  </TableCell>
                </TableRow>
              ) : (
                salaries.map((salary) => (
                  <TableRow key={salary.id}>
                    <TableCell className="font-medium">
                      {salary.staff_name}
                    </TableCell>
                    <TableCell className="text-sm">{salary.month}</TableCell>
                    <TableCell>{formatCurrency(salary.base_salary)}</TableCell>
                    <TableCell className="text-green-600">
                      +{formatCurrency(salary.bonus)}
                    </TableCell>
                    <TableCell className="text-red-600">
                      -{formatCurrency(salary.deductions)}
                    </TableCell>
                    <TableCell className="font-semibold">
                      {formatCurrency(salary.net_salary)}
                    </TableCell>
                    <TableCell>
                      <Badge
                        variant={
                          salary.status === 'paid' ? 'default' : 'secondary'
                        }
                      >
                        {salary.status}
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
                          <DropdownMenuItem
                            onClick={() => {
                              setEditingId(salary.id)
                              setFormData({
                                staff_id: salary.staff_id.toString(),
                                month: salary.month,
                                base_salary: salary.base_salary.toString(),
                                bonus: salary.bonus.toString(),
                                deductions: salary.deductions.toString(),
                              })
                              setDialogOpen(true)
                            }}
                          >
                            <Edit2 className="w-4 h-4 mr-2" />
                            Edit
                          </DropdownMenuItem>
                          {salary.status === 'pending' && (
                            <DropdownMenuItem
                              onClick={() => handleMarkAsPaid(salary.id)}
                            >
                              Mark as Paid
                            </DropdownMenuItem>
                          )}
                          <DropdownMenuItem
                            onClick={() => handleDelete(salary.id)}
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
