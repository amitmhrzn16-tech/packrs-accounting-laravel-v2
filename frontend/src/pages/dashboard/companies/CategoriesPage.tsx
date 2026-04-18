import React, { useState, useEffect } from 'react'
import { useParams } from 'react-router-dom'
import api from '@/lib/api'
import {
  Card,
  Button,
  Modal,
  Form,
  Input,
  Select,
  Tree,
  Tag,
  Typography,
  Space,
  Popconfirm,
  Tabs,
  Spin,
  Alert,
} from 'antd'
import { PlusOutlined, EditOutlined, DeleteOutlined, FolderOutlined } from '@ant-design/icons'

interface Category {
  id: number
  name: string
  type: 'income' | 'expense'
  parent_id?: number
  children?: Category[]
  key?: string
  title?: string
}

export default function CategoriesPage() {
  const { companyId } = useParams<{ companyId: string }>()
  const [incomeCategories, setIncomeCategories] = useState<Category[]>([])
  const [expenseCategories, setExpenseCategories] = useState<Category[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [isCreating, setIsCreating] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [modalOpen, setModalOpen] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [form] = Form.useForm()

  const [formData, setFormData] = useState({
    name: '',
    type: 'income' as 'income' | 'expense',
    parent_id: '',
  })

  useEffect(() => {
    loadCategories()
  }, [companyId])

  const loadCategories = async () => {
    try {
      setIsLoading(true)
      setError(null)

      const [incomeRes, expenseRes] = await Promise.all([
        api.get(`/companies/${companyId}/categories?type=income`),
        api.get(`/companies/${companyId}/categories?type=expense`),
      ])

      setIncomeCategories(incomeRes.data)
      setExpenseCategories(expenseRes.data)
    } catch (err) {
      setError('Failed to load categories. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsLoading(false)
    }
  }

  const handleCreateCategory = async () => {
    try {
      await form.validateFields()
      setIsCreating(true)
      setError(null)

      const payload: any = {
        name: formData.name,
        type: formData.type,
      }
      if (formData.parent_id) {
        payload.parent_id = parseInt(formData.parent_id)
      }

      if (editingId) {
        await api.put(
          `/companies/${companyId}/categories/${editingId}`,
          payload
        )
      } else {
        await api.post(`/companies/${companyId}/categories`, payload)
      }

      setModalOpen(false)
      setEditingId(null)
      setFormData({ name: '', type: 'income', parent_id: '' })
      form.resetFields()
      await loadCategories()
    } catch (err) {
      setError('Failed to save category. Please try again.')
      console.error('Error:', err)
    } finally {
      setIsCreating(false)
    }
  }

  const handleDelete = async (categoryId: number) => {
    try {
      await api.delete(`/companies/${companyId}/categories/${categoryId}`)
      await loadCategories()
    } catch (err) {
      setError('Failed to delete category. Please try again.')
      console.error('Error:', err)
    }
  }

  const convertToTreeData = (categories: Category[]): any[] => {
    return categories.map((cat) => ({
      key: cat.id.toString(),
      title: cat.name,
      id: cat.id,
      children: cat.children ? convertToTreeData(cat.children) : [],
    }))
  }

  const renderTreeNodeTitle = (nodeData: any, categories: Category[]) => {
    const findCategory = (cats: Category[], id: number): Category | undefined => {
      for (const cat of cats) {
        if (cat.id === id) return cat
        if (cat.children) {
          const found = findCategory(cat.children, id)
          if (found) return found
        }
      }
    }

    const category = formData.type === 'income' ? findCategory(incomeCategories, nodeData.id) : findCategory(expenseCategories, nodeData.id)

    return (
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', width: '100%' }}>
        <span>{nodeData.title}</span>
        <Space>
          <Button
            size="small"
            type="text"
            icon={<EditOutlined />}
            onClick={() => {
              setEditingId(nodeData.id)
              setFormData({
                name: nodeData.title,
                type: formData.type,
                parent_id: '',
              })
              form.setFieldsValue({
                name: nodeData.title,
                type: formData.type,
              })
              setModalOpen(true)
            }}
          />
          <Popconfirm
            title="Delete Category"
            description="Are you sure you want to delete this category?"
            onConfirm={() => handleDelete(nodeData.id)}
            okText="Yes"
            cancelText="No"
          >
            <Button size="small" type="text" danger icon={<DeleteOutlined />} />
          </Popconfirm>
        </Space>
      </div>
    )
  }

  if (isLoading) {
    return (
      <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', minHeight: '100vh' }}>
        <Spin size="large" />
      </div>
    )
  }

  const categories = formData.type === 'income' ? incomeCategories : expenseCategories
  const incomeTreeData = convertToTreeData(incomeCategories)
  const expenseTreeData = convertToTreeData(expenseCategories)

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '24px' }}>
      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start' }}>
        <div>
          <Typography.Title level={1} style={{ margin: '0 0 8px 0' }}>
            Categories
          </Typography.Title>
          <Typography.Text type="secondary">
            Manage income and expense categories
          </Typography.Text>
        </div>
        <Button
          type="primary"
          icon={<PlusOutlined />}
          onClick={() => {
            setEditingId(null)
            setFormData({ name: '', type: 'income', parent_id: '' })
            form.resetFields()
            setModalOpen(true)
          }}
        >
          New Category
        </Button>
      </div>

      {error && (
        <Alert
          message={error}
          type="error"
          closable
          onClose={() => setError(null)}
        />
      )}

      <Modal
        title={editingId ? 'Edit Category' : 'Create Category'}
        open={modalOpen}
        onOk={handleCreateCategory}
        onCancel={() => {
          setModalOpen(false)
          setEditingId(null)
          form.resetFields()
        }}
        confirmLoading={isCreating}
      >
        <Form
          form={form}
          layout="vertical"
          style={{ marginTop: '16px' }}
        >
          <Form.Item
            label="Type"
            name="type"
            rules={[{ required: true, message: 'Please select type' }]}
          >
            <Select
              value={formData.type}
              onChange={(value) => {
                setFormData({ ...formData, type: value, parent_id: '' })
                form.setFieldValue('type', value)
              }}
              disabled={isCreating}
              options={[
                { label: 'Income', value: 'income' },
                { label: 'Expense', value: 'expense' },
              ]}
            />
          </Form.Item>

          <Form.Item
            label="Category Name"
            name="name"
            rules={[{ required: true, message: 'Category name is required' }]}
          >
            <Input
              placeholder="e.g., Delivery Fees"
              value={formData.name}
              onChange={(e) => {
                setFormData({ ...formData, name: e.target.value })
              }}
              disabled={isCreating}
            />
          </Form.Item>

          <Form.Item
            label="Parent Category (Optional)"
            name="parent_id"
          >
            <Select
              placeholder="No parent (top-level)"
              value={formData.parent_id || undefined}
              onChange={(value) => {
                setFormData({ ...formData, parent_id: value || '' })
              }}
              disabled={isCreating}
              allowClear
              options={[
                { label: 'No parent (top-level)', value: '' },
                ...categories.map((cat) => ({
                  label: cat.name,
                  value: cat.id.toString(),
                })),
              ]}
            />
          </Form.Item>
        </Form>
      </Modal>

      <Tabs
        items={[
          {
            key: 'income',
            label: 'Income Categories',
            children: (
              <Card style={{ borderRadius: '8px' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '16px' }}>
                  <FolderOutlined style={{ fontSize: '20px', color: '#52c41a' }} />
                  <Typography.Title level={4} style={{ margin: 0 }}>
                    Income Categories
                  </Typography.Title>
                </div>
                {incomeCategories.length === 0 ? (
                  <Typography.Text type="secondary" style={{ textAlign: 'center', display: 'block', padding: '32px' }}>
                    No income categories yet
                  </Typography.Text>
                ) : (
                  <Tree
                    treeData={incomeTreeData}
                    titleRender={(nodeData: any) => renderTreeNodeTitle(nodeData, incomeCategories)}
                  />
                )}
              </Card>
            ),
          },
          {
            key: 'expense',
            label: 'Expense Categories',
            children: (
              <Card style={{ borderRadius: '8px' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '16px' }}>
                  <FolderOutlined style={{ fontSize: '20px', color: '#ff4d4f' }} />
                  <Typography.Title level={4} style={{ margin: 0 }}>
                    Expense Categories
                  </Typography.Title>
                </div>
                {expenseCategories.length === 0 ? (
                  <Typography.Text type="secondary" style={{ textAlign: 'center', display: 'block', padding: '32px' }}>
                    No expense categories yet
                  </Typography.Text>
                ) : (
                  <Tree
                    treeData={expenseTreeData}
                    titleRender={(nodeData: any) => renderTreeNodeTitle(nodeData, expenseCategories)}
                  />
                )}
              </Card>
            ),
          },
        ]}
        onChange={(key) => {
          setFormData({ ...formData, type: key as 'income' | 'expense', parent_id: '' })
        }}
      />
    </div>
  )
}
