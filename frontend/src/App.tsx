import { Routes, Route, Navigate } from 'react-router-dom';
import { Loader2 } from 'lucide-react';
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
import PayablesPage from '@/pages/dashboard/companies/PayablesPage';
import CategoriesPage from '@/pages/dashboard/companies/CategoriesPage';
import StaffPage from '@/pages/dashboard/companies/StaffPage';
import SalaryPage from '@/pages/dashboard/companies/SalaryPage';
import AdvancesPage from '@/pages/dashboard/companies/AdvancesPage';
import DailyCashPage from '@/pages/dashboard/companies/DailyCashPage';
import CodCashoutPage from '@/pages/dashboard/companies/CodCashoutPage';
import VendorsPage from '@/pages/dashboard/companies/VendorsPage';
import CreditorsPage from '@/pages/dashboard/companies/CreditorsPage';
import AuditLogPage from '@/pages/dashboard/companies/AuditLogPage';
import ReportsPage from '@/pages/dashboard/companies/ReportsPage';
import ProfitLossPage from '@/pages/dashboard/companies/ProfitLossPage';
import LogisticsReportsPage from '@/pages/dashboard/companies/LogisticsReportsPage';
import AttachmentsLibraryPage from '@/pages/dashboard/companies/AttachmentsLibraryPage';
import SettingsPage from '@/pages/dashboard/companies/SettingsPage';
import ExpenseVouchersPage from '@/pages/dashboard/companies/ExpenseVouchersPage';
import JournalEntriesPage from '@/pages/dashboard/companies/JournalEntriesPage';
import TrialBalancePage from '@/pages/dashboard/companies/TrialBalancePage';
import LedgerPage from '@/pages/dashboard/companies/LedgerPage';
import UsersPage from '@/pages/dashboard/UsersPage';
import AccountPage from '@/pages/dashboard/AccountPage';
import ComingSoonPage from '@/pages/dashboard/companies/ComingSoonPage';
import TypedTransactionsPage from '@/pages/dashboard/companies/TypedTransactionsPage';
import IntercompanyPage from '@/pages/dashboard/companies/IntercompanyPage';
import DeliveryAreasPage from '@/pages/dashboard/companies/DeliveryAreasPage';
import LabelEntryPage from '@/pages/dashboard/companies/LabelEntryPage';
import NewVendorsPage from '@/pages/dashboard/companies/NewVendorsPage';
import VendorRebatesPage from '@/pages/dashboard/companies/VendorRebatesPage';
import MoneyCheckPage from '@/pages/dashboard/companies/MoneyCheckPage';
import OnlineOrdersPage from '@/pages/dashboard/companies/OnlineOrdersPage';
import ParcelForecastPage from '@/pages/dashboard/companies/ParcelForecastPage';
import ParcelSortingPage from '@/pages/dashboard/companies/ParcelSortingPage';
import PickupsPage from '@/pages/dashboard/companies/PickupsPage';
import DmsCodReportPage from '@/pages/dashboard/companies/DmsCodReportPage';
import RiderCodCheckPage from '@/pages/dashboard/companies/RiderCodCheckPage';
import DocumentsPage from '@/pages/dashboard/companies/DocumentsPage';
import DmsSyncPage from '@/pages/dashboard/companies/DmsSyncPage';
import IntegrationsPage from '@/pages/dashboard/companies/IntegrationsPage';
import NcmPage from '@/pages/dashboard/companies/NcmPage';
import BankReconciliationPage from '@/pages/dashboard/companies/BankReconciliationPage';
import ContraEntriesPage from '@/pages/dashboard/companies/ContraEntriesPage';
import CashReconciliationPage from '@/pages/dashboard/companies/CashReconciliationPage';
import LeaveRequestsPage from '@/pages/dashboard/companies/LeaveRequestsPage';
import ComplaintsPage from '@/pages/dashboard/companies/ComplaintsPage';
import StaffReportPage from '@/pages/dashboard/companies/StaffReportPage';
import HrDashboardPage from '@/pages/dashboard/companies/HrDashboardPage';
import AttendancePage from '@/pages/dashboard/companies/AttendancePage';
import LiveLocationsPage from '@/pages/dashboard/companies/LiveLocationsPage';
import AttendanceChangeRequestsPage from '@/pages/dashboard/companies/AttendanceChangeRequestsPage';
import FingerprintPunchesPage from '@/pages/dashboard/companies/FingerprintPunchesPage';
import HrAnalyticsPage from '@/pages/dashboard/companies/HrAnalyticsPage';
import HrOnboardingPage from '@/pages/dashboard/companies/HrOnboardingPage';
import HrReportsPage from '@/pages/dashboard/companies/HrReportsPage';
import FixedAssetsPage from '@/pages/dashboard/companies/FixedAssetsPage';
import InventoryPage from '@/pages/dashboard/companies/InventoryPage';
import ExchangeOrdersPage from '@/pages/dashboard/companies/ExchangeOrdersPage';
import DeletedEntriesPage from '@/pages/dashboard/companies/DeletedEntriesPage';

