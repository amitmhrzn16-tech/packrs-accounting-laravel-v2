import { Routes, Route, Navigate } from 'react-router-dom';
import { useAuth } from '@/contexts/AuthContext';
import { Toaster } from 'sonner';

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

function ProtectedRoute({ children }: { children: React.ReactNode }) {
  const { user, loading } = useAuth();

  if (loading) {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-primary" />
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

export default function App() {
  return (
    <>
      <Toaster position="top-right" richColors />
      <Routes>
        {/* Auth routes */}
        <Route path="/login" element={<GuestRoute><LoginPage /></GuestRoute>} />
        <Route path="/register" element={<GuestRoute><RegisterPage /></GuestRoute>} />
        <Route path="/forgot-password" element={<GuestRoute><ForgotPasswordPage /></GuestRoute>} />
        <Route path="/reset-password" element={<GuestRoute><ResetPasswordPage /></GuestRoute>} />

        {/* Dashboard routes */}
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
        </Route>

        {/* Redirect root to dashboard */}
        <Route path="/" element={<Navigate to="/dashboard" replace />} />
        <Route path="*" element={<Navigate to="/dashboard" replace />} />
      </Routes>
    </>
  );
}
