import { createContext, useContext, useState, useEffect, ReactNode } from 'react';
import { useNavigate } from 'react-router-dom';
import api, { ensureCsrf, isTokenMode, setAuthToken } from '@/lib/api';
import { forgetTracking } from '@/lib/riderTracking';
import { isLockedOut, mayBeRider, type SecondFactor } from '@/lib/twoFactor';

// Native builds authenticate with a Bearer token instead of the SPA cookie;
// the backend mints one only when login is sent a `device_name`.
const DEVICE_NAME = 'Packrs Mobile';

interface User {
  id: string;
  name: string;
  email: string;
  role: string;
  two_factor_enabled?: boolean;
  must_change_password?: boolean;
  is_staff_account?: boolean;
  company_id?: string;
}

interface AuthContextType {
  user: User | null;
  token: string | null; // always null now (cookie auth); kept for back-compat with existing callers
  loading: boolean;
  /**
   * Throws an error with `two_factor_required` when the password was right and
   * a second factor is wanted; call again with it. Answers with how many backup
   * codes are left when one was just used.
   */
  login: (email: string, password: string, secondFactor?: SecondFactor) => Promise<number | undefined>;
  register: (name: string, email: string, password: string) => Promise<void>;
  logout: () => void;
  updateUser: (user: User) => void;
}

const AuthContext = createContext<AuthContextType | undefined>(undefined);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [loading, setLoading] = useState(true);
  const navigate = useNavigate();

  // Boot: ask the server who we are. Try user session first, fall back to staff
  // (rider) session. A 401 from both is expected when fully logged out, so
  // these probes opt out of the global redirect.
  useEffect(() => {
    (async () => {
      try {
        const res = await api.get('/auth/me', { _skipAuthRedirect: true } as any);
        setUser(res.data);
        localStorage.setItem('user', JSON.stringify(res.data));
      } catch {
        try {
          const staffRes = await api.get('/auth/staff/me', { _skipAuthRedirect: true } as any);
          setUser(staffRes.data);
          localStorage.setItem('user', JSON.stringify(staffRes.data));
        } catch {
          localStorage.removeItem('user');
        }
      } finally {
        setLoading(false);
      }
    })();
  }, []);

  const login = async (email: string, password: string, secondFactor?: SecondFactor) => {
    await ensureCsrf();
    let refused: unknown;
    // Try the regular user login first; if creds don't match a User row,
    // fall back to the Staff (rider) login endpoint. The first attempt
    // skips the global 401 redirect (we expect it to fail for staff) and
    // surfaces 429 messages with their actual retry hint.
    try {
      const res = await api.post(
        '/auth/login',
        { email, password, ...secondFactor, ...(isTokenMode ? { device_name: DEVICE_NAME } : {}) },
        { _skipAuthRedirect: true } as any,
      );
      if (res.status === 202 && res.data?.two_factor_required) {
        const err: any = new Error('two_factor_required');
        err.two_factor_required = true;
        throw err;
      }
      if (isTokenMode && res.data?.token) setAuthToken(res.data.token);
      const { recovery_codes_left, ...signedIn } = res.data;
      setUser(signedIn);
      localStorage.setItem('user', JSON.stringify(signedIn));
      return recovery_codes_left as number | undefined;
    } catch (err: any) {
      if (err?.two_factor_required) throw err;
      // Only fall through where the riders' list could still know them.
      if (!mayBeRider(err?.response?.status, secondFactor)) throw err;
      refused = err;
    }

    const res = await api
      .post(
        '/auth/staff/login',
        { email, password, ...(isTokenMode ? { device_name: DEVICE_NAME } : {}) },
        { _skipAuthRedirect: true } as any,
      )
      .catch((err) => {
        throw isLockedOut(refused) ? refused : err;
      });
    if (isTokenMode && res.data?.token) setAuthToken(res.data.token);
    setUser(res.data);
    localStorage.setItem('user', JSON.stringify(res.data));
    return undefined;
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
    const path = user?.is_staff_account ? '/auth/staff/logout' : '/auth/logout';
    // A rider's phone stops sharing their location the moment they sign out,
    // and keeps nothing of theirs for the next person to sign in on it.
    if (user?.is_staff_account) void forgetTracking();
    api.post(path).catch(() => {});
    if (isTokenMode) setAuthToken(null);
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
 * @deprecated Reads the GLOBAL role, which answers the wrong question.
 *
 * Approval is about the company being approved in. A vendor's portal login is
 * `viewer` globally — outside their own portal a vendor is nobody — and
 * `company_admin` on the books they run, so this disabled the button for the
 * only person entitled to press it.
 *
 * Use `useCompanyFeatures(companyId).canApproveHere()`, which mirrors the
 * server's own check.
 */
export function useCanApprove(): boolean {
  const { user } = useAuth();
  if (!user) return false;
  return ['super_admin', 'company_admin', 'accountant'].includes(user.role);
}

/**
 * Advances require admin sign-off — only super_admin and company_admin.
 */
/** @deprecated Global role — use `useCompanyFeatures(companyId).canApproveAdvancesHere()`. */
export function useCanApproveAdvances(): boolean {
  const { user } = useAuth();
  if (!user) return false;
  return ['super_admin', 'company_admin'].includes(user.role);
}
