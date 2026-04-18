import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import { formatCurrency, formatDate } from '@/lib/utils'
import { Card } from '@/components/ui/card'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
import { Badge } from '@/components/ui/badge'
import {
  BarChart,
  Bar,
  XAxis,
  YAxis,
  CartesianGrid,
  Tooltip,
  Legend,
  ResponsiveContainer,
} from 'recharts'
import { Loader2, TrendingUp, TrendingDown, Wallet } from 'lucide-react'

interface CompanyStats {
  opening_balance: number
  total_income: number
  total_expense: number
  net_balance: number
}

interface Transaction {
  id: number
  date: string
  particulars: string
  category: string
  amount: number
  type: 'income' | 'expense'
  payment_method: string
  status: string
}

interface ChartData {
  month: string
  income: number
  expense: number
}

export default function CompanyDashboard() {
  const { id: companyId } = useParams<{ id: string }>()
  const [stats, setStats] = useState<CompanyStats | null>(null)
  const [transactions, setTransactions] = useState<Transaction[]>([])
  const [chartData, setChartData] = useState<ChartData[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    loadDashboardData()
  }, [companyId])

  const loadDashboardData = async () => {
    try {
      setIsLoading(true)
      setError(null)

      const [statsResponse, transactionsResponse, chartResponse] =
        await Promise.all([
          api.get(`/companies/${companyId}`),
          api.get(`/companies/${companyId}/transactions?limit=5`),
          api.get(`/companies/${companyId}/chart-data`),
        ])

      setStats(statsResponse.data)
      setTransactions(transactionsResponse.data)
      setChartData(chartResponse.data)
    } catch (err) {
      setError('Failed to load dashboard data. Please try again.')
      console.error('Error loading dashboard:', err)
    } finally {
      setIsLoading(false)
    }
  }

  if (isLoading) {
    return (
      <div className="flex items-center justify-center min-h-screen">
        <Loader2 className="w-8 h-8 animate-spin text-blue-600" />
      </div>
    )
  }

  if (error) {
    return (
      <div className="p-4 bg-red-50 border border-red-200 rounded-lg text-red-700">
        {error}
      </div>
    )
  }

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-3xl font-bold text-gray-900">Dashboard</h1>
        <p className="text-gray-600 mt-1">
          Overview of your company's financial status
        </p>
      </div>

      {/* Stats Cards */}
      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
        <Card className="p-6">
          <div className="flex items-center justify-between">
            <div>
              <p className="text-sm font-medium text-gray-600">
                Opening Balance
              </p>
              <p className="text-2xl font-bold text-gray-900 mt-2">
                {formatCurrency(stats?.opening_balance || 0)}
              </p>
            </div>
            <Wallet className="w-10 h-10 text-blue-100" />
          </div>
        </Card>

        <Card className="p-6">
          <div className="flex items-center justify-between">
            <div>
              <p className="text-sm font-medium text-gray-600">Total Income</p>
              <p className="text-2xl font-bold text-green-600 mt-2">
                {formatCurrency(stats?.total_income || 0)}
              </p>
            </div>
            <TrendingUp className="w-10 h-10 text-green-100" />
          </div>
        </Card>

        <Card className="p-6">
          <div className="flex items-center justify-between">
            <div>
              <p className="text-sm font-medium text-gray-600">
                Total Expense
              </p>
              <p className="text-2xl font-bold text-red-600 mt-2">
                {formatCurrency(stats?.total_expense || 0)}
              </p>
            </div>
            <TrendingDown className="w-10 h-10 text-red-100" />
          </div>
        </Card>

        <Card className="p-6">
          <div className="flex items-center justify-between">
            <div>
              <p className="text-sm font-medium text-gray-600">Net Balance</p>
              <p
                className={`text-2xl font-bold mt-2 ${
                  (stats?.net_balance || 0) >= 0
                    ? 'text-green-600'
                    : 'text-red-600'
                }`}
              >
                {formatCurrency(stats?.net_balance || 0)}
              </p>
            </div>
            <Wallet className="w-10 h-10 text-purple-100" />
          </div>
        </Card>
      </div>

      {/* Chart */}
      {chartData.length > 0 && (
        <Card className="p-6">
          <h2 className="text-lg font-semibold text-gray-900 mb-6">
            Monthly Income vs Expenses
          </h2>
          <ResponsiveContainer width="100%" height={400}>
            <BarChart data={chartData}>
              <CartesianGrid strokeDasharray="3 3" />
              <XAxis dataKey="month" />
              <YAxis />
              <Tooltip />
              <Legend />
              <Bar dataKey="income" fill="#10b981" />
              <Bar dataKey="expense" fill="#ef4444" />
            </BarChart>
          </ResponsiveContainer>
        </Card>
      )}

      {/* Recent Transactions */}
      <Card className="p-6">
        <h2 className="text-lg font-semibold text-gray-900 mb-6">
          Recent Transactions
        </h2>
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Date</TableHead>
                <TableHead>Particulars</TableHead>
                <TableHead>Category</TableHead>
                <TableHead>Amount</TableHead>
                <TableHead>Method</TableHead>
                <TableHead>Status</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {transactions.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={6} className="text-center py-8">
                    <p className="text-gray-500">No transactions yet</p>
                  </TableCell>
                </TableRow>
              ) : (
                transactions.map((transaction) => (
                  <TableRow key={transaction.id}>
                    <TableCell className="text-sm text-gray-600">
                      {formatDate(transaction.date)}
                    </TableCell>
                    <TableCell className="font-medium">
                      {transaction.particulars}
                    </TableCell>
                    <TableCell className="text-sm text-gray-600">
                      {transaction.category}
                    </TableCell>
                    <TableCell>
                      <span
                        className={
                          transaction.type === 'income'
                            ? 'text-green-600 font-medium'
                            : 'text-red-600 font-medium'
                        }
                      >
                        {transaction.type === 'income' ? '+' : '-'}
                        {formatCurrency(transaction.amount)}
                      </span>
                    </TableCell>
                    <TableCell className="text-sm text-gray-600">
                      {transaction.payment_method}
                    </TableCell>
                    <TableCell>
                      <Badge
                        variant={
                          transaction.status === 'completed'
                            ? 'default'
                            : 'secondary'
                        }
                      >
                        {transaction.status}
                      </Badge>
                    </TableCell>
                  </TableRow>
                ))
              )}
            </TableBody>
          </Table>
        </div>
      </Card>
    </div>
  )
}
