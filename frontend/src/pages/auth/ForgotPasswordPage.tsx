import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Card, Input, Button, Typography, Space, App } from 'antd'
import { ArrowLeftOutlined, MailOutlined } from '@ant-design/icons'
import api from '@/lib/api'

const { Title, Text, Paragraph } = Typography

export default function ForgotPasswordPage() {
  const { message } = App.useApp()
  const [email, setEmail] = useState('')
  const [success, setSuccess] = useState(false)
  const [isLoading, setIsLoading] = useState(false)

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setIsLoading(true)

    try {
      await api.post('/auth/forgot-password', { email })
      setSuccess(true)
      setEmail('')
      message.success('Password reset link sent to your email')
    } catch (err) {
      const errorMessage =
        err instanceof Error ? err.message : 'Failed to send reset email. Please try again.'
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
                <p style={{ fontWeight: 600, margin: '0 0 4px 0' }}>Check your email</p>
                <p style={{ margin: 0, fontSize: 13 }}>
                  We've sent a password reset link to {email}. Please check your email and follow
                  the instructions.
                </p>
              </div>

              {/* Back to Login */}
              <Link
                to="/login"
                style={{
                  display: 'inline-flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  gap: 8,
                  height: 44,
                  padding: '0 16px',
                  borderRadius: 8,
                  background: '#111827',
                  color: 'white',
                  textDecoration: 'none',
                  fontSize: 14,
                  fontWeight: 500,
                  transition: 'background 0.2s',
                }}
                onMouseEnter={(e) => {
                  e.currentTarget.style.background = '#1f2937'
                }}
                onMouseLeave={(e) => {
                  e.currentTarget.style.background = '#111827'
                }}
              >
                <ArrowLeftOutlined style={{ fontSize: 12 }} />
                Back to Login
              </Link>
            </div>
          ) : (
            <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
              {/* Card Header */}
              <div style={{ marginBottom: 8 }}>
                <h2 style={{ fontSize: 18, fontWeight: 600, color: '#111827', margin: 0 }}>
                  Forgot Password
                </h2>
                <p style={{ fontSize: 13, color: '#6b7280', marginTop: 6, margin: 0 }}>
                  Enter your email address and we'll send you a link to reset your password
                </p>
              </div>

              {/* Email Field */}
              <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                <label
                  style={{
                    fontSize: 14,
                    fontWeight: 500,
                    color: '#374151',
                  }}
                >
                  Email
                </label>
                <Input
                  type="email"
                  placeholder="name@example.com"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  disabled={isLoading}
                  required
                  prefix={<MailOutlined style={{ color: '#9ca3af' }} />}
                  style={{
                    height: 44,
                    borderRadius: 8,
                    fontSize: 14,
                  }}
                />
              </div>

              {/* Submit Button */}
              <Button
                type="primary"
                htmlType="submit"
                disabled={isLoading}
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
                {isLoading ? 'Sending...' : 'Send Reset Link'}
              </Button>

              {/* Back to Login Link */}
              <div style={{ textAlign: 'center', marginTop: 8 }}>
                <p style={{ fontSize: 14, color: '#6b7280', margin: 0 }}>
                  Remember your password?{' '}
                  <Link
                    to="/login"
                    style={{
                      fontWeight: 600,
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
                    Sign in
                  </Link>
                </p>
              </div>
            </form>
          )}
        </Card>
      </div>
    </div>
  )
}
