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
      <div className="px-5 py-5 border-b border-gray-100">
        <div className="flex items-center gap-2.5">
          <div className="flex h-9 w-9 items-center justify-center rounded-lg bg-gradient-to-br from-indigo-600 to-violet-600 shadow-soft">
            <span className="text-sm font-bold text-white">P</span>
          </div>
          <div>
            <h1 className="text-base font-bold text-gray-900 tracking-tight">Packrs</h1>
            <p className="text-[10px] text-gray-400 font-medium uppercase tracking-wider">Accounting</p>
          </div>
        </div>
      </div>

      {/* Company selector */}
      {selectedCompany && (
        <div className="px-4 py-3.5 border-b border-gray-100 bg-indigo-50/50">
          <p className="text-[10px] font-semibold text-indigo-400 mb-1.5 uppercase tracking-wider">Current Company</p>
          <div className="flex items-center gap-2.5">
            <div className="flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-100 text-indigo-600 font-semibold text-xs">
              {selectedCompany.name?.charAt(0).toUpperCase()}
            </div>
            <div>
              <p className="text-sm font-semibold text-gray-900">{selectedCompany.name}</p>
              <p className="text-xs text-gray-400">{selectedCompany.currency}</p>
            </div>
          </div>
        </div>
      )}

      {/* Navigation */}
      <nav className="flex-1 px-3 py-3 space-y-0.5 overflow-y-auto">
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
                'w-full flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm font-medium transition-all duration-150',
                active
                  ? 'bg-indigo-50 text-indigo-700 shadow-sm'
                  : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'
              )}
            >
              <Icon className={cn('w-[18px] h-[18px] flex-shrink-0', active ? 'text-indigo-600' : 'text-gray-400')} />
              <span>{item.label}</span>
              {active && <div className="ml-auto w-1.5 h-1.5 rounded-full bg-indigo-500" />}
            </button>
          )
        })}
      </nav>

      {/* Back to companies button */}
      {companyId && (
        <div className="px-3 py-3 border-t border-gray-100">
          <Button
            variant="outline"
            className="w-full justify-start rounded-xl border-gray-200 hover:bg-indigo-50 hover:text-indigo-700 hover:border-indigo-200 transition-all"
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
          'hidden lg:flex lg:flex-col lg:w-64 bg-white/80 backdrop-blur-xl border-r border-gray-100 transition-all duration-300',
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
