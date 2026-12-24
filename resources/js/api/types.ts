/**
 * Wire types for the `/api/v1` operations the web UI calls.
 *
 * These follow the field list in the shared build spec. The domain stream documents the
 * final projection shapes in `docs/DOMAIN.md`; keep every API type in this one file so a
 * shape change is a single edit.
 *
 * The owner and guest projections are separate types on purpose. An owner payload has no
 * claim, availability or `guests`-audience fields at all, and the owner screens accept only
 * `OwnerList`/`OwnerItem`, so the compiler stops claim UI from reaching an owner view.
 */

export type Ulid = string;

/** ISO-8601 timestamp. */
export type IsoDateTime = string;

/** Calendar date, `YYYY-MM-DD`. */
export type IsoDate = string;

export const OCCASIONS = [
  'birthday',
  'christmas',
  'wedding',
  'baby_shower',
  'mothers_day',
  'fathers_day',
  'anniversary',
  'other',
] as const;

export type Occasion = (typeof OCCASIONS)[number];

export type ListRole = 'owner' | 'guest';

/** `guests` = "Family only" (owners never see it); `everyone` = "Ask {owner}". */
export type Audience = 'guests' | 'everyone';

export type MessageSource = 'web' | 'email' | 'api' | 'system';

export interface Person {
  id: number | string;
  name: string;
  /** Optional: the API may withhold addresses from guests. */
  email?: string | null;
}

/** An application in the identity provider's registry, for the app switcher. */
export interface SwitcherApp {
  name: string;
  url: string;
  description?: string | null;
  current?: boolean;
}

export interface Context {
  user: Person;
  apps?: SwitcherApp[];
}

// ---------------------------------------------------------------------------
// Lists
// ---------------------------------------------------------------------------

interface ListBase {
  id: Ulid;
  title: string;
  occasion: Occasion;
  event_date: IsoDate | null;
  description: string | null;
  linked_url: string | null;
  archived_at: IsoDateTime | null;
  /** Owner-side people: one for most lists, two for a wedding registry. */
  owners: Person[];
  item_count: number;
  member_count: number;
}

/** Dashboard card for a list the viewer owns. No claim data. */
export interface OwnerListSummary extends ListBase {
  role: 'owner';
}

/** Dashboard card for a list shared with the viewer. */
export interface GuestListSummary extends ListBase {
  role: 'guest';
  /** Units still available across all items ("5 of 9 still available"). */
  available_count: number;
  /** Units wanted across all items. */
  total_quantity: number;
  /** Units the viewer has claimed. */
  my_claim_count: number;
}

export type ListSummary = OwnerListSummary | GuestListSummary;

export interface ListsIndex {
  mine: OwnerListSummary[];
  shared: GuestListSummary[];
}

/** One structured detail on an item, such as Size: M or Colour: navy. */
export interface ItemSpec {
  name: string;
  value: string;
  /** Something close to this value is fine ("or similar"). */
  flexible?: boolean;
}

/** Another way to get an item (another shop, model or a used listing); any one of them will do. */
export interface ItemOption {
  name: string;
  url: string | null;
  /** In the item's currency. */
  price_estimate_cents: number | null;
  notes: string | null;
}

/** How much the owner wants an item. `normal` shows no badge. */
export type ItemPriority = 'high' | 'normal' | 'low';

/** Whether something similar will do; null when the owner has not said. */
export type ItemSubstitutes = 'exact_only' | 'similar_ok';

/** A detail the owner used before, with the values they gave it, newest first. */
export interface DetailSuggestion {
  name: string;
  values: string[];
}

export interface OwnerItem {
  self_purchased?: boolean;
  amount_paid_cents?: number | null;
  purchase_notes?: string | null;
  id: Ulid;
  list_id: Ulid;
  name: string;
  url: string | null;
  price_estimate_cents: number | null;
  currency: string;
  notes: string | null;
  /** Structured details in display order; empty when there are none. */
  specs: ItemSpec[];
  /** Other options, any of which will do; empty when there are none. */
  options: ItemOption[];
  priority: ItemPriority;
  substitutes: ItemSubstitutes | null;
  quantity: number;
  position: number;
  /** Count of `everyone`-audience messages: questions to the owner and answers. */
  question_count: number;
}

