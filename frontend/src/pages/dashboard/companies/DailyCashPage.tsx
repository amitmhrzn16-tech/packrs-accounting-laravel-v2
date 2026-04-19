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
} from 'antd'
import { PlusOutlined, EditOutlined, DeleteOutlined, BankOutlined } from '@ant-design/icons'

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
  const { companyId } = useParams<{ companyId: string }>()
  const { message } = App.useApp()
  const [form] = Form.useForm()
  const [dailyCash, setDailyCash] = useState<DailyCash[]>([])
  const [staffList, setStaffList] = useState<Staff[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [modalOpen, setModalOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)

  const [filters, setFilters] = useState({
    date: '',
    staff_id: '',
    status: '',
  })

  useEffect(() => {
    loadDailyCashAndStaff()
  }, [companyId, filters])

  const loadDailyCashAndStaff = async () => {
    try {
      setIsLoading(true)

      const params: any = {}
      if (filters.date) params.date = filters.date
      if (filters.staff_id) params.staff_id = filters.staff_id
      if (filters.status) params.status = filters.status

      const [cashRes, staffRes] = await Promise.all([
        api.get(`/companies/${companyId}/daily-cash`, { params }),
        api.get(`/companies/${companyId}/staff`),
      ])

      const cashPayload = cashRes.data?.data ?? cashRes.data
      const staffPayload = staffRes.data?.data ?? staffRes.data
      setDailyCash(Array.isArray(cashPayload) ? cashPayload : [])
      setStaffList(Array.isArray(staffPayload) ? staffPayload : [])
    } catch (err) {
      message.error('Failed to load daily cash entries')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateEntry = async (values: any) => {
    try {
      setIsCreating(true)

      const payload = {
        staff_id: values.staff_id,
        date: values.date.format('YYYY-MM-DD'),
        category: values.category,
        amount: values.amount,
        description: values.description || '',
      }

      if (editingId) {
        await api.put(`/companies/${companyId}/daily-cash/${editingId}`, payload)
        message.success('Entry updated successfully')
      } else {
        await api.post(`/companies/${companyId}/daily-cash`, payload)
        message.success('Entry created successfully')
      }

      setModalOpen(false)
      setEditingId(null)
      form.resetFields()
      await loadDailyCashAndStaff()
    } catch (err) {
      message.error('Failed to save entry')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleApprove = async (entryId: number) => {
    try {
      await api.patch(`/companies/${companyId}/daily-cash/${entryId}/approve`)
      message.success('Entry approved')
      await loadDailyCashAndStaff()
    } catch (err) {
      message.error('Failed to approve entry')
      console.error('Error:', err)
    }
  }

  const handleReject = async (entryId: number) => {
    try {
      await api.patch(`/companies/${companyId}/daily-cash/${entryId}/reject`)
      message.success('Entry rejected')
      await loadDailyCashAndStaff()
    } catch (err) {
      message.error('Failed to reject entry')
      console.error('Error:', err)
    }
  }

  const handleDelete = async (entryId: number) => {
    try {
      await api.delete(`/companies/${companyId}/daily-cash/${entryId}`)
      message.success('Entry deleted')
      await loadDailyCashAndStaff()
    } catch (err) {
      message.error('Failed to delete entry')
      console.error('Error:', err)
    }
  }

  const handleEdit = (entry: DailyCash) => {
    setEditingId(entry.id)
    form.setFieldsValue({
      staff_id: entry.staff_id,
      date: dayjs(entry.date),
      category: entry.category,
      amount: entry.amount,
      description: entry.description,
    })
    setModalOpen(true)
  }

  const handleCloseModal = () => {
    setModalOpen(false)
    setEditingId(null)
    form.resetFields()
  }

  const totalAmount = dailyCash.reduce((sum, entry) => sum + entry.amount, 0)
  const approvedAmount = dailyCash
    .filter((e) => e.status === 'approved')
    .reduce((sum, entry) => sum + entry.amount, 0)

  const tableColumns = [
    {
      title: 'Date',
      dataIndex: 'date',
      key: 'date',
      render: (text: string) => formatDate(text),
    },
    {
      title: 'Staff',
      dataIndex: 'staff_name',
      key: 'staff_name',
    },
    {
      title: 'Category',
      dataIndex: 'category',
      key: 'category',
    },
    {
      title: 'Amount',
      dataIndex: 'amount',
      key: 'amount',
      render: (text: number) => formatCurrency(text),
    },
    {
      title: 'Description',
      dataIndex: 'description',
      key: 'description',
    },
    {
      title: 'Status',
      dataIndex: 'status',
      key: 'status',
      render: (status: string) => {
        let color = 'default'
        if (status === 'approved') color = 'green'
        else if (status === 'rejected') color = 'red'
        else if (status === 'pending') color = 'orange'
        return <Tag color={color}>{status}</Tag>
      },
    },
    {
      title: 'Actions',
      key: 'actions',
      align: 'right' as const,
      render: (_: any, record: DailyCash) => (
        <Space size="small">
          {record.status === 'pending' && (
            <>
              <Button
                type="text"
                size="small"
                onClick={() => handleApprove(record.id)}
              >
                Approve
              </Button>
              <Button
                type="text"
                size="small"
                danger
                onClick={() => handleReject(record.id)}
              >
                Reject
              </Button>
            </>
          )}
          <Button
            type="text"
            size="small"
            icon={<EditOutlined />}
            onClick={() => handleEdit(record)}
          />
          <Popconfirm
            title="Delete Entry"
            description="Are you sure you want to delete this entry?"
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
            Daily Cash
          </Typography.Title>
          <Typography.Text type="secondary">
            Track daily cash expenses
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
          Add Entry
        </Button>
      </div>

      {/* Summary Cards */}
      <Row gutter={16}>
        <Col xs={24} sm={12}>
          <Card>
            <div style={{ textAlign: 'center', padding: '12px 0' }}>
              <Typography.Text type="secondary">Total Entries</Typography.Text>
              <div style={{ fontSize: '24px', fontWeight: 'bold', marginTop: '8px' }}>
                {formatCurrency(totalAmount)}
              </div>
            </div>
          </Card>
        </Col>
        <Col xs={24} sm={12}>
          <Card>
            <div style={{ textAlign: 'center', padding: '12px 0' }}>
              <Typography.Text type="secondary">Approved Amount</Typography.Text>
              <div
                style={{
                  fontSize: '24px',
                  fontWeight: 'bold',
                  marginTop: '8px',
                  color: '#52c41a',
                }}
              >
                {formatCurrency(approvedAmount)}
              </div>
            </div>
          </Card>
        </Col>
      </Row>

      {/* Filters */}
      <Card>
        <Row gutter={16}>
          <Col xs={24} sm={8}>
            <Form.Item label="Date" style={{ margin: 0 }}>
              <DatePicker
                value={filters.date ? dayjs(filters.date) : null}
                onChange={(date) =>
                  setFilters({
                    ...filters,
                    date: date ? date.format('YYYY-MM-DD') : '',
                  })
                }
                style={{ width: '100%' }}
              />
            </Form.Item>
          </Col>
          <Col xs={24} sm={8}>
            <Form.Item label="Staff" style={{ margin: 0 }}>
              <Select
                value={filters.staff_id || undefined}
                onChange={(value) => setFilters({ ...filters, staff_id: value || '' })}
                placeholder="All Staff"
                allowClear
                options={staffList.map((member) => ({
                  label: member.name,
                  value: member.id.toString(),
                }))}
              />
            </Form.Item>
          </Col>
          <Col xs={24} sm={8}>
            <Form.Item label="Status" style={{ margin: 0 }}>
              <Select
                value={filters.status || undefined}
                onChange={(value) => setFilters({ ...filters, status: value || '' })}
                placeholder="All Status"
                allowClear
                options={[
                  { label: 'Pending', value: 'pending' },
                  { label: 'Approved', value: 'approved' },
                  { label: 'Rejected', value: 'rejected' },
                ]}
              />
            </Form.Item>
          </Col>
        </Row>
      </Card>

      {/* Table */}
      <Card>
        <Table
          columns={tableColumns}
          dataSource={dailyCash.map((item) => ({ ...item, key: item.id }))}
          loading={isLoading}
          pagination={{ pageSize: 10, showSizeChanger: true }}
          locale={{
            emptyText: (
              <div style={{ textAlign: 'center', padding: '32px 0' }}>
                <BankOutlined style={{ fontSize: '48px', color: '#bfbfbf' }} />
                <p style={{ marginTop: '8px', color: '#8c8c8c' }}>No entries found</p>
              </div>
            ),
          }}
        />
      </Card>

      {/* Modal */}
      <Modal
        title={editingId ? 'Edit Daily Cash Entry' : 'Add Daily Cash Entry'}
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
          onFinish={handleCreateEntry}
          initialValues={{
            date: dayjs(),
          }}
        >
          <Form.Item
            name="staff_id"
            label="Staff Member"
            rules={[{ required: true, message: 'Please select staff member' }]}
          >
            <Select
              placeholder="Select staff member"
              options={staffList.map((member) => ({
                label: member.name,
                value: member.id,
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
            name="category"
            label="Category"
            rules={[{ required: true, message: 'Please enter category' }]}
          >
            <Input placeholder="e.g., Fuel, Maintenance" disabled={isCreating} />
          </Form.Item>

          <Form.Item
            name="amount"
            label="Amount"
            rules={[{ required: true, message: 'Please enter amount' }]}
          >
            <InputNumber
              placeholder="0.00"
              min={0}
              step={0.01}
              style={{ width: '100%' }}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item name="description" label="Description">
            <Input.TextArea
              placeholder="Additional details"
              rows={3}
              disabled={isCreating}
            />
          </Form.Item>
        </Form>
      </Modal>
    </div>
  )
}
