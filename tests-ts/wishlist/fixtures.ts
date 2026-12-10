import type { GuestItem, GuestList, Message, MessageThread, OwnerList } from '@/api/types';

export const LIST_ID = '01JDEXAMPLE0000000000LIST1';
export const ME = { id: 7, name: 'Ben Example' };

export function guestItem(overrides: Partial<GuestItem> = {}): GuestItem {
  return {
    id: '01JDEXAMPLE0000000000ITEM1',
    list_id: LIST_ID,
    name: 'E-reader with warm light',
    url: 'https://bigstore.example.test/reader',
    price_estimate_cents: 19000,
    currency: 'USD',
    notes: 'The waterproof one.',
    specs: [],
    options: [],
    priority: 'normal',
    substitutes: null,
    quantity: 1,
    position: 1,
    question_count: 0,
    claims: [],
    available: 1,
    my_claim_quantity: 0,
    my_claim_done: false,
    message_count: 0,
    ...overrides,
  };
}

/** A claim by someone else, with a sentinel name the owner view must never show. */
export const SENTINEL_CLAIMER = 'Sentinel Claimer';

export function claimedByOther(overrides: Partial<GuestItem> = {}): GuestItem {
  return guestItem({
    id: '01JDEXAMPLE0000000000ITEM2',
    name: 'Ceramic pour-over coffee set',
    claims: [{ user: { id: 99, name: SENTINEL_CLAIMER }, quantity: 1, created_at: '2026-11-28T10:00:00Z', mine: false, done: false }],
    available: 0,
    message_count: 3,
    ...overrides,
  });
}

const base = {
  id: LIST_ID,
  title: "Katherine's birthday list 2027",
  occasion: 'birthday' as const,
  event_date: '2027-03-14',
  description: null,
  linked_url: null,
  archived_at: null,
  owners: [{ id: 1, name: 'Katherine Example' }],
  item_count: 2,
  member_count: 7,
};

export function guestList(items: GuestItem[] = [guestItem(), claimedByOther()]): GuestList {
  return { ...base, role: 'guest', items, already_have: [], gifts: [], gift_matches: [] };
}

/**
 * An owner payload that wrongly carries guest-only data: claims, availability and message
 * counts. The owner view must render none of it.
 */
export function leakyOwnerList(): OwnerList {
  const leaky = guestList();
  return { ...(leaky as unknown as OwnerList), role: 'owner', pending_member_count: 2 };
}

export function message(overrides: Partial<Message> = {}): Message {
  return {
    id: '01JDEXAMPLE00000000000MSG1',
    item_id: '01JDEXAMPLE0000000000ITEM2',
    author: { id: 99, name: 'Linda Example' },
    mine: false,
    audience: 'guests',
    body: 'Tom and I are getting this one.',
    source: 'web',
    created_at: '2026-11-30T09:14:00Z',
    ...overrides,
  };
}

export function thread(role: 'owner' | 'guest', messages: Message[]): MessageThread {
  return {
    role,
    list: { id: LIST_ID, title: base.title, owners: base.owners },
    item: claimedByOther(),
    messages,
    // An owner's payload omits follower data entirely (owner-blind).
    ...(role === 'guest' ? { following: true, follower_count: 4 } : {}),
    muted: false,
  };
}
