import React, { useState, useEffect } from 'react'
import { useNavigate, useLocation } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import api from '@/lib/api'
import { Menu, Button, Typography, Divider, Spin, Avatar, theme } from 'antd'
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
  const { user, logout } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const { token } = theme.useToken()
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
      const company = companies.find((c) => c.id === parseInt(companyId))
      setSelectedCompany(company)
    }
  }, [companyId, companies])

  const isActive = (path: string) => location.pathname.includes(path)

  const mainNavItems = !companyId
    ? [
        { icon: DashboardOutlined, label: 'Dashboard', path: '/dashboard', key: 'dashboard' },
        ...(user?.role === 'super_admin'
          ? [{ icon: UserOutlined, label: 'Users', path: '/dashboard/users', key: 'users' }]
          : []),
        { icon: SettingOutlined, label: 'Account', path: '/dashboard/account', key: 'account' },
      ]
    : [
        { icon: DashboardOutlined, label: 'Overview', path: `/dashboard/companies/${companyId}`, key: 'overview' },
        { icon: TransactionOutlined, label: 'Transactions', path: `/dashboard/companies/${companyId}/transactions`, key: 'transactions' },
        { icon: RiseOutlined, label: 'Income', path: `/dashboard/companies/${companyId}/income`, key: 'income' },
        { icon: RiseOutlined, label: 'Expenses', path: `/dashboard/companies/${companyId}/expenses`, key: 'expenses' },
        { icon: TagsOutlined, label: 'Categories', path: `/dashboard/companies/${companyId}/categories`, key: 'categories' },
        { icon: TeamOutlined, label: 'Staff', path: `/dashboard/companies/${companyId}/staff`, key: 'staff' },
        { icon: WalletOutlined, label: 'Salary', path: `/dashboard/companies/${companyId}/salary`, key: 'salary' },
        { icon: GiftOutlined, label: 'Advances', path: `/dashboard/companies/${companyId}/advances`, key: 'advances' },
        { icon: DollarOutlined, label: 'Daily Cash', path: `/dashboard/companies/${companyId}/daily-cash`, key: 'daily-cash' },
        { icon: ShopOutlined, label: 'COD Cashout', path: `/dashboard/companies/${companyId}/cod-cashout`, key: 'cod-cashout' },
        { icon: BankOutlined, label: 'Vendors', path: `/dashboard/companies/${companyId}/vendors`, key: 'vendors' },
        { icon: FileTextOutlined, label: 'Reports', path: `/dashboard/companies/${companyId}/reports`, key: 'reports' },
        { icon: SettingOutlined, label: 'Settings', path: `/dashboard/companies/${companyId}/settings`, key: 'settings' },
      ]

  const menuItems: any[] = mainNavItems.map((item) => ({
    key: item.key,
    icon: <item.icon />,
    label: item.label,
    onClick: () => {
      navigate(item.path)
      onClose()
    },
  }))

  const activeItem = mainNavItems.find((item) => location.pathname === item.path)
    || mainNavItems.find((item) => item.path !== '/dashboard' && location.pathname.startsWith(item.path))
    || mainNavItems.find((item) => item.path === '/dashboard')
  const selectedKeys: string[] = activeItem ? [activeItem.key] : []

  return (
    <div
      style={{
        display: 'flex',
        flexDirection: 'column',
        height: '100%',
        background: '#fff',
      }}
    >
      {/* Logo/Brand */}
      <div
        style={{
          padding: '20px',
          borderBottom: `1px solid ${token.colorBorder}`,
        }}
      >
        <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
          <Avatar
            style={{
              background: 'linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%)',
              fontSize: '16px',
              fontWeight: 700,
            }}
          >
            P
          </Avatar>
          <div>
            <Typography.Title level={5} style={{ margin: 0, fontWeight: 700, fontSize: '16px' }}>
              Packrs
            </Typography.Title>
            <Typography.Text
              type="secondary"
              style={{
                fontSize: '10px',
                fontWeight: 500,
                textTransform: 'uppercase',
                letterSpacing: '0.05em',
              }}
            >
              Accounting
            </Typography.Text>
          </div>
        </div>
      </div>

      {/* Company selector */}
      {selectedCompany && (
        <>
          <div
            style={{
              padding: '14px 16px',
              borderBottom: `1px solid ${token.colorBorder}`,
              background: token.colorPrimaryBg,
            }}
          >
            <Typography.Text
              type="secondary"
              style={{
                display: 'block',
                fontSize: '10px',
                fontWeight: 600,
                textTransform: 'uppercase',
                letterSpacing: '0.05em',
                marginBottom: 8,
              }}
            >
              Current Company
            </Typography.Text>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
              <Avatar
                style={{
                  background: token.colorPrimary,
                  fontSize: '12px',
                  fontWeight: 600,
                }}
              >
                {selectedCompany.name?.charAt(0).toUpperCase()}
              </Avatar>
              <div>
                <Typography.Text style={{ display: 'block', fontWeight: 600, fontSize: '14px' }}>
                  {selectedCompany.name}
                </Typography.Text>
                <Typography.Text type="secondary" style={{ fontSize: '12px' }}>
                  {selectedCompany.currency}
                </Typography.Text>
              </div>
            </div>
          </div>
          <Divider style={{ margin: 0 }} />
        </>
      )}

      {/* Navigation */}
      <div
        style={{
          flex: 1,
          overflowY: 'auto',
          padding: '12px 8px',
        }}
      >
        {isLoadingCompanies ? (
          <div style={{ display: 'flex', justifyContent: 'center', padding: '24px 0' }}>
            <Spin />
          </div>
        ) : (
          <Menu
            mode="inline"
            selectedKeys={selectedKeys}
            items={menuItems}
            style={{
              border: 'none',
              background: 'transparent',
            }}
            theme="light"
          />
        )}
      </div>

      {/* Back to companies button */}
      {companyId && (
        <>
          <Divider style={{ margin: 0 }} />
          <div style={{ padding: '12px 8px' }}>
            <Button
              block
              icon={<ArrowLeftOutlined />}
              onClick={() => {
                navigate('/dashboard')
                onClose()
              }}
              style={{
                textAlign: 'left',
              }}
            >
              Back to Companies
            </Button>
          </div>
        </>
      )}
    </div>
  )
}
