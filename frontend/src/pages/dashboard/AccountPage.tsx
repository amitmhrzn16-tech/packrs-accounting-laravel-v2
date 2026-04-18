import React, { useState } from 'react'
import { useAuth } from '@/contexts/AuthContext'
import api from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Badge } from '@/components/ui/badge'
import { AlertCircle, Loader2, Check } from 'lucide-react'

export default function AccountPage() {
  const { user } = useAuth()
  const [isChangingPassword, setIsChangingPassword] = useState(false)
  const [passwordError, setPasswordError] = useState<string | null>(null)
  const [passwordSuccess, setPasswordSuccess] = useState(false)
  const [isLoading, setIsLoading] = useState(false)

  const [passwordForm, setPasswordForm] = useState({
    current_password: '',
    new_password: '',
    new_password_confirmation: '',
  })

  const roleColors: Record<string, string> = {
    super_admin: 'bg-red-100 text-red-800',
    company_admin: 'bg-blue-100 text-blue-800',
    accountant: 'bg-green-100 text-green-800',
    viewer: 'bg-gray-100 text-gray-800',
  }

  const handlePasswordChange = async (e: React.FormEvent) => {
    e.preventDefault()
    setPasswordError(null)
    setPasswordSuccess(false)

    // Validation
    if (!passwordForm.current_password) {
      setPasswordError('Current password is required')
      return
    }
    if (!passwordForm.new_password) {
      setPasswordError('New password is required')
      return
    }
    if (passwordForm.new_password.length < 8) {
      setPasswordError('New password must be at least 8 characters')
      return
    }
    if (passwordForm.new_password !== passwordForm.new_password_confirmation) {
      setPasswordError('Passwords do not match')
      return
    }

    try {
      setIsLoading(true)
      await api.post('/auth/change-password', {
        current_password: passwordForm.current_password,
        new_password: passwordForm.new_password,
        new_password_confirmation: passwordForm.new_password_confirmation,
      })
      setPasswordSuccess(true)
      setPasswordForm({
        current_password: '',
        new_password: '',
        new_password_confirmation: '',
      })
      setTimeout(() => setPasswordSuccess(false), 3000)
    } catch (err: any) {
      setPasswordError(
        err.response?.data?.message ||
        'Failed to change password. Please try again.'
      )
    } finally {
      setIsLoading(false)
    }
  }

  return (
    <div className="max-w-2xl space-y-6">
      <div>
        <h1 className="text-3xl font-bold text-gray-900">Account Settings</h1>
        <p className="text-gray-600 mt-1">
          Manage your profile and security settings
        </p>
      </div>

      {/* Profile Information */}
      <Card className="p-6">
        <h2 className="text-lg font-semibold text-gray-900 mb-6">
          Profile Information
        </h2>

        <div className="space-y-4">
          <div>
            <Label className="text-sm font-medium text-gray-600">Name</Label>
            <div className="mt-1 text-lg text-gray-900 font-medium">
              {user?.name}
            </div>
          </div>

          <div>
            <Label className="text-sm font-medium text-gray-600">Email</Label>
            <div className="mt-1 text-lg text-gray-900 font-medium">
              {user?.email}
            </div>
          </div>

          <div>
            <Label className="text-sm font-medium text-gray-600">Role</Label>
            <div className="mt-1">
              <Badge className={roleColors[user?.role || 'viewer']}>
                {user?.role?.replace('_', ' ').toUpperCase()}
              </Badge>
            </div>
          </div>
        </div>
      </Card>

      {/* Change Password */}
      <Card className="p-6">
        <h2 className="text-lg font-semibold text-gray-900 mb-6">
          Change Password
        </h2>

        <form onSubmit={handlePasswordChange} className="space-y-4">
          {passwordError && (
            <div className="p-4 bg-red-50 border border-red-200 rounded-lg text-sm text-red-700 flex items-start gap-3">
              <AlertCircle className="w-5 h-5 flex-shrink-0 mt-0.5" />
              <span>{passwordError}</span>
            </div>
          )}

          {passwordSuccess && (
            <div className="p-4 bg-green-50 border border-green-200 rounded-lg text-sm text-green-700 flex items-start gap-3">
              <Check className="w-5 h-5 flex-shrink-0 mt-0.5" />
              <span>Password changed successfully</span>
            </div>
          )}

          <div>
            <Label htmlFor="current_password">Current Password</Label>
            <Input
              id="current_password"
              type="password"
              value={passwordForm.current_password}
              onChange={(e) =>
                setPasswordForm({
                  ...passwordForm,
                  current_password: e.target.value,
                })
              }
              disabled={isLoading}
              className="mt-1"
            />
          </div>

          <div>
            <Label htmlFor="new_password">New Password</Label>
            <Input
              id="new_password"
              type="password"
              value={passwordForm.new_password}
              onChange={(e) =>
                setPasswordForm({
                  ...passwordForm,
                  new_password: e.target.value,
                })
              }
              disabled={isLoading}
              className="mt-1"
              placeholder="At least 8 characters"
            />
          </div>

          <div>
            <Label htmlFor="confirm_password">Confirm New Password</Label>
            <Input
              id="confirm_password"
              type="password"
              value={passwordForm.new_password_confirmation}
              onChange={(e) =>
                setPasswordForm({
                  ...passwordForm,
                  new_password_confirmation: e.target.value,
                })
              }
              disabled={isLoading}
              className="mt-1"
            />
          </div>

          <div className="pt-4">
            <Button type="submit" disabled={isLoading}>
              {isLoading ? (
                <>
                  <Loader2 className="w-4 h-4 mr-2 animate-spin" />
                  Updating...
                </>
              ) : (
                'Change Password'
              )}
            </Button>
          </div>
        </form>
      </Card>
    </div>
  )
}
