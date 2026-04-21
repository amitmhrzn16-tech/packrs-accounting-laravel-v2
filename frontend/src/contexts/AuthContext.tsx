import { createContext, useContext, useState, useEffect, ReactNode } from 'react';
import { useNavigate } from 'react-router-dom';
import api, { ensureCsrf } from '@/lib/api';

interface User {
  id: string;
  name: string;
  email: string;
  role: string;
  two_factor_enabled?: boolean;
  must_change_password?: boolean;
}

interface AuthContextType {
  user: User | null;
  token: string | null; // always null now (cookie auth); kept for back-compat with existing callers
  loading: boolean;
  login: (email: string, password: string, totp_code?: string) => Promise<void>;
  register: (name: string, email: string, password: string) => Promise<void>;
  logout: () => void;
  updateUser: (user: User) => void;
}

const AuthContext = createContext<AuthContextType | undefined>(undefined);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [loading, setLoading] = useState(true);
  const navigate = useNavigate();

  // Boot: ask the server who we are. A 401 here is expected when logged-out —
  // it must not redirect on the /login page itself. api.ts handles that gate.
  useEffect(() => {
    (async () => {
      try {
        const res = await api.get('/auth/me');
        setUser(res.data);
        localStorage.setItem('user', JSON.stringify(res.data));
      } catch {
        localStorage.removeItem('user');
      } finally {
        setLoading(false);
      }
    })();
  }, []);

  const login = async (email: string, password: string, totp_code?: string) => {
    await ensureCsrf();
    const res = await api.post('/auth/login', { email, password, totp_code });
    if (res.status === 202 && res.data?.two_factor_required) {
      const err: any = new Error('two_factor_required');
      err.two_factor_required = true;
      throw err;
    }
    setUser(res.data);
    localStorage.setItem('user', JSON.stringify(res.data));
  };

  const register = async (name: string, email: string, password: string) => {
    await ensureCsrf();
    const res = await api.post('/auth/register', {
      name,
      email,
      password,
      password_confirmation: password,
    });
    setUser(res.data);
    localStorage.setItem('user', JSON.stringify(res.data));
  };

  const logout = () => {
    api.post('/auth/logout').catch(() => {});
    localStorage.removeItem('user');
    setUser(null);
    navigate('/login');
  };

  const updateUser = (userData: User) => {
    setUser(userData);
    localStorage.setItem('user', JSON.stringify(userData));
  };

  return (
    <AuthContext.Provider value={{ user, token: null, loading, login, register, logout, updateUser }}>
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth() {
  const context = useContext(AuthContext);
  if (!context) throw new Error('useAuth must be used within AuthProvider');
  return context;
}

/**
 * Only super_admin, company_admin, and accountant roles can approve
 * income / expense / daily cash / cod cashout entries.
 */
export function useCanApprove(): boolean {
  const { user } = useAuth();
  if (!user) return false;
  return ['super_admin', 'company_admin', 'accountant'].includes(user.role);
}

/**
 * Advances require admin sign-off — only super_admin and company_admin.
 */
export function useCanApproveAdvances(): boolean {
  const { user } = useAuth();
  if (!user) return false;
  return ['super_admin', 'company_admin'].includes(user.role);
}
