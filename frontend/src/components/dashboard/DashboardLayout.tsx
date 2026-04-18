import React, { useState } from 'react'
import { useParams, useNavigate, Outlet, useLocation } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import { Dropdown, Avatar, Button, Typography } from 'antd'
import type { MenuProps } from 'antd'
import { MenuFoldOutlined, MenuUnfoldOutlined, SettingOutlined, LogoutOutlined } from '@ant-design/icons'
import { Sidebar } from './Sidebar'

export default function DashboardLayout() {
  const [sidebarCollapsed, setSidebarCollapsed] = useState(false)
  const { user, logout } = useAuth()
  const { companyId } = useParams()
  const navigate = useNavigate()

  const handleLogout = () => {
    logout()
    navigate('/login')
  }

  const userMenuItems: MenuProps['items'] = [
    {
      key: 'email',
      label: user?.email,
      disabled: true,
    },
    { type: 'divider' },
    {
      key: 'settings',
      label: 'Account Settings',
      icon: <SettingOutlined />,
      onClick: () => navigate('/dashboard/account'),
    },
    { type: 'divider' },
    {
      key: 'logout',
      label: 'Logout',
      icon: <LogoutOutlined />,
      onClick: handleLogout,
      danger: true,
    },
  ]

  const sidebarWidth = sidebarCollapsed ? 0 : 250

  return (
    <div style={{ display: 'flex', minHeight: '100vh', background: '#f5f5f5' }}>
      {/* Sidebar */}
      <div
        style={{
          width: sidebarWidth,
          minWidth: sidebarWidth,
          background: '#fff',
          borderRight: '1px solid #f0f0f0',
          position: 'fixed',
          top: 0,
          left: 0,
          bottom: 0,
          overflow: 'auto',
          transition: 'width 0.2s, min-width 0.2s',
          zIndex: 20,
        }}
      >
        {!sidebarCollapsed && (
          <Sidebar
            companyId={companyId}
            open={!sidebarCollapsed}
            onClose={() => setSidebarCollapsed(true)}
          />
        )}
      </div>

      {/* Main content */}
      <div style={{ flex: 1, marginLeft: sidebarWidth, transition: 'margin-left 0.2s' }}>
        {/* Header */}
        <div
          style={{
            background: '#fff',
            padding: '0 24px',
            height: 64,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
            boxShadow: '0 1px 2px rgba(0,0,0,0.03)',
            position: 'sticky',
            top: 0,
            zIndex: 19,
          }}
        >
          <Button
            type="text"
            icon={sidebarCollapsed ? <MenuUnfoldOutlined /> : <MenuFoldOutlined />}
            onClick={() => setSidebarCollapsed(!sidebarCollapsed)}
            style={{ fontSize: 16 }}
          />

          <Dropdown menu={{ items: userMenuItems }} placement="bottomRight" trigger={['click']}>
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 10,
                cursor: 'pointer',
                padding: '6px 12px',
                borderRadius: 8,
              }}
            >
              <Avatar
                style={{
                  background: 'linear-gradient(135deg, #4f46e5, #7c3aed)',
                  fontWeight: 600,
                  fontSize: 14,
                }}
              >
                {user?.name?.charAt(0).toUpperCase()}
              </Avatar>
              <div>
                <Typography.Text style={{ display: 'block', fontWeight: 600, fontSize: 14 }}>
                  {user?.name}
                </Typography.Text>
                <Typography.Text type="secondary" style={{ display: 'block', fontSize: 12, textTransform: 'capitalize' }}>
                  {user?.role?.replace('_', ' ')}
                </Typography.Text>
              </div>
            </div>
          </Dropdown>
        </div>

        {/* Page content */}
        <div style={{ padding: 24 }}>
          <Outlet />
        </div>
      </div>
    </div>
  )
}
