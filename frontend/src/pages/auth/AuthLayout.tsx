import { ReactNode } from 'react';

interface AuthLayoutProps {
  title: string;
  subtitle?: string;
  children: ReactNode;
}

export default function AuthLayout({ title, subtitle, children }: AuthLayoutProps) {
  return (
    <div className="flex min-h-[100svh] flex-col lg:flex-row">
      {/* Left panel — Branding (hidden on small screens) */}
      <div className="auth-left-panel relative hidden w-1/2 overflow-hidden bg-gradient-to-br from-indigo-600 via-indigo-500 to-violet-700 lg:flex">
        <div className="absolute left-10 top-20 h-72 w-72 rounded-full bg-white/10 blur-3xl" />
        <div className="absolute bottom-20 right-10 h-96 w-96 rounded-full bg-violet-300/10 blur-3xl" />
        <div
          className="absolute inset-0 opacity-5"
          style={{
            backgroundImage:
              'radial-gradient(circle at 1px 1px, white 1px, transparent 0)',
            backgroundSize: '40px 40px',
          }}
        />
        <div className="relative z-10 flex w-full flex-col justify-center px-16 text-white">
          <div className="mb-8 flex items-center gap-3">
            <div className="flex h-12 w-12 items-center justify-center rounded-xl bg-white/20 backdrop-blur">
              <span className="text-xl font-bold">P</span>
            </div>
            <div>
              <h2 className="text-2xl font-bold">Packrs Accounting</h2>
              <p className="text-xs uppercase tracking-wider text-white/70">
                Complete financial management
              </p>
            </div>
          </div>
          <h1 className="mb-4 text-4xl font-bold leading-tight">
            Manage your business finances with confidence
          </h1>
          <p className="text-lg text-white/80">
            Track income, expenses, payroll, and more — all in one place.
          </p>
        </div>
      </div>

      {/* Right panel — Form */}
      <div className="flex w-full flex-1 items-center justify-center bg-slate-50 px-4 py-8 sm:px-6 sm:py-12 lg:w-1/2">
        <div className="w-full max-w-md space-y-5 sm:space-y-6">
          <div className="auth-mobile-brand text-center lg:hidden">
            <div className="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-xl bg-gradient-to-br from-indigo-600 to-violet-700 text-white">
              <span className="text-lg font-bold">P</span>
            </div>
            <h2 className="text-lg font-bold sm:text-xl">Packrs Accounting</h2>
          </div>

          <div>
            <h1 className="text-xl font-bold sm:text-2xl">{title}</h1>
            {subtitle && <p className="mt-1 text-sm text-muted-foreground">{subtitle}</p>}
          </div>

          {children}
        </div>
      </div>
    </div>
  );
}
