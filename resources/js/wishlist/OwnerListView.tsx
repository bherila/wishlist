import { ChevronLeft, EyeOff, Link as LinkIcon, MessageCircleQuestion, Pencil, Plus, UserPlus } from 'lucide-react';

import type { AlreadyHave, OwnerItem, OwnerList } from '@/api/types';
import { Button } from '@/components/ui/button';

import { type AlreadyHaveApi, OwnerAlreadyHave } from './AlreadyHave';
import { Avatar } from './Avatar';
import { formatEventDate, formatPrice, linkDomain, plural, safeHref } from './format';
import { ItemBadges } from './ItemBadges';
import { ItemOptionList } from './ItemOptions';
import { ItemSpecList } from './ItemSpecs';
import { LinkedAppCard } from './LinkedAppCard';
import { OccasionBadge } from './occasions';
import { toOwnerList } from './projection';

interface OwnerListViewProps {
  list: OwnerList;
  /** Member names for the avatar stack, if the members list has loaded. */
  memberNames?: string[];
  onAddItem: () => void;
  /** Opens the editor, which is also where an item is removed. */
  onEditItem: (item: OwnerItem) => void;
  onInvite: () => void;
  /** Adds and removes "Already have" entries; without it the section is read-only. */
  alreadyHaveClient?: AlreadyHaveApi;
  onAlreadyHaveChange?: (entries: AlreadyHave[]) => void;
}

/**
 * The owner's view of their own list. It never renders claim UI: the list is re-projected
 * through `toOwnerList`, which drops any claim fields a payload might carry.
 */
export function OwnerListView({
  list: payload,
  memberNames = [],
  onAddItem,
  onEditItem,
  onInvite,
  alreadyHaveClient,
  onAlreadyHaveChange,
}: OwnerListViewProps) {
  const list = toOwnerList(payload);
  const date = formatEventDate(list.event_date);
  const others = Math.max(0, list.member_count - list.owners.length);
  const stack = memberNames.slice(0, 4);
  const extra = Math.max(0, others - stack.length);

  return (
    <div className='flex flex-col gap-6'>
      <a href='/' className='inline-flex min-h-11 items-center gap-1 self-start text-sm font-medium'>
        <ChevronLeft className='size-4' aria-hidden='true' />
        My lists
      </a>

      <div className='flex flex-wrap items-end justify-between gap-5'>
        <div className='flex min-w-0 flex-col gap-2.5'>
          <OccasionBadge occasion={list.occasion} />
          <h1 className='text-3xl leading-tight font-bold tracking-tight text-balance sm:text-4xl'>{list.title}</h1>
          <p className='m-0 flex flex-wrap gap-x-4 gap-y-1 text-[15px]'>
            {date ? <span>{date}</span> : null}
            <span>{plural(list.items.length, 'item')}</span>
          </p>
          {list.description ? <p className='m-0 max-w-2xl text-[15px] leading-relaxed text-foreground/80'>{list.description}</p> : null}
        </div>
        <div className='grid w-full grid-cols-2 gap-2.5 sm:flex sm:w-auto'>
          <Button variant='outline' className='h-11 text-[15px] font-semibold' onClick={onAddItem}>
            <Plus aria-hidden='true' />
            Add item
          </Button>
          <Button className='h-11 text-[15px] font-semibold' onClick={onInvite}>
            <UserPlus aria-hidden='true' />
            Invite people
          </Button>
        </div>
      </div>

      <div className='flex items-start gap-3 rounded-2xl bg-info px-4 py-3 text-sm leading-relaxed text-info-foreground'>
        <EyeOff className='mt-0.5 size-4.5 shrink-0' aria-hidden='true' />
        <span>
          <strong className='font-semibold'>Surprise mode is on.</strong> Your guests see what's claimed; you don't. Change items any time.
        </span>
      </div>

      {list.linked_url ? <LinkedAppCard url={list.linked_url} /> : null}

      <div className='flex flex-wrap items-center gap-3 text-sm text-muted-foreground'>
        {stack.length > 0 ? (
          <span className='flex'>
            {stack.map((n, i) => (
              <Avatar key={`${n}-${i}`} name={n} className={i > 0 ? '-ml-2 border-2 border-background' : 'border-2 border-background'} />
            ))}
            {extra > 0 ? <Avatar name='' label={`+${extra}`} className='-ml-2 border-2 border-background' /> : null}
          </span>
        ) : null}
        <span>
          {others === 0 ? 'Not shared with anyone yet' : `Shared with ${plural(others, 'person', 'people')}`}
          {list.pending_member_count > 0
            ? ` · ${list.pending_member_count} ${list.pending_member_count === 1 ? "hasn't" : "haven't"} opened their invite yet`
            : ''}
        </span>
        <button type='button' onClick={onInvite} className='min-h-11 font-semibold text-primary hover:underline'>
          Manage
        </button>
      </div>

      <ul className='m-0 flex list-none flex-col gap-3 p-0'>
        {list.items.map((item) => (
          <OwnerItemCard key={item.id} item={item} onEdit={() => onEditItem(item)} />
        ))}
        {list.items.length === 0 ? (
          <li className='flex flex-col items-center gap-3 rounded-2xl border border-dashed border-input px-5 py-10 text-center'>
            <p className='m-0 text-[15px]'>Your list is empty. Add the first thing you'd love.</p>
            <Button className='h-11' onClick={onAddItem}>
              <Plus aria-hidden='true' />
              Add item
            </Button>
          </li>
        ) : null}
      </ul>

      {alreadyHaveClient && onAlreadyHaveChange ? (
        <OwnerAlreadyHave
          listId={list.id}
          entries={list.already_have}
          client={alreadyHaveClient}
          onChange={onAlreadyHaveChange}
          readOnly={list.archived_at !== null}
        />
      ) : null}
    </div>
  );
}

