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
    // Drop the previous company's grants while the new ones are in flight, so
    // `modules === null` reliably means "nothing known yet" — callers that key
    // off it (e.g. the dashboard's data load) would otherwise act on the
    // permissions of the company the user just switched away from.
    setModules(null);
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

  /**
   * A module must be present in the payload before anything is allowed —
   * super admins included. The server omits modules the company has switched
   * off in Settings → Modules, so short-circuiting on isSuperAdmin here would
   * put disabled modules back in the sidebar for exactly the people most
   * likely to be looking at it.
   *
   * Super admins still bypass the per-action grants: for any module they can
   * see, every action is theirs.
   */
  function can(module: string, action: ModuleAction = 'view'): boolean {
    if (!modules) return false;
    const acts = modules[module];
    if (!Array.isArray(acts)) return false;
    return isSuperAdmin || acts.includes(action);
  }

  // Back-compat for callers using `has(key)` — treats it as `view`.
  function has(module: string): boolean {
    return can(module, 'view');
  }

  return { modules, isSuperAdmin, loading, can, has };
}
