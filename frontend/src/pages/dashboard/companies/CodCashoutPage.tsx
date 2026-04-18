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
import { Loader2, Plus, MoreHorizontal, Edit2, Trash2, Package } from 'lucide-react'

interface CodCashout {
  id: number
  vendor_id: number
  vendor_name: string
  date: string
  collection: number
  shipping_charges: number
  commission: number
  processing_fee: number
  net_cashout: number
  status: 'pending' | 'completed'
}

interface Vendor {
  id: number
  name: string
}

export default function CodCashoutPage() {
  const { id: companyId } = useParams<{ id: string }>()
  const [cashouts, setCashouts] = useState<CodCashout[]>([])
  const [vendors, setVendors] = useState<Vendor[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)

  const [filters, setFilters] = useState({
    status: 'all',
  })

  const [formData, setFormData] = useState({
    vendor_id: '',
    date: new Date().toISOString().split('T')[0],
    collection: '',
    shipping_charges: '',
    commission: '',
    processing_fee: '',
  })

  useEffect(() => {
    loadCashoutAndVendors()
  }, [companyId, filters])

  const loadCashoutAndVendors = async () => {
    try {
      setIsLoading(true)
      setError(null)

      const params: any = {}
      if (filters.status !== 'all') params.status = filters.status

      const [cashoutRes, vendorRes] = await Promise.all([
        api.get(`/companies/${companyId}/cod-cashout`, { params }),
        api.get(`/companies/${companyId}/vendors`),
      ])

      setCashouts(cashoutRes.data)
      setVendors(vendorRes.data)
    } catch (err) {
      setError('Failed to load COD cashout data. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateCashout = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!formData.vendor_id || !formData.collection) {
      setError('Please fill in all required fields')
      return
    }

    try {
      setIsCreating(true)
      setError(null)

      const payload = {
        vendor_id: parseInt(formData.vendor_id),
        date: formData.date,
        collection: parseFloat(formData.collection),
        shipping_charges: parseFloat(formData.shipping_charges) || 0,
        commission: parseFloat(formData.commission) || 0,
        processing_fee: parseFloat(formData.processing_fee) || 0,
      }

      if (editingId) {
        await api.put(
          `/companies/${companyId}/cod-cashout/${editingId}`,
          payload
        )
      } else {
        await api.post(`/companies/${companyId}/cod-cashout`, payload)
      }

      setDialogOpen(false)
      setEditingId(null)
      setFormData({
        vendor_id: '',
        date: new Date().toISOString().split('T')[0],
        collection: '',
        shipping_charges: '',
        commission: '',
        processing_fee: '',
      })
      await loadCashoutAndVendors()
    } catch (err) {
      setError('Failed to save cashout. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (cashoutId: number) => {
    if (!confirm('Are you sure you want to delete this cashout?')) return

    try {
      await api.delete(`/companies/${companyId}/cod-cashout/${cashoutId}`)
      await loadCashoutAndVendors()
    } catch (err) {
      setError('Failed to delete cashout. Please try again.')
      console.error('Error:', err)
    }
  }

  const handleComplete = async (cashoutId: number) => {
    try {
      await api.patch(`/companies/${companyId}/cod-cashout/${cashoutId}/complete`)
      await loadCashoutAndVendors()
    } catch (err) {
      setError('Failed to update cashout status. Please try again.')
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

  const totalCollection = cashouts.reduce((sum, c) => sum + c.collection, 0)
  const totalCharges = cashouts.reduce(
    (sum, c) => sum + (c.shipping_charges + c.commission + c.processing_fee),
    0
  )
  const totalCashout = cashouts.reduce((sum, c) => sum + c.net_cashout, 0)

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-3xl font-bold text-gray-900">COD Cashout</h1>
          <p className="text-gray-600 mt-1">
            Track COD collections and vendor payouts
          </p>
        </div>
        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
          <DialogTrigger asChild>
            <Button className="gap-2">
              <Plus className="w-4 h-4" />
              New Cashout
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>
                {editingId ? 'Edit' : 'Create'} COD Cashout
              </DialogTitle>
              <DialogDescription>
                Record a COD cashout to vendor
              </DialogDescription>
            </DialogHeader>

            <form onSubmit={handleCreateCashout} className="space-y-4">
              {error && (
                <div className="p-3 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700">
                  {error}
                </div>
              )}

              <div>
                <Label htmlFor="vendor">Vendor *</Label>
                <Select
                  value={formData.vendor_id}
                  onValueChange={(value) =>
                    setFormData({ ...formData, vendor_id: value })
                  }
                  disabled={isCreating}
                >
                  <SelectTrigger id="vendor">
                    <SelectValue placeholder="Select vendor" />
                  </SelectTrigger>
                  <SelectContent>
                    {vendors.map((vendor) => (
                      <SelectItem key={vendor.id} value={vendor.id.toString()}>
                        {vendor.name}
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
                <Label htmlFor="collection">Collection Amount *</Label>
                <Input
                  id="collection"
                  type="number"
                  step="0.01"
                  placeholder="0.00"
                  value={formData.collection}
                  onChange={(e) =>
                    setFormData({ ...formData, collection: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="shipping">Shipping Charges</Label>
                <Input
                  id="shipping"
                  type="number"
                  step="0.01"
                  placeholder="0.00"
                  value={formData.shipping_charges}
                  onChange={(e) =>
                    setFormData({
                      ...formData,
                      shipping_charges: e.target.value,
                    })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="commission">Commission</Label>
                <Input
                  id="commission"
                  type="number"
                  step="0.01"
                  placeholder="0.00"
                  value={formData.commission}
                  onChange={(e) =>
                    setFormData({ ...formData, commission: e.target.value })
                  }
                  disabled={isCreating}
                />
              </div>

              <div>
                <Label htmlFor="processing">Processing Fee</Label>
                <Input
                  id="processing"
                  type="number"
                  step="0.01"
                  placeholder="0.00"
                  value={formData.processing_fee}
                  onChange={(e) =>
                    setFormData({
                      ...formData,
                      processing_fee: e.target.value,
                    })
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
                      vendor_id: '',
                      date: new Date().toISOString().split('T')[0],
                      collection: '',
                      shipping_charges: '',
                      commission: '',
                      processing_fee: '',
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
      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Collection</p>
          <p className="text-2xl font-bold text-gray-900 mt-2">
            {formatCurrency(totalCollection)}
          </p>
        </Card>
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Charges</p>
          <p className="text-2xl font-bold text-red-600 mt-2">
            {formatCurrency(totalCharges)}
          </p>
        </Card>
        <Card className="p-4">
          <p className="text-sm text-gray-600">Total Net Cashout</p>
          <p className="text-2xl font-bold text-green-600 mt-2">
            {formatCurrency(totalCashout)}
          </p>
        </Card>
      </div>

      {/* Filter */}
      <Card className="p-4">
        <div>
          <Label className="text-xs mb-2">Status</Label>
          <Select
            value={filters.status}
            onValueChange={(value) =>
              setFilters({ ...filters, status: value })
            }
          >
            <SelectTrigger className="w-40 h-8">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">All Status</SelectItem>
              <SelectItem value="pending">Pending</SelectItem>
              <SelectItem value="completed">Completed</SelectItem>
            </SelectContent>
          </Select>
        </div>
      </Card>

      {/* Table */}
      <Card>
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Vendor</TableHead>
                <TableHead>Date</TableHead>
                <TableHead>Collection</TableHead>
                <TableHead>Shipping</TableHead>
                <TableHead>Commission</TableHead>
                <TableHead>Processing</TableHead>
                <TableHead>Net Cashout</TableHead>
                <TableHead>Status</TableHead>
                <TableHead className="text-right">Actions</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {cashouts.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={9} className="text-center py-8">
                    <Package className="w-12 h-12 text-gray-300 mx-auto mb-2" />
                    <p className="text-gray-500">No cashouts found</p>
                  </TableCell>
                </TableRow>
              ) : (
                cashouts.map((cashout) => (
                  <TableRow key={cashout.id}>
                    <TableCell className="font-medium">
                      {cashout.vendor_name}
                    </TableCell>
                    <TableCell className="text-sm">
                      {formatDate(cashout.date)}
                    </TableCell>
                    <TableCell>{formatCurrency(cashout.collection)}</TableCell>
                    <TableCell>
                      {formatCurrency(cashout.shipping_charges)}
                    </TableCell>
                    <TableCell>{formatCurrency(cashout.commission)}</TableCell>
                    <TableCell>{formatCurrency(cashout.processing_fee)}</TableCell>
                    <TableCell className="font-semibold">
                      {formatCurrency(cashout.net_cashout)}
                    </TableCell>
                    <TableCell>
                      <Badge
                        variant={
                          cashout.status === 'completed'
                            ? 'default'
                            : 'secondary'
                        }
                      >
                        {cashout.status}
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
                          {cashout.status === 'pending' && (
                            <DropdownMenuItem
                              onClick={() => handleComplete(cashout.id)}
                            >
                              Mark Complete
                            </DropdownMenuItem>
                          )}
                          <DropdownMenuItem
                            onClick={() => {
                              setEditingId(cashout.id)
                              setFormData({
                                vendor_id: cashout.vendor_id.toString(),
                                date: cashout.date,
                                collection: cashout.collection.toString(),
                                shipping_charges: cashout.shipping_charges.toString(),
                                commission: cashout.commission.toString(),
                                processing_fee: cashout.processing_fee.toString(),
                              })
                              setDialogOpen(true)
                            }}
                          >
                            <Edit2 className="w-4 h-4 mr-2" />
                            Edit
                          </DropdownMenuItem>
                          <DropdownMenuItem
                            onClick={() => handleDelete(cashout.id)}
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
