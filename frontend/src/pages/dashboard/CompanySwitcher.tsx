import React, { useState, useEffect } from 'react'
import { useNavigate } from 'react-router-dom'
import { Card, Button, Modal, Form, Input, Select, Typography, Row, Col, Empty, Spin, App } from 'antd'
import { BankOutlined, PlusOutlined, LoadingOutlined } from '@ant-design/icons'
import api from '@/lib/api'
import { formatDate, formatCurrency } from '@/lib/utils'

const { Title, Text, Paragraph } = Typography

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
  const [modalOpen, setModalOpen] = useState(false)
  const navigate = useNavigate()
  const { message } = App.useApp()
  const [form] = Form.useForm()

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
      const response = await api.get('/companies')
      const data = response.data.data || response.data
      setCompanies(Array.isArray(data) ? data : [])
    } catch (err) {
      message.error('Failed to load companies. Please try again.')
      console.error('Error loading companies:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateCompany = async () => {
    if (!formData.name.trim()) {
      message.error('Company name is required')
      return
    }

    try {
      setIsCreating(true)
      const response = await api.post('/companies', formData)
      setCompanies([...companies, response.data])
      setModalOpen(false)
      setFormData({ name: '', currency: 'USD', pan_vat: '' })
      form.resetFields()
      message.success('Company created successfully')
      navigate(`/dashboard/companies/${response.data.id}`)
    } catch (err) {
      message.error('Failed to create company. Please try again.')
      console.error('Error creating company:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleModalClose = () => {
    setModalOpen(false)
    setFormData({ name: '', currency: 'USD', pan_vat: '' })
    form.resetFields()
  }

  if (isLoading) {
    return (
      <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', minHeight: '60vh' }}>
        <div style={{ textAlign: 'center' }}>
          <Spin indicator={<LoadingOutlined style={{ fontSize: 32, color: '#1890ff' }} spin />} />
          <Paragraph style={{ marginTop: 12, color: '#999', fontSize: 14 }}>Loading companies...</Paragraph>
        </div>
      </div>
    )
  }

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 24 }}>
      <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
        <div>
          <Title level={2} style={{ margin: 0, marginBottom: 8 }}>Companies</Title>
          <Text type="secondary">Select a company to view and manage its accounting</Text>
        </div>
        <Button
          type="primary"
          size="large"
          icon={<PlusOutlined />}
          onClick={() => setModalOpen(true)}
        >
          Create Company
        </Button>
      </div>

      <Modal
        title="Create New Company"
        open={modalOpen}
        onOk={handleCreateCompany}
        onCancel={handleModalClose}
        confirmLoading={isCreating}
      >
        <Form layout="vertical" form={form}>
          <Form.Item label="Company Name *" required>
            <Input
              placeholder="e.g., Packrs Express"
              value={formData.name}
              onChange={(e) => setFormData({ ...formData, name: e.target.value })}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item label="Currency">
            <Select
              value={formData.currency}
              onChange={(value) => setFormData({ ...formData, currency: value })}
              disabled={isCreating}
              options={[
                { label: 'USD - US Dollar', value: 'USD' },
                { label: 'INR - Indian Rupee', value: 'INR' },
                { label: 'EUR - Euro', value: 'EUR' },
                { label: 'GBP - British Pound', value: 'GBP' },
                { label: 'PKR - Pakistani Rupee', value: 'PKR' },
              ]}
            />
          </Form.Item>

          <Form.Item label="PAN/VAT (Optional)">
            <Input
              placeholder="e.g., ABC123DEF456"
              value={formData.pan_vat}
              onChange={(e) => setFormData({ ...formData, pan_vat: e.target.value })}
              disabled={isCreating}
            />
          </Form.Item>
        </Form>
      </Modal>

      {companies.length === 0 ? (
        <Card style={{ borderStyle: 'dashed', borderWidth: 2, textAlign: 'center', padding: 64 }}>
          <Empty
            image={<BankOutlined style={{ fontSize: 48, color: '#1890ff' }} />}
            description="No companies yet"
            style={{ marginBottom: 24 }}
          >
            <Button
              type="primary"
              size="large"
              icon={<PlusOutlined />}
              onClick={() => setModalOpen(true)}
            >
              Create Company
            </Button>
          </Empty>
        </Card>
      ) : (
        <Row gutter={[20, 20]}>
          {companies.map((company) => (
            <Col key={company.id} xs={24} sm={12} lg={8}>
              <Card
                hoverable
                onClick={() => navigate(`/dashboard/companies/${company.id}`)}
                style={{
                  cursor: 'pointer',
                  height: '100%',
                  display: 'flex',
                  flexDirection: 'column',
                }}
              >
                <div style={{ display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', marginBottom: 16 }}>
                  <div
                    style={{
                      width: 48,
                      height: 48,
                      background: '#1890ff',
                      borderRadius: 8,
                      display: 'flex',
                      alignItems: 'center',
                      justifyContent: 'center',
                      color: '#fff',
                    }}
                  >
                    <BankOutlined style={{ fontSize: 24 }} />
                  </div>
                  <span style={{ fontSize: 12, fontWeight: 600, color: '#1890ff', background: '#f0f5ff', padding: '4px 10px', borderRadius: 4 }}>
                    {company.currency}
                  </span>
                </div>

                <Title level={4} style={{ margin: '0 0 8px 0' }}>
                  {company.name}
                </Title>

                {company.pan_vat && (
                  <Text type="secondary" style={{ fontSize: 12, marginBottom: 8, display: 'block' }}>
                    PAN/VAT: {company.pan_vat}
                  </Text>
                )}

                <Text type="secondary" style={{ fontSize: 12, marginBottom: 'auto' }}>
                  Created {formatDate(company.created_at)}
                </Text>

                <Button
                  block
                  style={{ marginTop: 16 }}
                  onClick={(e) => {
                    e.stopPropagation()
                    navigate(`/dashboard/companies/${company.id}`)
                  }}
                >
                  View Dashboard
                </Button>
              </Card>
            </Col>
          ))}
        </Row>
      )}
    </div>
  )
}
