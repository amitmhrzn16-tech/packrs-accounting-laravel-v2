import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import { formatCurrency } from '@/lib/utils'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Button } from '@/components/ui/button'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
import {
  LineChart,
  Line,
  BarChart,
  Bar,
  XAxis,
  YAxis,
  CartesianGrid,
  Tooltip,
  Legend,
  ResponsiveContainer,
  PieChart,
  Pie,
  Cell,
} from 'recharts'
import { Loader2, Download } from 'lucide-react'

interface ReportData {
  date_range: {
    start: string
    end: string
  }
  summary: {
    total_income: number
    total_expense: number
    net_income: number
  }
  monthly_breakdown: Array<{
    month: string
    income: number
    expense: number
  }>
  category_breakdown: Array<{
    category: string
    amount: number
    type: 'income' | 'expense'
  }>
  payment_method_breakdown: Array<{
    method: string
    amount: number
  }>
}

const COLORS = [
  '#3b82f6',
  '#10b981',
  '#f59e0b',
  '#ef4444',
  '#8b5cf6',
  '#ec4899',
  '#06b6d4',
  '#f97316',
]

export default function ReportsPage() {
  const { id: companyId } = useParams<{ id: string }>()
  const [reportData, setReportData] = useState<ReportData | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const today = new Date().toISOString().split('T')[0]
  const monthStart = new Date(
    new Date().getFullYear(),
    new Date().getMonth(),
    1
  )
    .toISOString()
    .split('T')[0]

  const [dateRange, setDateRange] = useState({
    startDate: monthStart,
    endDate: today,
  })

  useEffect(() => {
    loadReport()
  }, [companyId, dateRange])

  const loadReport = async () => {
    try {
      setIsLoading(true)
      setError(null)

      const response = await api.get(`/companies/${companyId}/reports`, {
        params: {
          start_date: dateRange.startDate,
          end_date: dateRange.endDate,
        },
      })

      setReportData(response.data)
    } catch (err) {
      setError('Failed to load report. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleExport = async () => {
    try {
      const response = await api.get(
        `/companies/${companyId}/reports/export`,
        {
          params: {
            start_date: dateRange.startDate,
            end_date: dateRange.endDate,
            format: 'pdf',
          },
          responseType: 'blob',
        }
      )

      const url = window.URL.createObjectURL(new Blob([response.data]))
      const link = document.createElement('a')
      link.href = url
      link.setAttribute(
        'download',
        `report-${dateRange.startDate}-${dateRange.endDate}.pdf`
      )
      document.body.appendChild(link)
      link.click()
      link.parentNode?.removeChild(link)
    } catch (err) {
      setError('Failed to export report. Please try again.')
      console.error('Error:', err)
    }
  }

  if (isLoading) {
    return (
      <div className="flex items-center justify-center min-h-screen">
        <Loader2 className="w-8 h-8 animate-spin text-blue-600" />
      </div>
    )
  }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-3xl font-bold text-gray-900">Reports</h1>
          <p className="text-gray-600 mt-1">
            Financial reports and analysis
          </p>
        </div>
        <Button onClick={handleExport} className="gap-2">
          <Download className="w-4 h-4" />
          Export PDF
        </Button>
      </div>

      {error && (
        <div className="p-4 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700">
          {error}
        </div>
      )}

      {/* Date Range Filter */}
      <Card className="p-4">
        <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
          <div>
            <Label htmlFor="startDate" className="text-sm">
              Start Date
            </Label>
            <Input
              id="startDate"
              type="date"
              value={dateRange.startDate}
              onChange={(e) =>
                setDateRange({ ...dateRange, startDate: e.target.value })
              }
              className="mt-1"
            />
          </div>
          <div>
            <Label htmlFor="endDate" className="text-sm">
              End Date
            </Label>
            <Input
              id="endDate"
              type="date"
              value={dateRange.endDate}
              onChange={(e) =>
                setDateRange({ ...dateRange, endDate: e.target.value })
              }
              className="mt-1"
            />
          </div>
          <div className="flex items-end">
            <Button onClick={loadReport} className="w-full">
              Generate Report
            </Button>
          </div>
        </div>
      </Card>

      {reportData && (
        <>
          {/* Summary Cards */}
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
            <Card className="p-6">
              <p className="text-sm font-medium text-gray-600">Total Income</p>
              <p className="text-3xl font-bold text-green-600 mt-2">
                {formatCurrency(reportData.summary.total_income)}
              </p>
            </Card>
            <Card className="p-6">
              <p className="text-sm font-medium text-gray-600">Total Expense</p>
              <p className="text-3xl font-bold text-red-600 mt-2">
                {formatCurrency(reportData.summary.total_expense)}
              </p>
            </Card>
            <Card className="p-6">
              <p className="text-sm font-medium text-gray-600">Net Income</p>
              <p
                className={`text-3xl font-bold mt-2 ${
                  reportData.summary.net_income >= 0
                    ? 'text-blue-600'
                    : 'text-red-600'
                }`}
              >
                {formatCurrency(reportData.summary.net_income)}
              </p>
            </Card>
          </div>

          {/* Monthly Breakdown Chart */}
          {reportData.monthly_breakdown.length > 0 && (
            <Card className="p-6">
              <h2 className="text-lg font-semibold text-gray-900 mb-6">
                Monthly Breakdown
              </h2>
              <ResponsiveContainer width="100%" height={400}>
                <BarChart data={reportData.monthly_breakdown}>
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

          {/* Category Breakdown */}
          {reportData.category_breakdown.length > 0 && (
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
              <Card className="p-6">
                <h2 className="text-lg font-semibold text-gray-900 mb-6">
                  Category Distribution
                </h2>
                <ResponsiveContainer width="100%" height={300}>
                  <PieChart>
                    <Pie
                      data={reportData.category_breakdown}
                      dataKey="amount"
                      nameKey="category"
                      cx="50%"
                      cy="50%"
                      outerRadius={100}
                      label
                    >
                      {reportData.category_breakdown.map((entry, index) => (
                        <Cell
                          key={`cell-${index}`}
                          fill={COLORS[index % COLORS.length]}
                        />
                      ))}
                    </Pie>
                    <Tooltip
                      formatter={(value) => formatCurrency(value as number)}
                    />
                  </PieChart>
                </ResponsiveContainer>
              </Card>

              {/* Category Table */}
              <Card className="p-6">
                <h2 className="text-lg font-semibold text-gray-900 mb-6">
                  Category Details
                </h2>
                <div className="overflow-x-auto">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Category</TableHead>
                        <TableHead>Type</TableHead>
                        <TableHead className="text-right">Amount</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {reportData.category_breakdown.map((item) => (
                        <TableRow key={item.category}>
                          <TableCell className="font-medium">
                            {item.category}
                          </TableCell>
                          <TableCell className="capitalize">
                            {item.type}
                          </TableCell>
                          <TableCell className="text-right">
                            {formatCurrency(item.amount)}
                          </TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              </Card>
            </div>
          )}

          {/* Payment Method Breakdown */}
          {reportData.payment_method_breakdown.length > 0 && (
            <Card className="p-6">
              <h2 className="text-lg font-semibold text-gray-900 mb-6">
                Payment Method Summary
              </h2>
              <div className="overflow-x-auto">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Payment Method</TableHead>
                      <TableHead className="text-right">Amount</TableHead>
                      <TableHead className="text-right">Percentage</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {reportData.payment_method_breakdown.map((item) => {
                      const total = reportData.payment_method_breakdown.reduce(
                        (sum, x) => sum + x.amount,
                        0
                      )
                      const percentage = ((item.amount / total) * 100).toFixed(1)
                      return (
                        <TableRow key={item.method}>
                          <TableCell className="font-medium capitalize">
                            {item.method}
                          </TableCell>
                          <TableCell className="text-right">
                            {formatCurrency(item.amount)}
                          </TableCell>
                          <TableCell className="text-right">
                            {percentage}%
                          </TableCell>
                        </TableRow>
                      )
                    })}
                  </TableBody>
                </Table>
              </div>
            </Card>
          )}
        </>
      )}
    </div>
  )
}
