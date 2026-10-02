import { useEffect, useState } from 'react';
import { useParams, useLocation, useNavigate, Outlet } from 'react-router-dom';
import { Menu } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { useAuth } from '@/contexts/AuthContext';
import { Sidebar } from './Sidebar';
import { MainContent } from './MainContent';
import { PinGate } from '@/components/pin/PinGate';
import NotificationBell from '@/components/NotificationBell';
import ChatWidget from '@/components/ChatWidget';

export default function DashboardLayout() {
  const { companyId } = useParams();
  const { pathname, search } = useLocation();
  const navigate = useNavigate();
  const { user } = useAuth();
  const [companyName, setCompanyName] = useState<string | undefined>(undefined);
  const [vendorLabel, setVendorLabel] = useState<string | undefined>(undefined);
  const [isVendorPortal, setIsVendorPortal] = useState(false);
  const [mobileOpen, setMobileOpen] = useState(false);

  // Close the mobile drawer whenever the route changes.
  useEffect(() => {
    setMobileOpen(false);
  }, [pathname]);

  // SSO web login finishes on /sso/login and redirects here with ?sso=ok.
  useEffect(() => {
    const params = new URLSearchParams(search);
    if (params.get('sso') !== 'ok') return;
    toast.success('Logged in successfully');
    params.delete('sso');
    const next = params.toString();
    navigate({ pathname, search: next ? `?${next}` : '' }, { replace: true });
  }, [search, pathname, navigate]);

  useEffect(() => {
    if (!companyId) {
      setCompanyName(undefined);
      return;
    }
    let cancelled = false;
    api
      .get(`/companies/${companyId}`)
      .then((res) => {
        if (cancelled) return;
        const data = res.data?.data ?? res.data;
        setCompanyName(data?.name);
        setVendorLabel(data?.vendor_label || undefined);
        setIsVendorPortal(Boolean(data?.is_vendor_portal));
      })
      .catch(() => {
        if (!cancelled) {
          setCompanyName(undefined);
          setVendorLabel(undefined);
          setIsVendorPortal(false);
        }
      });
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  const content = (
    <div className="flex min-h-screen bg-background">
      <Sidebar
        companyId={companyId}
        companyName={companyName}
        vendorLabel={vendorLabel}
        isVendorPortal={isVendorPortal}
        mobileOpen={mobileOpen}
        onClose={() => setMobileOpen(false)}
      />
      {/* Backdrop behind the mobile drawer */}
      {mobileOpen && (
        <div
          className="fixed inset-0 z-30 bg-black/40 lg:hidden"
          aria-hidden="true"
          onClick={() => setMobileOpen(false)}
        />
      )}
      <MainContent>
        <div className="sticky top-0 z-20 flex h-14 items-center gap-2 border-b bg-card/80 px-4 backdrop-blur sm:px-6">
          <button
            type="button"
            onClick={() => setMobileOpen(true)}
            className="-ml-1 rounded-md p-2 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground lg:hidden"
            aria-label="Open menu"
          >
            <Menu className="h-5 w-5" />
          </button>
          <div className="flex-1" />
          <NotificationBell />
        </div>
        {/* pb-24 keeps the last row (e.g. pagination) clear of the floating chat FAB */}
        <div className="p-4 pb-24 sm:p-6 sm:pb-24">
          <Outlet />
        </div>
      </MainContent>
      <ChatWidget />
    </div>
  );

  if (companyId) {
    return (
      <PinGate companyId={companyId} companyName={companyName} userName={user?.name}>
        {content}
      </PinGate>
    );
  }

  return content;
}
