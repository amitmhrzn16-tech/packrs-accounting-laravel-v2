import { describe, expect, it } from 'vitest';
import {
  differs,
  enteredMessage,
  monthName,
  needsLooking,
  type BooksStatus,
  type NcmTransferRow,
} from '@/lib/ncmBooks';

const row = (cod_id: string, status: BooksStatus | null, transfer_date = '2026-11-01'): NcmTransferRow => ({
  id: cod_id,
  cod_id,
  transfer_date,
  orders_count: 1,
  amount: 100,
  books: status === null
    ? null
    : { status, note: null, can_force: false, can_keep_typed: false, parts: [] },
});

describe('needsLooking', () => {
  it('puts what a person must check first and leaves out what is done', () => {
    const rows = [row('COD1', 'in_books'), row('COD2', 'waiting'), row('COD3', 'ready'), row('COD4', 'check'), row('COD5', null)];
    expect(needsLooking(rows).map((r) => r.cod_id)).toEqual(['COD4', 'COD3', 'COD2']);
  });

  it('shows the newest first within a status', () => {
    const rows = [row('COD1', 'ready', '2026-11-01'), row('COD2', 'ready', '2026-11-09')];
    expect(needsLooking(rows).map((r) => r.cod_id)).toEqual(['COD2', 'COD1']);
  });
});

describe('monthName', () => {
  it('names the month', () => {
    expect(monthName('2026-11')).toBe('Nov 2026');
  });
});

describe('differs', () => {
  it('ignores the paisa that whole-rupee typing leaves', () => {
    expect(differs(12.4, 45)).toBe(false);
    expect(differs(-36256.96, 45)).toBe(true);
    expect(differs(0.5, 0)).toBe(false);
  });
});

describe('enteredMessage', () => {
  it('says what was entered and what was left', () => {
    expect(enteredMessage({ transfers: 1, entries: 2, check: 0, waiting: 0 }))
      .toBe('1 transfer entered as 2 pending entries');
    expect(enteredMessage({ transfers: 0, entries: 0, check: 1, waiting: 3 }))
      .toBe('Nothing new to enter, 1 to check, 3 waiting for a statement');
  });
});
