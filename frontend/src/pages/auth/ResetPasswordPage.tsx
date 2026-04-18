import { useState, useEffect } from 'react'
import { useSearchParams, Link, useNavigate } from 'react-router-dom'
import { Card, Input, Button, Typography, Space, App } from 'antd'
import { EyeInvisibleOutlined, EyeTwoTone, ArrowLeftOutlined } from '@ant-design/icons'
import api from '@/lib/api'

const { Title, Text, Paragraph } = Typography

export default function ResetPasswordPage() {
  const navigate = useNavigate()
  const { message } = App.useApp()
  const [searchParams] = useSearchParams()
  const token = searchParams.get('token')

  const [password, setPassword] = useState('')
  const [passwordConfirm, setPasswordConfirm] = useState('')
  const [success, setSuccess] = useState(false)
  const [isLoading, setIsLoading] = useState(false)
  const [hasError, setHasError] = useState(false)

  useEffect(() => {
    if (!token) {
      setHasError(true)
      message.error('Invalid or missing reset token. Please request a new password reset.')
    }
  }, [token, message])

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()

    if (!token) {
      message.error('Invalid reset token')
      return
    }

    if (password !== passwordConfirm) {
      message.error('Passwords do not match')
      return
    }

    if (password.length < 8) {
      message.error('Password must be at least 8 characters')
      return
    }

    setIsLoading(true)

    try {
      await api.post('/auth/reset-password', { token, password })
      setSuccess(true)
      message.success('Password reset successful. Redirecting to login...')
      setTimeout(() => navigate('/login'), 2000)
    } catch (err) {
      const errorMessage =
        err instanceof Error ? err.message : 'Failed to reset password. Please try again.'
      message.error(errorMessage)
    } finally {
      setIsLoading(false)
    }
  }

  return (
    <div
      style={{
        display: 'flex',
        minHeight: '100vh',
        alignItems: 'center',
        justifyContent: 'center',
        background: '#f8fafc',
        padding: '24px',
        paddingTop: 48,
        paddingBottom: 48,
      }}
    >
      <div style={{ width: '100%', maxWidth: 420, display: 'flex', flexDirection: 'column', gap: 24 }}>
        {/* Branding */}
        <div style={{ textAlign: 'center' }}>
          <div
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
              width: 40,
              height: 40,
              borderRadius: 8,
              background: '#111827',
              color: 'white',
              marginBottom: 12,
            }}
          >
            <span style={{ fontSize: 18, fontWeight: 'bold' }}>P</span>
          </div>
          <h1 style={{ fontSize: 22, fontWeight: 'bold', color: '#111827', margin: 0 }}>
            Packrs Accounting
          </h1>
          <p style={{ fontSize: 14, color: '#6b7280', marginTop: 8, margin: 0 }}>
            Reset your password
          </p>
        </div>

        {/* Card */}
        <Card
          style={{
            boxShadow: '0 1px 3px 0 rgba(0, 0, 0, 0.1)',
            border: '1px solid #e5e7eb',
            borderRadius: 8,
          }}
        >
          {success ? (
            <div style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
              {/* Success Message */}
              <div
                style={{
                  padding: 12,
                  borderRadius: 6,
                  background: '#dcfce7',
                  border: '1px solid #86efac',
                  color: '#166534',
                  fontSize: 14,
                }}
              >
                <p style={{ fontWeight: 600, margin: '0 0 4px 0' }}>Password reset successful</p>
                <p style={{ margin: 0, fontSize: 13 }}>
                  Your password has been updated. Redirecting to login...
                </p>
              </div>
            </div>
          ) : hasError ? (
            <div style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
              {/* Error Message */}
              <div
                style={{
                  padding: 12,
                  borderRadius: 6,
                  background: '#fee2e2',
                  border: '1px solid #fecaca',
                  color: '#991b1b',
                  fontSize: 14,
                }}
              >
                <p style={{ fontWeight: 600, margin: '0 0 4px 0' }}>Invalid Reset Link</p>
                <p style={{ margin: 0, fontSize: 13 }}>
                  This password reset link is invalid or has expired. Please request a new one.
                </p>
              </div>

              {/* Back to Forgot Password */}
              <Link
                to="/forgot-password"
                style={{
                  display: 'inline-flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  gap: 8,
                  height: 44,
                  padding: '0 16px',
                  borderRadius: 8,
                  background: '#4f46e5',
                  color: 'white',
                  textDecoration: 'none',
                  fontSize: 14,
                  fontWeight: 500,
                  transition: 'background 0.2s',
                }}
                onMouseEnter={(e) => {
                  e.currentTarget.style.background = '#3730a3'
                }}
                onMouseLeave={(e) => {
                  e.currentTarget.style.background = '#4f46e5'
                }}
              >
                Request New Reset Link
              </Link>
            </div>
          ) : (
            <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
              {/* Card Header */}
              <div style={{ marginBottom: 8 }}>
                <h2 style={{ fontSize: 18, fontWeight: 600, color: '#111827', margin: 0 }}>
                  Set New Password
                </h2>
                <p style={{ fontSize: 13, color: '#6b7280', marginTop: 6, margin: 0 }}>
                  Enter your new password below
                </p>
              </div>

              {/* Password Field */}
              <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                <label
                  style={{
                    fontSize: 14,
                    fontWeight: 500,
                    color: '#374151',
                  }}
                >
                  New Password
                </label>
                <Input.Password
                  placeholder="Create a new password"
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  disabled={isLoading || !token}
                  required
                  style={{
                    height: 44,
                    borderRadius: 8,
                    fontSize: 14,
                  }}
                  iconRender={(visible) => (visible ? <EyeTwoTone /> : <EyeInvisibleOutlined />)}
                />
                <p style={{ fontSize: 12, color: '#9ca3af', margin: 0, marginTop: 4 }}>
                  Must be at least 8 characters
                </p>
              </div>

              {/* Confirm Password Field */}
              <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                <label
                  style={{
                    fontSize: 14,
                    fontWeight: 500,
                    color: '#374151',
                  }}
                >
                  Confirm Password
                </label>
                <Input.Password
                  placeholder="Confirm your new password"
                  value={passwordConfirm}
                  onChange={(e) => setPasswordConfirm(e.target.value)}
                  disabled={isLoading || !token}
                  required
                  style={{
                    height: 44,
                    borderRadius: 8,
                    fontSize: 14,
                  }}
                  iconRender={(visible) => (visible ? <EyeTwoTone /> : <EyeInvisibleOutlined />)}
                />
              </div>

              {/* Submit Button */}
              <Button
                type="primary"
                htmlType="submit"
                disabled={isLoading || !token}
                style={{
                  height: 44,
                  borderRadius: 8,
                  fontSize: 15,
                  fontWeight: 500,
                  background: '#111827',
                  border: 'none',
                  marginTop: 8,
                }}
              >
                {isLoading ? 'Resetting password...' : 'Reset Password'}
              </Button>

              {/* Back to Login Link */}
              <div style={{ textAlign: 'center', marginTop: 8 }}>
                <Link
                  to="/login"
                  style={{
                    display: 'inline-flex',
                    alignItems: 'center',
                    gap: 4,
                    fontSize: 14,
                    fontWeight: 500,
                    color: '#111827',
                    textDecoration: 'none',
                  }}
                  onMouseEnter={(e) => {
                    e.currentTarget.style.color = '#374151'
                  }}
                  onMouseLeave={(e) => {
                    e.currentTarget.style.color = '#111827'
                  }}
                >
                  <ArrowLeftOutlined style={{ fontSize: 12 }} />
                  Back to login
                </Link>
              </div>
            </form>
          )}
        </Card>
      </div>
    </div>
  )
}
