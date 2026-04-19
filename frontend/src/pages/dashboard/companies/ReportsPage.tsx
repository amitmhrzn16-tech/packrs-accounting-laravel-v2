import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import dayjs from 'dayjs'
import api from '@/lib/api'
import { formatCurrency } from '@/lib/utils'
import {
  Card,
  DatePicker,
  Button,
  Table,
  Statistic,
  Row,
  Col,
  Typography,
  Space,
  App,
  Form,
} from 'antd'
import { DownloadOutlined } from '@ant-design/icons'
import {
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
  const { companyId } = useParams<{ companyId: string }>()
  const { message } = App.useApp()
  const [reportData, setReportData] = useState<ReportData | null>(null)
  const [isLoading, setIsLoading] = useState(true)

  const today = dayjs()
  const monthStart = dayjs().startOf('month')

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

      const response = await api.get(`/companies/${companyId}/reports`, {
        params: {
          start_date: dateRange.startDate.format('YYYY-MM-DD'),
          end_date: dateRange.endDate.format('YYYY-MM-DD'),
        },
      })

      setReportData(response.data)
    } catch (err) {
      message.error('Failed to load report')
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
            start_date: dateRange.startDate.format('YYYY-MM-DD'),
            end_date: dateRange.endDate.format('YYYY-MM-DD'),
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
        `report-${dateRange.startDate.format('YYYY-MM-DD')}-${dateRange.endDate.format('YYYY-MM-DD')}.pdf`
      )
      document.body.appendChild(link)
      link.click()
      link.parentNode?.removeChild(link)
      message.success('Report exported successfully')
    } catch (err) {
      message.error('Failed to export report')
      console.error('Error:', err)
    }
  }

  const categoryTableColumns = [
    {
      title: 'Category',
      dataIndex: 'category',
      key: 'category',
    },
    {
      title: 'Type',
      dataIndex: 'type',
      key: 'type',
      render: (text: string) => text.charAt(0).toUpperCase() + text.slice(1),
    },
    {
      title: 'Amount',
      dataIndex: 'amount',
      key: 'amount',
      align: 'right' as const,
      render: (text: number) => formatCurrency(text),
    },
  ]

  const paymentMethodColumns = [
    {
      title: 'Payment Method',
      dataIndex: 'method',
      key: 'method',
      render: (text: string) => text.charAt(0).toUpperCase() + text.slice(1),
    },
    {
      title: 'Amount',
      dataIndex: 'amount',
      key: 'amount',
      align: 'right' as const,
      render: (text: number) => formatCurrency(text),
    },
    {
      title: 'Percentage',
      dataIndex: 'percentage',
      key: 'percentage',
      align: 'right' as const,
      render: (_: any, record: any) => {
        const total = reportData?.payment_method_breakdown.reduce(
          (sum, x) => sum + x.amount,
          0
        ) || 1
        const percentage = ((record.amount / total) * 100).toFixed(1)
        return `${percentage}%`
      },
    },
  ]

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '24px' }}>
      <div
        style={{
          display: 'flex',
          justifyContent: 'space-between',
          alignItems: 'flex-start',
        }}
      >
        <div>
          <Typography.Title level={2} style={{ margin: 0 }}>
            Reports
          </Typography.Title>
          <Typography.Text type="secondary">
            Financial reports and analysis
          </Typography.Text>
        </div>
        <Button
          type="primary"
          icon={<DownloadOutlined />}
          onClick={handleExport}
          disabled={!reportData}
        >
          Export PDF
        </Button>
      </div>

      {/* Date Range Filter */}
      <Card>
        <Row gutter={16}>
          <Col xs={24} sm={8}>
            <Form.Item label="Start Date" style={{ margin: 0 }}>
              <DatePicker
                value={dateRange.startDate}
                onChange={(date) =>
                  setDateRange({ ...dateRange, startDate: date || dayjs() })
                }
                style={{ width: '100%' }}
              />
            </Form.Item>
          </Col>
          <Col xs={24} sm={8}>
            <Form.Item label="End Date" style={{ margin: 0 }}>
              <DatePicker
                value={dateRange.endDate}
                onChange={(date) =>
                  setDateRange({ ...dateRange, endDate: date || dayjs() })
                }
                style={{ width: '100%' }}
              />
            </Form.Item>
          </Col>
          <Col xs={24} sm={8} style={{ display: 'flex', alignItems: 'flex-end' }}>
            <Button
              type="primary"
              onClick={loadReport}
              loading={isLoading}
              style={{ width: '100%' }}
            >
              Generate Report
            </Button>
          </Col>
        </Row>
      </Card>

      {reportData && (
        <>
          {/* Summary Cards */}
          <Row gutter={16}>
            <Col xs={24} sm={8}>
              <Card>
                <Statistic
                  title="Total Income"
                  value={reportData.summary.total_income}
                  formatter={(value) => formatCurrency(value as number)}
                  valueStyle={{ color: '#52c41a' }}
                />
              </Card>
            </Col>
            <Col xs={24} sm={8}>
              <Card>
                <Statistic
                  title="Total Expense"
                  value={reportData.summary.total_expense}
                  formatter={(value) => formatCurrency(value as number)}
                  valueStyle={{ color: '#cf1322' }}
                />
              </Card>
            </Col>
            <Col xs={24} sm={8}>
              <Card>
                <Statistic
                  title="Net Income"
                  value={reportData.summary.net_income}
                  formatter={(value) => formatCurrency(value as number)}
                  valueStyle={{
                    color: reportData.summary.net_income >= 0 ? '#1890ff' : '#cf1322',
                  }}
                />
              </Card>
            </Col>
          </Row>

          {/* Monthly Breakdown Chart */}
          {Array.isArray(reportData.monthly_breakdown) && reportData.monthly_breakdown.length > 0 && (
            <Card>
              <Typography.Title level={4} style={{ marginBottom: '16px' }}>
                Monthly Breakdown
              </Typography.Title>
              <ResponsiveContainer width="100%" height={400}>
                <BarChart data={reportData.monthly_breakdown}>
                  <CartesianGrid strokeDasharray="3 3" />
                  <XAxis dataKey="month" />
                  <YAxis />
                  <Tooltip />
                  <Legend />
                  <Bar dataKey="income" fill="#52c41a" />
                  <Bar dataKey="expense" fill="#cf1322" />
                </BarChart>
              </ResponsiveContainer>
            </Card>
          )}

          {/* Category Breakdown */}
          {Array.isArray(reportData.category_breakdown) && reportData.category_breakdown.length > 0 && (
            <Row gutter={16}>
              <Col xs={24} lg={12}>
                <Card>
                  <Typography.Title level={4} style={{ marginBottom: '16px' }}>
                    Category Distribution
                  </Typography.Title>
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
              </Col>

              {/* Category Table */}
              <Col xs={24} lg={12}>
                <Card>
                  <Typography.Title level={4} style={{ marginBottom: '16px' }}>
                    Category Details
                  </Typography.Title>
                  <Table
                    columns={categoryTableColumns}
                    dataSource={reportData.category_breakdown.map((item, idx) => ({
                      ...item,
                      key: idx,
                    }))}
                    pagination={false}
                  />
                </Card>
              </Col>
            </Row>
          )}

          {/* Payment Method Breakdown */}
          {Array.isArray(reportData.payment_method_breakdown) && reportData.payment_method_breakdown.length > 0 && (
            <Card>
              <Typography.Title level={4} style={{ marginBottom: '16px' }}>
                Payment Method Summary
              </Typography.Title>
              <Table
                columns={paymentMethodColumns}
                dataSource={reportData.payment_method_breakdown.map((item, idx) => ({
                  ...item,
                  key: idx,
                }))}
                pagination={false}
              />
            </Card>
          )}
        </>
      )}
    </div>
  )
}
