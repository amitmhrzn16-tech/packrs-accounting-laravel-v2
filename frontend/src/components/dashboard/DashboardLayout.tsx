import { useEffect, useState } from 'react';
import { useParams, Outlet } from 'react-router-dom';
import api from '@/lib/api';
import { Sidebar } from './Sidebar';
import { MainContent } from './MainContent';

export default function DashboardLayout() {
  const { companyId } = useParams();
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

  return (
    <div className="flex min-h-screen bg-background">
      <Sidebar companyId={companyId} companyName={companyName} />
      <MainContent>
        <div className="p-6">
          <Outlet />
        </div>
      </MainContent>
    </div>
  );
}
