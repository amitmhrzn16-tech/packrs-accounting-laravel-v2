import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import { Card, Statistic, Table, Row, Col, Typography, Spin, Tag, Empty } from 'antd'
import { LoadingOutlined, WalletOutlined, ArrowUpOutlined, ArrowDownOutlined } from '@ant-design/icons'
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
import api from '@/lib/api'
import { formatCurrency, formatDate } from '@/lib/utils'

const { Title, Text } = Typography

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
  const { companyId } = useParams<{ companyId: string }>()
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
      const transPayload = transactionsResponse.data?.data ?? transactionsResponse.data
      setTransactions(Array.isArray(transPayload) ? transPayload : [])
      const chartPayload = chartResponse.data?.data ?? chartResponse.data
      setChartData(Array.isArray(chartPayload) ? chartPayload : [])
    } catch (err) {
      setError('Failed to load dashboard data. Please try again.')
      console.error('Error loading dashboard:', err)
    } finally {
      setIsLoading(false)
    }
  }

  if (isLoading) {
    return (
      <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', minHeight: '100vh' }}>
        <Spin indicator={<LoadingOutlined style={{ fontSize: 32 }} spin />} />
      </div>
    )
  }

  if (error) {
    return (
      <Card style={{ color: '#cf1322', background: '#fff1f0', borderColor: '#ffccc7' }}>
        {error}
      </Card>
    )
  }

  const columns = [
    {
      title: 'Date',
      dataIndex: 'date',
      key: 'date',
      render: (text: string) => formatDate(text),
    },
    {
      title: 'Particulars',
      dataIndex: 'particulars',
      key: 'particulars',
    },
    {
      title: 'Category',
      dataIndex: 'category',
      key: 'category',
    },
    {
      title: 'Amount',
      dataIndex: 'amount',
      key: 'amount',
      render: (amount: number, record: Transaction) => (
        <span style={{ color: record.type === 'income' ? '#52c41a' : '#ff4d4f', fontWeight: 500 }}>
          {record.type === 'income' ? '+' : '-'}
          {formatCurrency(amount)}
        </span>
      ),
    },
    {
      title: 'Method',
      dataIndex: 'payment_method',
      key: 'payment_method',
    },
    {
      title: 'Status',
      dataIndex: 'status',
      key: 'status',
      render: (status: string) => (
        <Tag color={status === 'completed' ? 'green' : 'orange'}>
          {status}
        </Tag>
      ),
    },
  ]

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 24 }}>
      <div>
        <Title level={2} style={{ margin: 0, marginBottom: 8 }}>Dashboard</Title>
        <Text type="secondary">Overview of your company's financial status</Text>
      </div>

      {/* Stats Cards */}
      <Row gutter={[16, 16]}>
        <Col xs={24} sm={12} lg={6}>
          <Card>
            <Statistic
              title="Opening Balance"
              value={stats?.opening_balance || 0}
              formatter={(value) => formatCurrency(value as number)}
              prefix={<WalletOutlined />}
            />
          </Card>
        </Col>

        <Col xs={24} sm={12} lg={6}>
          <Card>
            <Statistic
              title="Total Income"
              value={stats?.total_income || 0}
              formatter={(value) => formatCurrency(value as number)}
              valueStyle={{ color: '#52c41a' }}
              prefix={<ArrowUpOutlined />}
            />
          </Card>
        </Col>

        <Col xs={24} sm={12} lg={6}>
          <Card>
            <Statistic
              title="Total Expense"
              value={stats?.total_expense || 0}
              formatter={(value) => formatCurrency(value as number)}
              valueStyle={{ color: '#ff4d4f' }}
              prefix={<ArrowDownOutlined />}
            />
          </Card>
        </Col>

        <Col xs={24} sm={12} lg={6}>
          <Card>
            <Statistic
              title="Net Balance"
              value={stats?.net_balance || 0}
              formatter={(value) => formatCurrency(value as number)}
              valueStyle={{ color: (stats?.net_balance || 0) >= 0 ? '#52c41a' : '#ff4d4f' }}
              prefix={<WalletOutlined />}
            />
          </Card>
        </Col>
      </Row>

      {/* Chart */}
      {Array.isArray(chartData) && chartData.length > 0 && (
        <Card>
          <Title level={4} style={{ margin: '0 0 24px 0' }}>
            Monthly Income vs Expenses
          </Title>
          <ResponsiveContainer width="100%" height={400}>
            <BarChart data={chartData}>
              <CartesianGrid strokeDasharray="3 3" />
              <XAxis dataKey="month" />
              <YAxis />
              <Tooltip />
              <Legend />
              <Bar dataKey="income" fill="#52c41a" />
              <Bar dataKey="expense" fill="#ff4d4f" />
            </BarChart>
          </ResponsiveContainer>
        </Card>
      )}

      {/* Recent Transactions */}
      <Card>
        <Title level={4} style={{ margin: '0 0 24px 0' }}>
          Recent Transactions
        </Title>
        <Table
          columns={columns}
          dataSource={transactions.length === 0 ? [] : transactions}
          rowKey="id"
          pagination={false}
          locale={{
            emptyText: <Empty description="No transactions yet" />,
          }}
        />
      </Card>
    </div>
  )
}
