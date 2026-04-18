import React, { useState, useEffect } from 'react'
import { useNavigate, useLocation } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import api from '@/lib/api'
import { cn } from '@/lib/utils'
import { Button } from '@/components/ui/button'
import {
  Sheet,
  SheetContent,
  SheetTitle,
} from '@/components/ui/sheet'
import {
  ChevronDown,
  LayoutDashboard,
  Users,
  Settings,
  LogOut,
  Building2,
  ArrowLeft,
  TrendingUp,
  Receipt,
  Tags,
  Users2,
  Wallet,
  Gift,
  Banknote,
  Package,
  FileText,
} from 'lucide-react'

interface SidebarProps {
  companyId?: string
  open: boolean
  onClose: () => void
}

export function Sidebar({ companyId, open, onClose }: SidebarProps) {
  const { user, logout } = useAuth()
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
      const company = companies.find((c) => c.id === parseInt(companyId))
      setSelectedCompany(company)
    }
  }, [companyId, companies])

  const isActive = (path: string) => location.pathname.includes(path)

  const mainNavItems = !companyId
    ? [
        { icon: LayoutDashboard, label: 'Dashboard', path: '/dashboard' },
        ...(user?.role === 'super_admin'
          ? [{ icon: Users, label: 'Users', path: '/dashboard/users' }]
          : []),
        { icon: Settings, label: 'Account', path: '/dashboard/account' },
      ]
    : [
        { icon: LayoutDashboard, label: 'Overview', path: `/dashboard/companies/${companyId}` },
        { icon: Receipt, label: 'Transactions', path: `/dashboard/companies/${companyId}/transactions` },
        { icon: TrendingUp, label: 'Income', path: `/dashboard/companies/${companyId}/income` },
        { icon: TrendingUp, label: 'Expenses', path: `/dashboard/companies/${companyId}/expenses` },
        { icon: Tags, label: 'Categories', path: `/dashboard/companies/${companyId}/categories` },
        { icon: Users2, label: 'Staff', path: `/dashboard/companies/${companyId}/staff` },
        { icon: Wallet, label: 'Salary', path: `/dashboard/companies/${companyId}/salary` },
        { icon: Gift, label: 'Advances', path: `/dashboard/companies/${companyId}/advances` },
        { icon: Banknote, label: 'Daily Cash', path: `/dashboard/companies/${companyId}/daily-cash` },
        { icon: Package, label: 'COD Cashout', path: `/dashboard/companies/${companyId}/cod-cashout` },
        { icon: Building2, label: 'Vendors', path: `/dashboard/companies/${companyId}/vendors` },
        { icon: FileText, label: 'Reports', path: `/dashboard/companies/${companyId}/reports` },
        { icon: Settings, label: 'Settings', path: `/dashboard/companies/${companyId}/settings` },
      ]

  const sidebarContent = (
    <div className="flex flex-col h-full">
      {/* Logo/Brand */}
      <div className="px-4 py-6 border-b border-gray-200">
        <h1 className="text-xl font-bold text-gray-900">Packrs</h1>
        <p className="text-xs text-gray-500">Accounting</p>
      </div>

      {/* Company selector */}
      {selectedCompany && (
        <div className="px-4 py-4 border-b border-gray-200 bg-gray-50">
          <p className="text-xs font-semibold text-gray-600 mb-2">CURRENT COMPANY</p>
          <div className="flex items-center justify-between">
            <div>
              <p className="text-sm font-medium text-gray-900">{selectedCompany.name}</p>
              <p className="text-xs text-gray-500">{selectedCompany.currency}</p>
            </div>
          </div>
        </div>
      )}

      {/* Navigation */}
      <nav className="flex-1 px-3 py-4 space-y-1 overflow-y-auto">
        {mainNavItems.map((item) => {
          const Icon = item.icon
          const active = isActive(item.path)
          return (
            <button
              key={item.path}
              onClick={() => {
                navigate(item.path)
                onClose()
              }}
              className={cn(
                'w-full flex items-center gap-3 px-3 py-2 rounded-lg text-sm font-medium transition-colors',
                active
                  ? 'bg-blue-50 text-blue-700'
                  : 'text-gray-700 hover:bg-gray-100'
              )}
            >
              <Icon className="w-5 h-5 flex-shrink-0" />
              <span>{item.label}</span>
            </button>
          )
        })}
      </nav>

      {/* Back to companies button */}
      {companyId && (
        <div className="px-3 py-4 border-t border-gray-200">
          <Button
            variant="outline"
            className="w-full justify-start"
            onClick={() => {
              navigate('/dashboard')
              onClose()
            }}
          >
            <ArrowLeft className="w-4 h-4 mr-2" />
            Back to Companies
          </Button>
        </div>
      )}
    </div>
  )

  return (
    <>
      {/* Desktop sidebar */}
      <aside
        className={cn(
          'hidden lg:flex lg:flex-col lg:w-64 bg-white border-r border-gray-200 transition-all duration-300',
          !open && 'lg:w-0 lg:border-0 overflow-hidden'
        )}
      >
        {sidebarContent}
      </aside>

      {/* Mobile sidebar sheet */}
      {open && (
        <Sheet open={open} onOpenChange={onClose}>
          <SheetContent side="left" className="w-64 p-0">
            <SheetTitle className="sr-only">Navigation</SheetTitle>
            {sidebarContent}
          </SheetContent>
        </Sheet>
      )}
    </>
  )
}
