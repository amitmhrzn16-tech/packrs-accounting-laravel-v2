import { useEffect, useState } from 'react';
import api from '@/lib/api';

interface MyFeaturesResponse {
  modules: Record<string, string[]>;
  is_super_admin: boolean;
}

export type ModuleAction = 'view' | 'add' | 'edit' | 'delete' | 'approve' | 'comments';

export function useCompanyFeatures(companyId: string | undefined) {
  const [modules, setModules] = useState<Record<string, string[]> | null>(null);
  const [isSuperAdmin, setIsSuperAdmin] = useState(false);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    if (!companyId) {
      setModules(null);
      setLoading(false);
      return;
    }
    let cancelled = false;
    setLoading(true);
    api
      .get<MyFeaturesResponse>(`/companies/${companyId}/my-features`)
      .then((res) => {
        if (cancelled) return;
        setModules(res.data.modules ?? {});
        setIsSuperAdmin(res.data.is_super_admin);
      })
      .catch(() => {
        if (cancelled) return;
        setModules({});
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  function can(module: string, action: ModuleAction = 'view'): boolean {
    if (isSuperAdmin) return true;
    if (!modules) return false;
    const acts = modules[module];
    return Array.isArray(acts) && acts.includes(action);
  }

  // Back-compat for callers using `has(key)` — treats it as `view`.
  function has(module: string): boolean {
    return can(module, 'view');
  }

  return { modules, isSuperAdmin, loading, can, has };
}