interface OwnerItemCardProps {
  item: OwnerItem;
  onEdit: () => void;
}

function OwnerItemCard({ item, onEdit }: OwnerItemCardProps) {
  const href = safeHref(item.url);
  const price = formatPrice(item.price_estimate_cents, item.currency);
  return (
    <li className='flex items-start gap-3 rounded-2xl border bg-card p-4 text-foreground sm:gap-5 sm:px-5.5 sm:py-5'>
      <div className='flex min-w-0 flex-1 flex-col gap-2'>
        <div className='flex flex-wrap items-baseline gap-x-3 gap-y-1'>
          <h2 className='text-lg font-semibold'>
            <button type='button' onClick={onEdit} className='text-left hover:underline'>
              {item.name}
            </button>
          </h2>
          {price ? <span className='text-[15px] text-muted-foreground'>{price}</span> : null}
          {item.quantity > 1 ? <span className='text-[15px] text-muted-foreground'>× {item.quantity}</span> : null}
          <ItemBadges item={item} className='self-center' />
        </div>
        <ItemSpecList specs={item.specs ?? []} />
        <ItemOptionList options={item.options ?? []} currency={item.currency} />
        {item.notes ? <p className='m-0 text-[15px] leading-relaxed text-foreground/80'>{item.notes}</p> : null}
        <div className='flex flex-wrap items-center gap-x-4'>
          {href ? (
            <a href={href} target='_blank' rel='noopener noreferrer nofollow' className='inline-flex min-h-11 items-center gap-1.5 text-sm font-medium'>
              <LinkIcon className='size-4' aria-hidden='true' />
              {linkDomain(href)}
            </a>
          ) : null}
          {item.question_count > 0 ? (
            <a
              href={`/lists/${encodeURIComponent(item.list_id)}/items/${encodeURIComponent(item.id)}`}
              className='inline-flex min-h-11 items-center gap-1.5 text-sm font-medium'
            >
              <MessageCircleQuestion className='size-4' aria-hidden='true' />
              {item.question_count === 1 ? '1 question' : `${item.question_count} questions`}
            </a>
          ) : null}
        </div>
      </div>
      <Button variant='ghost' size='icon-lg' className='size-11 shrink-0' aria-label={`Edit ${item.name}`} onClick={onEdit}>
        <Pencil className='size-5' />
      </Button>
    </li>
  );
}
