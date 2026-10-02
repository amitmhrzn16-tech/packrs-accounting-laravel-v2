import { useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { ArrowRight, Eye, EyeOff, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { useAuth } from '@/contexts/AuthContext';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { loadSsoConfig, ssoLoginWithDmsUrl } from '@/lib/sso';
import AuthLayout from './AuthLayout';

export default function LoginPage() {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const { login } = useAuth();

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [isLoading, setIsLoading] = useState(false);
  const [dmsConfigured, setDmsConfigured] = useState(false);
  const [dmsLabel, setDmsLabel] = useState('Login via DMS');

  useEffect(() => {
    let cancelled = false;
    loadSsoConfig().then((cfg) => {
      if (cancelled) return;
      setDmsConfigured(cfg.enabled);
      setDmsLabel(cfg.loginLabel);
    });
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    const sso = searchParams.get('sso');
    if (sso === 'failed') {
      toast.error('DMS sign-in failed. Please try again or use email and password.');
    } else if (sso === 'denied') {
      toast.error('DMS sign-in is not available right now.');
    }
  }, [searchParams]);

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setIsLoading(true);
    try {
      await login(email, password);
      navigate('/dashboard');
    } catch (err: any) {
      // Surface the server-provided message — 429 throttle, 422 validation,
      // 503 maintenance, etc. — instead of always saying "invalid credentials".
      const status = err?.response?.status;
      const userMessage = err?.userMessage as string | undefined;
      const serverMessage =
        err?.response?.data?.errors?.email?.[0] ??
        err?.response?.data?.message;
      let msg: string;
      if (userMessage) {
        msg = userMessage;
      } else if (status === 429) {
        const retryAfter = Number(err?.response?.headers?.['retry-after'] ?? 0);
        const wait = retryAfter > 0 ? `${retryAfter} second${retryAfter === 1 ? '' : 's'}` : 'a minute';
        msg = `Too many login attempts. Please wait ${wait} and try again.`;
      } else if (serverMessage) {
        msg = serverMessage;
      } else if (status === 401 || status === 422) {
        msg = 'Invalid email or password.';
      } else if (status >= 500) {
        msg = 'The server is having trouble right now. Please try again in a moment.';
      } else if (err instanceof Error && err.message) {
        msg = err.message;
      } else {
        msg = 'Could not sign in. Please try again.';
      }
      toast.error(msg);
    } finally {
      setIsLoading(false);
    }
  }

  return (
    <AuthLayout title="Welcome back" subtitle="Sign in to your account to continue">
      <form onSubmit={handleSubmit} className="space-y-4" noValidate>
        <div className="space-y-2">
          <Label htmlFor="email">Email</Label>
          <Input
            id="email"
            type="email"
            inputMode="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            placeholder="you@example.com"
            autoComplete="email"
            autoCapitalize="none"
            autoCorrect="off"
            spellCheck={false}
            disabled={isLoading}
            required
            className="h-11 text-base sm:h-10 sm:text-sm"
          />
        </div>
        <div className="space-y-2">
          <div className="flex items-center justify-between">
            <Label htmlFor="password">Password</Label>
            <Link
              to="/forgot-password"
              className="text-xs font-medium text-primary hover:underline"
            >
              Forgot password?
            </Link>
          </div>
          <div className="relative">
            <Input
              id="password"
              type={showPassword ? 'text' : 'password'}
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              autoComplete="current-password"
              autoCapitalize="none"
              autoCorrect="off"
              spellCheck={false}
              disabled={isLoading}
              required
              className="h-11 pr-12 text-base sm:h-10 sm:text-sm"
            />
            <button
              type="button"
              onClick={() => setShowPassword(!showPassword)}
              className="absolute right-2 top-1/2 flex h-9 w-9 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
              tabIndex={-1}
              aria-label={showPassword ? 'Hide password' : 'Show password'}
            >
              {showPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
            </button>
          </div>
        </div>
        <Button type="submit" className="h-11 w-full text-base sm:h-10 sm:text-sm" disabled={isLoading}>
          {isLoading ? (
            <Loader2 className="mr-2 h-4 w-4 animate-spin" />
          ) : (
            <ArrowRight className="mr-2 h-4 w-4" />
          )}
          {isLoading ? 'Signing in...' : 'Sign in'}
        </Button>
      </form>

      {dmsConfigured && (
        <>
          <div className="relative py-1">
            <div className="absolute inset-0 flex items-center">
              <span className="w-full border-t" />
            </div>
            <div className="relative flex justify-center text-xs uppercase">
              <span className="bg-slate-50 px-2 text-muted-foreground">Or</span>
            </div>
          </div>
          <Button
            type="button"
            variant="outline"
            className="h-11 w-full text-base sm:h-10 sm:text-sm"
            disabled={isLoading}
            onClick={() => {
              window.location.href = ssoLoginWithDmsUrl();
            }}
          >
            {dmsLabel}
          </Button>
        </>
      )}

      <p className="text-center text-sm text-muted-foreground">
        Don&apos;t have an account?{' '}
        <Link to="/register" className="font-medium text-primary hover:underline">
          Create one
        </Link>
      </p>
    </AuthLayout>
  );
}
