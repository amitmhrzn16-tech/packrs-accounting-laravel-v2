import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { Form, Input, Button, Typography, Card, Space, App } from 'antd'
import { EyeInvisibleOutlined, EyeTwoTone, ArrowRightOutlined } from '@ant-design/icons'
import { useAuth } from '@/contexts/AuthContext'

const { Title, Text, Paragraph } = Typography

export default function LoginPage() {
  const navigate = useNavigate()
  const { login } = useAuth()
  const { message } = App.useApp()

  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [isLoading, setIsLoading] = useState(false)

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setIsLoading(true)

    try {
      await login(email, password)
      navigate('/dashboard')
    } catch (err) {
      const errorMessage = err instanceof Error ? err.message : 'Invalid email or password.'
      message.error(errorMessage)
    } finally {
      setIsLoading(false)
    }
  }

  return (
    <div style={{ display: 'flex', minHeight: '100vh' }}>
      {/* Left panel - Branding */}
      <div
        style={{
          display: 'none',
          width: '50%',
          background: 'linear-gradient(135deg, #4f46e5 0%, #6366f1 50%, #7c3aed 100%)',
          position: 'relative',
          overflow: 'hidden',
          '@media (min-width: 1024px)': {
            display: 'flex',
          },
        }}
        className="auth-left-panel"
      >
        {/* Decorative gradient blobs */}
        <div
          style={{
            position: 'absolute',
            top: 80,
            left: 40,
            width: 288,
            height: 288,
            background: 'rgba(255, 255, 255, 0.1)',
            borderRadius: '50%',
            filter: 'blur(60px)',
            animation: 'float 6s ease-in-out infinite',
          }}
        />
        <div
          style={{
            position: 'absolute',
            bottom: 80,
            right: 40,
            width: 384,
            height: 384,
            background: 'rgba(196, 181, 253, 0.1)',
            borderRadius: '50%',
            filter: 'blur(60px)',
            animation: 'float 6s ease-in-out infinite',
            animationDelay: '1.5s',
          }}
        />

        {/* Grid pattern */}
        <div
          style={{
            position: 'absolute',
            inset: 0,
            opacity: 0.05,
            backgroundImage: 'radial-gradient(circle at 1px 1px, white 1px, transparent 0)',
            backgroundSize: '40px 40px',
          }}
        />

        <div
          style={{
            position: 'relative',
            zIndex: 10,
            display: 'flex',
            flexDirection: 'column',
            justifyContent: 'center',
            padding: '0 64px',
            color: 'white',
            width: '100%',
          }}
        >
          {/* Logo and branding */}
          <div style={{ marginBottom: 32 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 12, marginBottom: 32 }}>
              <div
                style={{
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  width: 48,
                  height: 48,
                  borderRadius: 12,
                  background: 'rgba(255, 255, 255, 0.2)',
                  backdropFilter: 'blur(10px)',
                  border: '1px solid rgba(255, 255, 255, 0.2)',
                }}
              >
                <span style={{ fontSize: 20, fontWeight: 'bold', color: 'white' }}>P</span>
              </div>
              <span style={{ fontSize: 22, fontWeight: 'bold', letterSpacing: '-0.5px' }}>
                Packrs
              </span>
            </div>

            <h1 style={{ fontSize: 36, fontWeight: 'bold', lineHeight: 1.2, marginBottom: 16 }}>
              Smart Accounting
              <br />
              <span style={{ color: 'rgba(224, 242, 254, 0.8)' }}>for Growing Businesses</span>
            </h1>

            <p
              style={{
                fontSize: 18,
                color: 'rgba(224, 242, 254, 0.8)',
                maxWidth: 400,
                lineHeight: 1.6,
              }}
            >
              Track transactions, manage staff payroll, generate reports, and keep your finances
              organized — all in one place.
            </p>
          </div>

          {/* Features */}
          <div style={{ marginTop: 48, display: 'flex', flexDirection: 'column', gap: 16 }}>
            {['Multi-company management', 'Real-time financial reports', 'Staff & salary tracking'].map(
              (feature, i) => (
                <div
                  key={i}
                  style={{
                    display: 'flex',
                    alignItems: 'center',
                    gap: 12,
                    color: 'rgba(224, 242, 254, 0.9)',
                    animation: `fadeInUp 0.6s ease-out ${0.3 + i * 0.15}s both`,
                  }}
                >
                  <div
                    style={{
                      display: 'flex',
                      alignItems: 'center',
                      justifyContent: 'center',
                      width: 24,
                      height: 24,
                      borderRadius: '50%',
                      background: 'rgba(255, 255, 255, 0.2)',
                      flexShrink: 0,
                    }}
                  >
                    <svg
                      style={{ width: 14, height: 14, color: 'inherit' }}
                      fill="none"
                      viewBox="0 0 24 24"
                      stroke="currentColor"
                      strokeWidth={2.5}
                    >
                      <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" />
                    </svg>
                  </div>
                  <span style={{ fontSize: 14, fontWeight: 500 }}>{feature}</span>
                </div>
              )
            )}
          </div>
        </div>
      </div>

      {/* Right panel - Login form */}
      <div
        style={{
          flex: 1,
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'center',
          padding: '24px',
          paddingTop: 48,
          paddingBottom: 48,
          background: '#f8fafc',
        }}
      >
        <div style={{ width: '100%', maxWidth: 420 }}>
          {/* Mobile branding */}
          <div
            style={{
              display: 'none',
              textAlign: 'center',
              marginBottom: 32,
              '@media (max-width: 1023px)': {
                display: 'block',
              },
            }}
            className="auth-mobile-brand"
          >
            <div
              style={{
                display: 'inline-flex',
                alignItems: 'center',
                justifyContent: 'center',
                width: 48,
                height: 48,
                borderRadius: 12,
                background: 'linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%)',
                color: 'white',
                marginBottom: 12,
              }}
            >
              <span style={{ fontSize: 20, fontWeight: 'bold' }}>P</span>
            </div>
            <h1 style={{ fontSize: 22, fontWeight: 'bold', color: '#1f2937', margin: 0 }}>
              Packrs Accounting
            </h1>
          </div>

          {/* Header */}
          <div style={{ marginBottom: 32 }}>
            <h2 style={{ fontSize: 24, fontWeight: 'bold', color: '#111827', margin: 0 }}>
              Welcome back
            </h2>
            <p style={{ fontSize: 14, color: '#6b7280', marginTop: 8, margin: 0 }}>
              Sign in to your account to continue
            </p>
          </div>

          {/* Form */}
          <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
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
                placeholder="you@company.com"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                disabled={isLoading}
                required
                style={{
                  height: 44,
                  borderRadius: 8,
                  fontSize: 14,
                }}
              />
            </div>

            {/* Password Field */}
            <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
              <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
                <label
                  style={{
                    fontSize: 14,
                    fontWeight: 500,
                    color: '#374151',
                  }}
                >
                  Password
                </label>
                <Link
                  to="/forgot-password"
                  style={{
                    fontSize: 12,
                    fontWeight: 500,
                    color: '#4f46e5',
                    textDecoration: 'none',
                  }}
                  onMouseEnter={(e) => {
                    e.currentTarget.style.color = '#3730a3'
                  }}
                  onMouseLeave={(e) => {
                    e.currentTarget.style.color = '#4f46e5'
                  }}
                >
                  Forgot password?
                </Link>
              </div>
              <Input.Password
                placeholder="Enter your password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                disabled={isLoading}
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
              disabled={isLoading}
              style={{
                height: 44,
                borderRadius: 8,
                fontSize: 15,
                fontWeight: 500,
                background: 'linear-gradient(90deg, #4f46e5 0%, #4f46e5 100%)',
                border: 'none',
                marginTop: 8,
              }}
            >
              {isLoading ? 'Signing in...' : 'Sign In'}
              {!isLoading && <ArrowRightOutlined style={{ marginLeft: 8 }} />}
            </Button>
          </form>

          {/* Register Link */}
          <p
            style={{
              marginTop: 32,
              textAlign: 'center',
              fontSize: 14,
              color: '#6b7280',
            }}
          >
            Don't have an account?{' '}
            <Link
              to="/register"
              style={{
                fontWeight: 600,
                color: '#4f46e5',
                textDecoration: 'none',
              }}
              onMouseEnter={(e) => {
                e.currentTarget.style.color = '#3730a3'
              }}
              onMouseLeave={(e) => {
                e.currentTarget.style.color = '#4f46e5'
              }}
            >
              Create one
            </Link>
          </p>
        </div>
      </div>

      <style>{`
        @keyframes float {
          0%, 100% { transform: translateY(0px); }
          50% { transform: translateY(-20px); }
        }
        @keyframes fadeInUp {
          from {
            opacity: 0;
            transform: translateY(10px);
          }
          to {
            opacity: 1;
            transform: translateY(0);
          }
        }
      `}</style>
    </div>
  )
}
