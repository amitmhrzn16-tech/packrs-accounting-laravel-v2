// Canonical list of sidebar features. Must stay in sync with
// app/Support/CompanyFeature.php on the backend.

export const ALWAYS_ON_FEATURES = ['dashboard', 'settings'] as const;

export const GRANTABLE_FEATURES = [
  'income',
  'expenses',
  'transactions',
  'payables',
  'staff',
  'hr',
  'attendance',
  'salary',
  'advances',
  'daily_cash',
  'vendors',
  'cod_cashout',
  'intercompany',
  'contra',
  'bank_recon',
  'reconciliation',
  'cash_reconciliation',
  'reports',
  'dms_sync',
  'fixed_assets',
  'inventory',
] as const;

export const FEATURE_LABELS: Record<string, string> = {
  dashboard: 'Dashboard',
  income: 'Income',
  expenses: 'Expenses',
  transactions: 'Transactions',
  payables: 'Payables',
  staff: 'Staff & Riders',
  hr: 'HR Dashboard',
  attendance: 'Attendance & Leaves',
  salary: 'Salary Payments',
  advances: 'Advances',
  daily_cash: 'Daily Cash',
  vendors: 'Vendors / Clients',
  cod_cashout: 'COD Cashout',
  intercompany: 'Intercompany',
  contra: 'Contra Entries',
  bank_recon: 'Bank Reconciliation',
  reconciliation: 'Legacy Reconciliation',
  cash_reconciliation: 'Cash Reconciliation',
  reports: 'Reports',
  dms_sync: 'DMS Sync',
  fixed_assets: 'Assets',
  inventory: 'Inventory',
  settings: 'Settings',
};
