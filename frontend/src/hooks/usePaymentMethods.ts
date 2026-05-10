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

async function fetchMethods(cacheKey: string, url: string): Promise<PaymentMethodOption[]> {
  if (cache.has(cacheKey)) return cache.get(cacheKey)!;
  if (inflight.has(cacheKey)) return inflight.get(cacheKey)!;

  const promise = api
    .get(url)
    .then((res) => {
      const raw = res.data?.data ?? res.data ?? [];
      const list: PaymentMethodOption[] = Array.isArray(raw) ? raw : [];
      cache.set(cacheKey, list);
      inflight.delete(cacheKey);
      return list;
    })
    .catch((err) => {
      inflight.delete(cacheKey);
      throw err;
    });

  inflight.set(cacheKey, promise);
  return promise;
}

interface Options {
  /**
   * Override the endpoint. Riders authenticate via the staff guard and
   * cannot hit `/companies/{id}/payment-methods`, so they pass
   * `/rider/payment-methods` instead. The cache key is keyed off the URL
   * so admin and rider responses don't collide.
   */
  url?: string;
}

/**
 * Hook to read the company's configured payment methods. Caches in-memory
 * for the page lifetime so multiple components on a page don't re-fetch.
 */
export function usePaymentMethods(companyId: string | undefined, options: Options = {}) {
  const url = options.url ?? (companyId ? `/companies/${companyId}/payment-methods` : '');
  const cacheKey = url;
  const [methods, setMethods] = useState<PaymentMethodOption[]>(
    cacheKey ? cache.get(cacheKey) ?? [] : [],
  );
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (!cacheKey) return;
    let cancelled = false;
    setLoading(true);
    fetchMethods(cacheKey, url)
      .then((list) => {
        if (!cancelled) setMethods(list);
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [cacheKey, url]);

  const active = useMemo(() => methods.filter((m) => m.is_active !== false), [methods]);

  function refresh() {
    if (!cacheKey) return Promise.resolve([] as PaymentMethodOption[]);
    cache.delete(cacheKey);
    return fetchMethods(cacheKey, url).then((list) => {
      setMethods(list);
      return list;
    });
  }

  return { methods, active, loading, refresh };
}
