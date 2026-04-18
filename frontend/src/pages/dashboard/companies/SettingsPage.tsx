import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import { Card, Form, Input, Select, InputNumber, Button, Typography, Divider, App, Spin } from 'antd'
import { SaveOutlined, ExclamationCircleOutlined, CheckCircleOutlined } from '@ant-design/icons'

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

const { Title, Text } = Typography

export default function SettingsPage() {
  const { companyId } = useParams<{ companyId: string }>()
  const [company, setCompany] = useState<CompanySettings | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [isSaving, setIsSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [success, setSuccess] = useState(false)
  const [form] = Form.useForm()

  const [formData, setFormData] = useState({
    name: '',
    currency: 'USD',
    pan_vat: '',
    fiscal_year_start: '01-01',
    opening_balance: 0,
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
        opening_balance: response.data.opening_balance,
        slack_webhook_url: response.data.slack_webhook_url || '',
      })
      form.setFieldsValue({
        name: response.data.name,
        currency: response.data.currency,
        pan_vat: response.data.pan_vat || '',
        fiscal_year_start: response.data.fiscal_year_start || '01-01',
        opening_balance: response.data.opening_balance,
        slack_webhook_url: response.data.slack_webhook_url || '',
      })
    } catch (err) {
      setError('Failed to load company settings. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleSaveSettings = async (values: any) => {
    setError(null)
    setSuccess(false)

    try {
      setIsSaving(true)
      await api.put(`/companies/${companyId}`, {
        name: values.name,
        currency: values.currency,
        pan_vat: values.pan_vat,
        fiscal_year_start: values.fiscal_year_start,
        opening_balance: values.opening_balance,
        slack_webhook_url: values.slack_webhook_url,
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
      <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', minHeight: '100vh' }}>
        <Spin size="large" />
      </div>
    )
  }

  return (
    <div style={{ maxWidth: '800px', display: 'flex', flexDirection: 'column', gap: '24px' }}>
      <div>
        <Title level={1} style={{ margin: 0, fontSize: '32px', fontWeight: 'bold' }}>
          Company Settings
        </Title>
        <Text type="secondary" style={{ marginTop: '8px', display: 'block' }}>
          Manage your company information and preferences
        </Text>
      </div>

      {error && (
        <Card style={{ borderColor: '#ff4d4f', backgroundColor: '#fff2f0', padding: '16px' }}>
          <div style={{ display: 'flex', gap: '12px', alignItems: 'flex-start' }}>
            <ExclamationCircleOutlined style={{ color: '#ff4d4f', fontSize: '16px', marginTop: '2px' }} />
            <Text style={{ color: '#ff4d4f', fontSize: '14px' }}>{error}</Text>
          </div>
        </Card>
      )}

      {success && (
        <Card style={{ borderColor: '#52c41a', backgroundColor: '#f6ffed', padding: '16px' }}>
          <div style={{ display: 'flex', gap: '12px', alignItems: 'flex-start' }}>
            <CheckCircleOutlined style={{ color: '#52c41a', fontSize: '16px', marginTop: '2px' }} />
            <Text style={{ color: '#52c41a', fontSize: '14px' }}>Settings saved successfully</Text>
          </div>
        </Card>
      )}

      {/* Company Information */}
      <Card title="Company Information">
        <Form
          form={form}
          layout="vertical"
          onFinish={handleSaveSettings}
        >
          <Form.Item
            label="Company Name"
            name="name"
            rules={[{ required: true, message: 'Company name is required' }]}
          >
            <Input disabled={isSaving} />
          </Form.Item>

          <Form.Item
            label="Currency"
            name="currency"
          >
            <Select disabled={isSaving}>
              <Select.Option value="USD">USD</Select.Option>
              <Select.Option value="INR">INR</Select.Option>
              <Select.Option value="EUR">EUR</Select.Option>
              <Select.Option value="GBP">GBP</Select.Option>
              <Select.Option value="PKR">PKR</Select.Option>
            </Select>
          </Form.Item>

          <Form.Item
            label="PAN/VAT Number"
            name="pan_vat"
          >
            <Input placeholder="e.g., ABC123DEF456" disabled={isSaving} />
          </Form.Item>

          <Form.Item
            label="Fiscal Year Start"
            name="fiscal_year_start"
          >
            <Input placeholder="MM-DD" disabled={isSaving} />
          </Form.Item>
          <Text type="secondary" style={{ fontSize: '12px' }}>
            Format: MM-DD (e.g., 01-01 for January 1st)
          </Text>

          <Form.Item
            label="Opening Balance"
            name="opening_balance"
            style={{ marginTop: '16px' }}
          >
            <InputNumber step={0.01} placeholder="0.00" disabled={isSaving} style={{ width: '100%' }} />
          </Form.Item>

          <Form.Item style={{ marginTop: '24px' }}>
            <Button type="primary" htmlType="submit" loading={isSaving} icon={<SaveOutlined />}>
              Save Changes
            </Button>
          </Form.Item>
        </Form>
      </Card>

      {/* Integration Settings */}
      <Card title="Integration Settings">
        <Form
          layout="vertical"
          onFinish={handleSaveSettings}
        >
          <Form.Item
            label="Slack Webhook URL"
            name="slack_webhook_url"
          >
            <Input
              placeholder="https://hooks.slack.com/services/..."
              disabled={isSaving}
              style={{ fontFamily: 'monospace', fontSize: '12px' }}
            />
          </Form.Item>
          <Text type="secondary" style={{ fontSize: '12px' }}>
            Enable Slack notifications for important accounting events
          </Text>

          <Form.Item style={{ marginTop: '24px' }}>
            <Button type="primary" htmlType="submit" loading={isSaving} icon={<SaveOutlined />}>
              Save Changes
            </Button>
          </Form.Item>
        </Form>
      </Card>

      {/* Company Information Summary */}
      {company && (
        <Card title="Company Details" style={{ backgroundColor: '#fafafa' }}>
          <div style={{ display: 'flex', flexDirection: 'column', gap: '12px' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between' }}>
              <Text type="secondary">Created</Text>
              <Text strong>{new Date(company.created_at).toLocaleDateString()}</Text>
            </div>
            <Divider style={{ margin: '8px 0' }} />
            <div style={{ display: 'flex', justifyContent: 'space-between' }}>
              <Text type="secondary">Company ID</Text>
              <Text strong>{company.id}</Text>
            </div>
          </div>
        </Card>
      )}
    </div>
  )
}
