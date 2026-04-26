import { useCallback, useEffect, useState } from 'react';
import api from '@/lib/api';

export interface UsePaginatedFetchOptions {
  initialPerPage?: number;
}

export interface UsePaginatedFetchResult<T> {
  rows: T[];
  page: number;
  perPage: number;
  total: number;
  isLoading: boolean;
  setPage: (page: number) => void;
  setPerPage: (perPage: number) => void;
  reload: () => Promise<void>;
}

/**
 * Drive a Laravel-paginated endpoint with explicit per-page navigation.
 * Each render fetches one page; `setPage`/`setPerPage` re-fetch automatically.
 */
export function usePaginatedFetch<T = any>(
  url: string | null,
  params: Record<string, any>,
  opts: UsePaginatedFetchOptions = {},
): UsePaginatedFetchResult<T> {
  const initialPerPage = opts.initialPerPage ?? 20;
  const [rows, setRows] = useState<T[]>([]);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(initialPerPage);
  const [total, setTotal] = useState(0);
  const [isLoading, setIsLoading] = useState(false);

  // Re-stringify so changing filter values triggers a refetch without forcing
  // callers to memoize their params object.
  const paramsKey = JSON.stringify(params);

  const reload = useCallback(async () => {
    if (!url) return;
    setIsLoading(true);
    try {
      const res = await api.get(url, { params: { ...params, page, per_page: perPage } });
      const body = res.data ?? {};
      const data: T[] = Array.isArray(body) ? body : (body.data ?? []);
      setRows(data);
      setTotal(Number(body.total ?? data.length ?? 0));
    } finally {
      setIsLoading(false);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [url, paramsKey, page, perPage]);

  useEffect(() => {
    reload();
  }, [reload]);

  // When filters change, snap back to page 1 so the user isn't stuck on
  // a page that no longer exists in the filtered result set.
  useEffect(() => {
    setPage(1);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [paramsKey, perPage]);

  return { rows, page, perPage, total, isLoading, setPage, setPerPage, reload };
}
