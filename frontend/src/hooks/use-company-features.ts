import { useEffect, useState } from 'react';
import api from '@/lib/api';

interface MyFeaturesResponse {
  modules: Record<string, string[]>;
  is_super_admin: boolean;
  /** Their role in THIS company, which is what decides approval rights. */
  company_role?: string | null;
}

/**
 * The six universal actions, plus the ones that exist on a single module.
 * `verify` is the middle link of the expense-voucher chain and is deliberately
 * not universal — see CompanyFeature::MODULE_EXTRA_ACTIONS.
 */
export type ModuleAction =
  | 'view'
  | 'add'
  | 'edit'
  | 'delete'
  | 'approve'
  | 'comments'
  | 'verify';

export function useCompanyFeatures(companyId: string | undefined) {
  const [modules, setModules] = useState<Record<string, string[]> | null>(null);
  const [isSuperAdmin, setIsSuperAdmin] = useState(false);
  const [companyRole, setCompanyRole] = useState<string | null>(null);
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
        setCompanyRole(res.data.company_role ?? null);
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

  /**
   * May this person approve entries in this company?
   *
   * The role here, not the global one. A vendor's portal login is `viewer`
   * globally — outside their own portal a vendor is nobody — and
   * `company_admin` on the company they run. Asking the global role disabled
   * the button for the admin of those books.
   */
  function canApproveHere(): boolean {
    return isSuperAdmin || ['company_admin', 'accountant'].includes(companyRole ?? '');
  }

  /** Advances need admin sign-off — company_admin only, no accountant. */
  function canApproveAdvancesHere(): boolean {
    return isSuperAdmin || companyRole === 'company_admin';
  }

  return {
    modules, isSuperAdmin, companyRole, loading, can, has,
    canApproveHere, canApproveAdvancesHere,
  };
}
