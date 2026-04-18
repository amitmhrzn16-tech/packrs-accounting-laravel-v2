import React, { useState } from 'react'
import { useParams, useNavigate, Outlet, useLocation } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import { Layout, Dropdown, Avatar, Button, Space, Typography, theme } from 'antd'
import { MenuFoldOutlined, MenuUnfoldOutlined, SettingOutlined, LogoutOutlined } from '@ant-design/icons'
import { Sidebar } from './Sidebar'

const { Header, Content, Sider } = Layout

export default function DashboardLayout() {
  const [sidebarCollapsed, setSidebarCollapsed] = useState(false)
  const { user, logout } = useAuth()
  const { companyId } = useParams()
  const navigate = useNavigate()
  const location = useLocation()
  const { token } = theme.useToken()

  const handleLogout = () => {
    logout()
    navigate('/login')
  }

  const userMenuItems: any[] = [
    {
      key: 'email',
      label: user?.email,
      disabled: true,
    },
    {
      type: 'divider' as const,
      key: 'd1',
    },
    {
      key: 'settings',
      label: 'Account Settings',
      icon: <SettingOutlined />,
      onClick: () => navigate('/dashboard/account'),
    },
    {
      type: 'divider' as const,
      key: 'd2',
    },
    {
      key: 'logout',
      label: 'Logout',
      icon: <LogoutOutlined />,
      onClick: handleLogout,
      danger: true,
    },
  ]

  return (
    <Layout style={{ minHeight: '100vh' }}>
      <Sider
        width={250}
        collapsed={sidebarCollapsed}
        onCollapse={(collapsed) => setSidebarCollapsed(collapsed)}
        style={{
          background: '#fff',
          overflow: 'auto',
          position: 'fixed',
          left: 0,
          top: 0,
          bottom: 0,
        }}
      >
        <Sidebar
          companyId={companyId}
          open={!sidebarCollapsed}
          onClose={() => setSidebarCollapsed(true)}
        />
      </Sider>

      <Layout
        style={{
          marginLeft: sidebarCollapsed ? 80 : 250,
          transition: 'margin-left 0.2s',
        }}
      >
        <Header
          style={{
            background: '#fff',
            paddingInline: 24,
            boxShadow: '0 1px 2px rgba(0, 0, 0, 0.03)',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
            position: 'sticky',
            top: 0,
            zIndex: 19,
          }}
        >
          <Button
            type="text"
            icon={sidebarCollapsed ? <MenuUnfoldOutlined /> : <MenuFoldOutlined />}
            onClick={() => setSidebarCollapsed(!sidebarCollapsed)}
            style={{ fontSize: '16px', width: 64, height: 64 }}
          />

          <Dropdown menu={{ items: userMenuItems }} placement="bottomRight" trigger={['click']}>
            <Button
              type="text"
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 12,
                padding: '8px 12px',
                border: 'none',
              }}
            >
              <Avatar
                style={{
                  background: 'linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%)',
                  fontSize: '14px',
                  fontWeight: 600,
                }}
              >
                {user?.name?.charAt(0).toUpperCase()}
              </Avatar>
              <div style={{ textAlign: 'left', display: { xs: 'none', sm: 'block' } }}>
                <Typography.Text style={{ display: 'block', fontWeight: 600, fontSize: '14px' }}>
                  {user?.name}
                </Typography.Text>
                <Typography.Text
                  type="secondary"
                  style={{ display: 'block', fontSize: '12px', textTransform: 'capitalize' }}
                >
                  {user?.role?.replace('_', ' ')}
                </Typography.Text>
              </div>
            </Button>
          </Dropdown>
        </Header>

        <Content
          style={{
            padding: '24px',
            background: '#fafafa',
            overflow: 'auto',
          }}
        >
          <Outlet />
        </Content>
      </Layout>
    </Layout>
  )
}
