import { Check, Plus } from 'lucide-react';
import { useEffect, useState } from 'react';

import { api } from '@/api/client';
import type { GuestListSummary, ListInput, ListsIndex, OwnerListSummary } from '@/api/types';

import { Avatar } from './Avatar';
import { availabilityLabel, firstName, formatEventDate, ownerNames, plural } from './format';
import { InstallPromptSlot } from './InstallPromptSlot';
import { NewListDialog } from './NewListDialog';
import { OccasionBadge } from './occasions';
import { PageError, PageLoading } from './PageState';
import { errorText } from './Sheet';

interface DashboardProps {
  userName: string;
  /** Open the new-list sheet on load (`/?new=1`, from the navbar). */
  startNew?: boolean;
  createList?: (input: ListInput) => Promise<{ id: string }>;
}

export function Dashboard({ userName, startNew = false, createList = api.createList }: DashboardProps) {
  const [lists, setLists] = useState<ListsIndex | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [newOpen, setNewOpen] = useState(startNew);

  useEffect(() => {
    api.listLists().then(setLists, (e: unknown) => setError(errorText(e)));
  }, []);

  return (
    <div className='flex flex-col gap-10 sm:gap-11'>
      <div className='flex flex-col gap-1.5'>
        <h1 className='text-3xl leading-tight font-bold tracking-tight sm:text-4xl'>Hi, {firstName({ name: userName })}</h1>
        <p className='m-0 text-base'>Your lists, and the lists your family has shared with you.</p>
      </div>

      <InstallPromptSlot variant='card' />

      {error ? <PageError message={error} /> : null}
      {!lists && !error ? <PageLoading /> : null}
      {lists ? <DashboardLists lists={lists} onNew={() => setNewOpen(true)} /> : null}

      <NewListDialog open={newOpen} onOpenChange={setNewOpen} onCreate={createList} />
    </div>
  );
}

interface DashboardListsProps {
  lists: ListsIndex;
  onNew: () => void;
}

export function DashboardLists({ lists, onNew }: DashboardListsProps) {
  return (
    <>
      <section aria-labelledby='yours' className='flex flex-col gap-4'>
        <div className='flex flex-wrap items-baseline justify-between gap-3'>
          <h2 id='yours' className='text-2xl font-semibold'>
            Your lists
          </h2>
          <p className='m-0 text-sm'>You won't see what's been claimed on your own lists.</p>
        </div>
        <div className='grid grid-cols-[repeat(auto-fill,minmax(min(100%,18.75rem),1fr))] gap-4'>
          {lists.mine.map((l) => (
            <OwnerCard key={l.id} list={l} />
          ))}
          <button
            type='button'
            onClick={onNew}
            className='flex min-h-36 flex-col items-center justify-center gap-2 rounded-2xl border-[1.5px] border-dashed border-input p-5 text-[15px] font-semibold text-primary hover:bg-card'
          >
            <Plus className='size-6' aria-hidden='true' />
            Start a new list
          </button>
        </div>
      </section>

      <section aria-labelledby='shared' className='flex flex-col gap-4'>
        <h2 id='shared' className='text-2xl font-semibold'>
          Shared with you
        </h2>
        {lists.shared.length > 0 ? (
          <div className='grid grid-cols-[repeat(auto-fill,minmax(min(100%,18.75rem),1fr))] gap-4'>
            {lists.shared.map((l) => (
              <GuestCard key={l.id} list={l} />
            ))}
          </div>
        ) : (
          <p className='m-0 text-[15px]'>When someone invites you to their list, it shows up here.</p>
        )}
      </section>
    </>
  );
}

const cardClass =
  'flex flex-col gap-3.5 rounded-2xl border bg-card p-5 text-card-foreground no-underline transition-colors hover:border-input hover:no-underline sm:p-5.5';

/** Owner card: date, item count and "Shared with N". Never claim data. */
function OwnerCard({ list }: { list: OwnerListSummary }) {
  const date = formatEventDate(list.event_date);
  const others = Math.max(0, list.member_count - list.owners.length);
  return (
    <a href={`/lists/${encodeURIComponent(list.id)}`} className={cardClass}>
      <OccasionBadge occasion={list.occasion} />
      <span className='text-xl leading-snug font-semibold'>{list.title}</span>
      <span className='flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted-foreground'>
        {date ? <span>{date}</span> : null}
        <span>{plural(list.item_count, 'item')}</span>
        <span>{others === 0 ? 'Not shared yet' : `Shared with ${others}`}</span>
      </span>
    </a>
  );
}

function GuestCard({ list }: { list: GuestListSummary }) {
  const date = formatEventDate(list.event_date);
  return (
    <a href={`/lists/${encodeURIComponent(list.id)}`} className={cardClass}>
      <span className='flex items-center gap-2.5'>
        <Avatar name={list.owners[0]?.name} />
        <span className='text-sm text-muted-foreground'>From {ownerNames(list.owners)}</span>
        <OccasionBadge occasion={list.occasion} className='ml-auto' />
      </span>
      <span className='text-xl leading-snug font-semibold'>{list.title}</span>
      <span className='flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted-foreground'>
        {date ? <span>{date}</span> : null}
        <span>{availabilityLabel(list.available_count, list.total_quantity)}</span>
      </span>
      {list.my_claim_count > 0 ? (
        <span className='inline-flex items-center gap-1.5 self-start rounded-full bg-claimed px-2.5 py-1 text-[13px] font-semibold text-claimed-foreground'>
          <Check className='size-3.5' aria-hidden='true' />
          You claimed {list.my_claim_count}
        </span>
      ) : null}
    </a>
  );
}
