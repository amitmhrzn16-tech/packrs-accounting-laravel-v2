import { useEffect, useMemo, useState } from 'react';
import api from '@/lib/api';

export interface PaymentMethodOption {
  id: number;
  key: string;
  label: string;
  is_active: boolean;
  opening_balance?: number;
}

const cache = new Map<string, PaymentMethodOption[]>();
const inflight = new Map<string, Promise<PaymentMethodOption[]>>();

async function fetchMethods(companyId: string): Promise<PaymentMethodOption[]> {
  if (cache.has(companyId)) return cache.get(companyId)!;
  if (inflight.has(companyId)) return inflight.get(companyId)!;

  const promise = api
    .get(`/companies/${companyId}/payment-methods`)
    .then((res) => {
      const raw = res.data?.data ?? res.data ?? [];
      const list: PaymentMethodOption[] = Array.isArray(raw) ? raw : [];
      cache.set(companyId, list);
      inflight.delete(companyId);
      return list;
    })
    .catch((err) => {
      inflight.delete(companyId);
      throw err;
    });

  inflight.set(companyId, promise);
  return promise;
}

/**
 * Hook to read the company's configured payment methods. Caches in-memory
 * for the page lifetime so multiple components on a page don't re-fetch.
 */
export function usePaymentMethods(companyId: string | undefined) {
  const [methods, setMethods] = useState<PaymentMethodOption[]>(
    companyId ? cache.get(companyId) ?? [] : [],
  );
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    setLoading(true);
    fetchMethods(companyId)
      .then((list) => {
        if (!cancelled) setMethods(list);
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [companyId]);

  const active = useMemo(() => methods.filter((m) => m.is_active !== false), [methods]);

  /**
   * Resolve a stored payment-method key to its live Settings label. Falls back
   * to a title-cased key for legacy/unknown values (e.g. 'rider_collection').
   * Use this everywhere a raw `payment_method` string would otherwise render,
   * so renaming a method in Settings reflects across all modules.
   */
  const labelFor = useMemo(() => {
    const map = new Map(methods.map((m) => [m.key, m.label]));
    return (key?: string | null): string => {
      if (!key) return '—';
      return map.get(key) ?? key.charAt(0).toUpperCase() + key.slice(1).replace(/_/g, ' ');
    };
  }, [methods]);

  function refresh() {
    if (!companyId) return Promise.resolve([] as PaymentMethodOption[]);
    cache.delete(companyId);
    return fetchMethods(companyId).then((list) => {
      setMethods(list);
      return list;
    });
  }

  return { methods, active, loading, refresh, labelFor };
}
