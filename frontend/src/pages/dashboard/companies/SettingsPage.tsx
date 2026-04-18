import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import { AlertCircle, Loader2, Check } from 'lucide-react'

interface CompanySettings {
  id: number
  name: string
  currency: string
  pan_vat?: string
  fiscal_year_start?: string
  opening_balance: number
  slack_webhook_url?: string
  created_at: string
}

export default function SettingsPage() {
  const { id: companyId } = useParams<{ id: string }>()
  const [company, setCompany] = useState<CompanySettings | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [isSaving, setIsSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [success, setSuccess] = useState(false)

  const [formData, setFormData] = useState({
    name: '',
    currency: 'USD',
    pan_vat: '',
    fiscal_year_start: '01-01',
    opening_balance: '',
    slack_webhook_url: '',
  })

  useEffect(() => {
    loadCompanySettings()
  }, [companyId])

  const loadCompanySettings = async () => {
    try {
      setIsLoading(true)
      setError(null)
      const response = await api.get(`/companies/${companyId}`)
      setCompany(response.data)
      setFormData({
        name: response.data.name,
        currency: response.data.currency,
        pan_vat: response.data.pan_vat || '',
        fiscal_year_start: response.data.fiscal_year_start || '01-01',
        opening_balance: response.data.opening_balance.toString(),
        slack_webhook_url: response.data.slack_webhook_url || '',
      })
    } catch (err) {
      setError('Failed to load company settings. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleSaveSettings = async (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    setSuccess(false)

    if (!formData.name.trim()) {
      setError('Company name is required')
      return
    }

    try {
      setIsSaving(true)
      await api.put(`/companies/${companyId}`, {
        name: formData.name,
        currency: formData.currency,
        pan_vat: formData.pan_vat,
        fiscal_year_start: formData.fiscal_year_start,
        opening_balance: parseFloat(formData.opening_balance),
        slack_webhook_url: formData.slack_webhook_url,
      })
      setSuccess(true)
      await loadCompanySettings()
      setTimeout(() => setSuccess(false), 3000)
    } catch (err: any) {
      setError(
        err.response?.data?.message ||
        'Failed to save settings. Please try again.'
      )
    } finally {
      setIsSaving(false)
    }
  }

  if (isLoading) {
    return (
      <div className="flex items-center justify-center min-h-screen">
        <Loader2 className="w-8 h-8 animate-spin text-blue-600" />
      </div>
    )
  }

  return (
    <div className="max-w-2xl space-y-6">
      <div>
        <h1 className="text-3xl font-bold text-gray-900">Company Settings</h1>
        <p className="text-gray-600 mt-1">
          Manage your company information and preferences
        </p>
      </div>

      {error && (
        <div className="p-4 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700 flex items-start gap-3">
          <AlertCircle className="w-5 h-5 flex-shrink-0 mt-0.5" />
          <span>{error}</span>
        </div>
      )}

      {success && (
        <div className="p-4 bg-green-50 border border-green-200 rounded-lg text-sm text-green-700 flex items-start gap-3">
          <Check className="w-5 h-5 flex-shrink-0 mt-0.5" />
          <span>Settings saved successfully</span>
        </div>
      )}

      {/* Company Information */}
      <Card className="p-6">
        <h2 className="text-lg font-semibold text-gray-900 mb-6">
          Company Information
        </h2>

        <form onSubmit={handleSaveSettings} className="space-y-4">
          <div>
            <Label htmlFor="name">Company Name</Label>
            <Input
              id="name"
              value={formData.name}
              onChange={(e) =>
                setFormData({ ...formData, name: e.target.value })
              }
              disabled={isSaving}
              className="mt-1"
            />
          </div>

          <div>
            <Label htmlFor="currency">Currency</Label>
            <Select
              value={formData.currency}
              onValueChange={(value) =>
                setFormData({ ...formData, currency: value })
              }
              disabled={isSaving}
            >
              <SelectTrigger id="currency" className="mt-1">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="USD">USD</SelectItem>
                <SelectItem value="INR">INR</SelectItem>
                <SelectItem value="EUR">EUR</SelectItem>
                <SelectItem value="GBP">GBP</SelectItem>
                <SelectItem value="PKR">PKR</SelectItem>
              </SelectContent>
            </Select>
          </div>

          <div>
            <Label htmlFor="pan_vat">PAN/VAT Number</Label>
            <Input
              id="pan_vat"
              placeholder="e.g., ABC123DEF456"
              value={formData.pan_vat}
              onChange={(e) =>
                setFormData({ ...formData, pan_vat: e.target.value })
              }
              disabled={isSaving}
              className="mt-1"
            />
          </div>

          <div>
            <Label htmlFor="fiscal_year">Fiscal Year Start</Label>
            <Input
              id="fiscal_year"
              type="text"
              placeholder="MM-DD"
              value={formData.fiscal_year_start}
              onChange={(e) =>
                setFormData({ ...formData, fiscal_year_start: e.target.value })
              }
              disabled={isSaving}
              className="mt-1"
            />
            <p className="text-xs text-gray-500 mt-1">
              Format: MM-DD (e.g., 01-01 for January 1st)
            </p>
          </div>

          <div>
            <Label htmlFor="opening_balance">Opening Balance</Label>
            <Input
              id="opening_balance"
              type="number"
              step="0.01"
              placeholder="0.00"
              value={formData.opening_balance}
              onChange={(e) =>
                setFormData({ ...formData, opening_balance: e.target.value })
              }
              disabled={isSaving}
              className="mt-1"
            />
          </div>

          <div className="pt-4">
            <Button type="submit" disabled={isSaving}>
              {isSaving ? (
                <>
                  <Loader2 className="w-4 h-4 mr-2 animate-spin" />
                  Saving...
                </>
              ) : (
                'Save Changes'
              )}
            </Button>
          </div>
        </form>
      </Card>

      {/* Integration Settings */}
      <Card className="p-6">
        <h2 className="text-lg font-semibold text-gray-900 mb-6">
          Integration Settings
        </h2>

        <form onSubmit={handleSaveSettings} className="space-y-4">
          <div>
            <Label htmlFor="slack_webhook">Slack Webhook URL</Label>
            <Input
              id="slack_webhook"
              placeholder="https://hooks.slack.com/services/..."
              value={formData.slack_webhook_url}
              onChange={(e) =>
                setFormData({ ...formData, slack_webhook_url: e.target.value })
              }
              disabled={isSaving}
              className="mt-1 font-mono text-sm"
            />
            <p className="text-xs text-gray-500 mt-1">
              Enable Slack notifications for important accounting events
            </p>
          </div>

          <div className="pt-4">
            <Button type="submit" disabled={isSaving}>
              {isSaving ? (
                <>
                  <Loader2 className="w-4 h-4 mr-2 animate-spin" />
                  Saving...
                </>
              ) : (
                'Save Changes'
              )}
            </Button>
          </div>
        </form>
      </Card>

      {/* Company Information Summary */}
      {company && (
        <Card className="p-6 bg-gray-50 border border-gray-200">
          <h2 className="text-lg font-semibold text-gray-900 mb-4">
            Company Details
          </h2>
          <div className="space-y-3">
            <div className="flex justify-between">
              <span className="text-sm text-gray-600">Created</span>
              <span className="text-sm font-medium text-gray-900">
                {new Date(company.created_at).toLocaleDateString()}
              </span>
            </div>
            <div className="flex justify-between">
              <span className="text-sm text-gray-600">Company ID</span>
              <span className="text-sm font-medium text-gray-900">
                {company.id}
              </span>
            </div>
          </div>
        </Card>
      )}
    </div>
  )
}
