import { ReactNode } from 'react';
import { LineFigure } from '@/components/ui/line-figure';

interface AuthLayoutProps {
  title: string;
  subtitle?: string;
  children: ReactNode;
}

export default function AuthLayout({ title, subtitle, children }: AuthLayoutProps) {
  return (
    <div className="flex min-h-[100svh] flex-col lg:flex-row">
      {/* Left panel — Branding (hidden on small screens) */}
      <div className="auth-left-panel relative hidden w-1/2 overflow-hidden bg-[#2f27a8] lg:flex">
        <div className="relative z-10 flex w-full flex-col justify-center px-16 text-white">
          <div className="mb-8 flex items-center gap-3">
            <div className="flex h-12 w-12 items-center justify-center rounded-lg border border-white/40">
              <span className="text-xl font-bold">P</span>
            </div>
            <div>
              <h2 className="text-2xl font-bold">Packrs Accounting</h2>
              <p className="text-sm text-white/75">
                Complete financial management
              </p>
            </div>
          </div>
          <h1 className="mb-4 text-4xl font-bold leading-tight">
            Manage your business finances with confidence
          </h1>
          <p className="text-lg text-white/80">
            Track income, expenses, payroll, and more, all in one place.
          </p>
          <LineFigure className="on-brand mt-12 h-64 self-start text-white/50" surface="#2f27a8" />
        </div>
      </div>

      {/* Right panel — Form */}
      <div className="flex w-full flex-1 items-center justify-center bg-canvas px-4 py-8 sm:px-6 sm:py-12 lg:w-1/2">
        <div className="w-full max-w-md space-y-5 sm:space-y-6">
          <div className="auth-mobile-brand text-center lg:hidden">
            <div className="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-lg bg-primary text-primary-foreground">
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
