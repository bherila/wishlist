/**
 * Typed client for the `/api/v1` operations the web UI uses. It calls the same REST
 * routes agents use, with the session cookie and CSRF token through `fetchWrapper`.
 *
 * Paths are kept in one table (`paths`) so they can follow the operation registry if a
 * binding changes. Each function names the operation id it calls.
 */
import { fetchWrapper } from '@/fetchWrapper';

import type {
  AiKeyInput,
  AiKeyStatus,
  AlreadyHave,
  AlreadyHaveInput,
  Context,
  DeploymentSettings,
  DetailSuggestion,
  Envelope,
  Gift,
  GiftInput,
  GiftMatch,
  GuestItem,
  InviteInput,
  InviteResult,
  InviteSuggestion,
  ItemInput,
  ListDetail,
  ListInput,
  ListLink,
  ListsIndex,
  Member,
  MemberInvitation,
  Message,
  MessageInput,
  MessageThread,
  OwnerItem,
  OwnerList,
  RecordingInput,
  Ulid,
} from './types';

const BASE = '/api/v1';
const seg = (id: string): string => encodeURIComponent(id);

export const paths = {
  context: () => `${BASE}/context`,
  lists: () => `${BASE}/lists`,
  list: (list: Ulid) => `${BASE}/lists/${seg(list)}`,
  listArchive: (list: Ulid) => `${BASE}/lists/${seg(list)}/archive`,
  items: (list: Ulid) => `${BASE}/lists/${seg(list)}/items`,
  item: (item: Ulid) => `${BASE}/items/${seg(item)}`,
  moveToAlreadyHave: (item: Ulid) => `${BASE}/items/${seg(item)}/move-to-already-have`,
  itemsReorder: (list: Ulid) => `${BASE}/lists/${seg(list)}/items/reorder`,
  detailSuggestions: () => `${BASE}/item-detail-suggestions`,
  recordClaim: (item: Ulid) => `${BASE}/items/${seg(item)}/claim-on-behalf`,
  withdrawClaim: (item: Ulid) => `${BASE}/items/${seg(item)}/withdraw-recording`,
  claim: (item: Ulid) => `${BASE}/items/${seg(item)}/claim`,
  gifts: (list: Ulid) => `${BASE}/lists/${seg(list)}/gifts`,
  alreadyHaveList: (list: Ulid) => `${BASE}/lists/${seg(list)}/already-have`,
  alreadyHave: (entry: Ulid) => `${BASE}/already-have/${seg(entry)}`,
  aiKey: () => `${BASE}/me/ai-key`,
  adminSettings: () => `${BASE}/admin/settings`,
  gift: (gift: Ulid) => `${BASE}/gifts/${seg(gift)}`,
  giftLink: (gift: Ulid) => `${BASE}/gifts/${seg(gift)}/link`,
  matchDismiss: (match: Ulid) => `${BASE}/gift-matches/${seg(match)}/dismiss`,
  messages: (item: Ulid) => `${BASE}/items/${seg(item)}/messages`,
  follow: (item: Ulid) => `${BASE}/items/${seg(item)}/follow`,
  members: (list: Ulid) => `${BASE}/lists/${seg(list)}/members`,
  member: (list: Ulid, member: string | number) => `${BASE}/lists/${seg(list)}/members/${seg(String(member))}`,
  memberResend: (list: Ulid, member: string | number) =>
    `${BASE}/lists/${seg(list)}/members/${seg(String(member))}/resend`,
  inviteSuggest: (list: Ulid, q: string) => `${BASE}/lists/${seg(list)}/invites/suggest?q=${encodeURIComponent(q)}`,
} as const;

/** Unwraps `{ data }`, and tolerates a bare body. */
function unwrap<T>(body: unknown): T {
  if (body !== null && typeof body === 'object' && 'data' in body) {
    return (body as Envelope<T>).data;
  }
  return body as T;
}

async function get<T>(url: string): Promise<T> {
  return unwrap<T>(await fetchWrapper.get(url));
}
async function post<T>(url: string, body: unknown = {}): Promise<T> {
  return unwrap<T>(await fetchWrapper.post(url, body));
}
async function put<T>(url: string, body: unknown): Promise<T> {
  return unwrap<T>(await fetchWrapper.put(url, body));
}
async function del<T>(url: string, body: unknown = {}): Promise<T> {
  return unwrap<T>(await fetchWrapper.delete(url, body));
}

