import React, { useState, useEffect } from 'react'
import { useNavigate, useLocation } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import api from '@/lib/api'
import { Button, Typography, Divider, Spin, Avatar } from 'antd'
import {
  DashboardOutlined,
  UserOutlined,
  SettingOutlined,
  BankOutlined,
  ArrowLeftOutlined,
  TransactionOutlined,
  TagsOutlined,
  TeamOutlined,
  WalletOutlined,
  GiftOutlined,
  DollarOutlined,
  ShopOutlined,
  FileTextOutlined,
  RiseOutlined,
} from '@ant-design/icons'

interface SidebarProps {
  companyId?: string
  open: boolean
  onClose: () => void
}

export function Sidebar({ companyId, open, onClose }: SidebarProps) {
  const { user } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [companies, setCompanies] = useState<any[]>([])
  const [selectedCompany, setSelectedCompany] = useState<any>(null)
  const [isLoadingCompanies, setIsLoadingCompanies] = useState(false)

  useEffect(() => {
    if (open && !companyId) {
      loadCompanies()
    }
  }, [open, companyId])

  const loadCompanies = async () => {
    try {
      setIsLoadingCompanies(true)
      const response = await api.get('/companies')
      const data = response.data.data || response.data
      setCompanies(Array.isArray(data) ? data : [])
    } catch (error) {
      console.error('Failed to load companies:', error)
    } finally {
      setIsLoadingCompanies(false)
    }
  }

  useEffect(() => {
    if (companyId && companies.length > 0) {
      const company = companies.find((c: any) => c.id === parseInt(companyId))
      setSelectedCompany(company)
    }
  }, [companyId, companies])

  const navItems = !companyId
    ? [
        { icon: <DashboardOutlined />, label: 'Dashboard', path: '/dashboard' },
        ...(user?.role === 'super_admin'
          ? [{ icon: <UserOutlined />, label: 'Users', path: '/dashboard/users' }]
          : []),
        { icon: <SettingOutlined />, label: 'Account', path: '/dashboard/account' },
      ]
    : [
        { icon: <DashboardOutlined />, label: 'Overview', path: `/dashboard/companies/${companyId}` },
        { icon: <TransactionOutlined />, label: 'Transactions', path: `/dashboard/companies/${companyId}/transactions` },
        { icon: <RiseOutlined />, label: 'Income', path: `/dashboard/companies/${companyId}/income` },
        { icon: <RiseOutlined />, label: 'Expenses', path: `/dashboard/companies/${companyId}/expenses` },
        { icon: <TagsOutlined />, label: 'Categories', path: `/dashboard/companies/${companyId}/categories` },
        { icon: <TeamOutlined />, label: 'Staff', path: `/dashboard/companies/${companyId}/staff` },
        { icon: <WalletOutlined />, label: 'Salary', path: `/dashboard/companies/${companyId}/salary` },
        { icon: <GiftOutlined />, label: 'Advances', path: `/dashboard/companies/${companyId}/advances` },
        { icon: <DollarOutlined />, label: 'Daily Cash', path: `/dashboard/companies/${companyId}/daily-cash` },
        { icon: <ShopOutlined />, label: 'COD Cashout', path: `/dashboard/companies/${companyId}/cod-cashout` },
        { icon: <BankOutlined />, label: 'Vendors', path: `/dashboard/companies/${companyId}/vendors` },
        { icon: <FileTextOutlined />, label: 'Reports', path: `/dashboard/companies/${companyId}/reports` },
        { icon: <SettingOutlined />, label: 'Settings', path: `/dashboard/companies/${companyId}/settings` },
      ]

  const isActive = (path: string) => location.pathname === path

  return (
    <div style={{ display: 'flex', flexDirection: 'column', height: '100%' }}>
      {/* Logo */}
      <div style={{ padding: 20, borderBottom: '1px solid #f0f0f0' }}>
        <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
          <Avatar
            style={{
              background: 'linear-gradient(135deg, #4f46e5, #7c3aed)',
              fontWeight: 700,
              fontSize: 16,
            }}
          >
            P
          </Avatar>
          <div>
            <Typography.Title level={5} style={{ margin: 0, fontWeight: 700, fontSize: 16 }}>
              Packrs
            </Typography.Title>
            <Typography.Text type="secondary" style={{ fontSize: 10, textTransform: 'uppercase', letterSpacing: '0.05em' }}>
              Accounting
            </Typography.Text>
          </div>
        </div>
      </div>

      {/* Company info */}
      {selectedCompany && (
        <div style={{ padding: '14px 16px', borderBottom: '1px solid #f0f0f0', background: '#f0f5ff' }}>
          <Typography.Text type="secondary" style={{ display: 'block', fontSize: 10, fontWeight: 600, textTransform: 'uppercase', letterSpacing: '0.05em', marginBottom: 8 }}>
            Current Company
          </Typography.Text>
          <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <Avatar style={{ background: '#4f46e5', fontSize: 12, fontWeight: 600 }}>
              {selectedCompany.name?.charAt(0).toUpperCase()}
            </Avatar>
            <div>
              <Typography.Text style={{ display: 'block', fontWeight: 600, fontSize: 14 }}>
                {selectedCompany.name}
              </Typography.Text>
              <Typography.Text type="secondary" style={{ fontSize: 12 }}>
                {selectedCompany.currency}
              </Typography.Text>
            </div>
          </div>
        </div>
      )}

      {/* Navigation - plain buttons instead of antd Menu */}
      <div style={{ flex: 1, overflowY: 'auto', padding: '8px' }}>
        {isLoadingCompanies ? (
          <div style={{ display: 'flex', justifyContent: 'center', padding: 24 }}>
            <Spin />
          </div>
        ) : (
          navItems.map((item) => {
            const active = isActive(item.path)
            return (
              <div
                key={item.path}
                onClick={() => { navigate(item.path); onClose() }}
                style={{
                  display: 'flex',
                  alignItems: 'center',
                  gap: 10,
                  padding: '10px 16px',
                  borderRadius: 8,
                  cursor: 'pointer',
                  fontSize: 14,
                  fontWeight: active ? 600 : 400,
                  color: active ? '#4f46e5' : '#595959',
                  background: active ? '#f0f5ff' : 'transparent',
                  marginBottom: 2,
                  transition: 'all 0.15s',
                }}
                onMouseEnter={(e) => {
                  if (!active) e.currentTarget.style.background = '#fafafa'
                }}
                onMouseLeave={(e) => {
                  if (!active) e.currentTarget.style.background = 'transparent'
                }}
              >
                <span style={{ fontSize: 16, display: 'flex' }}>{item.icon}</span>
                <span>{item.label}</span>
              </div>
            )
          })
        )}
      </div>

      {/* Back button */}
      {companyId && (
        <>
          <Divider style={{ margin: 0 }} />
          <div style={{ padding: '12px 8px' }}>
            <Button
              block
              icon={<ArrowLeftOutlined />}
              onClick={() => { navigate('/dashboard'); onClose() }}
              style={{ textAlign: 'left' }}
            >
              Back to Companies
            </Button>
          </div>
        </>
      )}
    </div>
  )
}
