import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import { formatCurrency, formatDate } from '@/lib/utils'
import {
  Card,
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
  Spin,
  Alert,
  Table as AntTable,
  Row,
  Col,
  Statistic,
  Dropdown,
} from 'antd'
import { PlusOutlined, EditOutlined, DeleteOutlined, EllipsisOutlined } from '@ant-design/icons'
import dayjs from 'dayjs'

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
  const { companyId } = useParams<{ companyId: string }>()
  const [advances, setAdvances] = useState<Advance[]>([])
  const [staffList, setStaffList] = useState<Staff[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [modalOpen, setModalOpen] = useState(false)
  const [recoveryModalOpen, setRecoveryModalOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [recoveryAdvanceId, setRecoveryAdvanceId] = useState<number | null>(null)
  const [form] = Form.useForm()
  const [recoveryForm] = Form.useForm()

  const [formData, setFormData] = useState({
    staff_id: '',
    amount: '',
    date: dayjs().format('YYYY-MM-DD'),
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

      const advancePayload = advanceRes.data?.data ?? advanceRes.data
      const staffPayload = staffRes.data?.data ?? staffRes.data
      setAdvances(Array.isArray(advancePayload) ? advancePayload : [])
      setStaffList(Array.isArray(staffPayload) ? staffPayload : [])
    } catch (err) {
      setError('Failed to load advances. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateAdvance = async () => {
    try {
      await form.validateFields()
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

      setModalOpen(false)
      setEditingId(null)
      setFormData({
        staff_id: '',
        amount: '',
        date: dayjs().format('YYYY-MM-DD'),
      })
      form.resetFields()
      await loadAdvancesAndStaff()
    } catch (err) {
      setError('Failed to save advance. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleRecoverAmount = async () => {
    try {
      await recoveryForm.validateFields()
      setIsCreating(true)
      setError(null)

      await api.post(`/companies/${companyId}/advances/${recoveryAdvanceId}/recover`, {
        amount: parseFloat(recoveryAmount),
      })

      setRecoveryModalOpen(false)
      setRecoveryAdvanceId(null)
      setRecoveryAmount('')
      recoveryForm.resetFields()
      await loadAdvancesAndStaff()
    } catch (err) {
      setError('Failed to record recovery. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (advanceId: number) => {
    try {
      await api.delete(`/companies/${companyId}/advances/${advanceId}`)
      await loadAdvancesAndStaff()
    } catch (err) {
      setError('Failed to delete advance. Please try again.')
      console.error('Error:', err)
    }
  }

  const getMenuItems = (advance: Advance) => {
    const items = []

    if (advance.remaining > 0) {
      items.push({
        key: 'recovery',
        label: 'Record Recovery',
        onClick: () => {
          setRecoveryAdvanceId(advance.id)
          setRecoveryAmount('')
          recoveryForm.resetFields()
          setRecoveryModalOpen(true)
        },
      })
    }

    items.push({
      key: 'edit',
      label: 'Edit',
      icon: <EditOutlined />,
      onClick: () => {
        setEditingId(advance.id)
        setFormData({
          staff_id: advance.staff_id.toString(),
          amount: advance.amount.toString(),
          date: advance.date,
        })
        form.setFieldsValue({
          staff_id: advance.staff_id,
          amount: advance.amount,
          date: dayjs(advance.date),
        })
        setModalOpen(true)
      },
    })

    items.push({
      type: 'divider',
      key: 'divider',
    })

    items.push({
      key: 'delete',
      label: 'Delete',
      danger: true,
      onClick: () => handleDelete(advance.id),
    })

    return items as any[]
  }

  if (isLoading) {
    return (
      <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', minHeight: '100vh' }}>
        <Spin size="large" />
      </div>
    )
  }

  const totalAdvanced = advances.reduce((sum, a) => sum + a.amount, 0)
  const totalRecovered = advances.reduce((sum, a) => sum + a.recovered, 0)
  const totalRemaining = advances.reduce((sum, a) => sum + a.remaining, 0)

  const getStatusColor = (status: string) => {
    switch (status) {
      case 'recovered':
        return 'green'
      case 'partial':
        return 'orange'
      case 'pending':
        return 'default'
      default:
        return 'default'
    }
  }

  const columns = [
    {
      title: 'Staff',
      dataIndex: 'staff_name',
      key: 'staff_name',
      render: (text: string) => <span style={{ fontWeight: 500 }}>{text}</span>,
    },
    {
      title: 'Date',
      dataIndex: 'date',
      key: 'date',
      render: (date: string) => formatDate(date),
    },
    {
      title: 'Amount',
      dataIndex: 'amount',
      key: 'amount',
      render: (value: number) => formatCurrency(value),
    },
    {
      title: 'Recovered',
      dataIndex: 'recovered',
      key: 'recovered',
      render: (value: number) => <span style={{ color: '#52c41a' }}>{formatCurrency(value)}</span>,
    },
    {
      title: 'Remaining',
      dataIndex: 'remaining',
      key: 'remaining',
      render: (value: number) => <span style={{ color: '#ff7a45' }}>{formatCurrency(value)}</span>,
    },
    {
      title: 'Status',
      dataIndex: 'status',
      key: 'status',
      render: (status: string) => (
        <Tag color={getStatusColor(status)}>
          {status}
        </Tag>
      ),
    },
    {
      title: 'Actions',
      key: 'actions',
      width: 100,
      align: 'right' as const,
      render: (_: any, record: Advance) => (
        <Dropdown menu={{ items: getMenuItems(record) }} trigger={['click']}>
          <Button type="text" icon={<EllipsisOutlined />} />
        </Dropdown>
      ),
    },
  ]

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '24px' }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start' }}>
        <div>
          <Typography.Title level={1} style={{ margin: '0 0 8px 0' }}>
            Advances
          </Typography.Title>
          <Typography.Text type="secondary">
            Track staff advances and recoveries
          </Typography.Text>
        </div>
        <Button
          type="primary"
          icon={<PlusOutlined />}
          onClick={() => {
            setEditingId(null)
            setFormData({
              staff_id: '',
              amount: '',
              date: dayjs().format('YYYY-MM-DD'),
            })
            form.resetFields()
            setModalOpen(true)
          }}
        >
          Give Advance
        </Button>
      </div>

      {error && (
        <Alert
          message={error}
          type="error"
          closable
          onClose={() => setError(null)}
        />
      )}

      <Modal
        title={editingId ? 'Edit Advance' : 'Give Advance'}
        open={modalOpen}
        onOk={handleCreateAdvance}
        onCancel={() => {
          setModalOpen(false)
          setEditingId(null)
          form.resetFields()
        }}
        confirmLoading={isCreating}
      >
        <Form
          form={form}
          layout="vertical"
          style={{ marginTop: '16px' }}
        >
          <Form.Item
            label="Staff Member"
            name="staff_id"
            rules={[{ required: true, message: 'Please select staff member' }]}
          >
            <Select
              placeholder="Select staff member"
              value={formData.staff_id || undefined}
              onChange={(value) => setFormData({ ...formData, staff_id: value })}
              disabled={isCreating}
              options={staffList.map((member) => ({
                label: member.name,
                value: member.id.toString(),
              }))}
            />
          </Form.Item>

          <Form.Item
            label="Amount"
            name="amount"
            rules={[{ required: true, message: 'Amount is required' }]}
          >
            <InputNumber
              placeholder="0.00"
              value={formData.amount ? parseFloat(formData.amount) : undefined}
              onChange={(value) => setFormData({ ...formData, amount: value?.toString() || '' })}
              disabled={isCreating}
              min={0}
              step={0.01}
              style={{ width: '100%' }}
            />
          </Form.Item>

          <Form.Item
            label="Date"
            name="date"
          >
            <DatePicker
              value={formData.date ? dayjs(formData.date) : undefined}
              onChange={(date) => {
                setFormData({ ...formData, date: date?.format('YYYY-MM-DD') || '' })
              }}
              disabled={isCreating}
              style={{ width: '100%' }}
            />
          </Form.Item>
        </Form>
      </Modal>

      <Row gutter={16}>
        <Col xs={24} sm={12} lg={8}>
          <Card>
            <Statistic
              title="Total Advances"
              value={totalAdvanced}
              prefix="$"
              formatter={(value) => formatCurrency(value as number)}
            />
          </Card>
        </Col>
        <Col xs={24} sm={12} lg={8}>
          <Card>
            <Statistic
              title="Total Recovered"
              value={totalRecovered}
              prefix="$"
              valueStyle={{ color: '#52c41a' }}
              formatter={(value) => formatCurrency(value as number)}
            />
          </Card>
        </Col>
        <Col xs={24} sm={12} lg={8}>
          <Card>
            <Statistic
              title="Total Remaining"
              value={totalRemaining}
              prefix="$"
              valueStyle={{ color: '#ff7a45' }}
              formatter={(value) => formatCurrency(value as number)}
            />
          </Card>
        </Col>
      </Row>

      <Card>
        <AntTable
          columns={columns}
          dataSource={advances.map((advance) => ({ ...advance, key: advance.id }))}
          pagination={false}
          locale={{
            emptyText: 'No advances recorded',
          }}
        />
      </Card>

      <Modal
        title="Record Advance Recovery"
        open={recoveryModalOpen}
        onOk={handleRecoverAmount}
        onCancel={() => {
          setRecoveryModalOpen(false)
          setRecoveryAdvanceId(null)
          setRecoveryAmount('')
          recoveryForm.resetFields()
        }}
        confirmLoading={isCreating}
      >
        <Form
          form={recoveryForm}
          layout="vertical"
          style={{ marginTop: '16px' }}
        >
          <Form.Item
            label="Recovery Amount"
            name="recovery_amount"
            rules={[{ required: true, message: 'Recovery amount is required' }]}
          >
            <InputNumber
              placeholder="0.00"
              value={recoveryAmount ? parseFloat(recoveryAmount) : undefined}
              onChange={(value) => setRecoveryAmount(value?.toString() || '')}
              disabled={isCreating}
              min={0}
              step={0.01}
              style={{ width: '100%' }}
            />
          </Form.Item>
        </Form>
      </Modal>
    </div>
  )
}
