import { useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { Form, Input, Button, Typography, Card, Space, App } from 'antd'
import {
  EyeInvisibleOutlined,
  EyeTwoTone,
  ArrowRightOutlined,
  SafetyCertificateOutlined,
  ThunderboltOutlined,
  TeamOutlined,
} from '@ant-design/icons'
import { useAuth } from '@/contexts/AuthContext'

const { Title, Text, Paragraph } = Typography

export default function RegisterPage() {
  const navigate = useNavigate()
  const { register } = useAuth()
  const { message } = App.useApp()

  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [passwordConfirm, setPasswordConfirm] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [showPasswordConfirm, setShowPasswordConfirm] = useState(false)
  const [isLoading, setIsLoading] = useState(false)

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()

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
      await register(name, email, password)
      navigate('/dashboard')
    } catch (err) {
      const errorMessage =
        err instanceof Error ? err.message : 'Registration failed. Please try again.'
      message.error(errorMessage)
    } finally {
      setIsLoading(false)
    }
  }

  const benefits = [
    { icon: SafetyCertificateOutlined, title: 'Bank-grade Security', desc: 'Your financial data is encrypted and protected' },
    { icon: ThunderboltOutlined, title: 'Instant Setup', desc: 'Get started in under 2 minutes' },
    { icon: TeamOutlined, title: 'Team Ready', desc: 'Invite your team and collaborate seamlessly' },
  ]

  return (
    <div style={{ display: 'flex', minHeight: '100vh' }}>
      {/* Left panel - Branding */}
      <div
        style={{
          display: 'none',
          width: '50%',
          background: 'linear-gradient(135deg, #7c3aed 0%, #6366f1 50%, #4f46e5 100%)',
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
            top: 128,
            right: 64,
            width: 320,
            height: 320,
            background: 'rgba(255, 255, 255, 0.1)',
            borderRadius: '50%',
            filter: 'blur(60px)',
            animation: 'float 6s ease-in-out infinite',
          }}
        />
        <div
          style={{
            position: 'absolute',
            bottom: 64,
            left: 32,
            width: 256,
            height: 256,
            background: 'rgba(165, 140, 251, 0.1)',
            borderRadius: '50%',
            filter: 'blur(60px)',
            animation: 'float 6s ease-in-out infinite',
            animationDelay: '1s',
          }}
        />
        <div
          style={{
            position: 'absolute',
            top: '33%',
            left: '25%',
            width: 160,
            height: 160,
            background: 'rgba(196, 181, 253, 0.1)',
            borderRadius: '50%',
            filter: 'blur(60px)',
            animation: 'float 6s ease-in-out infinite',
            animationDelay: '2s',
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
              Start Managing
              <br />
              <span style={{ color: 'rgba(233, 213, 255, 0.8)' }}>Your Finances Today</span>
            </h1>

            <p
              style={{
                fontSize: 18,
                color: 'rgba(224, 242, 254, 0.8)',
                maxWidth: 400,
                lineHeight: 1.6,
                marginBottom: 48,
              }}
            >
              Join thousands of businesses that trust Packrs for their accounting needs. Simple,
              powerful, and built for growth.
            </p>
          </div>

          {/* Benefits */}
          <div style={{ display: 'flex', flexDirection: 'column', gap: 24 }}>
            {benefits.map((benefit, i) => (
              <div
                key={i}
                style={{
                  display: 'flex',
                  alignItems: 'flex-start',
                  gap: 16,
                  animation: `fadeInUp 0.6s ease-out ${0.3 + i * 0.15}s both`,
                }}
              >
                <div
                  style={{
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    width: 40,
                    height: 40,
                    borderRadius: 8,
                    background: 'rgba(255, 255, 255, 0.15)',
                    backdropFilter: 'blur(10px)',
                    border: '1px solid rgba(255, 255, 255, 0.1)',
                    flexShrink: 0,
                    color: 'rgba(233, 213, 255, 0.8)',
                    fontSize: 20,
                  }}
                >
                  <benefit.icon />
                </div>
                <div>
                  <h3 style={{ fontWeight: 600, color: 'white', fontSize: 14, margin: 0 }}>
                    {benefit.title}
                  </h3>
                  <p
                    style={{
                      color: 'rgba(165, 140, 251, 0.8)',
                      fontSize: 14,
                      marginTop: 4,
                      margin: 0,
                    }}
                  >
                    {benefit.desc}
                  </p>
                </div>
              </div>
            ))}
          </div>
        </div>
      </div>

      {/* Right panel - Register form */}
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
                background: 'linear-gradient(135deg, #7c3aed 0%, #4f46e5 100%)',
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
              Create your account
            </h2>
            <p style={{ fontSize: 14, color: '#6b7280', marginTop: 8, margin: 0 }}>
              Get started with Packrs in just a few steps
            </p>
          </div>

          {/* Form */}
          <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
            {/* Name Field */}
            <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
              <label
                style={{
                  fontSize: 14,
                  fontWeight: 500,
                  color: '#374151',
                }}
              >
                Full Name
              </label>
              <Input
                type="text"
                placeholder="John Doe"
                value={name}
                onChange={(e) => setName(e.target.value)}
                disabled={isLoading}
                required
                style={{
                  height: 44,
                  borderRadius: 8,
                  fontSize: 14,
                }}
              />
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
              <label
                style={{
                  fontSize: 14,
                  fontWeight: 500,
                  color: '#374151',
                }}
              >
                Password
              </label>
              <Input.Password
                placeholder="Create a password"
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
                placeholder="Confirm your password"
                value={passwordConfirm}
                onChange={(e) => setPasswordConfirm(e.target.value)}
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
                background: 'linear-gradient(90deg, #4f46e5 0%, #7c3aed 100%)',
                border: 'none',
                marginTop: 8,
              }}
            >
              {isLoading ? 'Creating account...' : 'Create Account'}
              {!isLoading && <ArrowRightOutlined style={{ marginLeft: 8 }} />}
            </Button>
          </form>

          {/* Sign In Link */}
          <p
            style={{
              marginTop: 32,
              textAlign: 'center',
              fontSize: 14,
              color: '#6b7280',
            }}
          >
            Already have an account?{' '}
            <Link
              to="/login"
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
              Sign in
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
