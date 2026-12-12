import { Check, ChevronLeft, ExternalLink, Gift, MessageCircle, PackageCheck, ShieldCheck, Undo2, X } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

import type { Gift as OtherGift, GiftMatch, GuestItem, GuestList, Member, Person } from '@/api/types';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

import { GuestAlreadyHave } from './AlreadyHave';
import { Avatar } from './Avatar';
import {
  availabilityLabel,
  formatEventDate,
  itemPrice,
  linkDomain,
  messageLabel,
  ownerNames,
  plural,
  safeHref,
} from './format';
import { RecordDialog, RecordingInfo } from './GuestRecording';
import { ItemBadges } from './ItemBadges';
import { ItemSpecList } from './ItemSpecs';
import { LinkedAppCard } from './LinkedAppCard';
import { OccasionBadge } from './occasions';
import { type GiftApi, OtherGifts } from './OtherGifts';
import { claimedUnits, claimStatus, type ItemFilter, type ItemSort, matchesFilter, sortItems } from './projection';
import { PurchaseNotice } from './PurchaseNotice';
import { errorText } from './Sheet';
import { type ClaimApi, useGuestClaims } from './useGuestClaims';

interface GuestListViewProps {
  guests?: Member[];
  list: GuestList;
  me: Pick<Person, 'id' | 'name'>;
  client: ClaimApi & GiftApi;
}

