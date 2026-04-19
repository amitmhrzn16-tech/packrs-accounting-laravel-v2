import { Routes, Route, Navigate } from 'react-router-dom';
import { ConfigProvider, App as AntApp, Spin } from 'antd';
import { Toaster } from 'sonner';
import { useAuth } from '@/contexts/AuthContext';

// Auth pages
import LoginPage from '@/pages/auth/LoginPage';
import RegisterPage from '@/pages/auth/RegisterPage';
import ForgotPasswordPage from '@/pages/auth/ForgotPasswordPage';
import ResetPasswordPage from '@/pages/auth/ResetPasswordPage';

// Dashboard pages
import DashboardLayout from '@/components/dashboard/DashboardLayout';
import CompanySwitcher from '@/pages/dashboard/CompanySwitcher';
import CompanyDashboard from '@/pages/dashboard/companies/CompanyDashboard';
import TransactionsPage from '@/pages/dashboard/companies/TransactionsPage';
import CategoriesPage from '@/pages/dashboard/companies/CategoriesPage';
import StaffPage from '@/pages/dashboard/companies/StaffPage';
import SalaryPage from '@/pages/dashboard/companies/SalaryPage';
import AdvancesPage from '@/pages/dashboard/companies/AdvancesPage';
import DailyCashPage from '@/pages/dashboard/companies/DailyCashPage';
import CodCashoutPage from '@/pages/dashboard/companies/CodCashoutPage';
import VendorsPage from '@/pages/dashboard/companies/VendorsPage';
import ReportsPage from '@/pages/dashboard/companies/ReportsPage';
import SettingsPage from '@/pages/dashboard/companies/SettingsPage';
import UsersPage from '@/pages/dashboard/UsersPage';
import AccountPage from '@/pages/dashboard/AccountPage';
import ComingSoonPage from '@/pages/dashboard/companies/ComingSoonPage';

function ProtectedRoute({ children }: { children: React.ReactNode }) {
  const { user, loading } = useAuth();
  if (loading) {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <Spin size="large" />
      </div>
    );
  }
  if (!user) return <Navigate to="/login" replace />;
  return <>{children}</>;
}

function GuestRoute({ children }: { children: React.ReactNode }) {
  const { user, loading } = useAuth();
  if (loading) return null;
  if (user) return <Navigate to="/dashboard" replace />;
  return <>{children}</>;
}

const theme = {
  token: {
    colorPrimary: '#4f46e5',
    colorSuccess: '#10b981',
    colorWarning: '#f59e0b',
    colorError: '#ef4444',
    colorInfo: '#6366f1',
    borderRadius: 8,
    fontFamily: '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
  },
  components: {
    Button: { borderRadius: 8, controlHeight: 40 },
    Input: { borderRadius: 8, controlHeight: 40 },
    Select: { borderRadius: 8, controlHeight: 40 },
    Card: { borderRadiusLG: 12 },
    Table: { borderRadius: 12 },
    Modal: { borderRadiusLG: 16 },
    Menu: { itemBorderRadius: 8 },
  },
};

export default function App() {
  return (
    <ConfigProvider theme={theme}>
      <AntApp>
        <Toaster position="top-right" richColors />
        <Routes>
          <Route path="/login" element={<GuestRoute><LoginPage /></GuestRoute>} />
          <Route path="/register" element={<GuestRoute><RegisterPage /></GuestRoute>} />
          <Route path="/forgot-password" element={<GuestRoute><ForgotPasswordPage /></GuestRoute>} />
          <Route path="/reset-password" element={<GuestRoute><ResetPasswordPage /></GuestRoute>} />

          <Route path="/dashboard" element={<ProtectedRoute><DashboardLayout /></ProtectedRoute>}>
            <Route index element={<CompanySwitcher />} />
            <Route path="users" element={<UsersPage />} />
            <Route path="account" element={<AccountPage />} />
            <Route path="companies/:companyId" element={<CompanyDashboard />} />
            <Route path="companies/:companyId/transactions" element={<TransactionsPage />} />
            <Route path="companies/:companyId/categories" element={<CategoriesPage />} />
            <Route path="companies/:companyId/staff" element={<StaffPage />} />
            <Route path="companies/:companyId/salary" element={<SalaryPage />} />
            <Route path="companies/:companyId/advances" element={<AdvancesPage />} />
            <Route path="companies/:companyId/daily-cash" element={<DailyCashPage />} />
            <Route path="companies/:companyId/cod-cashout" element={<CodCashoutPage />} />
            <Route path="companies/:companyId/vendors" element={<VendorsPage />} />
            <Route path="companies/:companyId/reports" element={<ReportsPage />} />
            <Route path="companies/:companyId/settings" element={<SettingsPage />} />

            {/* Coming-soon placeholders for pages being ported from the reference */}
            <Route path="companies/:companyId/income" element={<ComingSoonPage title="Income" />} />
            <Route path="companies/:companyId/expenses" element={<ComingSoonPage title="Expenses" />} />
            <Route path="companies/:companyId/intercompany" element={<ComingSoonPage title="Intercompany" />} />
            <Route path="companies/:companyId/contra" element={<ComingSoonPage title="Contra Entries" />} />
            <Route path="companies/:companyId/bank-recon" element={<ComingSoonPage title="Bank Reconciliation" />} />
            <Route path="companies/:companyId/reconciliation" element={<ComingSoonPage title="Legacy Reconciliation" />} />
            <Route path="companies/:companyId/cash-reconciliation" element={<ComingSoonPage title="Cash Reconciliation" />} />
            <Route path="companies/:companyId/dms-sync" element={<ComingSoonPage title="DMS Sync" />} />
          </Route>

          <Route path="/" element={<Navigate to="/dashboard" replace />} />
          <Route path="*" element={<Navigate to="/dashboard" replace />} />
        </Routes>
      </AntApp>
    </ConfigProvider>
  );
}
