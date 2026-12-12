import type { IsoDate, IsoDateTime, OwnerItem, Person } from '@/api/types';

export function itemPrice(item: OwnerItem): string | null {
  if (item.amount_paid_cents == null) return formatPrice(item.price_estimate_cents, item.currency);
  return `${formatPrice(item.amount_paid_cents, item.currency, false, true)} paid per unit`;
}

/** "about $420"; `short` gives "~$420" for phone cards. */
export function formatPrice(cents: number | null, currency = 'USD', short = false, exact = false): string | null {
  if (cents === null) return null;
  let amount: string;
  try {
    amount = new Intl.NumberFormat(undefined, {
      style: 'currency',
      currency,
      maximumFractionDigits: cents % 100 === 0 ? 0 : 2,
    }).format(cents / 100);
  } catch {
    amount = `${(cents / 100).toFixed(2)} ${currency}`;
  }
  if (exact) return amount;
  return short ? `~${amount}` : `about ${amount}`;
}

/** Parses "420", "$420.50" or "1,200" into cents; null for blank, undefined for invalid. */
export function parsePriceToCents(text: string): number | null | undefined {
  const cleaned = text.replace(/[\s$,]/g, '');
  if (cleaned === '') return null;
  if (!/^\d+(\.\d{1,2})?$/.test(cleaned)) return undefined;
  return Math.round(parseFloat(cleaned) * 100);
}

/** A calendar date without timezone drift: "March 14, 2027". */
export function formatEventDate(date: IsoDate | null, opts: { short?: boolean } = {}): string | null {
  if (!date) return null;
  const [y, m, d] = date.slice(0, 10).split('-').map(Number);
  if (!y || !m || !d) return null;
  const value = new Date(Date.UTC(y, m - 1, d));
  return value.toLocaleDateString(undefined, {
    timeZone: 'UTC',
    month: opts.short ? 'short' : 'long',
    day: 'numeric',
    ...(opts.short ? {} : { year: 'numeric' }),
  });
}

/** "Nov 30, 9:12 AM" */
export function formatTimestamp(ts: IsoDateTime): string {
  const value = new Date(ts);
  if (Number.isNaN(value.getTime())) return '';
  return value.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

export function initials(name: string | null | undefined): string {
  const words = (name ?? '').replace(/[^\p{L}\p{N}\s@.]/gu, ' ').trim().split(/\s+/).filter(Boolean);
  if (words.length === 0) return '?';
  const first = words[0] ?? '';
  if (words.length === 1) return first.slice(0, 2).toUpperCase();
  return `${first[0] ?? ''}${words[words.length - 1]?.[0] ?? ''}`.toUpperCase();
}

export function firstName(person: Pick<Person, 'name'> | null | undefined): string {
  return (person?.name ?? '').trim().split(/\s+/)[0] || 'the owner';
}

/** "Katherine", "Ben & Alex", "Ann, Bo & Cy" */
export function ownerNames(owners: Pick<Person, 'name'>[]): string {
  const names = owners.map((o) => firstName(o));
  if (names.length <= 1) return names[0] ?? 'the owner';
  return `${names.slice(0, -1).join(', ')} & ${names[names.length - 1]}`;
}

/** "kitchenstore.example" from a full URL; null when it isn't one. */
export function linkDomain(url: string | null): string | null {
  if (!url) return null;
  try {
    return new URL(url).hostname.replace(/^www\./, '');
  } catch {
    return null;
  }
}

/** Only http(s) links are rendered as anchors. */
export function safeHref(url: string | null): string | null {
  if (!url) return null;
  try {
    const parsed = new URL(url);
    return parsed.protocol === 'https:' || parsed.protocol === 'http:' ? parsed.toString() : null;
  } catch {
    return null;
  }
}

export function messageLabel(count: number): string {
  if (count === 0) return 'Start a conversation';
  return count === 1 ? '1 message' : `${count} messages`;
}

export function plural(n: number, one: string, many = `${one}s`): string {
  return `${n} ${n === 1 ? one : many}`;
}

/** "5 of 9 still available" / "All 7 available" */
export function availabilityLabel(available: number, total: number): string {
  if (total > 0 && available === total) return `All ${total} available`;
  return `${available} of ${total} still available`;
}