export interface GuestRecording {
  id: string;
  by: string;
  note: string | null;
  confirmed: boolean;
  can_withdraw: boolean;
}

export interface RecordingInput {
  on_behalf_of: number;
  recording_note: string | null;
}

export interface Claim {
  recording?: GuestRecording;
  user: Person;
  quantity: number;
  created_at: IsoDateTime;
  /** True when this claim is the viewer's own. */
  mine: boolean;
  /** Marked done: bought, wrapped or given. */
  done: boolean;
}

export interface GuestItem extends OwnerItem {
  claims: Claim[];
  /** `quantity` minus the sum of claims. */
  available: number;
  /** Units the viewer has claimed (0 when none). */
  my_claim_quantity: number;
  /** The viewer marked their claim done. */
  my_claim_done: boolean;
  my_claim_reimbursed?: boolean;
  /** All messages in both audiences. */
  message_count: number;
}

/** Something the owners already have, so nobody buys it again. Everyone on the list sees it; nobody claims it. */
export interface AlreadyHave {
  id: Ulid;
  name: string;
  url: string | null;
  notes: string | null;
  created_at: IsoDateTime;
}

export interface AlreadyHaveInput {
  name: string;
  url?: string | null;
  notes?: string | null;
}

export interface OwnerList extends ListBase {
  role: 'owner';
  items: OwnerItem[];
  /** Things the owners already have. */
  already_have: AlreadyHave[];
  /** Members who have not opened their invite yet. */
  pending_member_count: number;
}

export interface GuestList extends ListBase {
  role: 'guest';
  items: GuestItem[];
  /** Things the owners already have: please don't buy them. */
  already_have: AlreadyHave[];
  /** Other gifts guests got the owner that are not on the list. */
  gifts: Gift[];
  /** Items that may be one of those gifts, waiting for the giver. */
  gift_matches: GiftMatch[];
}

export interface GiftMatch {
  id: Ulid;
  gift_id: Ulid;
  item_id: Ulid;
  /** `check`: the duplicate check; `guest`: a guest or their agent. */
  source: 'check' | 'guest';
  reason: string | null;
  dismissed: boolean;
  created_at: IsoDateTime;
}

/** Something a guest got the owner that is not on the list. Guests only. */
export interface Gift {
  recording?: GuestRecording;
  already_have_warning?: { name: string; token: string };
  id: Ulid;
  name: string;
  notes: string | null;
  user: Person;
  /** The viewer is the giver. */
  mine: boolean;
  created_at: IsoDateTime;
}

export type AiProvider = 'anthropic' | 'gemini' | 'bedrock';

/** `admin.settings.get`: one environment setting. `value` is null when it is hidden or not set. */
export interface DeploymentSetting {
  key: string;
  set: boolean;
  value: string | null;
  hidden: boolean;
  in_file: boolean;
}

/** `admin.settings.get`: the deployment's settings for an administrator, never its secrets. */
export interface DeploymentSettings {
  release: { id: string | null; commit: string | null; created_at: string | null } | null;
  runtime: { php: string; laravel: string; environment: string; debug: boolean; config_cached: boolean; env_file: boolean };
  features: { name: string; status: 'on' | 'off' | 'partial'; detail: string }[];
  settings: DeploymentSetting[];
}

/** `ai_key.get`: your own model key for the duplicate check. The key itself is never returned. */
export interface AiKeyStatus {
  configured: boolean;
  provider: AiProvider | null;
  model: string | null;
  region: string | null;
  key_ends_with: string | null;
  updated_at: IsoDateTime | null;
}

export interface AiKeyInput {
  provider: AiProvider;
  api_key: string;
  model?: string | null;
  region?: string | null;
}

export interface GiftInput extends Partial<RecordingInput> {
  name: string;
  notes?: string | null;
}

export type ListDetail = OwnerList | GuestList;

export interface ListInput {
  title: string;
  occasion: Occasion;
  event_date?: IsoDate | null;
  description?: string | null;
  linked_url?: string | null;
}