// Rider portal
import PickupAnswerPage from '@/pages/PickupAnswerPage';
import RiderLayout from '@/components/rider/RiderLayout';
import RiderDashboardPage from '@/pages/rider/RiderDashboardPage';
import RiderParcelsPage from '@/pages/rider/RiderParcelsPage';
import RiderCollectionsPage from '@/pages/rider/RiderCollectionsPage';
import RiderLeavesPage from '@/pages/rider/RiderLeavesPage';
import RiderCallListPage from '@/pages/rider/RiderCallListPage';
import RiderPickupsPage from '@/pages/rider/RiderPickupsPage';
import RiderComplaintsPage from '@/pages/rider/RiderComplaintsPage';
import RiderAttendancePage from '@/pages/rider/RiderAttendancePage';
import RiderExchangeOrdersPage from '@/pages/rider/RiderExchangeOrdersPage';
import RiderExpenseVouchersPage from '@/pages/rider/RiderExpenseVouchersPage';

function ProtectedRoute({ children }: { children: React.ReactNode }) {
  const { user, loading } = useAuth();
  if (loading) {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <Loader2 className="h-8 w-8 animate-spin text-primary" />
      </div>
    );
  }
  if (!user) return <Navigate to="/login" replace />;
  // Riders shouldn't see the admin dashboard.
  if (user.is_staff_account) return <Navigate to="/r" replace />;
  return <>{children}</>;
}

function GuestRoute({ children }: { children: React.ReactNode }) {
  const { user, loading } = useAuth();
  if (loading) return null;
  if (user) return <Navigate to={user.is_staff_account ? '/r' : '/dashboard'} replace />;
  return <>{children}</>;
}

