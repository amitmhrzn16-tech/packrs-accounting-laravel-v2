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
  Tag,
  Switch,
  Typography,
  Space,
  Popconfirm,
  Spin,
  Alert,
  Table as AntTable,
  Dropdown,
} from 'antd'
import { PlusOutlined, EditOutlined, DeleteOutlined, EllipsisOutlined } from '@ant-design/icons'

interface Staff {
  id: number
  name: string
  phone: string
  position: string
  salary: number
  status: 'active' | 'inactive'
}

export default function StaffPage() {
  const { companyId } = useParams<{ companyId: string }>()
  const [staff, setStaff] = useState<Staff[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [modalOpen, setModalOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [form] = Form.useForm()

  const [formData, setFormData] = useState({
    name: '',
    phone: '',
    position: '',
    salary: '',
  })

  useEffect(() => {
    loadStaff()
  }, [companyId])

  const loadStaff = async () => {
    try {
      setIsLoading(true)
      setError(null)
      const response = await api.get(`/companies/${companyId}/staff`)
      const payload = response.data?.data ?? response.data
      setStaff(Array.isArray(payload) ? payload : [])
    } catch (err) {
      setError('Failed to load staff. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateStaff = async () => {
    try {
      await form.validateFields()
      setIsCreating(true)
      setError(null)

      if (editingId) {
        await api.put(`/companies/${companyId}/staff/${editingId}`, {
          name: formData.name,
          phone: formData.phone,
          position: formData.position,
          salary: parseFloat(formData.salary),
        })
      } else {
        await api.post(`/companies/${companyId}/staff`, {
          name: formData.name,
          phone: formData.phone,
          position: formData.position,
          salary: parseFloat(formData.salary),
        })
      }

      setModalOpen(false)
      setEditingId(null)
      setFormData({ name: '', phone: '', position: '', salary: '' })
      form.resetFields()
      await loadStaff()
    } catch (err) {
      setError('Failed to save staff member. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (staffId: number) => {
    try {
      await api.delete(`/companies/${companyId}/staff/${staffId}`)
      await loadStaff()
    } catch (err) {
      setError('Failed to delete staff member. Please try again.')
      console.error('Error:', err)
    }
  }

  const handleToggleStatus = async (staffId: number, currentStatus: string) => {
    try {
      const newStatus = currentStatus === 'active' ? 'inactive' : 'active'
      await api.patch(`/companies/${companyId}/staff/${staffId}`, {
        status: newStatus,
      })
      await loadStaff()
    } catch (err) {
      setError('Failed to update staff status. Please try again.')
      console.error('Error:', err)
    }
  }

  const getMenuItems = (member: Staff): any[] => [
    {
      key: 'edit',
      label: 'Edit',
      icon: <EditOutlined />,
      onClick: () => {
        setEditingId(member.id)
        setFormData({
          name: member.name,
          phone: member.phone,
          position: member.position,
          salary: member.salary.toString(),
        })
        form.setFieldsValue({
          name: member.name,
          phone: member.phone,
          position: member.position,
          salary: member.salary,
        })
        setModalOpen(true)
      },
    },
    {
      key: 'status',
      label: member.status === 'active' ? 'Deactivate' : 'Activate',
      onClick: () => handleToggleStatus(member.id, member.status),
    },
    {
      type: 'divider',
    },
    {
      key: 'delete',
      label: 'Delete',
      danger: true,
      onClick: () => handleDelete(member.id),
    },
  ]

  if (isLoading) {
    return (
      <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', minHeight: '100vh' }}>
        <Spin size="large" />
      </div>
    )
  }

  const columns = [
    {
      title: 'Name',
      dataIndex: 'name',
      key: 'name',
      render: (text: string) => <span style={{ fontWeight: 500 }}>{text}</span>,
    },
    {
      title: 'Phone',
      dataIndex: 'phone',
      key: 'phone',
    },
    {
      title: 'Position',
      dataIndex: 'position',
      key: 'position',
    },
    {
      title: 'Monthly Salary',
      dataIndex: 'salary',
      key: 'salary',
      render: (salary: number) => formatCurrency(salary),
    },
    {
      title: 'Status',
      dataIndex: 'status',
      key: 'status',
      render: (status: string, record: Staff) => (
        <Tag
          color={status === 'active' ? 'green' : 'default'}
          onClick={() => handleToggleStatus(record.id, status)}
          style={{ cursor: 'pointer' }}
        >
          {status}
        </Tag>
      ),
    },
    {
      title: 'Actions',
      key: 'actions',
      width: 100,
      align: 'right' as const,
      render: (_: any, record: Staff) => (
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
            Staff
          </Typography.Title>
          <Typography.Text type="secondary">
            Manage riders and staff members
          </Typography.Text>
        </div>
        <Button
          type="primary"
          icon={<PlusOutlined />}
          onClick={() => {
            setEditingId(null)
            setFormData({ name: '', phone: '', position: '', salary: '' })
            form.resetFields()
            setModalOpen(true)
          }}
        >
          Add Staff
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
        title={editingId ? 'Edit Staff Member' : 'Add Staff Member'}
        open={modalOpen}
        onOk={handleCreateStaff}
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
            label="Name"
            name="name"
            rules={[{ required: true, message: 'Name is required' }]}
          >
            <Input
              placeholder="Full name"
              value={formData.name}
              onChange={(e) => setFormData({ ...formData, name: e.target.value })}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item
            label="Phone"
            name="phone"
            rules={[{ required: true, message: 'Phone is required' }]}
          >
            <Input
              placeholder="+1234567890"
              value={formData.phone}
              onChange={(e) => setFormData({ ...formData, phone: e.target.value })}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item
            label="Position"
            name="position"
            rules={[{ required: true, message: 'Position is required' }]}
          >
            <Input
              placeholder="e.g., Rider, Manager"
              value={formData.position}
              onChange={(e) => setFormData({ ...formData, position: e.target.value })}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item
            label="Monthly Salary"
            name="salary"
            rules={[{ required: true, message: 'Salary is required' }]}
          >
            <InputNumber
              placeholder="0.00"
              value={formData.salary ? parseFloat(formData.salary) : undefined}
              onChange={(value) => setFormData({ ...formData, salary: value?.toString() || '' })}
              disabled={isCreating}
              min={0}
              step={0.01}
              style={{ width: '100%' }}
            />
          </Form.Item>
        </Form>
      </Modal>

      <Card>
        <AntTable
          columns={columns}
          dataSource={staff.map((member) => ({ ...member, key: member.id }))}
          pagination={false}
          locale={{
            emptyText: 'No staff members added yet',
          }}
        />
      </Card>
    </div>
  )
}
