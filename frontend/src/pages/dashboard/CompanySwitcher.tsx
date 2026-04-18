import React, { useState, useEffect } from 'react'
import { useNavigate } from 'react-router-dom'
import api from '@/lib/api'
import { formatDate, formatCurrency } from '@/lib/utils'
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
import { Plus, Building2, Loader2 } from 'lucide-react'

interface Company {
  id: number
  name: string
  currency: string
  pan_vat: string | null
  created_at: string
}

export default function CompanySwitcher() {
  const [companies, setCompanies] = useState<Company[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const navigate = useNavigate()

  const [formData, setFormData] = useState({
    name: '',
    currency: 'USD',
    pan_vat: '',
  })

  useEffect(() => {
    loadCompanies()
  }, [])

  const loadCompanies = async () => {
    try {
      setIsLoading(true)
      setError(null)
      const response = await api.get('/companies')
      // API returns paginated response: { data: [...], current_page, ... }
      const data = response.data.data || response.data
      setCompanies(Array.isArray(data) ? data : [])
    } catch (err) {
      setError('Failed to load companies. Please try again.')
      console.error('Error loading companies:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateCompany = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!formData.name.trim()) {
      setError('Company name is required')
      return
    }

    try {
      setIsCreating(true)
      setError(null)
      const response = await api.post('/companies', formData)
      setCompanies([...companies, response.data])
      setDialogOpen(false)
      setFormData({ name: '', currency: 'USD', pan_vat: '' })
      navigate(`/dashboard/companies/${response.data.id}`)
    } catch (err) {
      setError('Failed to create company. Please try again.')
      console.error('Error creating company:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const createCompanyForm = (
    <form onSubmit={handleCreateCompany} className="space-y-4">
      {error && (
        <div className="p-3 bg-red-50 border border-red-100 rounded-lg text-sm text-red-700 animate-scale-in">
          {error}
        </div>
      )}

      <div className="space-y-1.5">
        <Label htmlFor="name" className="text-sm font-medium text-gray-700">Company Name *</Label>
        <Input
          id="name"
          placeholder="e.g., Packrs Express"
          value={formData.name}
          onChange={(e) => setFormData({ ...formData, name: e.target.value })}
          disabled={isCreating}
          className="h-11 rounded-lg border-gray-200 focus:border-indigo-500 focus:ring-indigo-500/20"
        />
      </div>

      <div className="space-y-1.5">
        <Label htmlFor="currency" className="text-sm font-medium text-gray-700">Currency</Label>
        <Select
          value={formData.currency}
          onValueChange={(value) => setFormData({ ...formData, currency: value })}
          disabled={isCreating}
        >
          <SelectTrigger id="currency" className="h-11 rounded-lg border-gray-200">
            <SelectValue />
          </SelectTrigger>
          <SelectContent className="rounded-xl">
            <SelectItem value="USD">USD - US Dollar</SelectItem>
            <SelectItem value="INR">INR - Indian Rupee</SelectItem>
            <SelectItem value="EUR">EUR - Euro</SelectItem>
            <SelectItem value="GBP">GBP - British Pound</SelectItem>
            <SelectItem value="PKR">PKR - Pakistani Rupee</SelectItem>
          </SelectContent>
        </Select>
      </div>

      <div className="space-y-1.5">
        <Label htmlFor="pan_vat" className="text-sm font-medium text-gray-700">PAN/VAT <span className="text-gray-400 font-normal">(Optional)</span></Label>
        <Input
          id="pan_vat"
          placeholder="e.g., ABC123DEF456"
          value={formData.pan_vat}
          onChange={(e) => setFormData({ ...formData, pan_vat: e.target.value })}
          disabled={isCreating}
          className="h-11 rounded-lg border-gray-200 focus:border-indigo-500 focus:ring-indigo-500/20"
        />
      </div>

      <div className="flex gap-3 justify-end pt-4">
        <Button
          type="button"
          variant="outline"
          onClick={() => setDialogOpen(false)}
          disabled={isCreating}
          className="rounded-lg"
        >
          Cancel
        </Button>
        <Button
          type="submit"
          disabled={isCreating}
          className="rounded-lg bg-gradient-to-r from-indigo-600 to-violet-600 hover:from-indigo-700 hover:to-violet-700 shadow-soft"
        >
          {isCreating ? (
            <>
              <Loader2 className="w-4 h-4 mr-2 animate-spin" />
              Creating...
            </>
          ) : (
            'Create Company'
          )}
        </Button>
      </div>
    </form>
  )

  if (isLoading) {
    return (
      <div className="flex items-center justify-center min-h-[60vh]">
        <div className="text-center">
          <Loader2 className="w-8 h-8 animate-spin text-indigo-600 mx-auto" />
          <p className="mt-3 text-sm text-gray-400">Loading companies...</p>
        </div>
      </div>
    )
  }

  return (
    <div className="space-y-6 animate-fade-in-up">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-bold text-gray-900 tracking-tight">Companies</h1>
          <p className="text-gray-500 mt-1 text-sm">
            Select a company to view and manage its accounting
          </p>
        </div>
        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
          <DialogTrigger asChild>
            <Button className="gap-2 rounded-xl bg-gradient-to-r from-indigo-600 to-violet-600 hover:from-indigo-700 hover:to-violet-700 shadow-soft hover:shadow-glow transition-all">
              <Plus className="w-4 h-4" />
              Create Company
            </Button>
          </DialogTrigger>
          <DialogContent className="rounded-2xl">
            <DialogHeader>
              <DialogTitle>Create New Company</DialogTitle>
              <DialogDescription>
                Add a new company to manage its accounting records
              </DialogDescription>
            </DialogHeader>
            {createCompanyForm}
          </DialogContent>
        </Dialog>
      </div>

      {error && !dialogOpen && (
        <div className="p-4 bg-red-50 border border-red-100 rounded-xl text-sm text-red-700 animate-scale-in">
          {error}
        </div>
      )}

      {companies.length === 0 ? (
        <Card className="p-16 text-center rounded-2xl border-dashed border-2 border-gray-200 bg-white/50">
          <div className="w-16 h-16 bg-indigo-50 rounded-2xl flex items-center justify-center mx-auto mb-5">
            <Building2 className="w-8 h-8 text-indigo-400" />
          </div>
          <h3 className="text-lg font-semibold text-gray-900 mb-2">
            No companies yet
          </h3>
          <p className="text-gray-500 mb-8 text-sm max-w-sm mx-auto">
            Create your first company to get started with accounting and financial management
          </p>
          <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
            <DialogTrigger asChild>
              <Button className="gap-2 rounded-xl bg-gradient-to-r from-indigo-600 to-violet-600 hover:from-indigo-700 hover:to-violet-700 shadow-soft">
                <Plus className="w-4 h-4" />
                Create Company
              </Button>
            </DialogTrigger>
            <DialogContent className="rounded-2xl">
              <DialogHeader>
                <DialogTitle>Create New Company</DialogTitle>
                <DialogDescription>
                  Add a new company to manage its accounting records
                </DialogDescription>
              </DialogHeader>
              {createCompanyForm}
            </DialogContent>
          </Dialog>
        </Card>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5 stagger-children">
          {companies.map((company) => (
            <Card
              key={company.id}
              className="p-6 hover:shadow-soft-lg hover:-translate-y-0.5 transition-all duration-300 cursor-pointer group rounded-2xl border-gray-100 bg-white"
              onClick={() => navigate(`/dashboard/companies/${company.id}`)}
            >
              <div className="flex items-start justify-between mb-4">
                <div className="w-12 h-12 bg-gradient-to-br from-indigo-500 to-violet-600 rounded-xl flex items-center justify-center text-white shadow-soft">
                  <Building2 className="w-6 h-6" />
                </div>
                <span className="text-xs font-semibold text-indigo-600 bg-indigo-50 px-2.5 py-1 rounded-lg">
                  {company.currency}
                </span>
              </div>

              <h3 className="text-lg font-semibold text-gray-900 mb-1 group-hover:text-indigo-600 transition-colors">
                {company.name}
              </h3>

              {company.pan_vat && (
                <p className="text-sm text-gray-500 mb-3">
                  PAN/VAT: {company.pan_vat}
                </p>
              )}

              <p className="text-xs text-gray-400">
                Created {formatDate(company.created_at)}
              </p>

              <div className="mt-5 pt-4 border-t border-gray-50">
                <Button
                  className="w-full rounded-xl bg-gray-50 text-gray-700 hover:bg-indigo-50 hover:text-indigo-700 border-0 font-medium transition-all"
                  variant="outline"
                  onClick={(e) => {
                    e.stopPropagation()
                    navigate(`/dashboard/companies/${company.id}`)
                  }}
                >
                  View Dashboard
                </Button>
              </div>
            </Card>
          ))}
        </div>
      )}
    </div>
  )
}
