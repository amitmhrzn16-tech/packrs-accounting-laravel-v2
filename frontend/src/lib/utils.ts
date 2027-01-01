import { type ClassValue, clsx } from 'clsx';
import { twMerge } from 'tailwind-merge';
import { ADToBS } from 'bikram-sambat-js';
import { nepaliDate } from '@/lib/nepaliDate';

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}

export const SUPPORTED_CURRENCIES: Array<{
  code: string;
  name: string;
  symbol: string;
  locale: string;
}> = [
  { code: 'NPR', name: 'Nepalese Rupee', symbol: 'रू', locale: 'en-NP' },
  { code: 'USD', name: 'US Dollar', symbol: '$', locale: 'en-US' },
  { code: 'EUR', name: 'Euro', symbol: '€', locale: 'en-IE' },
  { code: 'GBP', name: 'British Pound', symbol: '£', locale: 'en-GB' },
  { code: 'INR', name: 'Indian Rupee', symbol: '₹', locale: 'en-IN' },
  { code: 'JPY', name: 'Japanese Yen', symbol: '¥', locale: 'ja-JP' },
  { code: 'CNY', name: 'Chinese Yuan', symbol: '¥', locale: 'zh-CN' },
  { code: 'AUD', name: 'Australian Dollar', symbol: 'A$', locale: 'en-AU' },
  { code: 'CAD', name: 'Canadian Dollar', symbol: 'C$', locale: 'en-CA' },
  { code: 'SGD', name: 'Singapore Dollar', symbol: 'S$', locale: 'en-SG' },
  { code: 'AED', name: 'UAE Dirham', symbol: 'د.إ', locale: 'en-AE' },
  { code: 'CHF', name: 'Swiss Franc', symbol: 'CHF', locale: 'de-CH' },
];

export function getCurrencyMeta(code: string) {
  return SUPPORTED_CURRENCIES.find((c) => c.code === code) || SUPPORTED_CURRENCIES[0];
}

/**
 * South-Asian digit grouping, in full.
 *
 * This used to abbreviate anything from a lakh upward — "58.39 L", "1.20 Cr".
 * Compact is fine on a marketing chart and wrong in a ledger: 58.39 L is any
 * value between 5,838,500 and 5,839,499, so two figures that differ by
 * hundreds render identically and a total that does not add up looks like it
 * does. In a book somebody reconciles against a bank statement, the exact
 * number is the whole point.
 *
 * Grouping stays Indian — 58,39,000.00 rather than 5,839,000.00 — because that
 * is how the amounts are read aloud and written down here.
 */
function formatSouthAsian(amount: number): string {
  const abs = Math.abs(amount);
  const sign = amount < 0 ? '-' : '';

  return `${sign}${abs.toLocaleString('en-IN', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

const SOUTH_ASIAN_CURRENCIES = ['NPR', 'INR'];

export function formatCurrency(amount: number, currency = 'NPR'): string {
  const meta = getCurrencyMeta(currency);

  if (SOUTH_ASIAN_CURRENCIES.includes(meta.code)) {
    return `${meta.symbol} ${formatSouthAsian(amount)}`;
  }

  try {
    return new Intl.NumberFormat(meta.locale, {
      style: 'currency',
      currency: meta.code,
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(amount);
  } catch {
    return `${meta.symbol} ${amount.toLocaleString('en-US', {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    })}`;
  }
}

export function formatDate(dateStr: string | Date): string {
  const date = new Date(dateStr);
  return date.toLocaleDateString('en-US', {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
  });
}

export function formatDateInput(date: string | Date): string {
  const d = new Date(date);
  return d.toISOString().split('T')[0];
}

const NEPALI_MONTHS = [
  'Baishakh', 'Jestha', 'Ashadh', 'Shrawan', 'Bhadra', 'Ashwin',
  'Kartik', 'Mangsir', 'Poush', 'Magh', 'Falgun', 'Chaitra',
];

/**
 * Bikram Sambat (Nepali miti) for a Gregorian date, e.g. "Shrawan 7, 2083".
 * Returns '' for empty/out-of-range dates (the converter supports ~1944–2033 AD).
 */
export function formatDateBS(dateStr: string | Date | null | undefined): string {
  if (!dateStr) return '';
  try {
    const iso =
      typeof dateStr === 'string'
        ? dateStr.slice(0, 10)
        : new Date(dateStr).toISOString().slice(0, 10);
    const [y, m, d] = nepaliDate(iso) ?? ADToBS(iso).split('-').map(Number); // "2083-04-07"
    if (!y || !m || !d) return '';
    return `${NEPALI_MONTHS[m - 1]} ${d}, ${y}`;
  } catch {
    return '';
  }
}
