import { useEffect, useState } from 'react';
import { useParams, Outlet } from 'react-router-dom';
import api from '@/lib/api';
import { useAuth } from '@/contexts/AuthContext';
import { Sidebar } from './Sidebar';
import { MainContent } from './MainContent';
import { PinGate } from '@/components/pin/PinGate';
import NotificationBell from '@/components/NotificationBell';
import ChatWidget from '@/components/ChatWidget';

export default function DashboardLayout() {
  const { companyId } = useParams();
  const { user } = useAuth();
  const [companyName, setCompanyName] = useState<string | undefined>(undefined);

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
      })
      .catch(() => {
        if (!cancelled) setCompanyName(undefined);
      });
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  const content = (
    <div className="flex min-h-screen bg-background">
      <Sidebar companyId={companyId} companyName={companyName} />
      <MainContent>
        <div className="sticky top-0 z-30 flex h-14 items-center justify-end gap-2 border-b bg-card/80 px-6 backdrop-blur">
          <NotificationBell />
        </div>
        <div className="p-6">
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