export const api = {
  /** `context.get` */
  context: () => get<Context>(paths.context()),

  /** `lists.list` (mine and shared) */
  listLists: () => get<ListsIndex>(paths.lists()),
  /** `lists.get`; the payload's `role` picks the owner or guest projection. */
  getList: (list: Ulid) => get<ListDetail>(paths.list(list)),
  /** `lists.create` */
  createList: (input: ListInput) => post<OwnerList>(paths.lists(), input),
  /** `lists.update` */
  updateList: (list: Ulid, input: Partial<ListInput>) => put<OwnerList>(paths.list(list), input),
  /** `lists.archive` */
  archiveList: (list: Ulid) => post<OwnerList>(paths.listArchive(list)),

  /** `items.create` */
  createItem: (list: Ulid, input: ItemInput) => post<OwnerItem>(paths.items(list), input),
  /** `items.update` */
  updateItem: (item: Ulid, input: Partial<ItemInput>) => put<OwnerItem>(paths.item(item), input),
  /** `items.delete` */
  deleteItem: (item: Ulid) => del<null>(paths.item(item)),
  /** `items.move_to_already_have` */
  moveToAlreadyHave: (item: Ulid) => post<null>(paths.moveToAlreadyHave(item)),
  /** Details the viewer used before on lists they own, to offer again in the item editor. */
  suggestItemDetails: () => get<DetailSuggestion[]>(paths.detailSuggestions()),
  /** `items.reorder` */
  reorderItems: (list: Ulid, itemIds: Ulid[]) => post<null>(paths.itemsReorder(list), { item_ids: itemIds }),

  recordClaim: (item: Ulid, input: RecordingInput & { quantity: number; done: boolean }) => post<GuestItem>(paths.recordClaim(item), input),
  confirmClaim: (item: Ulid) => put<GuestItem>(paths.claim(item), { confirm: true }),
  withdrawClaim: (item: Ulid, recording: string) => post<GuestItem>(paths.withdrawClaim(item), { recording }),
  /** `claims.claim` (guest only) */
  claim: (item: Ulid, quantity = 1) => post<GuestItem>(paths.claim(item), { quantity }),
  /** `claims.update` (guest only): mark the viewer's claim done, or not. */
  setReimbursed: (item: Ulid, reimbursed: boolean) => put<GuestItem>(paths.claim(item), { reimbursed }),
  setClaimDone: (item: Ulid, done: boolean) => put<GuestItem>(paths.claim(item), { done }),
  /** `admin.settings.get` (provider administrators): the deployment's settings, never its secrets. */
  getAdminSettings: () => get<DeploymentSettings>(paths.adminSettings()),
  /** `ai_key.get`: whether you set your own model key for the duplicate check. */
  getAiKey: () => get<AiKeyStatus>(paths.aiKey()),
  /** `ai_key.update`: set your own model key. */
  setAiKey: (input: AiKeyInput) => put<AiKeyStatus>(paths.aiKey(), input),
  /** `ai_key.delete`: forget it. */
  deleteAiKey: () => del<AiKeyStatus>(paths.aiKey()),
  /** `already_have.create` (owners): something you already have, so nobody buys it again. */
  addAlreadyHave: (list: Ulid, input: AlreadyHaveInput) => post<AlreadyHave>(paths.alreadyHaveList(list), input),
  /** `already_have.delete` (owners). */
  removeAlreadyHave: (entry: Ulid) => del<unknown>(paths.alreadyHave(entry)),
  /** `gifts.create` (guest only): something got for the owner that is not on the list. */
  addGift: (list: Ulid, input: GiftInput) => post<Gift>(paths.gifts(list), input),
  updateGift: (gift: Ulid, input: Partial<Pick<GiftInput, 'name' | 'notes'>> & { dismiss_warning?: string; confirm?: boolean }) => put<Gift>(paths.gift(gift), input),
  /** `gifts.delete` (guest only, the giver). */
  removeGift: (gift: Ulid) => del<unknown>(paths.gift(gift)),
  /** `gifts.link` (the giver): the item is the gift they got; it becomes their done claim. */
  linkGift: (gift: Ulid, item: Ulid) => post<GuestItem>(paths.giftLink(gift), { item }),
  /** `gifts.matches.dismiss` (the giver): the item is not their gift. */
  dismissMatch: (match: Ulid) => post<GiftMatch>(paths.matchDismiss(match)),
  /** `claims.release` (guest only): "Put it back". */
  release: (item: Ulid) => del<GuestItem>(paths.claim(item)),

  /** `messages.list` */
  listMessages: (item: Ulid) => get<MessageThread>(paths.messages(item)),
  /** `messages.post` */
  postMessage: (item: Ulid, input: MessageInput) => post<Message>(paths.messages(item), input),
  /** Follow or mute an item's thread ("Email me new messages"). */
  setFollowing: (item: Ulid, following: boolean) =>
    following ? post<null>(paths.follow(item)) : del<null>(paths.follow(item)),

  /** `members.list` */
  listMembers: (list: Ulid) => get<Member[]>(paths.members(list)),
  /** `members.invite` */
  invite: (list: Ulid, input: InviteInput) => post<InviteResult>(paths.members(list), input),
  /** `members.resend` */
  resendInvite: (list: Ulid, member: string | number) => post<Member>(paths.memberResend(list, member)),
  /** `members.remove` */
  removeMember: (list: Ulid, member: string | number) => del<null>(paths.member(list, member)),
  /** `invites.suggest` */
  suggestInvites: (list: Ulid, q: string) => get<InviteSuggestion[]>(paths.inviteSuggest(list, q)),

  /**
   * Not an API operation: the session-only web route for a pending member's invitation state,
   * which carries the sign-up link for the inviter alone. No agent token can reach it.
   */
  memberInvitation: (list: Ulid, member: string | number) =>
    get<MemberInvitation>(`/lists/${seg(list)}/members/${seg(String(member))}/invitation`),

  /** Session-only web routes as well: a link's address lets whoever has it join. */
  listLinks: async (list: Ulid) => ((await fetchWrapper.get(`/lists/${seg(list)}/links`)) as { links: ListLink[] }).links,
  makeListLink: (list: Ulid, label: string | null) => fetchWrapper.post(`/lists/${seg(list)}/links`, { label }),
  cancelListLink: (list: Ulid, link: number) => fetchWrapper.delete(`/lists/${seg(list)}/links/${link}`, {}),
};

export type Api = typeof api;
