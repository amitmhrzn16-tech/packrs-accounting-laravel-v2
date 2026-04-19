import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import { Table, Button, Modal, Form, Input, Select, DatePicker, Tag, Space, Typography, Card, Row, Col, Popconfirm, App, Empty, Spin } from 'antd'
import { PlusOutlined, EditOutlined, DeleteOutlined, LoadingOutlined } from '@ant-design/icons'
import dayjs from 'dayjs'
import api from '@/lib/api'
import { formatCurrency, formatDate } from '@/lib/utils'

const { Title, Text } = Typography

interface Transaction {
  id: number
  date: string
  particulars: string
  category: string
  amount: number
  type: 'income' | 'expense'
  payment_method: string
  status: string
  reference?: string
}

interface Category {
  id: number
  name: string
}

export default function TransactionsPage() {
  const { companyId } = useParams<{ companyId: string }>()
  const [transactions, setTransactions] = useState<Transaction[]>([])
  const [categories, setCategories] = useState<Category[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [modalOpen, setModalOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const { message } = App.useApp()
  const [form] = Form.useForm()

  const [filters, setFilters] = useState({
    type: 'all',
    dateFrom: '',
    dateTo: '',
    category: 'all',
    paymentMethod: 'all',
    search: '',
  })

  const [formData, setFormData] = useState({
    type: 'income',
    amount: '',
    date: new Date().toISOString().split('T')[0],
    category_id: '',
    particulars: '',
    payment_method: 'cash',
    reference: '',
  })

  useEffect(() => {
    loadTransactionsAndCategories()
  }, [companyId, filters])

  const loadTransactionsAndCategories = async () => {
    try {
      setIsLoading(true)

      const params: any = {}
      if (filters.type !== 'all') params.type = filters.type
      if (filters.dateFrom) params.date_from = filters.dateFrom
      if (filters.dateTo) params.date_to = filters.dateTo
      if (filters.category !== 'all') params.category_id = filters.category
      if (filters.paymentMethod !== 'all')
        params.payment_method = filters.paymentMethod
      if (filters.search) params.search = filters.search

      const [transResponse, catResponse] = await Promise.all([
        api.get(`/companies/${companyId}/transactions`, { params }),
        api.get(`/companies/${companyId}/categories`),
      ])

      const transPayload = transResponse.data?.data ?? transResponse.data
      const catPayload = catResponse.data?.data ?? catResponse.data
      setTransactions(Array.isArray(transPayload) ? transPayload : [])
      setCategories(Array.isArray(catPayload) ? catPayload : [])
    } catch (err) {
      message.error('Failed to load transactions. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateTransaction = async () => {
    if (!formData.amount || !formData.category_id) {
      message.error('Please fill in all required fields')
      return
    }

    try {
      setIsCreating(true)

      if (editingId) {
        await api.put(`/companies/${companyId}/transactions/${editingId}`, {
          ...formData,
          amount: parseFloat(formData.amount),
        })
        message.success('Transaction updated successfully')
      } else {
        await api.post(`/companies/${companyId}/transactions`, {
          ...formData,
          amount: parseFloat(formData.amount),
        })
        message.success('Transaction created successfully')
      }

      setModalOpen(false)
      setEditingId(null)
      setFormData({
        type: 'income',
        amount: '',
        date: new Date().toISOString().split('T')[0],
        category_id: '',
        particulars: '',
        payment_method: 'cash',
        reference: '',
      })
      form.resetFields()
      await loadTransactionsAndCategories()
    } catch (err) {
      message.error('Failed to save transaction. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (transactionId: number) => {
    try {
      await api.delete(`/companies/${companyId}/transactions/${transactionId}`)
      message.success('Transaction deleted successfully')
      await loadTransactionsAndCategories()
    } catch (err) {
      message.error('Failed to delete transaction. Please try again.')
      console.error('Error:', err)
    }
  }

  const handleModalClose = () => {
    setModalOpen(false)
    setEditingId(null)
    setFormData({
      type: 'income',
      amount: '',
      date: new Date().toISOString().split('T')[0],
      category_id: '',
      particulars: '',
      payment_method: 'cash',
      reference: '',
    })
    form.resetFields()
  }

  const handleEdit = (transaction: Transaction) => {
    setEditingId(transaction.id)
    setFormData({
      type: transaction.type,
      amount: transaction.amount.toString(),
      date: transaction.date,
      category_id: transaction.category,
      particulars: transaction.particulars,
      payment_method: transaction.payment_method,
      reference: transaction.reference || '',
    })
    setModalOpen(true)
  }

  const columns = [
    {
      title: 'Date',
      dataIndex: 'date',
      key: 'date',
      width: 100,
      render: (text: string) => formatDate(text),
    },
    {
      title: 'Particulars',
      dataIndex: 'particulars',
      key: 'particulars',
    },
    {
      title: 'Category',
      dataIndex: 'category',
      key: 'category',
      width: 100,
    },
    {
      title: 'Amount',
      dataIndex: 'amount',
      key: 'amount',
      width: 120,
      render: (amount: number, record: Transaction) => (
        <span style={{ color: record.type === 'income' ? '#52c41a' : '#ff4d4f', fontWeight: 500 }}>
          {record.type === 'income' ? '+' : '-'}
          {formatCurrency(amount)}
        </span>
      ),
    },
    {
      title: 'Method',
      dataIndex: 'payment_method',
      key: 'payment_method',
      width: 100,
    },
    {
      title: 'Status',
      dataIndex: 'status',
      key: 'status',
      width: 80,
      render: (status: string) => (
        <Tag color={status === 'completed' ? 'green' : 'orange'}>
          {status}
        </Tag>
      ),
    },
    {
      title: 'Actions',
      key: 'actions',
      width: 100,
      render: (_: any, record: Transaction) => (
        <Space size="small">
          <Button
            type="text"
            size="small"
            icon={<EditOutlined />}
            onClick={() => handleEdit(record)}
          />
          <Popconfirm
            title="Delete Transaction"
            description="Are you sure you want to delete this transaction?"
            onConfirm={() => handleDelete(record.id)}
            okText="Yes"
            cancelText="No"
          >
            <Button
              type="text"
              size="small"
              danger
              icon={<DeleteOutlined />}
            />
          </Popconfirm>
        </Space>
      ),
    },
  ]

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 24 }}>
      <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
        <div>
          <Title level={2} style={{ margin: 0, marginBottom: 8 }}>Transactions</Title>
          <Text type="secondary">View and manage all transactions</Text>
        </div>
        <Button
          type="primary"
          size="large"
          icon={<PlusOutlined />}
          onClick={() => setModalOpen(true)}
        >
          New Transaction
        </Button>
      </div>

      <Modal
        title={editingId ? 'Edit Transaction' : 'Create Transaction'}
        open={modalOpen}
        onOk={handleCreateTransaction}
        onCancel={handleModalClose}
        confirmLoading={isCreating}
      >
        <Form layout="vertical" form={form}>
          <Form.Item label="Type" required>
            <Select
              value={formData.type}
              onChange={(value) => setFormData({ ...formData, type: value })}
              disabled={isCreating}
              options={[
                { label: 'Income', value: 'income' },
                { label: 'Expense', value: 'expense' },
              ]}
            />
          </Form.Item>

          <Form.Item label="Amount *" required>
            <Input
              type="number"
              step="0.01"
              placeholder="0.00"
              value={formData.amount}
              onChange={(e) => setFormData({ ...formData, amount: e.target.value })}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item label="Date">
            <DatePicker
              value={formData.date ? dayjs(formData.date) : null}
              onChange={(date) => setFormData({ ...formData, date: date?.format('YYYY-MM-DD') || '' })}
              disabled={isCreating}
              style={{ width: '100%' }}
            />
          </Form.Item>

          <Form.Item label="Category *" required>
            <Select
              placeholder="Select category"
              value={formData.category_id || undefined}
              onChange={(value) => setFormData({ ...formData, category_id: value })}
              disabled={isCreating}
              options={categories.map((cat) => ({
                label: cat.name,
                value: cat.id.toString(),
              }))}
            />
          </Form.Item>

          <Form.Item label="Particulars">
            <Input
              placeholder="Description"
              value={formData.particulars}
              onChange={(e) => setFormData({ ...formData, particulars: e.target.value })}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item label="Payment Method">
            <Select
              value={formData.payment_method}
              onChange={(value) => setFormData({ ...formData, payment_method: value })}
              disabled={isCreating}
              options={[
                { label: 'Cash', value: 'cash' },
                { label: 'Bank Transfer', value: 'bank' },
                { label: 'Check', value: 'check' },
                { label: 'Digital Payment', value: 'digital' },
              ]}
            />
          </Form.Item>

          <Form.Item label="Reference">
            <Input
              placeholder="Reference number"
              value={formData.reference}
              onChange={(e) => setFormData({ ...formData, reference: e.target.value })}
              disabled={isCreating}
            />
          </Form.Item>
        </Form>
      </Modal>

      {/* Filters */}
      <Card>
        <Row gutter={[16, 16]}>
          <Col xs={24} sm={12} md={8} lg={4}>
            <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
              <Text type="secondary" style={{ fontSize: 12 }}>Type</Text>
              <Select
                value={filters.type}
                onChange={(value) => setFilters({ ...filters, type: value })}
                options={[
                  { label: 'All Types', value: 'all' },
                  { label: 'Income', value: 'income' },
                  { label: 'Expense', value: 'expense' },
                ]}
              />
            </div>
          </Col>

          <Col xs={24} sm={12} md={8} lg={4}>
            <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
              <Text type="secondary" style={{ fontSize: 12 }}>From Date</Text>
              <DatePicker
                value={filters.dateFrom ? dayjs(filters.dateFrom) : null}
                onChange={(date) => setFilters({ ...filters, dateFrom: date?.format('YYYY-MM-DD') || '' })}
                style={{ width: '100%' }}
              />
            </div>
          </Col>

          <Col xs={24} sm={12} md={8} lg={4}>
            <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
              <Text type="secondary" style={{ fontSize: 12 }}>To Date</Text>
              <DatePicker
                value={filters.dateTo ? dayjs(filters.dateTo) : null}
                onChange={(date) => setFilters({ ...filters, dateTo: date?.format('YYYY-MM-DD') || '' })}
                style={{ width: '100%' }}
              />
            </div>
          </Col>

          <Col xs={24} sm={12} md={8} lg={4}>
            <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
              <Text type="secondary" style={{ fontSize: 12 }}>Category</Text>
              <Select
                value={filters.category}
                onChange={(value) => setFilters({ ...filters, category: value })}
                options={[
                  { label: 'All Categories', value: 'all' },
                  ...categories.map((cat) => ({
                    label: cat.name,
                    value: cat.id.toString(),
                  })),
                ]}
              />
            </div>
          </Col>

          <Col xs={24} sm={12} md={8} lg={4}>
            <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
              <Text type="secondary" style={{ fontSize: 12 }}>Payment Method</Text>
              <Select
                value={filters.paymentMethod}
                onChange={(value) => setFilters({ ...filters, paymentMethod: value })}
                options={[
                  { label: 'All Methods', value: 'all' },
                  { label: 'Cash', value: 'cash' },
                  { label: 'Bank Transfer', value: 'bank' },
                  { label: 'Check', value: 'check' },
                  { label: 'Digital Payment', value: 'digital' },
                ]}
              />
            </div>
          </Col>

          <Col xs={24} sm={12} md={8} lg={4}>
            <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
              <Text type="secondary" style={{ fontSize: 12 }}>Search</Text>
              <Input
                placeholder="Search..."
                value={filters.search}
                onChange={(e) => setFilters({ ...filters, search: e.target.value })}
              />
            </div>
          </Col>
        </Row>
      </Card>

      {/* Transactions Table */}
      <Card>
        <Spin spinning={isLoading} indicator={<LoadingOutlined style={{ fontSize: 24 }} spin />}>
          <Table
            columns={columns}
            dataSource={transactions}
            rowKey="id"
            pagination={false}
            locale={{
              emptyText: <Empty description="No transactions found" />,
            }}
            scroll={{ x: 800 }}
          />
        </Spin>
      </Card>
    </div>
  )
}
