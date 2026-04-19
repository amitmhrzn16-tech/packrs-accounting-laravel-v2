import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import { formatCurrency } from '@/lib/utils'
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

interface Salary {
  id: number
  staff_id: number
  staff_name: string
  month: string
  base_salary: number
  bonus: number
  deductions: number
  net_salary: number
  status: 'pending' | 'paid'
  paid_date?: string
}

interface Staff {
  id: number
  name: string
  salary: number
}

export default function SalaryPage() {
  const { companyId } = useParams<{ companyId: string }>()
  const [salaries, setSalaries] = useState<Salary[]>([])
  const [staffList, setStaffList] = useState<Staff[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [modalOpen, setModalOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [form] = Form.useForm()

  const [filters, setFilters] = useState({
    month: dayjs().format('YYYY-MM'),
    staff_id: 'all',
  })

  const [formData, setFormData] = useState({
    staff_id: '',
    month: dayjs().format('YYYY-MM'),
    base_salary: '',
    bonus: '0',
    deductions: '0',
  })

  useEffect(() => {
    loadSalariesAndStaff()
  }, [companyId, filters])

  const loadSalariesAndStaff = async () => {
    try {
      setIsLoading(true)
      setError(null)

      const params: any = {}
      if (filters.month) params.month = filters.month
      if (filters.staff_id !== 'all') params.staff_id = filters.staff_id

      const [salaryRes, staffRes] = await Promise.all([
        api.get(`/companies/${companyId}/salary`, { params }),
        api.get(`/companies/${companyId}/staff`),
      ])

      const salaryPayload = salaryRes.data?.data ?? salaryRes.data
      const staffPayload = staffRes.data?.data ?? staffRes.data
      setSalaries(Array.isArray(salaryPayload) ? salaryPayload : [])
      setStaffList(Array.isArray(staffPayload) ? staffPayload : [])
    } catch (err) {
      setError('Failed to load salary data. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateSalary = async () => {
    try {
      await form.validateFields()
      setIsCreating(true)
      setError(null)

      const payload = {
        staff_id: parseInt(formData.staff_id),
        month: formData.month,
        base_salary: parseFloat(formData.base_salary),
        bonus: parseFloat(formData.bonus) || 0,
        deductions: parseFloat(formData.deductions) || 0,
      }

      if (editingId) {
        await api.put(
          `/companies/${companyId}/salary/${editingId}`,
          payload
        )
      } else {
        await api.post(`/companies/${companyId}/salary`, payload)
      }

      setModalOpen(false)
      setEditingId(null)
      setFormData({
        staff_id: '',
        month: dayjs().format('YYYY-MM'),
        base_salary: '',
        bonus: '0',
        deductions: '0',
      })
      form.resetFields()
      await loadSalariesAndStaff()
    } catch (err) {
      setError('Failed to save salary. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (salaryId: number) => {
    try {
      await api.delete(`/companies/${companyId}/salary/${salaryId}`)
      await loadSalariesAndStaff()
    } catch (err) {
      setError('Failed to delete salary. Please try again.')
      console.error('Error:', err)
    }
  }

  const handleMarkAsPaid = async (salaryId: number) => {
    try {
      await api.patch(`/companies/${companyId}/salary/${salaryId}/mark-paid`)
      await loadSalariesAndStaff()
    } catch (err) {
      setError('Failed to update salary status. Please try again.')
      console.error('Error:', err)
    }
  }

  const getMenuItems = (salary: Salary) => {
    const items: any[] = [
      {
        key: 'edit',
        label: 'Edit',
        icon: <EditOutlined />,
        onClick: () => {
          setEditingId(salary.id)
          setFormData({
            staff_id: salary.staff_id.toString(),
            month: salary.month,
            base_salary: salary.base_salary.toString(),
            bonus: salary.bonus.toString(),
            deductions: salary.deductions.toString(),
          })
          form.setFieldsValue({
            staff_id: salary.staff_id,
            month: dayjs(salary.month),
            base_salary: salary.base_salary,
            bonus: salary.bonus,
            deductions: salary.deductions,
          })
          setModalOpen(true)
        },
      },
    ]

    if (salary.status === 'pending') {
      items.push({
        key: 'mark_paid',
        label: 'Mark as Paid',
        onClick: () => handleMarkAsPaid(salary.id),
      })
    }

    items.push({
      type: 'divider',
      key: 'divider',
    })

    items.push({
      key: 'delete',
      label: 'Delete',
      danger: true,
      onClick: () => handleDelete(salary.id),
    })

    return items
  }

  if (isLoading) {
    return (
      <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', minHeight: '100vh' }}>
        <Spin size="large" />
      </div>
    )
  }

  const totalBaseSalary = salaries.reduce((sum, s) => sum + s.base_salary, 0)
  const totalBonus = salaries.reduce((sum, s) => sum + s.bonus, 0)
  const totalDeductions = salaries.reduce((sum, s) => sum + s.deductions, 0)
  const totalNetSalary = salaries.reduce((sum, s) => sum + s.net_salary, 0)

  const columns = [
    {
      title: 'Staff',
      dataIndex: 'staff_name',
      key: 'staff_name',
      render: (text: string) => <span style={{ fontWeight: 500 }}>{text}</span>,
    },
    {
      title: 'Month',
      dataIndex: 'month',
      key: 'month',
    },
    {
      title: 'Base Salary',
      dataIndex: 'base_salary',
      key: 'base_salary',
      render: (value: number) => formatCurrency(value),
    },
    {
      title: 'Bonus',
      dataIndex: 'bonus',
      key: 'bonus',
      render: (value: number) => <span style={{ color: '#52c41a' }}>+{formatCurrency(value)}</span>,
    },
    {
      title: 'Deductions',
      dataIndex: 'deductions',
      key: 'deductions',
      render: (value: number) => <span style={{ color: '#ff4d4f' }}>-{formatCurrency(value)}</span>,
    },
    {
      title: 'Net Salary',
      dataIndex: 'net_salary',
      key: 'net_salary',
      render: (value: number) => <span style={{ fontWeight: 600 }}>{formatCurrency(value)}</span>,
    },
    {
      title: 'Status',
      dataIndex: 'status',
      key: 'status',
      render: (status: string) => (
        <Tag color={status === 'paid' ? 'green' : 'default'}>
          {status}
        </Tag>
      ),
    },
    {
      title: 'Actions',
      key: 'actions',
      width: 100,
      align: 'right' as const,
      render: (_: any, record: Salary) => (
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
            Salary
          </Typography.Title>
          <Typography.Text type="secondary">
            Manage salary payments and deductions
          </Typography.Text>
        </div>
        <Button
          type="primary"
          icon={<PlusOutlined />}
          onClick={() => {
            setEditingId(null)
            setFormData({
              staff_id: '',
              month: dayjs().format('YYYY-MM'),
              base_salary: '',
              bonus: '0',
              deductions: '0',
            })
            form.resetFields()
            setModalOpen(true)
          }}
        >
          Add Salary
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
        title={editingId ? 'Edit Salary Entry' : 'Create Salary Entry'}
        open={modalOpen}
        onOk={handleCreateSalary}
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
            label="Month"
            name="month"
            rules={[{ required: true, message: 'Please select month' }]}
          >
            <DatePicker
              picker="month"
              value={formData.month ? dayjs(formData.month) : undefined}
              onChange={(date) => {
                const monthStr = date?.format('YYYY-MM') || ''
                setFormData({ ...formData, month: monthStr })
              }}
              disabled={isCreating}
              style={{ width: '100%' }}
            />
          </Form.Item>

          <Form.Item
            label="Base Salary"
            name="base_salary"
            rules={[{ required: true, message: 'Base salary is required' }]}
          >
            <InputNumber
              placeholder="0.00"
              value={formData.base_salary ? parseFloat(formData.base_salary) : undefined}
              onChange={(value) => setFormData({ ...formData, base_salary: value?.toString() || '' })}
              disabled={isCreating}
              min={0}
              step={0.01}
              style={{ width: '100%' }}
            />
          </Form.Item>

          <Form.Item
            label="Bonus"
            name="bonus"
          >
            <InputNumber
              placeholder="0.00"
              value={formData.bonus ? parseFloat(formData.bonus) : undefined}
              onChange={(value) => setFormData({ ...formData, bonus: value?.toString() || '0' })}
              disabled={isCreating}
              min={0}
              step={0.01}
              style={{ width: '100%' }}
            />
          </Form.Item>

          <Form.Item
            label="Deductions"
            name="deductions"
          >
            <InputNumber
              placeholder="0.00"
              value={formData.deductions ? parseFloat(formData.deductions) : undefined}
              onChange={(value) => setFormData({ ...formData, deductions: value?.toString() || '0' })}
              disabled={isCreating}
              min={0}
              step={0.01}
              style={{ width: '100%' }}
            />
          </Form.Item>
        </Form>
      </Modal>

      <Row gutter={16}>
        <Col xs={24} sm={12} lg={6}>
          <Card>
            <Statistic
              title="Total Base Salary"
              value={totalBaseSalary}
              prefix="$"
              formatter={(value) => formatCurrency(value as number)}
            />
          </Card>
        </Col>
        <Col xs={24} sm={12} lg={6}>
          <Card>
            <Statistic
              title="Total Bonus"
              value={totalBonus}
              prefix="+"
              valueStyle={{ color: '#52c41a' }}
              formatter={(value) => formatCurrency(value as number)}
            />
          </Card>
        </Col>
        <Col xs={24} sm={12} lg={6}>
          <Card>
            <Statistic
              title="Total Deductions"
              value={totalDeductions}
              prefix="-"
              valueStyle={{ color: '#ff4d4f' }}
              formatter={(value) => formatCurrency(value as number)}
            />
          </Card>
        </Col>
        <Col xs={24} sm={12} lg={6}>
          <Card>
            <Statistic
              title="Total Net Salary"
              value={totalNetSalary}
              prefix="$"
              valueStyle={{ color: '#1890ff' }}
              formatter={(value) => formatCurrency(value as number)}
            />
          </Card>
        </Col>
      </Row>

      <Card>
        <Row gutter={16}>
          <Col xs={24} sm={12}>
            <Form layout="vertical">
              <Form.Item label="Month">
                <DatePicker
                  picker="month"
                  value={dayjs(filters.month)}
                  onChange={(date) => {
                    setFilters({ ...filters, month: date?.format('YYYY-MM') || '' })
                  }}
                  style={{ width: '100%' }}
                />
              </Form.Item>
            </Form>
          </Col>
          <Col xs={24} sm={12}>
            <Form layout="vertical">
              <Form.Item label="Staff Member">
                <Select
                  value={filters.staff_id}
                  onChange={(value) => setFilters({ ...filters, staff_id: value })}
                  options={[
                    { label: 'All Staff', value: 'all' },
                    ...staffList.map((member) => ({
                      label: member.name,
                      value: member.id.toString(),
                    })),
                  ]}
                />
              </Form.Item>
            </Form>
          </Col>
        </Row>
      </Card>

      <Card>
        <AntTable
          columns={columns}
          dataSource={salaries.map((salary) => ({ ...salary, key: salary.id }))}
          pagination={false}
          locale={{
            emptyText: 'No salary entries found',
          }}
        />
      </Card>
    </div>
  )
}
