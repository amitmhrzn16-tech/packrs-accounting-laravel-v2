import React, { useState, useEffect } from 'react'
import { useAuth } from '@/contexts/AuthContext'
import api from '@/lib/api'
import { formatDate } from '@/lib/utils'
import { Card, Table, Select, Tag, Typography, Empty, Spin, Result } from 'antd'
import { UserOutlined } from '@ant-design/icons'

interface User {
  id: number
  name: string
  email: string
  role: 'super_admin' | 'company_admin' | 'accountant' | 'viewer'
  created_at: string
}

const roleColors: Record<string, string> = {
  super_admin: 'red',
  company_admin: 'blue',
  accountant: 'green',
  viewer: 'default',
}

const roleDisplayNames: Record<string, string> = {
  super_admin: 'Super Admin',
  company_admin: 'Company Admin',
  accountant: 'Accountant',
  viewer: 'Viewer',
}

const { Title, Text } = Typography

export default function UsersPage() {
  const { user: currentUser } = useAuth()
  const [users, setUsers] = useState<User[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [updatingUserId, setUpdatingUserId] = useState<number | null>(null)

  useEffect(() => {
    loadUsers()
  }, [])

  const loadUsers = async () => {
    try {
      setIsLoading(true)
      setError(null)
      const response = await api.get('/users')
      const payload = response.data?.data ?? response.data
      setUsers(Array.isArray(payload) ? payload : [])
    } catch (err) {
      setError('Failed to load users. Please try again.')
      console.error('Error loading users:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleRoleChange = async (userId: number, newRole: string) => {
    try {
      setUpdatingUserId(userId)
      await api.put(`/users/${userId}`, { role: newRole })
      setUsers(
        users.map((u) =>
          u.id === userId
            ? { ...u, role: newRole as User['role'] }
            : u
        )
      )
    } catch (err) {
      setError('Failed to update user role. Please try again.')
      console.error('Error updating user:', err)
    } finally {
      setUpdatingUserId(null)
    }
  }

  if (currentUser?.role !== 'super_admin') {
    return (
      <Result
        status="403"
        title="Access Denied"
        subTitle="Only super admins can access user management"
        style={{ marginTop: '48px' }}
      />
    )
  }

  const columns = [
    {
      title: 'Name',
      dataIndex: 'name',
      key: 'name',
      render: (text: string) => <Text strong>{text}</Text>,
    },
    {
      title: 'Email',
      dataIndex: 'email',
      key: 'email',
      render: (text: string) => <Text type="secondary">{text}</Text>,
    },
    {
      title: 'Role',
      dataIndex: 'role',
      key: 'role',
      render: (role: string) => (
        <Tag color={roleColors[role]}>{roleDisplayNames[role]}</Tag>
      ),
    },
    {
      title: 'Created',
      dataIndex: 'created_at',
      key: 'created_at',
      render: (date: string) => <Text type="secondary">{formatDate(date)}</Text>,
    },
    {
      title: 'Actions',
      key: 'actions',
      render: (_: any, record: User) => (
        <Select
          value={record.role}
          onChange={(value) => handleRoleChange(record.id, value)}
          disabled={updatingUserId === record.id}
          style={{ width: '160px' }}
        >
          <Select.Option value="super_admin">Super Admin</Select.Option>
          <Select.Option value="company_admin">Company Admin</Select.Option>
          <Select.Option value="accountant">Accountant</Select.Option>
          <Select.Option value="viewer">Viewer</Select.Option>
        </Select>
      ),
    },
  ]

  if (isLoading) {
    return (
      <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', minHeight: '100vh' }}>
        <Spin size="large" />
      </div>
    )
  }

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '24px' }}>
      <div>
        <Title level={1} style={{ margin: 0, fontSize: '32px', fontWeight: 'bold' }}>
          Users
        </Title>
        <Text type="secondary" style={{ marginTop: '8px', display: 'block' }}>
          Manage system users and their roles
        </Text>
      </div>

      {error && (
        <Card style={{ borderColor: '#ff4d4f', backgroundColor: '#fff2f0', padding: '16px' }}>
          <Text style={{ color: '#ff4d4f' }}>{error}</Text>
        </Card>
      )}

      <Card>
        <Table
          columns={columns}
          dataSource={users}
          rowKey="id"
          locale={{
            emptyText: (
              <div style={{ textAlign: 'center', padding: '32px 0' }}>
                <UserOutlined style={{ fontSize: '48px', color: '#d9d9d9' }} />
                <p style={{ color: '#999', marginTop: '16px' }}>No users found</p>
              </div>
            ),
          }}
          pagination={false}
        />
      </Card>
    </div>
  )
}
