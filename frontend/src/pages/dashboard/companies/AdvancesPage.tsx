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
import { Loader2, Plus, MoreHorizontal, Edit2, Trash2, Gift } from 'lucide-react'

interface Advance {
  id: number
  staff_id: number
  staff_name: string
  amount: number
  date: string
  recovered: number
  remaining: number
  status: 'pending' | 'partial' | 'recovered'
}

interface Staff {
  id: number
  name: string
}

export default function AdvancesPage() {
  const { id: companyId } = useParams<{ id: string }>()
  const [advances, setAdvances] = useState<Advance[]>([])
  const [staffList, setStaffList] = useState<Staff[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [recoveryDialogOpen, setRecoveryDialogOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [recoveryAdvanceId, setRecoveryAdvanceId] = useState<number | null>(null)

  const [formData, setFormData] = useState({
    staff_id: '',
    amount: '',
    date: new Date().toISOString().split('T')[0],
  })

  const [recoveryAmount, setRecoveryAmount] = useState('')

  useEffect(() => {
    loadAdvancesAndStaff()
  }, [companyId])

  const loadAdvancesAndStaff = async () => {
    try {
      setIsLoading(true)
      setError(null)

      const [advanceRes, staffRes] = await Promise.all([
        api.get(`/companies/${companyId}/advances`),
        api.get(`/companies/${companyId}/staff`),
      ])

      setAdvances(advanceRes.data)
      setStaffList(staffRes.data)
    } catch (err) {
      setError('Failed to load advances. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateAdvance = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!formData.staff_id || !formData.amount) {
      setError('Please fill in all required fields')
      return
    }

    try {
      setIsCreating(true)
      setError(null)

      if (editingId) {
        await api.put(`/companies/${companyId}/advances/${editingId}`, {
          staff_id: parseInt(formData.staff_id),
          amount: parseFloat(formData.amount),
          date: formData.date,
        })
      } else {
        await api.post(`/companies/${companyId}/advances`, {
          staff_id: parseInt(formData.staff_id),
          amount: parseFloat(formData.amount),
          date: formData.date,
        })
      }

      setDialogOpen(false)
      setEditingId(null)
      setFormData({
        staff_id: '',
        amount: '',
        date: new Date().toISOString().split('T')[0],
      })
      await loadAdvancesAndStaff()
    } catch (err) {
      setError('Failed to save advance. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleRecoverAmount = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!recoveryAmount || !recoveryAdvanceId) {
      setError('Please enter a recovery amount')
      return
    }

    try {
      setIsCreating(true)
      setError(null)

      await api.post(`/companies/${companyId}/advances/${recoveryAdvanceId}/recover`, {
        amount: parseFloat(recoveryAmount),
      })

      setRecoveryDialogOpen(false)
      setRecoveryAdvanceId(null)
      setRecoveryAmount('')
      await loadAdvancesAndStaff()
    } catch (err) {
      setError('Failed to record recovery. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (advanceId: number) => {
    if (!confirm('Are you sure you want to delete this advance?')) return

    try {
      await api.delete(`/companies/${companyId}/advances/${advanceId}`)
      await loadAdvancesAndStaff()
    } catch (err) {
      setError('Failed to delete advance. Please try again.')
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

  const totalAdvanced = advances.reduce((sum, a) => sum + a.amount, 0)
  const totalRecovered = advances.reduce((sum, a) => sum + a.recovered, 0)
  const totalRemaining = advances.reduce((sum, a) => sum + a.remaining, 0)

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-3xl font-bold text-gray-900">Advances</h1>
          <p className="text-gray-600 mt-1">
            Track staff advances and recoveries
          </p>
        </div>
        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
          <DialogTrigger asChild>
            <Button className="gap-2">
              <Plus className="w-4 h-4" />
              Give Advance
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>
                {editingId ? 'Edit' : 'Give'} Advance
              </DialogTitle>
              <DialogDescription>
                Record an advance given to a staff member
              </DialogDescription>
            </DialogHeader>

            <form onSubmit={handleCreateAdvance} className="space-y-4">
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

              <div className="flex gap-3 justify-end pt-4">
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => {
                    setDialogOpen(false)
                    setEditingId(null)
                    setFormData({
                      staff_id: '',
                      amount: '',
                      date: new Date().toISOString().split('T')[0],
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

      {error && !dialogOpen && !recoveryDialogOpen && (
        <div className="p-4 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700">
          {error}
        </div>
      )}

      {/* Summary Cards */}
      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Advances</p>
          <p className="text-2xl font-bold text-gray-900 mt-2">
            {formatCurrency(totalAdvanced)}
          </p>
        </Card>
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Recovered</p>
          <p className="text-2xl font-bold text-green-600 mt-2">
            {formatCurrency(totalRecovered)}
          </p>
        </Card>
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Remaining</p>
          <p className="text-2xl font-bold text-orange-600 mt-2">
            {formatCurrency(totalRemaining)}
          </p>
        </Card>
      </div>

      {/* Advances Table */}
      <Card>
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Staff</TableHead>
                <TableHead>Date</TableHead>
                <TableHead>Amount</TableHead>
                <TableHead>Recovered</TableHead>
                <TableHead>Remaining</TableHead>
                <TableHead>Status</TableHead>
                <TableHead className="text-right">Actions</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {advances.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={7} className="text-center py-8">
                    <Gift className="w-12 h-12 text-gray-300 mx-auto mb-2" />
                    <p className="text-gray-500">No advances recorded</p>
                  </TableCell>
                </TableRow>
              ) : (
                advances.map((advance) => (
                  <TableRow key={advance.id}>
                    <TableCell className="font-medium">
                      {advance.staff_name}
                    </TableCell>
                    <TableCell className="text-sm">
                      {formatDate(advance.date)}
                    </TableCell>
                    <TableCell>{formatCurrency(advance.amount)}</TableCell>
                    <TableCell className="text-green-600">
                      {formatCurrency(advance.recovered)}
                    </TableCell>
                    <TableCell className="text-orange-600">
                      {formatCurrency(advance.remaining)}
                    </TableCell>
                    <TableCell>
                      <Badge
                        variant={
                          advance.status === 'recovered'
                            ? 'default'
                            : advance.status === 'partial'
                              ? 'secondary'
                              : 'outline'
                        }
                      >
                        {advance.status}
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
                          {advance.remaining > 0 && (
                            <DialogTrigger asChild>
                              <DropdownMenuItem
                                onSelect={() => {
                                  setRecoveryAdvanceId(advance.id)
                                  setRecoveryDialogOpen(true)
                                }}
                              >
                                Record Recovery
                              </DropdownMenuItem>
                            </DialogTrigger>
                          )}
                          <DropdownMenuItem
                            onClick={() => {
                              setEditingId(advance.id)
                              setFormData({
                                staff_id: advance.staff_id.toString(),
                                amount: advance.amount.toString(),
                                date: advance.date,
                              })
                              setDialogOpen(true)
                            }}
                          >
                            <Edit2 className="w-4 h-4 mr-2" />
                            Edit
                          </DropdownMenuItem>
                          <DropdownMenuItem
                            onClick={() => handleDelete(advance.id)}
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

      {/* Recovery Dialog */}
      <Dialog open={recoveryDialogOpen} onOpenChange={setRecoveryDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Record Advance Recovery</DialogTitle>
            <DialogDescription>
              Record how much of the advance was recovered
            </DialogDescription>
          </DialogHeader>

          <form onSubmit={handleRecoverAmount} className="space-y-4">
            {error && (
              <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700">
                {error}
              </div>
            )}

            <div>
              <Label htmlFor="recovery_amount">Recovery Amount *</Label>
              <Input
                id="recovery_amount"
                type="number"
                step="0.01"
                placeholder="0.00"
                value={recoveryAmount}
                onChange={(e) => setRecoveryAmount(e.target.value)}
                disabled={isCreating}
              />
            </div>

            <div className="flex gap-3 justify-end pt-4">
              <Button
                type="button"
                variant="outline"
                onClick={() => {
                  setRecoveryDialogOpen(false)
                  setRecoveryAdvanceId(null)
                  setRecoveryAmount('')
                }}
                disabled={isCreating}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={isCreating}>
                {isCreating ? (
                  <>
                    <Loader2 className="w-4 h-4 mr-2 animate-spin" />
                    Recording...
                  </>
                ) : (
                  'Record'
                )}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  )
}
