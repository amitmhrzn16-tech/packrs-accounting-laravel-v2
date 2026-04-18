import React, { useState } from 'react'
import { useAuth } from '@/contexts/AuthContext'
import api from '@/lib/api'
import { Card, Form, Input, Button, Typography, Descriptions, Divider, Tag } from 'antd'
import { LockOutlined, ExclamationCircleOutlined, CheckCircleOutlined } from '@ant-design/icons'

const { Title, Text } = Typography

export default function AccountPage() {
  const { user } = useAuth()
  const [passwordError, setPasswordError] = useState<string | null>(null)
  const [passwordSuccess, setPasswordSuccess] = useState(false)
  const [isLoading, setIsLoading] = useState(false)
  const [form] = Form.useForm()

  const [passwordForm, setPasswordForm] = useState({
    current_password: '',
    new_password: '',
    new_password_confirmation: '',
  })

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

  const handlePasswordChange = async () => {
    setPasswordError(null)
    setPasswordSuccess(false)

    // Validation
    if (!passwordForm.current_password) {
      setPasswordError('Current password is required')
      return
    }
    if (!passwordForm.new_password) {
      setPasswordError('New password is required')
      return
    }
    if (passwordForm.new_password.length < 6) {
      setPasswordError('New password must be at least 6 characters')
      return
    }
    if (passwordForm.new_password !== passwordForm.new_password_confirmation) {
      setPasswordError('Passwords do not match')
      return
    }

    try {
      setIsLoading(true)
      await api.post('/auth/change-password', {
        current_password: passwordForm.current_password,
        new_password: passwordForm.new_password,
        new_password_confirmation: passwordForm.new_password_confirmation,
      })
      setPasswordSuccess(true)
      setPasswordForm({
        current_password: '',
        new_password: '',
        new_password_confirmation: '',
      })
      form.resetFields()
      setTimeout(() => setPasswordSuccess(false), 3000)
    } catch (err: any) {
      setPasswordError(
        err.response?.data?.message ||
        'Failed to change password. Please try again.'
      )
    } finally {
      setIsLoading(false)
    }
  }

  return (
    <div style={{ maxWidth: '800px', display: 'flex', flexDirection: 'column', gap: '24px' }}>
      <div>
        <Title level={1} style={{ margin: 0, fontSize: '32px', fontWeight: 'bold' }}>
          Account Settings
        </Title>
        <Text type="secondary" style={{ marginTop: '8px', display: 'block' }}>
          Manage your profile and security settings
        </Text>
      </div>

      {/* Profile Information */}
      <Card title="Profile Information">
        <Descriptions column={1}>
          <Descriptions.Item label="Name">
            <Text strong>{user?.name}</Text>
          </Descriptions.Item>
          <Descriptions.Item label="Email">
            <Text strong>{user?.email}</Text>
          </Descriptions.Item>
          <Descriptions.Item label="Role">
            <Tag color={roleColors[user?.role || 'viewer']}>
              {roleDisplayNames[user?.role || 'viewer']}
            </Tag>
          </Descriptions.Item>
        </Descriptions>
      </Card>

      <Divider />

      {/* Change Password */}
      <Card title="Change Password" extra={<LockOutlined />}>
        {passwordError && (
          <Card style={{ borderColor: '#ff4d4f', backgroundColor: '#fff2f0', marginBottom: '16px', padding: '12px' }}>
            <div style={{ display: 'flex', gap: '12px', alignItems: 'flex-start' }}>
              <ExclamationCircleOutlined style={{ color: '#ff4d4f', fontSize: '16px', marginTop: '2px' }} />
              <Text style={{ color: '#ff4d4f', fontSize: '14px' }}>{passwordError}</Text>
            </div>
          </Card>
        )}

        {passwordSuccess && (
          <Card style={{ borderColor: '#52c41a', backgroundColor: '#f6ffed', marginBottom: '16px', padding: '12px' }}>
            <div style={{ display: 'flex', gap: '12px', alignItems: 'flex-start' }}>
              <CheckCircleOutlined style={{ color: '#52c41a', fontSize: '16px', marginTop: '2px' }} />
              <Text style={{ color: '#52c41a', fontSize: '14px' }}>Password changed successfully</Text>
            </div>
          </Card>
        )}

        <Form
          form={form}
          layout="vertical"
        >
          <Form.Item
            label="Current Password"
            name="current_password"
            rules={[{ required: true, message: 'Current password is required' }]}
          >
            <Input.Password
              value={passwordForm.current_password}
              onChange={(e) =>
                setPasswordForm({
                  ...passwordForm,
                  current_password: e.target.value,
                })
              }
              disabled={isLoading}
            />
          </Form.Item>

          <Form.Item
            label="New Password"
            name="new_password"
            rules={[
              { required: true, message: 'New password is required' },
              { min: 6, message: 'New password must be at least 6 characters' },
            ]}
          >
            <Input.Password
              value={passwordForm.new_password}
              onChange={(e) =>
                setPasswordForm({
                  ...passwordForm,
                  new_password: e.target.value,
                })
              }
              disabled={isLoading}
              placeholder="At least 6 characters"
            />
          </Form.Item>

          <Form.Item
            label="Confirm New Password"
            name="new_password_confirmation"
            rules={[
              { required: true, message: 'Please confirm your new password' },
              {
                validator: (_, value) => {
                  if (!value || passwordForm.new_password === value) {
                    return Promise.resolve()
                  }
                  return Promise.reject(new Error('Passwords do not match'))
                },
              },
            ]}
          >
            <Input.Password
              value={passwordForm.new_password_confirmation}
              onChange={(e) =>
                setPasswordForm({
                  ...passwordForm,
                  new_password_confirmation: e.target.value,
                })
              }
              disabled={isLoading}
            />
          </Form.Item>

          <Form.Item style={{ marginTop: '24px' }}>
            <Button
              type="primary"
              loading={isLoading}
              onClick={handlePasswordChange}
              icon={<LockOutlined />}
            >
              Change Password
            </Button>
          </Form.Item>
        </Form>
      </Card>
    </div>
  )
}
