import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import {
  Table,
  Button,
  Modal,
  Form,
  Input,
  Select,
  Tag,
  Typography,
  Space,
  Popconfirm,
  App,
  Card,
} from 'antd'
import { PlusOutlined, EditOutlined, DeleteOutlined, BankOutlined } from '@ant-design/icons'

interface Vendor {
  id: number
  name: string
  type: string
  contact_person?: string
  phone: string
  email?: string
  status: 'active' | 'inactive'
}

export default function VendorsPage() {
  const { companyId } = useParams<{ companyId: string }>()
  const { message } = App.useApp()
  const [form] = Form.useForm()
  const [vendors, setVendors] = useState<Vendor[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [modalOpen, setModalOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)

  useEffect(() => {
    loadVendors()
  }, [companyId])

  const loadVendors = async () => {
    try {
      setIsLoading(true)
      const response = await api.get(`/companies/${companyId}/vendors`)
      const payload = response.data?.data ?? response.data
      setVendors(Array.isArray(payload) ? payload : [])
    } catch (err) {
      message.error('Failed to load vendors')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateVendor = async (values: any) => {
    try {
      setIsCreating(true)

      if (editingId) {
        await api.put(`/companies/${companyId}/vendors/${editingId}`, values)
        message.success('Vendor updated successfully')
      } else {
        await api.post(`/companies/${companyId}/vendors`, values)
        message.success('Vendor created successfully')
      }

      setModalOpen(false)
      setEditingId(null)
      form.resetFields()
      await loadVendors()
    } catch (err) {
      message.error('Failed to save vendor')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (vendorId: number) => {
    try {
      await api.delete(`/companies/${companyId}/vendors/${vendorId}`)
      message.success('Vendor deleted')
      await loadVendors()
    } catch (err) {
      message.error('Failed to delete vendor')
      console.error('Error:', err)
    }
  }

  const handleToggleStatus = async (vendorId: number, currentStatus: string) => {
    try {
      const newStatus = currentStatus === 'active' ? 'inactive' : 'active'
      await api.patch(`/companies/${companyId}/vendors/${vendorId}`, {
        status: newStatus,
      })
      message.success('Vendor status updated')
      await loadVendors()
    } catch (err) {
      message.error('Failed to update vendor status')
      console.error('Error:', err)
    }
  }

  const handleEdit = (vendor: Vendor) => {
    setEditingId(vendor.id)
    form.setFieldsValue({
      name: vendor.name,
      type: vendor.type,
      contact_person: vendor.contact_person || '',
      phone: vendor.phone,
      email: vendor.email || '',
    })
    setModalOpen(true)
  }

  const handleCloseModal = () => {
    setModalOpen(false)
    setEditingId(null)
    form.resetFields()
  }

  const tableColumns = [
    {
      title: 'Name',
      dataIndex: 'name',
      key: 'name',
    },
    {
      title: 'Type',
      dataIndex: 'type',
      key: 'type',
      render: (text: string) => text.charAt(0).toUpperCase() + text.slice(1),
    },
    {
      title: 'Contact',
      dataIndex: 'contact_person',
      key: 'contact_person',
    },
    {
      title: 'Phone',
      dataIndex: 'phone',
      key: 'phone',
    },
    {
      title: 'Email',
      dataIndex: 'email',
      key: 'email',
    },
    {
      title: 'Status',
      dataIndex: 'status',
      key: 'status',
      render: (status: string, record: Vendor) => {
        const color = status === 'active' ? 'green' : 'orange'
        return (
          <Tag
            color={color}
            style={{ cursor: 'pointer' }}
            onClick={() => handleToggleStatus(record.id, status)}
          >
            {status}
          </Tag>
        )
      },
    },
    {
      title: 'Actions',
      key: 'actions',
      align: 'right' as const,
      render: (_: any, record: Vendor) => (
        <Space size="small">
          <Button
            type="text"
            size="small"
            icon={<EditOutlined />}
            onClick={() => handleEdit(record)}
          />
          <Button
            type="text"
            size="small"
            onClick={() => handleToggleStatus(record.id, record.status)}
          >
            {record.status === 'active' ? 'Deactivate' : 'Activate'}
          </Button>
          <Popconfirm
            title="Delete Vendor"
            description="Are you sure you want to delete this vendor?"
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
            Vendors
          </Typography.Title>
          <Typography.Text type="secondary">
            Manage vendor information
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
          Add Vendor
        </Button>
      </div>

      {/* Table */}
      <Card>
        <Table
          columns={tableColumns}
          dataSource={vendors.map((item) => ({ ...item, key: item.id }))}
          loading={isLoading}
          pagination={{ pageSize: 10, showSizeChanger: true }}
          locale={{
            emptyText: (
              <div style={{ textAlign: 'center', padding: '32px 0' }}>
                <BankOutlined style={{ fontSize: '48px', color: '#bfbfbf' }} />
                <p style={{ marginTop: '8px', color: '#8c8c8c' }}>No vendors added yet</p>
              </div>
            ),
          }}
        />
      </Card>

      {/* Modal */}
      <Modal
        title={editingId ? 'Edit Vendor' : 'Add Vendor'}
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
          onFinish={handleCreateVendor}
          initialValues={{
            type: 'logistics',
          }}
        >
          <Form.Item
            name="name"
            label="Vendor Name"
            rules={[{ required: true, message: 'Please enter vendor name' }]}
          >
            <Input
              placeholder="Company name"
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item name="type" label="Type">
            <Select
              options={[
                { label: 'Logistics', value: 'logistics' },
                { label: 'Supplier', value: 'supplier' },
                { label: 'Service Provider', value: 'service' },
                { label: 'Other', value: 'other' },
              ]}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item name="contact_person" label="Contact Person">
            <Input
              placeholder="Full name"
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item
            name="phone"
            label="Phone"
            rules={[{ required: true, message: 'Please enter phone number' }]}
          >
            <Input
              placeholder="+1234567890"
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item name="email" label="Email">
            <Input
              type="email"
              placeholder="email@example.com"
              disabled={isCreating}
            />
          </Form.Item>
        </Form>
      </Modal>
    </div>
  )
}
