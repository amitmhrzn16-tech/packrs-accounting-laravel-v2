import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { ArrowRight, Eye, EyeOff, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { useAuth } from '@/contexts/AuthContext';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { backupCodesLeftWords, refusalWords, type SecondFactor } from '@/lib/twoFactor';
import AuthLayout from './AuthLayout';
import LoginCodeStep from './LoginCodeStep';

export default function LoginPage() {
  const navigate = useNavigate();
  const { login } = useAuth();

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [isLoading, setIsLoading] = useState(false);
  const [askingForCode, setAskingForCode] = useState(false);
  const [codeError, setCodeError] = useState('');

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setIsLoading(true);
    try {
      await login(email, password);
      navigate('/dashboard');
    } catch (err: any) {
      if (err?.two_factor_required) {
        setCodeError('');
        setAskingForCode(true);
        return;
      }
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

  async function handleCode(factor: SecondFactor): Promise<boolean> {
    setIsLoading(true);
    setCodeError('');
    try {
      const left = await login(email, password, factor);
      const words = backupCodesLeftWords(left);
      if (words) toast.warning(words, { duration: 10000 });
      navigate('/dashboard');
      return true;
    } catch (err) {
      setCodeError(refusalWords(err, 'Could not sign in. Please try again.'));
      return false;
    } finally {
      setIsLoading(false);
    }
  }

  if (askingForCode) {
    return (
      <AuthLayout title="Enter your code" subtitle="Open Google Authenticator on your phone and type the code for Packrs Accounting">
        <LoginCodeStep
          busy={isLoading}
          error={codeError}
          onSubmit={handleCode}
          onBack={() => {
            setAskingForCode(false);
            setPassword('');
          }}
        />
      </AuthLayout>
    );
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
              className="absolute right-0.5 top-1/2 flex h-10 w-10 sm:h-9 sm:w-9 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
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

      <p className="text-center text-sm text-muted-foreground">
        Don&apos;t have an account?{' '}
        <Link to="/register" className="font-medium text-primary hover:underline">
          Create one
        </Link>
      </p>
    </AuthLayout>
  );
}