export function GuestListView({ list, me, client, guests = [] }: GuestListViewProps) {
  const [recording, setRecording] = useState<GuestItem | null | undefined>(undefined);
  const { changeClaim, items, toast, error, busy, claim, release, setDone, reimburse, replace, setError, undo, dismiss, clearError } = useGuestClaims(list.items, me, client);
  const [gifts, setGifts] = useState<OtherGift[]>(list.gifts);
  const [matches, setMatches] = useState<GiftMatch[]>(list.gift_matches);
  useEffect(() => setGifts(list.gifts), [list.gifts]);
  useEffect(() => setMatches(list.gift_matches), [list.gift_matches]);

  useEffect(() => {
    const target = window.location.hash.slice(1);
    if (/^(claim|gift)-/.test(target)) document.getElementById(target)?.scrollIntoView?.({ block: 'center' });
  }, [list.id]);

  const link = async (match: GiftMatch) => {
    try {
      replace(await client.linkGift(match.gift_id, match.item_id));
      setGifts((prev) => prev.filter((g) => g.id !== match.gift_id));
      setMatches((prev) => prev.filter((m) => m.gift_id !== match.gift_id));
    } catch (e) {
      setError(errorText(e));
    }
  };
  const dismissMatch = async (match: GiftMatch) => {
    setMatches((prev) => prev.filter((m) => m.id !== match.id));
    try {
      await client.dismissMatch(match.id);
    } catch (e) {
      setMatches((prev) => [...prev, match]);
      setError(errorText(e));
    }
  };
  const [filter, setFilter] = useState<ItemFilter>('all');
  const [sort, setSort] = useState<ItemSort>('list');
  const owner = ownerNames(list.owners);

  const counts = useMemo(
    () => ({
      all: items.length,
      available: items.filter((i) => matchesFilter(i, 'available')).length,
      claimed: items.filter((i) => matchesFilter(i, 'claimed')).length,
    }),
    [items],
  );
  const availableUnits = items.reduce((n, i) => n + i.available, 0);
  const totalUnits = items.reduce((n, i) => n + i.quantity, 0);
  const mine = items.filter((i) => i.my_claim_quantity > 0);
  const visible = sortItems(
    items.filter((i) => matchesFilter(i, filter)),
    sort,
  );
  const hasPriorities = items.some((i) => (i.priority ?? 'normal') !== 'normal');
  const date = formatEventDate(list.event_date);

  return (
    <div className='flex flex-col gap-6'>
      {recording !== undefined ? (
        <RecordDialog guests={guests} item={recording} onClose={() => setRecording(undefined)}
          onSave={async (input, name, quantity, done) => {
            if (recording && client.recordClaim) {
              replace(await client.recordClaim(recording.id, { ...input, quantity, done }));
            } else if (!recording) {
              const gift = await client.addGift(list.id, { ...input, name });
              setGifts((previous) => [...previous, gift]);
            }
          }}
        />
      ) : null}
      <a href='/' className='inline-flex min-h-11 items-center gap-1 self-start text-sm font-medium'>
        <ChevronLeft className='size-4' aria-hidden='true' />
        Shared with you
      </a>

      <header className='flex flex-col gap-2.5'>
        <div className='flex flex-wrap items-center gap-2.5'>
          <Avatar name={list.owners[0]?.name} />
          <span className='text-[15px] text-muted-foreground'>{owner}'s list</span>
          <OccasionBadge occasion={list.occasion} />
        </div>
        <h1 className='text-3xl leading-tight font-bold tracking-tight text-balance sm:text-4xl'>{list.title}</h1>
        <p className='m-0 flex flex-wrap gap-x-4 gap-y-1 text-[15px]'>
          {date ? <span>{date}</span> : null}
          <span>{availabilityLabel(availableUnits, totalUnits)}</span>
          <span>Shared with {list.member_count}</span>
        </p>
        {list.description ? <p className='m-0 max-w-2xl text-[15px] leading-relaxed text-foreground/80'>{list.description}</p> : null}
      </header>

      {list.linked_url ? <LinkedAppCard url={list.linked_url} /> : null}

      <div className='flex flex-wrap items-start gap-7'>
        <div className='flex min-w-0 flex-[999_1_32rem] flex-col gap-4'>
          <div className='flex flex-wrap items-center justify-between gap-x-4 gap-y-2'>
            <div role='group' aria-label='Show items' className='flex flex-wrap gap-1.5'>
              {(
                [
                  ['all', `All · ${counts.all}`],
                  ['available', `Available · ${counts.available}`],
                  ['claimed', `Claimed · ${counts.claimed}`],
                ] as const
              ).map(([value, label]) => (
                <button
                  key={value}
                  type='button'
                  aria-pressed={filter === value}
                  onClick={() => setFilter(value)}
                  className={cn(
                    'min-h-11 rounded-full border px-4 text-sm font-semibold transition-colors',
                    filter === value
                      ? 'border-inverse bg-inverse text-inverse-foreground'
                      : 'border-input bg-card text-foreground hover:bg-accent',
                  )}
                >
                  {label}
                </button>
              ))}
            </div>
            <label className='inline-flex items-center gap-2 text-sm text-muted-foreground'>
              Sort
              <select
                value={sort}
                onChange={(e) => setSort(e.target.value as ItemSort)}
                className='min-h-11 rounded-full border border-input bg-card px-3.5 text-sm font-semibold text-foreground'
              >
                <option value='list'>{owner}'s order</option>
                {hasPriorities ? <option value='priority'>Most wanted first</option> : null}
                <option value='price'>Lowest price first</option>
              </select>
            </label>
          </div>
          <p className='-mt-1 m-0 text-[13px]'>Claiming marks an item taken for everyone here except {owner}.</p>

          {error ? (
            <div role='alert' className='flex items-center justify-between gap-3 rounded-xl border border-destructive/40 px-4 py-3 text-sm text-destructive'>
              {error}
              <Button variant='ghost' size='icon-sm' aria-label='Dismiss' onClick={clearError}>
                <X />
              </Button>
            </div>
          ) : null}

          <ul className='m-0 flex list-none flex-col gap-3 p-0'>
            {visible.map((item) => (
              <GuestItemCard
                key={item.id}
                item={item}
                busy={busy.has(item.id)}
                canRecord={!!client.recordClaim && guests.length > 0 && item.available > 0}
                onRecord={() => setRecording(item)}
                onConfirm={() => { const confirm = client.confirmClaim; if (confirm) void changeClaim(item.id, () => confirm(item.id)); }}
                onWithdraw={(id) => { const withdraw = client.withdrawClaim; if (withdraw) void changeClaim(item.id, () => withdraw(item.id, id)); }}
                onCorrect={(quantity) => void changeClaim(item.id, () => client.claim(item.id, quantity))}
                onClaim={() => void claim(item.id)}
                onRelease={() => void release(item.id)}
                onReimburse={() => void reimburse(item.id, !item.my_claim_reimbursed)}
                onDone={(done) => void setDone(item.id, done)}
                matches={matches.filter((m) => m.item_id === item.id)}
                gifts={gifts}
                onLink={(m) => void link(m)}
                onDismissMatch={(m) => void dismissMatch(m)}
              />
            ))}
            {visible.length === 0 ? (
              <li className='rounded-2xl border border-dashed border-input px-5 py-8 text-center text-[15px]'>
                {filter === 'available' ? 'Everything has been claimed.' : filter === 'claimed' ? 'Nothing claimed yet.' : 'No items yet.'}
              </li>
            ) : null}
          </ul>
        </div>

        <aside aria-label='Your gifts' className='flex flex-[1_1_17rem] flex-col gap-4'>
          <section className='flex flex-col gap-3 rounded-2xl border bg-card p-5'>
            <h2 className='text-lg font-semibold'>You're getting</h2>
            {mine.length > 0 ? (
              <ul className='m-0 flex list-none flex-col gap-2.5 p-0'>
                {mine.map((m) => (
                  <li key={m.id} className='flex justify-between gap-3 text-[15px] text-foreground'>
                    <span>
                      {m.name}
                      {m.my_claim_quantity > 1 ? <span className='text-muted-foreground'> × {m.my_claim_quantity}</span> : null}
                    </span>
                    <span className='whitespace-nowrap text-muted-foreground'>{itemPrice(m)}</span>
                  </li>
                ))}
              </ul>
            ) : (
              <p className='m-0 text-[15px]'>Nothing yet. Pick something on the list and it shows up here.</p>
            )}
          </section>
          <GuestAlreadyHave owner={owner} entries={list.already_have ?? []} />
          <OtherGifts onRecord={guests.length > 0 ? () => setRecording(null) : undefined} entries={list.already_have} listId={list.id} owner={owner} gifts={gifts} client={client} onChange={setGifts} />
          <section className='flex items-start gap-3 rounded-2xl bg-info px-5 py-4 text-info-foreground'>
            <ShieldCheck className='mt-0.5 size-5 shrink-0' aria-hidden='true' />
            <p className='m-0 text-sm leading-relaxed text-info-foreground'>
              {owner} can't see claims or family-only conversations, so the surprise is safe. Everyone else on this list can.
            </p>
          </section>
        </aside>
      </div>

      {toast ? (
        <div
          role='status'
          className='fixed bottom-safe left-1/2 z-40 flex w-max max-w-[calc(100%-2rem)] -translate-x-1/2 items-center gap-3 rounded-2xl bg-inverse py-2.5 pr-2.5 pl-4 text-inverse-foreground shadow-xl'
        >
          <Gift className='size-5 shrink-0 text-claimed-border' aria-hidden='true' />
          <span className='text-[15px]'>
            {items.find((i) => i.id === toast.itemId)?.self_purchased ? "You're giving" : "You're getting"} “{toast.name}”.<span className='max-sm:hidden'> It's marked taken for everyone else.</span>
          </span>
          <button
            type='button'
            onClick={() => void undo()}
            className='inline-flex min-h-11 items-center gap-1.5 rounded-xl bg-inverse-foreground px-3.5 text-sm font-semibold text-inverse'
          >
            <Undo2 className='size-4' aria-hidden='true' />
            Undo
          </button>
          <button type='button' aria-label='Dismiss' onClick={dismiss} className='flex size-11 items-center justify-center rounded-xl'>
            <X className='size-4' aria-hidden='true' />
          </button>
        </div>
      ) : null}
    </div>
  );
}

