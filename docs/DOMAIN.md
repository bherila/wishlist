# Domain: lists, items, claims, messages

The core invariant: **a list's owners never learn what was claimed.** Everything below
exists to keep that true on every surface: web, REST, MCP, mail, push, counts and exports.

Code lives in `app/Domain/Lists`. HTTP, mail and push layers call the Actions and return
their results; they hold no business rules of their own.

## Data model

| Table | What it holds |
|---|---|
| `wish_lists` | ulid `id`, `title` (≤120), `occasion` (`birthday, christmas, wedding, baby_shower, mothers_day, fathers_day, anniversary, other`), `event_date`, `description` (≤2000), `linked_url` (https, ≤2048), `archived_at`. No owner column: ownership lives in members. |
| `list_members` | `list_id`, `user_id` (null until a pending invite is applied), `email` (trimmed, lower-cased), `role` `owner\|guest`, `invited_by_id`, `invited_at`, `joined_at`, `removed_at`. Unique (`list_id`, `email`). A list can have several owners; every owner is owner-side and blind. |
| `items` | ulid `id`, `list_id`, `name` (≤200), `url` (http/https), `price_estimate_cents`, `currency` (`USD`), `notes` (≤5000), `quantity` (≥1), `position`, soft deletes. |
| `claims` | `item_id`, `user_id`, `quantity`, `created_at`. Unique (`item_id`, `user_id`). No claim raises the sum per item past `items.quantity`, but an owner can lower the quantity below it (see Claiming). Releasing deletes the row. |
| `item_messages` | ulid `id`, `item_id`, `author_id` (null for system notices), `audience` `guests\|everyone`, `body` (≤5000, plain text), `source` `web\|email\|api\|system`, `email_message_id` (unique), `created_at`. Immutable. |
| `item_followers` | (`item_id`, `user_id`), `muted_at`. Claiming or posting follows an item; muting stops its email and push. |
| `list_events` | Append-only audit: claimed, claim changed, released, item edited/deleted, member invited/resent/joined/removed. Never exposed to owners. |

`notification_preferences` and `push_subscriptions` belong to the push layer (`docs/PUSH.md`).

## Visibility

`ListViewer::for(User, WishList)` decides the role, and nothing else does:

- **owner**: an active member row with role `owner`. If a user somehow holds both an owner and a guest row, the owner row wins.
- **guest**: an active member row with role `guest`.
- **none**: no row, a pending row (no account bound yet), or a removed row. Every operation answers **404** (`ModelNotFoundException`), never 403, so a list's existence is not confirmed.

A member who may see the list but not do something gets **403** (`AuthorizationException`): a guest editing items, an owner claiming. Invalid input gets **422** (`ValidationException`). Too many invitations get **429** (`ThrottleRequestsException`).

Message audiences:

- `guests` ("Family only") is the default for a guest's message. Owners never see it, are never sent it, and never count it.
- `everyone` ("Ask the owner") is visible to owners. An owner's own messages are always `everyone`, whatever was asked, and a reply by email lands in the audience of the email it answers.

Inference leaks closed by construction:

- Claims, releases, messages, follows and audit rows never change an item's or a list's `updated_at`. No model declares `$touches`. Claims and messages have no `updated_at` of their own, and claim quantities change through query-builder updates.
- An owner's edit or delete of a claimed item looks the same to the owner as any other edit. Claimers get a `system` message in the `guests` lane ("… changed this item after you claimed it").
- `MessageRecipients::for($message)` (mail) and `AudiencePushPolicy` (push) apply the audience rules, so owners never receive `guests` content.

## Projections: the API contract

`Projections::for(ListViewer)` returns an `OwnerProjection` or a `GuestProjection`, and both implement `ListProjection`. The guest shapes are supersets of the owner shapes.

Field names match the web UI's wire types (`resources/js/api/types.ts`).

### Item

Owner shape (`OwnerItem`):

```json
{
  "id": "01J…", "list_id": "01J…", "name": "Kettle", "url": "https://shop.example.test/kettle",
  "price_estimate_cents": 4500, "currency": "USD", "notes": null, "quantity": 2, "position": 1,
  "created_at": "…", "updated_at": "…",
  "question_count": 1
}
```

`question_count` counts `everyone`-audience messages only, never the guests lane.

Guest shape (`GuestItem`) adds:

```json
{
  "claimed_quantity": 1, "available": 1, "my_claim_quantity": 1,
  "claims": [{ "user": { "id": 7, "name": "Gwen" }, "quantity": 1, "mine": true, "created_at": "…" }],
  "message_count": 4,
  "following": true
}
```

`message_count` counts both audiences.

### List and dashboard card

Both the list and the card share `ListBase`:

```json
{
  "role": "owner", "id": "01J…", "title": "…", "occasion": "wedding", "event_date": "2027-06-12",
  "description": null, "linked_url": null, "archived_at": null, "created_at": "…", "updated_at": "…",
  "owners": [{ "id": 3, "name": "…" }], "item_count": 9, "member_count": 4
}
```

`member_count` counts the people the list is shared with: active guest members, joined or not.