export default function App() {
  return (
    <>
      <Toaster position="top-right" richColors />
      <Routes>
        <Route path="/login" element={<GuestRoute><LoginPage /></GuestRoute>} />
        <Route path="/register" element={<GuestRoute><RegisterPage /></GuestRoute>} />
        <Route path="/forgot-password" element={<GuestRoute><ForgotPasswordPage /></GuestRoute>} />
        {/* A vendor's own page, opened from their group. No sign-in. */}
        <Route path="/pickup/:key" element={<PickupAnswerPage />} />
        <Route path="/reset-password" element={<GuestRoute><ResetPasswordPage /></GuestRoute>} />

        <Route path="/dashboard" element={<ProtectedRoute><DashboardLayout /></ProtectedRoute>}>
          <Route index element={<CompanySwitcher />} />
          <Route path="users" element={<UsersPage />} />
          <Route path="account" element={<AccountPage />} />
          <Route path="companies/:companyId" element={<CompanyDashboard />} />
          <Route path="companies/:companyId/transactions" element={<TransactionsPage />} />
          <Route path="companies/:companyId/payables" element={<PayablesPage />} />
          <Route path="companies/:companyId/categories" element={<CategoriesPage />} />
          <Route path="companies/:companyId/staff" element={<StaffPage />} />
          <Route path="companies/:companyId/salary" element={<SalaryPage />} />
          <Route path="companies/:companyId/advances" element={<AdvancesPage />} />
          <Route path="companies/:companyId/daily-cash" element={<DailyCashPage />} />
          <Route path="companies/:companyId/cod-cashout" element={<CodCashoutPage />} />
          <Route path="companies/:companyId/vendors" element={<VendorsPage />} />
          <Route path="companies/:companyId/creditors" element={<CreditorsPage />} />
          <Route path="companies/:companyId/audit-log" element={<AuditLogPage />} />
          <Route path="companies/:companyId/reports" element={<ReportsPage />} />
          <Route path="companies/:companyId/profit-loss" element={<ProfitLossPage />} />
          <Route path="companies/:companyId/logistics-reports" element={<LogisticsReportsPage />} />
          <Route path="companies/:companyId/attachments" element={<AttachmentsLibraryPage />} />
          <Route path="companies/:companyId/expense-vouchers" element={<ExpenseVouchersPage />} />
          <Route path="companies/:companyId/journal-entries" element={<JournalEntriesPage />} />
          <Route path="companies/:companyId/trial-balance" element={<TrialBalancePage />} />
          <Route path="companies/:companyId/ledger" element={<LedgerPage />} />
          <Route path="companies/:companyId/settings" element={<SettingsPage />} />

          <Route path="companies/:companyId/online-orders" element={<OnlineOrdersPage />} />
          <Route path="companies/:companyId/income" element={<TypedTransactionsPage type="income" />} />
          <Route path="companies/:companyId/expenses" element={<TypedTransactionsPage type="expense" />} />

          {/* Coming-soon placeholders for pages being ported from the reference */}
          <Route path="companies/:companyId/intercompany" element={<IntercompanyPage />} />
          <Route path="companies/:companyId/contra" element={<ContraEntriesPage />} />
          <Route path="companies/:companyId/bank-recon" element={<BankReconciliationPage />} />
          <Route path="companies/:companyId/money-check" element={<MoneyCheckPage />} />
          <Route path="companies/:companyId/reconciliation" element={<BankReconciliationPage />} />
          <Route path="companies/:companyId/cash-reconciliation" element={<CashReconciliationPage />} />
          <Route path="companies/:companyId/dms-sync" element={<DmsSyncPage />} />
          <Route path="companies/:companyId/delivery-areas" element={<DeliveryAreasPage />} />
          <Route path="companies/:companyId/label-entry" element={<LabelEntryPage />} />
          <Route path="companies/:companyId/new-vendors" element={<NewVendorsPage />} />
          <Route path="companies/:companyId/vendor-rebates" element={<VendorRebatesPage />} />
          <Route path="companies/:companyId/busy-days" element={<ParcelForecastPage />} />
          <Route path="companies/:companyId/parcel-sorting" element={<ParcelSortingPage />} />
          <Route path="companies/:companyId/pickups" element={<PickupsPage />} />
          <Route path="companies/:companyId/dms-cod-report" element={<DmsCodReportPage />} />
          <Route path="companies/:companyId/rider-cod-check" element={<RiderCodCheckPage />} />
          <Route path="companies/:companyId/documents" element={<DocumentsPage />} />
          <Route path="companies/:companyId/ncm" element={<NcmPage />} />
          <Route path="companies/:companyId/integrations" element={<IntegrationsPage />} />
          <Route path="companies/:companyId/leave-requests" element={<LeaveRequestsPage />} />
          <Route path="companies/:companyId/complaints" element={<ComplaintsPage />} />
          <Route path="companies/:companyId/staff-report" element={<StaffReportPage />} />
          <Route path="companies/:companyId/hr" element={<HrDashboardPage />} />
          <Route path="companies/:companyId/attendance" element={<AttendancePage />} />
          <Route path="companies/:companyId/live-locations" element={<LiveLocationsPage />} />
          <Route path="companies/:companyId/attendance/change-requests" element={<AttendanceChangeRequestsPage />} />
          <Route path="companies/:companyId/fingerprint-punches" element={<FingerprintPunchesPage />} />
          <Route path="companies/:companyId/hr-analytics" element={<HrAnalyticsPage />} />
          <Route path="companies/:companyId/hr-onboarding" element={<HrOnboardingPage />} />
          <Route path="companies/:companyId/hr-reports" element={<HrReportsPage />} />
          <Route path="companies/:companyId/assets" element={<FixedAssetsPage />} />
          <Route path="companies/:companyId/inventory" element={<InventoryPage />} />
          <Route path="companies/:companyId/exchange-orders" element={<ExchangeOrdersPage />} />
          <Route path="companies/:companyId/deleted-entries" element={<DeletedEntriesPage />} />
        </Route>

        {/* Rider portal */}
        <Route path="/r" element={<RiderLayout />}>
          <Route index element={<RiderDashboardPage />} />
          <Route path="parcels" element={<RiderParcelsPage />} />
          <Route path="collections" element={<RiderCollectionsPage />} />
          <Route path="leaves" element={<RiderLeavesPage />} />
          <Route path="call-list" element={<RiderCallListPage />} />
          <Route path="pickups" element={<RiderPickupsPage />} />
          <Route path="attendance" element={<RiderAttendancePage />} />
          <Route path="complaints" element={<RiderComplaintsPage />} />
          <Route path="exchange-orders" element={<RiderExchangeOrdersPage />} />
          <Route path="expense-vouchers" element={<RiderExpenseVouchersPage />} />
        </Route>

        <Route path="/" element={<Navigate to="/dashboard" replace />} />
        <Route path="*" element={<Navigate to="/dashboard" replace />} />
      </Routes>
    </>
  );
}
