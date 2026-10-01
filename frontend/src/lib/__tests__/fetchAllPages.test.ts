import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * fetchAllPages feeds nearly every screen in the app, and the ways it can go
 * wrong are all silent: a page dropped, rows out of order, a queue that never
 * ends. It used to walk pages strictly in series — thirty round trips waiting
 * on each other for a company with three thousand expenses — which is why
 * those screens stayed slow after the date windows and indexes went in.
 *
 * These cover the behaviour that must survive making it concurrent.
 */

const get = vi.fn();

// Stubbed at axios, not at the module: fetchAllPages calls the instance created
// in its own file, so mocking the module's default export changes nothing it
// actually uses. The interceptors api.ts registers at import time has to exist.
vi.mock('axios', () => {
  const instance = {
    get,
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
    defaults: { headers: { common: {} } },
    interceptors: {
      request: { use: vi.fn() },
      response: { use: vi.fn() },
    },
  };

  return { default: { create: () => instance } };
});

const { fetchAllPages } = await import('@/lib/api');

/** A paginated body of `total` rows, cut into pages of `perPage`. */
function paginated(total: number, perPage: number) {
  const lastPage = Math.max(1, Math.ceil(total / perPage));

  return (_url: string, cfg: any) => {
    const page = Number(cfg.params.page);
    const size = Number(cfg.params.per_page);
    const start = (page - 1) * size;
    const data = Array.from({ length: Math.max(0, Math.min(size, total - start)) }, (_, i) => ({
      id: start + i + 1,
    }));

    return Promise.resolve({ data: { data, last_page: lastPage, total } });
  };
}

beforeEach(() => {
  get.mockReset();
});

describe('fetchAllPages', () => {
  it('returns every row across pages, in page order', async () => {
    get.mockImplementation(paginated(250, 100));

    const rows = await fetchAllPages<{ id: number }>('/things');

    expect(rows).toHaveLength(250);
    // Order is the server's, not whichever request happened to land first.
    expect(rows.map((r) => r.id)).toEqual(Array.from({ length: 250 }, (_, i) => i + 1));
  });

  it('asks for the remaining pages at the same time rather than in series', async () => {
    let inFlight = 0;
    let peak = 0;
    const body = paginated(1000, 100);
    get.mockImplementation(async (url: string, cfg: any) => {
      inFlight += 1;
      peak = Math.max(peak, inFlight);
      await new Promise((r) => setTimeout(r, 5));
      try {
        return await body(url, cfg);
      } finally {
        inFlight -= 1;
      }
    });

    const rows = await fetchAllPages('/things');

    expect(rows).toHaveLength(1000);
    // The point of the change. Serially this peaks at 1.
    expect(peak).toBeGreaterThan(1);
  });

  it('keeps a lid on how many requests are open at once', async () => {
    let inFlight = 0;
    let peak = 0;
    const body = paginated(5000, 100);
    get.mockImplementation(async (url: string, cfg: any) => {
      inFlight += 1;
      peak = Math.max(peak, inFlight);
      await new Promise((r) => setTimeout(r, 2));
      try {
        return await body(url, cfg);
      } finally {
        inFlight -= 1;
      }
    });

    await fetchAllPages('/things');

    // Fifty pages must not mean fifty open sockets: several of these run
    // together on one screen, against a 300/min read limit.
    expect(peak).toBeLessThanOrEqual(5);
  });

  it('makes one request when there is only one page', async () => {
    get.mockImplementation(paginated(10, 100));

    const rows = await fetchAllPages('/things');

    expect(rows).toHaveLength(10);
    expect(get).toHaveBeenCalledTimes(1);
  });

  it('handles an endpoint that answers with a bare array', async () => {
    get.mockResolvedValue({ data: [{ id: 1 }, { id: 2 }] });

    const rows = await fetchAllPages('/things');

    expect(rows).toHaveLength(2);
    expect(get).toHaveBeenCalledTimes(1);
  });

  it('returns nothing, and asks nothing further, for an empty list', async () => {
    get.mockResolvedValue({ data: { data: [], last_page: 1, total: 0 } });

    expect(await fetchAllPages('/things')).toEqual([]);
    expect(get).toHaveBeenCalledTimes(1);
  });

  it('picks up pages that appear while it is reading', async () => {
    // A write landing mid-read pushes last_page up. The sequential version
    // re-read it every time and followed it; losing that would silently drop
    // whatever was added.
    let lastPage = 2;
    get.mockImplementation((_url: string, cfg: any) => {
      const page = Number(cfg.params.page);
      if (page === 2) {
        lastPage = 3;
      }
      const data = page <= 3 ? [{ id: page }] : [];

      return Promise.resolve({ data: { data, last_page: lastPage } });
    });

    const rows = await fetchAllPages<{ id: number }>('/things');

    expect(rows.map((r) => r.id)).toEqual([1, 2, 3]);
  });

  it('passes the caller params and per_page through on every page', async () => {
    get.mockImplementation(paginated(150, 50));

    await fetchAllPages('/things', { status: 'pending' }, 50);

    expect(get).toHaveBeenCalledTimes(3);
    for (const call of get.mock.calls) {
      expect(call[1].params).toMatchObject({ status: 'pending', per_page: 50 });
    }
  });

  it('rejects when a page fails, rather than returning a partial list', async () => {
    get.mockImplementation((url: string, cfg: any) => {
      if (Number(cfg.params.page) === 3) {
        return Promise.reject(new Error('boom'));
      }

      return paginated(500, 100)(url, cfg);
    });

    // Callers that tolerate failure already wrap this in .catch(). Silently
    // returning four fifths of a list would be worse than failing.
    await expect(fetchAllPages('/things')).rejects.toThrow('boom');
  });

  it('stops at the page cap instead of walking forever', async () => {
    get.mockImplementation((_url: string, cfg: any) =>
      Promise.resolve({ data: { data: [{ id: Number(cfg.params.page) }], last_page: 10_000 } })
    );

    const rows = await fetchAllPages('/things');

    expect(rows).toHaveLength(200);
  });
});