// ---------------------------------------------------------------------------
// Items
// ---------------------------------------------------------------------------

export interface ItemInput {
  self_purchased?: boolean;
  amount_paid_cents?: number | null;
  purchase_notes?: string | null;
  name: string;
  url?: string | null;
  price_estimate_cents?: number | null;
  currency?: string;
  notes?: string | null;
  /** Replaces every detail; `[]` or null clears them. */
  specs?: ItemSpec[] | null;
  /** Replaces every option; `[]` or null clears them. */
  options?: ItemOption[] | null;
  priority?: ItemPriority;
  substitutes?: ItemSubstitutes | null;
  quantity?: number;
}

export interface ClaimResult {
  item: GuestItem;
}

// ---------------------------------------------------------------------------
// Messages
// ---------------------------------------------------------------------------

export interface Message {
  id: Ulid;
  item_id: Ulid;
  /** Null for a `system` notice. */
  author: Person | null;
  /** True when the viewer wrote it. */
  mine: boolean;
  audience: Audience;
  body: string;
  source: MessageSource;
  created_at: IsoDateTime;
}

export interface MessageThread {
  role: ListRole;
  list: Pick<ListBase, 'id' | 'title' | 'owners'>;
  item: OwnerItem | GuestItem;
  /** The newest page of the conversation, oldest first. */
  messages: Message[];
  /** Pass as `before` to load the page of older messages; null or absent when there are none. */
  next_cursor?: Ulid | null;
  /** Guests only: an owner's payload omits it (owner-blind), so owners read `muted`. */
  following?: boolean;
  muted: boolean;
  /** Followers who would be emailed a new message, excluding the viewer. */
  follower_count?: number;
}

export interface MessageInput {
  body: string;
  audience: Audience;
}

// ---------------------------------------------------------------------------
// Members and invitations
// ---------------------------------------------------------------------------

/** `retrying` is shown to owners only: no account yet, and the sign-up invitation is waiting on the identity provider. */
export type MemberStatus = 'joined' | 'invited' | 'pending_signup' | 'retrying';

export interface Member {
  user_id?: number | string | null;
  id: number | string;
  name: string | null;
  email: string;
  role: ListRole;
  status: MemberStatus;
  invited_at: IsoDateTime | null;
  joined_at: IsoDateTime | null;
}

export interface InviteSuggestion {
  user_id: number | string;
  name: string;
  email: string;
  /** How many lists the viewer shares with this person. */
  shared_list_count: number;
  /** A few of those list titles, for "On 4 lists with you · Jack's 35th, …". */
  shared_list_titles: string[];
}

export interface InviteInput {
  emails: string[];
  note?: string | null;
}

/** How the identity provider took a pending member's sign-up invitation. */
export type InvitationDelivery = 'sent' | 'link_only' | 'retrying' | 'failed';

/**
 * `GET /lists/{list}/members/{member}/invitation`: a web-only, owner-only route, not an API
 * operation. `link` is the provider's sign-up link, a bearer credential returned only to the
 * owner whose request produced it, and null for everyone else.
 */
export interface MemberInvitation {
  member_id: number | string;
  status: MemberStatus | 'removed';
  delivery: InvitationDelivery | null;
  retryable: boolean;
  link: string | null;
}

/** A link an owner shares themselves. Not an API operation. `url` is null once used, and for other owners. */
export interface ListLink {
  id: number;
  url: string | null;
  label: string | null;
  used: boolean;
  expires_at: string;
}

/** Why `members.invite` did not invite an address. */
export type InviteFailureCode = 'already_member' | 'invalid' | 'rate_limited';

export interface InviteFailure {
  email: string;
  code: InviteFailureCode;
  message: string;
}

export interface InviteResult {
  members: Member[];
  /** Addresses not invited; the rest of the call still went out. */
  failed: InviteFailure[];
}

// ---------------------------------------------------------------------------
// Envelope
// ---------------------------------------------------------------------------

/** Every operation answers `{ data: T }`. */
export interface Envelope<T> {
  data: T;
}
