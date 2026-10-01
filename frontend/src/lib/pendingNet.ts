/**
 * Query params for the "everything still awaiting approval" fetch that sits
 * alongside a date-windowed list.
 *
 * Three approval screens open on a date window so they load at all, and each
 * pairs that with a second, unwindowed fetch of whatever is still pending —
 * because narrowing the view must never hide money somebody still has to act
 * on, and a collection left unapproved since March is exactly that.
 *
 * That second fetch used to carry no filters at all, only the status. Which
 * defeated the filter bar: filtering COD cashouts to one vendor narrowed the
 * windowed list, and then every pending cashout of every other vendor was
 * merged straight back in. Vendor was the loudest symptom because vendor is
 * what people filter by, but rider, payment method and search were all going
 * the same way.
 *
 * So only the dates are dropped, and only because the window is a default the
 * page chose rather than something anybody asked for — which is the whole
 * reason this second fetch exists. A filter somebody set by hand is a question,
 * and a safety net that answers a different one is not a safety net.
 */
const DATE_KEYS = ['date', 'start_date', 'end_date', 'from', 'to', 'from_date', 'to_date'];

export function pendingNetParams<T extends Record<string, any>>(
  params: T,
  status: string = 'pending',
): Record<string, any> {
  const out: Record<string, any> = {};

  for (const [key, value] of Object.entries(params)) {
    if (!DATE_KEYS.includes(key)) {
      out[key] = value;
    }
  }

  // Set last and unconditionally: the pending fetch asks about pending, whatever
  // status the view was filtered to.
  out.status = status;

  return out;
}