interface GuestItemCardProps {
  item: GuestItem;
  busy: boolean;
  canRecord: boolean;
  onRecord: () => void;
  onConfirm: () => void;
  onWithdraw: (recording: string) => void;
  onCorrect: (quantity: number) => void;
  onClaim: () => void;
  onRelease: () => void;
  onReimburse: () => void;
  onDone: (done: boolean) => void;
  matches: GiftMatch[];
  gifts: OtherGift[];
  onLink: (match: GiftMatch) => void;
  onDismissMatch: (match: GiftMatch) => void;
}

function GuestItemCard({ item, busy, canRecord, onRecord, onConfirm, onWithdraw, onCorrect, onClaim, onRelease, onDone, onReimburse, matches, gifts, onLink, onDismissMatch }: GuestItemCardProps) {
  const status = claimStatus(item);
  const href = item.self_purchased ? null : safeHref(item.url);
  const domain = linkDomain(item.url);
  const price = itemPrice(item);
  const others = item.claims.filter((c) => !c.mine);
  const multi = item.quantity > 1;
  const claimed = claimedUnits(item);

  return (
    <li
      id={`claim-${item.id}`}
      className={cn(
        'flex flex-wrap items-start gap-x-5 gap-y-4 rounded-2xl border p-4 text-foreground sm:px-5.5 sm:py-5',
        status === 'mine' ? 'border-claimed-border bg-card' : status === 'taken' ? 'bg-muted/60' : 'bg-card',
      )}
    >
      <div className='flex min-w-0 flex-[999_1_22rem] flex-col gap-2'>
        <div className='flex flex-wrap items-baseline gap-x-3 gap-y-1'>
          <h2 className='text-lg font-semibold'>{item.name}</h2>
          {price ? <span className='text-[15px] text-muted-foreground'>{price}</span> : null}
          <ItemBadges item={item} className='self-center' />
        </div>
        <ItemSpecList specs={item.specs ?? []} />
        <PurchaseNotice item={item} />
        {item.notes ? <p className='m-0 text-[15px] leading-relaxed text-foreground/80'>{item.notes}</p> : null}

        {multi ? (
          <div className='flex flex-col gap-1.5 pt-1'>
            <div
              role='progressbar'
              aria-label={`${claimed} of ${item.quantity} claimed`}
              aria-valuemin={0}
              aria-valuemax={item.quantity}
              aria-valuenow={claimed}
              className='h-2 w-full max-w-sm overflow-hidden rounded-full bg-secondary'
            >
              <div className='h-full rounded-full bg-primary transition-[width]' style={{ width: `${(claimed / item.quantity) * 100}%` }} />
            </div>
            <span className='text-[13px] text-muted-foreground'>
              {item.available} of {item.quantity} still needed
              {others.length > 0 ? ` · ${others.map((c) => `${c.user.name} has ${c.quantity}`).join(', ')}` : ''}
            </span>
          </div>
        ) : null}

        {item.claims.map((claim) => claim.recording ? (
          <div key={claim.recording.id} className='text-sm'>
            {claim.mine ? 'Your claim' : `${claim.user.name}’s claim`} · {claim.quantity}
            <RecordingInfo recording={claim.recording} created={claim.created_at} mine={claim.mine} busy={busy}
              onConfirm={onConfirm} onWithdraw={() => onWithdraw(claim.recording!.id)} />
            {claim.mine && (multi || claim.quantity > 1) ? (
              <form className='mt-2 flex items-center gap-2' onSubmit={(event) => {
                event.preventDefault();
                onCorrect(Number(new FormData(event.currentTarget).get('quantity')));
              }}>
                <input className='w-20 rounded-md border p-2' name='quantity' type='number' aria-label='Your quantity' required min={1}
                  max={claim.quantity + item.available} defaultValue={claim.quantity} />
                <Button size='sm' variant='outline' disabled={busy}>Update quantity</Button>
              </form>
            ) : null}
          </div>
        ) : null)}

        {matches.map((m) => {
          const gift = gifts.find((g) => g.id === m.gift_id);
          if (!gift) return null;
          return (
            <div key={m.id} role='note' className='flex flex-col gap-2 rounded-xl bg-info px-3.5 py-3 text-sm text-info-foreground'>
              <span>
                {gift.mine ? (
                  <>Is this the “{gift.name}” you already got?</>
                ) : (
                  <>
                    {gift.user.name} may already have this: “{gift.name}”.
                  </>
                )}
                {m.reason ? <span className='block text-[13px] opacity-80'>{m.reason}</span> : null}
              </span>
              {gift.mine ? (
                <span className='flex flex-wrap gap-2'>
                  <Button size='sm' onClick={() => onLink(m)}>
                    Yes, that's it
                  </Button>
                  <Button size='sm' variant='outline' onClick={() => onDismissMatch(m)}>
                    No
                  </Button>
                </span>
              ) : null}
            </div>
          );
        })}

        <div className='flex flex-wrap items-center gap-x-4'>
          {href ? (
            <a href={href} target='_blank' rel='noopener noreferrer nofollow' className='inline-flex min-h-11 items-center gap-1.5 text-sm font-medium'>
              <ExternalLink className='size-4' aria-hidden='true' />
              {domain}
            </a>
          ) : null}
          <a
            href={`/lists/${encodeURIComponent(item.list_id)}/items/${encodeURIComponent(item.id)}`}
            className='inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-foreground/80 no-underline'
          >
            <MessageCircle className='size-4' aria-hidden='true' />
            {messageLabel(item.message_count)}
          </a>
        </div>
      </div>

      <div className='flex w-full flex-col items-stretch gap-2 sm:w-auto sm:min-w-44 sm:items-end'>
        {status === 'mine' ? (
          <>
            <span className='inline-flex items-center justify-center gap-1.5 self-start rounded-full bg-claimed px-3 py-2 text-sm font-semibold text-claimed-foreground sm:self-end'>
              <Check className='size-4' aria-hidden='true' />
              {item.self_purchased ? (item.my_claim_done ? 'Handed over' : "You're giving this") : item.my_claim_done
                ? item.my_claim_quantity > 1
                  ? `You got ${item.my_claim_quantity}`
                  : 'You got this'
                : item.my_claim_quantity > 1
                  ? `You're getting ${item.my_claim_quantity}`
                  : "You're getting this"}
            </span>
            <div className='grid grid-cols-2 gap-2 sm:flex sm:flex-col sm:items-stretch'>
              {item.self_purchased ? (
                <Button variant='outline' disabled={busy} aria-pressed={!!item.my_claim_reimbursed} onClick={onReimburse}>
                  {item.my_claim_reimbursed ? 'Undo reimbursement' : 'Mark reimbursed'}
                </Button>
              ) : null}
              <Button
                variant={item.my_claim_done ? 'outline' : 'default'}
                className='h-11 text-sm font-semibold'
                disabled={busy}
                aria-pressed={item.my_claim_done}
                onClick={() => onDone(!item.my_claim_done)}
              >
                <PackageCheck aria-hidden='true' />
                {item.my_claim_done ? 'Not done yet' : item.self_purchased ? 'Mark handed over' : 'Mark as done'}
              </Button>
              <Button variant='outline' className='h-11 text-sm font-semibold' disabled={busy} onClick={onRelease}>
                <Undo2 aria-hidden='true' />
                Put it back
              </Button>
            </div>
            <span className='text-[13px] text-muted-foreground sm:text-right'>
              {item.self_purchased ? 'Reimburse the owner outside the app.' : item.my_claim_done ? 'Everyone else sees you have it' : 'Mark it done once you have bought it'}
            </span>
          </>
        ) : null}

        {status === 'available' ? (
          <>
            <Button className='h-12 text-[15px] font-semibold sm:h-11' disabled={busy} onClick={onClaim}>
              <Gift aria-hidden='true' />
              {item.self_purchased ? 'Claim to give' : multi && claimed > 0 ? "I'll get one" : "I'll get this"}
            </Button>
          </>
        ) : null}

        {canRecord ? <Button variant='ghost' className='text-sm' disabled={busy} onClick={onRecord}>Claim for someone else</Button> : null}
        {status === 'taken' || (status === 'available' && others.length > 0 && !multi) ? (
          <ClaimedBy item={item} />
        ) : null}
      </div>
    </li>
  );
}

function ClaimedBy({ item }: { item: GuestItem }) {
  const others = item.claims.filter((c) => !c.mine);
  const first = others[0];
  if (!first) return null;
  const names = others.length === 1 ? first.user.name : `${first.user.name} + ${plural(others.length - 1, 'other')}`;
  return (
    <>
      <span className='inline-flex items-center gap-2 self-start rounded-full bg-secondary py-1.5 pr-3 pl-1.5 text-sm font-medium text-secondary-foreground sm:self-end'>
        <Avatar name={first.user.name} size='sm' className='border-2 border-card' />
        {others.every((c) => c.done) ? 'Got by' : 'Claimed by'} {names}
      </span>
    </>
  );
}