- **`list()`** adds `member_id` (the viewer's member row) and `items` (item shapes for the viewer, by position). An owner's list also has `pending_member_count`: members who have not opened their invite yet.
- **Guest list and guest card** add unit counts across the list: `available_count`, `total_quantity` and `my_claim_count`.
- **`Projections::dashboard(user)`** returns `{ "mine": [owner cards], "shared": [guest cards] }`.

### Message (`message()`, `messages(item)`)

```json
{ "id": "01J…", "item_id": "01J…", "audience": "guests", "body": "…", "source": "web",
  "via_email": false, "is_system": false, "author": { "id": 7, "name": "…" }, "mine": true,
  "created_at": "…" }
```

`author` is null for a system notice. `messages()` returns only the audiences the viewer may read. `message()` throws for a message outside them.

`messages(item, before?, limit?)` (and `ListMessages`, input `before` and `limit`) returns `{ "messages": [...], "next_cursor": "01J…" | null }`: the newest page of up to 100 messages (`limit`, default and maximum 100), oldest first. Pass `next_cursor` back as `before` for the page of older messages; it is null when none are left. A `before` that is not a message the viewer may read on that item is a 422, the same for every such id.

### Member (`member()`, `members()`)

```json
{ "id": 4, "user_id": null, "name": null, "email": "invitee@example.test", "role": "guest",
  "status": "pending_signup", "invited_at": "…", "joined_at": null }
```

`status` is one of these:

- `pending_signup`: no account yet.
- `invited`: bound to an account but not opened yet.
- `joined`: has opened the list.
- `retrying` (owners only): `pending_signup`, and the identity provider was unavailable or busy, so the queue is still trying to create the sign-up invitation. Guests see `pending_signup`.

The invite dialog shows each status with Resend and Remove. For a pending sign-up it also reads `GET /lists/{list}/members/{member}/invitation` (session only, not an API operation) for the delivery state, and offers **Copy sign-up link** only when that route returned the link, which it does for the owner whose request produced it and no one else.

`email` is shown to owners, and to each member for their own row. For other viewers it is null.

### Invite suggestion (`SuggestInvitees`)

```json
{ "user_id": 9, "name": "…", "email": "…", "shared_list_count": 4, "shared_list_titles": ["…"] }
```

`shared_list_titles` holds at most three titles.

## Actions (`App\Domain\Lists\Actions`)

Each Action is a plain class with a `handle()` method. It validates its input, authorizes through `ListViewer`, runs in a transaction, and returns the projected array for the caller.

| Operation | Action | Who |
|---|---|---|
| `lists.list` | `ListLists` | anyone (their own lists) |
| `lists.get` | `ShowList` (first visit marks an invited member joined) | member |
| `lists.create` | `CreateList` (the creator becomes an owner member) | anyone |
| `lists.update` / `lists.archive` | `UpdateList` / `ArchiveList` (archived: read-only) | owner |
| `items.create` / `update` / `delete` / `reorder` | `CreateItem` / `UpdateItem` / `DeleteItem` / `ReorderItems` | owner |
| `claims.claim` | `ClaimItem` (sets the caller's quantity; row-locked) | guest |
| `claims.release` | `ReleaseClaim` | guest |
| `messages.list` / `messages.post` | `ListMessages` / `PostMessage` (web, API and inbound mail) | member |
| follow / mute | `SetItemMuted` | member |
| `members.list` | `ListMembers` | member |
| `members.invite` / `resend` / `remove` | `InviteMember` / `ResendInvitation` / `RemoveMember` | owner |
| `invites.suggest` | `SuggestInvitees` (≤8 people sharing a list with the inviter) | owner |
| sign-in | `ApplyPendingInvitations` (from `OAuthLoginController::afterSignIn`) | internal |

**Claiming.** `ClaimItem` locks the item row (`SELECT … FOR UPDATE`), reads the other guests' total, and refuses with a 422 when the request would exceed `quantity`. So two guests racing for the last unit cannot both get it.

**Over-claimed items.** The owner never sees claims, so nothing stops them lowering `quantity` below the claimed total. The item then stays over-claimed: guests see `available: 0` (never negative), a guest may always keep, lower or release their own claim, and only an increase is refused. The edit posts the usual claimer notice in the `guests` lane, which also gives the new numbers ("It now asks for 1, and 3 are claimed."). The owner's view is the same as for any edit.

**Inviting.** `InviteMember` only records the member. If the address belongs to an account here, it binds that account (`invited`); otherwise the row stays `pending`. It then fires `InvitationRequested`. A listener sends the email and, for a pending row, asks the identity provider to admit the address (`docs/IDENTITY.md`). On sign-in, pending rows whose normalised address matches the provider-verified address are bound and joined. Invitations are limited per inviter and per list per day (`InvitationLimits`).

## Events (`App\Domain\Lists\Events`)

All events dispatch after the transaction commits. The domain defines and fires them, and the mail and push layers listen.

| Event | Payload | Notes |
|---|---|---|
| `ItemClaimed` | `claim`, `item`, `claimer`, `previousQuantity` | Guest-side only. Never notify an owner. |
| `ItemReleased` | `item`, `claimer`, `quantity` | Guest-side only. |
| `MessagePosted` | `message` | Recipients: `MessageRecipients::for($message)`. |
| `InvitationRequested` | `member`, `list`, `inviter`, `resend`, `note`; `hasAccount()` | Send the invitation; for a pending row, call the provider. |
| `ItemChangedAfterClaim` | `item`, `editor`, `change` (`updated`/`deleted`), `claimerIds`, `notice` | `notice` has already gone out through `MessagePosted`, so don't email it twice. |
| `ItemAdded` | `item`, `owner` | For "new items on shared lists". |
| `MemberRemoved` | `member`, `remover`, `providerInvitationId` | Rotate the member's reply tokens, and revoke the pending provider invitation the removal ended (captured at removal, so a late revoke never touches a re-invitation). |

The listeners are in `app/Listeners/Lists`, registered by event discovery
(`tests/Feature/Lists/ListenerRegistrationTest.php` pins each event's listeners, once):

| Event | Listener | Does |
|---|---|---|
| `MessagePosted` | `SendMessageNotifications` (queued) | `ThreadMessageMail` to each follower that `MessageRecipients`, the mail `RecipientPolicy` and `ListViewer::canRead()` all allow, each with its own Reply-To token and one-click unsubscribe; `MessagePush` through `SendsPush` with `AudiencePushPolicy`. |
| `InvitationRequested` | `SendInvitation` (queued) | Account here: `InvitationMail` (co-owner copy for an owner) and `InvitationPush`. No account: the provider invitation (`docs/IDENTITY.md`); its state is on the member row (`provider_invitation_*`). |
| `ItemAdded` | `QueueNewItemsAnnouncement` | Schedules `AnnounceNewItems`, one digest per list 10 minutes out, to joined guests who turned "new items" on. Each guest's sent-marker (`notification_deliveries`, per channel) is written after their send, and the list's marker only after everyone is handled, so a retry after a failure tells the rest and nobody twice. |
| `MemberRemoved` | `RevokeRemovedMemberReplyTokens` (sync), `RevokeProviderInvitation` (queued) | Reply addresses for that list stop at once; a pending provider invitation is revoked. |
| `ItemClaimed`, `ItemReleased` | none | A claim notifies nobody: never an owner, and not co-guests either (they see it on the list). |
| `ItemChangedAfterClaim` | none | The notice is a message and goes out once, through `MessagePosted`. |

**The week-before reminder** is scheduled, not an event: `lists:send-reminders` runs
`App\Jobs\SendEventReminders` daily (16:00 UTC). For each open list whose `event_date` is seven
days out, each joined guest whose account can sign in gets one `EventReminderMail` and/or one
`EventReminderPush`, per their `reminders` email and push switches. Only a guest's copy says
"2 of 3 still available": both read the list through the recipient's own projection, and an
owner's copy (which the job never sends) has list fields only. Owners get nothing from it. A
sent-marker per (list, guest, channel) holding the date makes it idempotent per date: a rerun or a
retry after a failure reminds nobody twice, and a moved date gets its own reminder.

Every listener respects `notification_preferences` per channel: the mail side checks the email
switch, and `SendsPush` the push switch.

## The owner-blind census

`tests/Feature/Privacy/OwnerBlindCensusTest.php` seeds a list with sentinel claims, a sentinel `guests` message and a claimer notice (`tests/Support/OwnerSurfaces/CensusFixture.php`). It then runs every owner-reachable surface as an owner and scans everything returned (JSON, HTML, headers, rendered mail) for the sentinels and for claim vocabulary. Each surface must also contain owner-visible canaries, which proves the probe actually reached the list. A second test makes a round of guest activity and asserts that every owner surface is byte-identical before and after.

Surfaces are discovered, not listed by hand. `tests/Support/OwnerSurfaces/Sources/` enumerates:

- every route;
- every domain Action;
- every `ListProjection` method;
- every Mailable;
- every Notification;
- every push payload (`App\Push\PushPayload`), event listener (`app/Listeners`) and queued job
  (`app/Jobs`). Their probes replay the census list's messages, invitations and new items with
  mail faked and a push device for everyone, and scan only what reached the owners
  (`tests/Support/OwnerSurfaces/OwnerInbox.php`).

`tests/Feature/Privacy/OwnerNotificationFlowTest.php` runs the whole path through the queue:
owners who follow every item with every notification on, while guests claim, put back, post in
the family-only lane on the web and by email reply, and the owner edits and deletes claimed
items. The owners' mailbox and push devices must stay empty, and a later question to the owner
must reach them carrying none of it.

Every discovered key must be classified in `tests/Support/OwnerSurfaces/Registrations/` as one of:

- `probe`: run as an owner and scanned;
- `refused`: must refuse an owner;
- `exempt`: carries a reason.

The census fails on an unclassified or stale key. A new layer adds a Registrations file of its own, and a Source for any new kind of surface, such as an API/MCP operation registry.
