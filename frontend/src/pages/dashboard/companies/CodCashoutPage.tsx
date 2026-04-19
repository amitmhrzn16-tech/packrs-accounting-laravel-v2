import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import dayjs from 'dayjs'
import api from '@/lib/api'
import { formatCurrency, formatDate } from '@/lib/utils'
import {
  Table,
  Button,
  Modal,
  Form,
  Input,
  InputNumber,
  Select,
  DatePicker,
  Tag,
  Typography,
  Space,
  Popconfirm,
  App,
  Row,
  Col,
  Card,
  Statistic,
} from 'antd'
import { PlusOutlined, EditOutlined, DeleteOutlined, ShoppingOutlined } from '@ant-design/icons'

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
  const { companyId } = useParams<{ companyId: string }>()
  const { message } = App.useApp()
  const [form] = Form.useForm()
  const [cashouts, setCashouts] = useState<CodCashout[]>([])
  const [vendors, setVendors] = useState<Vendor[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [modalOpen, setModalOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)

  const [filters, setFilters] = useState({
    status: '',
  })

  useEffect(() => {
    loadCashoutAndVendors()
  }, [companyId, filters])

  const loadCashoutAndVendors = async () => {
    try {
      setIsLoading(true)

      const params: any = {}
      if (filters.status) params.status = filters.status

      const [cashoutRes, vendorRes] = await Promise.all([
        api.get(`/companies/${companyId}/cod-cashout`, { params }),
        api.get(`/companies/${companyId}/vendors`),
      ])

      const cashoutPayload = cashoutRes.data?.data ?? cashoutRes.data
      const vendorPayload = vendorRes.data?.data ?? vendorRes.data
      setCashouts(Array.isArray(cashoutPayload) ? cashoutPayload : [])
      setVendors(Array.isArray(vendorPayload) ? vendorPayload : [])
    } catch (err) {
      message.error('Failed to load COD cashout data')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateCashout = async (values: any) => {
    try {
      setIsCreating(true)

      const payload = {
        vendor_id: values.vendor_id,
        date: values.date.format('YYYY-MM-DD'),
        collection: values.collection,
        shipping_charges: values.shipping_charges || 0,
        commission: values.commission || 0,
        processing_fee: values.processing_fee || 0,
      }

      if (editingId) {
        await api.put(`/companies/${companyId}/cod-cashout/${editingId}`, payload)
        message.success('Cashout updated successfully')
      } else {
        await api.post(`/companies/${companyId}/cod-cashout`, payload)
        message.success('Cashout created successfully')
      }

      setModalOpen(false)
      setEditingId(null)
      form.resetFields()
      await loadCashoutAndVendors()
    } catch (err) {
      message.error('Failed to save cashout')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (cashoutId: number) => {
    try {
      await api.delete(`/companies/${companyId}/cod-cashout/${cashoutId}`)
      message.success('Cashout deleted')
      await loadCashoutAndVendors()
    } catch (err) {
      message.error('Failed to delete cashout')
      console.error('Error:', err)
    }
  }

  const handleComplete = async (cashoutId: number) => {
    try {
      await api.patch(`/companies/${companyId}/cod-cashout/${cashoutId}/complete`)
      message.success('Cashout marked complete')
      await loadCashoutAndVendors()
    } catch (err) {
      message.error('Failed to update cashout status')
      console.error('Error:', err)
    }
  }

  const handleEdit = (cashout: CodCashout) => {
    setEditingId(cashout.id)
    form.setFieldsValue({
      vendor_id: cashout.vendor_id,
      date: dayjs(cashout.date),
      collection: cashout.collection,
      shipping_charges: cashout.shipping_charges,
      commission: cashout.commission,
      processing_fee: cashout.processing_fee,
    })
    setModalOpen(true)
  }

  const handleCloseModal = () => {
    setModalOpen(false)
    setEditingId(null)
    form.resetFields()
  }

  const totalCollection = cashouts.reduce((sum, c) => sum + c.collection, 0)
  const totalCharges = cashouts.reduce(
    (sum, c) => sum + (c.shipping_charges + c.commission + c.processing_fee),
    0
  )
  const totalCashout = cashouts.reduce((sum, c) => sum + c.net_cashout, 0)

  const tableColumns = [
    {
      title: 'Vendor',
      dataIndex: 'vendor_name',
      key: 'vendor_name',
    },
    {
      title: 'Date',
      dataIndex: 'date',
      key: 'date',
      render: (text: string) => formatDate(text),
    },
    {
      title: 'Collection',
      dataIndex: 'collection',
      key: 'collection',
      render: (text: number) => formatCurrency(text),
    },
    {
      title: 'Shipping',
      dataIndex: 'shipping_charges',
      key: 'shipping_charges',
      render: (text: number) => formatCurrency(text),
    },
    {
      title: 'Commission',
      dataIndex: 'commission',
      key: 'commission',
      render: (text: number) => formatCurrency(text),
    },
    {
      title: 'Processing',
      dataIndex: 'processing_fee',
      key: 'processing_fee',
      render: (text: number) => formatCurrency(text),
    },
    {
      title: 'Net Cashout',
      dataIndex: 'net_cashout',
      key: 'net_cashout',
      render: (text: number) => <strong>{formatCurrency(text)}</strong>,
    },
    {
      title: 'Status',
      dataIndex: 'status',
      key: 'status',
      render: (status: string) => {
        let color = 'orange'
        if (status === 'completed') color = 'green'
        return <Tag color={color}>{status}</Tag>
      },
    },
    {
      title: 'Actions',
      key: 'actions',
      align: 'right' as const,
      render: (_: any, record: CodCashout) => (
        <Space size="small">
          {record.status === 'pending' && (
            <Button
              type="text"
              size="small"
              onClick={() => handleComplete(record.id)}
            >
              Complete
            </Button>
          )}
          <Button
            type="text"
            size="small"
            icon={<EditOutlined />}
            onClick={() => handleEdit(record)}
          />
          <Popconfirm
            title="Delete Cashout"
            description="Are you sure you want to delete this cashout?"
            onConfirm={() => handleDelete(record.id)}
            okText="Yes"
            cancelText="No"
          >
            <Button type="text" size="small" danger icon={<DeleteOutlined />} />
          </Popconfirm>
        </Space>
      ),
    },
  ]

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '24px' }}>
      <div
        style={{
          display: 'flex',
          justifyContent: 'space-between',
          alignItems: 'flex-start',
        }}
      >
        <div>
          <Typography.Title level={2} style={{ margin: 0 }}>
            COD Cashout
          </Typography.Title>
          <Typography.Text type="secondary">
            Track COD collections and vendor payouts
          </Typography.Text>
        </div>
        <Button
          type="primary"
          icon={<PlusOutlined />}
          onClick={() => {
            setEditingId(null)
            form.resetFields()
            setModalOpen(true)
          }}
        >
          New Cashout
        </Button>
      </div>

      {/* Summary Cards */}
      <Row gutter={16}>
        <Col xs={24} sm={8}>
          <Card>
            <Statistic
              title="Total Collection"
              value={totalCollection}
              formatter={(value) => formatCurrency(value as number)}
            />
          </Card>
        </Col>
        <Col xs={24} sm={8}>
          <Card>
            <Statistic
              title="Total Charges"
              value={totalCharges}
              formatter={(value) => formatCurrency(value as number)}
              valueStyle={{ color: '#cf1322' }}
            />
          </Card>
        </Col>
        <Col xs={24} sm={8}>
          <Card>
            <Statistic
              title="Total Net Cashout"
              value={totalCashout}
              formatter={(value) => formatCurrency(value as number)}
              valueStyle={{ color: '#52c41a' }}
            />
          </Card>
        </Col>
      </Row>

      {/* Filter */}
      <Card>
        <Form.Item label="Status" style={{ margin: 0 }}>
          <Select
            value={filters.status || undefined}
            onChange={(value) => setFilters({ ...filters, status: value || '' })}
            placeholder="All Status"
            allowClear
            options={[
              { label: 'Pending', value: 'pending' },
              { label: 'Completed', value: 'completed' },
            ]}
            style={{ width: '200px' }}
          />
        </Form.Item>
      </Card>

      {/* Table */}
      <Card>
        <Table
          columns={tableColumns}
          dataSource={cashouts.map((item) => ({ ...item, key: item.id }))}
          loading={isLoading}
          pagination={{ pageSize: 10, showSizeChanger: true }}
          locale={{
            emptyText: (
              <div style={{ textAlign: 'center', padding: '32px 0' }}>
                <ShoppingOutlined style={{ fontSize: '48px', color: '#bfbfbf' }} />
                <p style={{ marginTop: '8px', color: '#8c8c8c' }}>No cashouts found</p>
              </div>
            ),
          }}
        />
      </Card>

      {/* Modal */}
      <Modal
        title={editingId ? 'Edit COD Cashout' : 'Create COD Cashout'}
        open={modalOpen}
        onCancel={handleCloseModal}
        footer={[
          <Button key="cancel" onClick={handleCloseModal}>
            Cancel
          </Button>,
          <Button
            key="submit"
            type="primary"
            loading={isCreating}
            onClick={() => form.submit()}
          >
            Save
          </Button>,
        ]}
      >
        <Form
          form={form}
          layout="vertical"
          onFinish={handleCreateCashout}
          initialValues={{
            date: dayjs(),
            shipping_charges: 0,
            commission: 0,
            processing_fee: 0,
          }}
        >
          <Form.Item
            name="vendor_id"
            label="Vendor"
            rules={[{ required: true, message: 'Please select vendor' }]}
          >
            <Select
              placeholder="Select vendor"
              options={vendors.map((vendor) => ({
                label: vendor.name,
                value: vendor.id,
              }))}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item
            name="date"
            label="Date"
            rules={[{ required: true, message: 'Please select date' }]}
          >
            <DatePicker style={{ width: '100%' }} disabled={isCreating} />
          </Form.Item>

          <Form.Item
            name="collection"
            label="Collection Amount"
            rules={[{ required: true, message: 'Please enter collection amount' }]}
          >
            <InputNumber
              placeholder="0.00"
              min={0}
              step={0.01}
              style={{ width: '100%' }}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item name="shipping_charges" label="Shipping Charges">
            <InputNumber
              placeholder="0.00"
              min={0}
              step={0.01}
              style={{ width: '100%' }}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item name="commission" label="Commission">
            <InputNumber
              placeholder="0.00"
              min={0}
              step={0.01}
              style={{ width: '100%' }}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item name="processing_fee" label="Processing Fee">
            <InputNumber
              placeholder="0.00"
              min={0}
              step={0.01}
              style={{ width: '100%' }}
              disabled={isCreating}
            />
          </Form.Item>
        </Form>
      </Modal>
    </div>
  )
}
