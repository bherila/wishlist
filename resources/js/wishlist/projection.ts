import type { GuestItem, Message, OwnerItem, OwnerList } from '@/api/types';

/**
 * Defence in depth for the owner view. The server's owner projection already omits claim
 * data; these copy only the owner-visible fields, so a payload that wrongly carries claims
 * still cannot reach an owner screen.
 */
export function toOwnerItem(item: OwnerItem): OwnerItem {
  return {
    id: item.id,
    list_id: item.list_id,
    name: item.name,
    url: item.url,
    self_purchased: item.self_purchased ?? false,
    amount_paid_cents: item.amount_paid_cents ?? null,
    purchase_notes: item.purchase_notes ?? null,
    price_estimate_cents: item.price_estimate_cents,
    currency: item.currency,
    notes: item.notes,
    specs: (item.specs ?? []).map((spec) => ({ name: spec.name, value: spec.value, flexible: spec.flexible === true })),
    options: (item.options ?? []).map((option) => ({
      name: option.name,
      url: option.url ?? null,
      price_estimate_cents: option.price_estimate_cents ?? null,
      notes: option.notes ?? null,
    })),
    priority: item.priority ?? 'normal',
    substitutes: item.substitutes ?? null,
    quantity: item.quantity,
    position: item.position,
    question_count: item.question_count ?? 0,
  };
}

export function toOwnerList(list: OwnerList): OwnerList {
  return {
    id: list.id,
    role: 'owner',
    title: list.title,
    occasion: list.occasion,
    event_date: list.event_date,
    description: list.description,
    linked_url: list.linked_url,
    archived_at: list.archived_at,
    owners: list.owners ?? [],
    item_count: list.item_count,
    member_count: list.member_count,
    pending_member_count: list.pending_member_count ?? 0,
    items: (list.items ?? []).map(toOwnerItem),
    already_have: list.already_have ?? [],
  };
}

/** Owners see only `everyone`-audience messages. */
export function ownerVisibleMessages(messages: Message[]): Message[] {
  return messages.filter((m) => m.audience === 'everyone');
}

// ---------------------------------------------------------------------------
// Guest claim state
// ---------------------------------------------------------------------------

export type ClaimStatus = 'available' | 'mine' | 'taken';

export function claimStatus(item: GuestItem): ClaimStatus {
  if (item.my_claim_quantity > 0) return 'mine';
  return item.available > 0 ? 'available' : 'taken';
}

export type ItemFilter = 'all' | 'available' | 'claimed';

export type ItemSort = 'list' | 'priority' | 'price';

const RANK = { high: 0, normal: 1, low: 2 } as const;

/**
 * The owner's order ('list'), most wanted first ('priority'), or cheapest first with unpriced
 * items last ('price'). Stable: ties keep the owner's order.
 */
export function sortItems<T extends OwnerItem>(items: T[], sort: ItemSort): T[] {
  if (sort === 'list') return items;
  const key = (item: T): number =>
    sort === 'priority' ? RANK[item.priority ?? 'normal'] : (item.amount_paid_cents ?? item.price_estimate_cents ?? Number.POSITIVE_INFINITY);
  return items
    .map((item, index) => ({ item, index }))
    .sort((a, b) => key(a.item) - key(b.item) || a.index - b.index)
    .map(({ item }) => item);
}

export function matchesFilter(item: GuestItem, filter: ItemFilter): boolean {
  if (filter === 'all') return true;
  if (filter === 'available') return item.available > 0 && item.my_claim_quantity === 0;
  return item.claims.length > 0;
}

/** The optimistic result of the viewer claiming `quantity` more of an item. */
export function applyClaim(
  item: GuestItem,
  me: { id: number | string; name: string },
  quantity = 1,
  now = new Date().toISOString(),
): GuestItem {
  const take = Math.min(quantity, item.available);
  if (take <= 0) return item;
  const existing = item.claims.find((c) => c.mine);
  const claims = existing
    ? item.claims.map((c) => (c.mine ? { ...c, quantity: c.quantity + take } : c))
    : [...item.claims, { user: { id: me.id, name: me.name }, quantity: take, created_at: now, mine: true, done: false }];
  return { ...item, claims, available: item.available - take, my_claim_quantity: item.my_claim_quantity + take };
}

/** The optimistic result of "Put it back": the viewer's whole claim is released. */
export function applyRelease(item: GuestItem): GuestItem {
  if (item.my_claim_quantity === 0) return item;
  return {
    ...item,
    claims: item.claims.filter((c) => !c.mine),
    available: Math.min(item.quantity, item.available + item.my_claim_quantity),
    my_claim_quantity: 0,
    my_claim_done: false,
    my_claim_reimbursed: false,
  };
}

/** The optimistic result of marking the viewer's claim done, or not. */
export function applyDone(item: GuestItem, done: boolean): GuestItem {
  if (item.my_claim_quantity === 0) return item;
  return { ...item, claims: item.claims.map((c) => (c.mine ? { ...c, done } : c)), my_claim_done: done };
}

/** Claimed units, for the quantity progress bar. */
export function claimedUnits(item: GuestItem): number {
  return Math.max(0, item.quantity - item.available);
}
