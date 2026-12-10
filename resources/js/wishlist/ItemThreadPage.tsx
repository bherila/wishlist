import { ChevronLeft, ExternalLink, Lock, Mail, MessageCircleQuestion } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

import { api } from '@/api/client';
import type { GuestItem, Message, MessageInput, MessageThread } from '@/api/types';
import { Checkbox } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';

import { Avatar } from './Avatar';
import { Composer } from './Composer';
import { formatPrice, formatTimestamp, linkDomain, ownerNames, safeHref } from './format';
import { ItemBadges } from './ItemBadges';
import { ItemOptionList } from './ItemOptions';
import { ItemSpecList } from './ItemSpecs';
import { PageError, PageLoading } from './PageState';
import { ownerVisibleMessages, toOwnerItem } from './projection';
import { errorText } from './Sheet';

interface ItemThreadPageProps {
  listId: string;
  itemId: string;
}

export function ItemThreadPage({ listId, itemId }: ItemThreadPageProps) {
  const [thread, setThread] = useState<MessageThread | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    api.listMessages(itemId).then(setThread, (e: unknown) => setError(errorText(e)));
  }, [itemId]);
  useEffect(load, [load]);

  if (error) return <PageError message={error} />;
  if (!thread) return <PageLoading />;

  return (
    <ItemThreadView
      listId={listId}
      thread={thread}
      onSend={async (input) => {
        await api.postMessage(itemId, input);
        load();
      }}
      onFollowChange={(following) => {
        setThread((t) => (t ? { ...t, muted: !following, ...(t.following === undefined ? {} : { following }) } : t));
        api.setFollowing(itemId, following).catch((e: unknown) => setError(errorText(e)));
      }}
    />
  );
}

/**
 * Whether the viewer gets email for new messages. A guest's payload carries
 * `following`; an owner's deliberately does not (the owner-blind census), so the
 * owner's own `muted` is the only state to read.
 */
export function emailsOn(thread: MessageThread): boolean {
  return !thread.muted && (thread.following ?? true);
}

interface ItemThreadViewProps {
  listId: string;
  thread: MessageThread;
  onSend: (input: MessageInput) => Promise<unknown>;
  onFollowChange: (following: boolean) => void;
}

export function ItemThreadView({ listId, thread, onSend, onFollowChange }: ItemThreadViewProps) {
  const isOwner = thread.role === 'owner';
  const owner = ownerNames(thread.list.owners);
  // Owners only ever see the `everyone` lane and no claim data, whatever the payload holds.
  const item = isOwner ? toOwnerItem(thread.item) : thread.item;
  const messages = isOwner ? ownerVisibleMessages(thread.messages) : thread.messages;
  const guestItem = !isOwner && 'claims' in item ? (item as GuestItem) : null;
  const href = safeHref(item.url);
  const price = formatPrice(item.price_estimate_cents, item.currency);

  return (
    <div className='flex flex-col gap-6'>
      <a href={`/lists/${encodeURIComponent(listId)}`} className='inline-flex min-h-11 items-center gap-1 self-start text-sm font-medium'>
        <ChevronLeft className='size-4' aria-hidden='true' />
        {thread.list.title}
      </a>

      <div className='flex flex-wrap items-start gap-7'>
        <section aria-label='Item' className='flex flex-[1_1_18rem] flex-col gap-3 rounded-2xl border bg-card p-5'>
          <h1 className='text-2xl leading-tight font-bold tracking-tight'>{item.name}</h1>
          {price ? <p className='m-0 text-[15px]'>{price}</p> : null}
          <ItemBadges item={item} className='self-start' />
          <ItemSpecList specs={item.specs ?? []} />
          <ItemOptionList options={item.options ?? []} currency={item.currency} />
          {item.notes ? <p className='m-0 text-[15px] leading-relaxed text-foreground/80'>{item.notes}</p> : null}
          {href ? (
            <a href={href} target='_blank' rel='noopener noreferrer nofollow' className='inline-flex min-h-11 items-center gap-1.5 self-start text-sm font-medium'>
              <ExternalLink className='size-4' aria-hidden='true' />
              {linkDomain(href)}
            </a>
          ) : null}
          {guestItem ? (
            <>
              <div className='h-px bg-border' />
              {guestItem.claims.length > 0 ? (
                guestItem.claims.map((c) => (
                  <span
                    key={String(c.user.id)}
                    className={cn(
                      'inline-flex items-center gap-2 self-start rounded-full py-1.5 pr-3 pl-1.5 text-sm font-medium',
                      c.mine ? 'bg-claimed text-claimed-foreground' : 'bg-secondary text-secondary-foreground',
                    )}
                  >
                    <Avatar name={c.user.name} size='sm' />
                    {c.mine ? "You're getting this" : `Claimed by ${c.user.name}`}
                    {c.quantity > 1 ? ` × ${c.quantity}` : ''}
                  </span>
                ))
              ) : (
                <span className='text-sm text-muted-foreground'>Nobody has claimed this yet.</span>
              )}
              <p className='m-0 text-[13px]'>Family-only messages are hidden from {owner}. “Ask {owner}” messages are not.</p>
            </>
          ) : (
            <p className='m-0 text-[13px]'>You see questions people asked you, and your answers. Everything else stays a surprise.</p>
          )}
        </section>

        <section aria-labelledby='convo' className='flex min-w-0 flex-[999_1_28rem] flex-col gap-4'>
          <div className='flex flex-wrap items-center justify-between gap-3'>
            <h2 id='convo' className='text-xl font-semibold'>
              {isOwner ? 'Questions' : 'Conversation'}
            </h2>
            <label className='inline-flex min-h-11 cursor-pointer items-center gap-2.5 text-sm font-medium'>
              <Checkbox checked={emailsOn(thread)} onCheckedChange={(v) => onFollowChange(v === true)} />
              Email me new messages
            </label>
          </div>

          <ol className='m-0 flex list-none flex-col gap-4 p-0'>
            {messages.map((m) => (
              <MessageRow key={m.id} message={m} ownerName={owner} showAudience={!isOwner} />
            ))}
            {messages.length === 0 ? (
              <li className='rounded-2xl border border-dashed border-input px-5 py-8 text-center text-[15px] text-muted-foreground'>
                {isOwner ? 'No questions yet.' : 'No messages yet. Start the conversation.'}
              </li>
            ) : null}
          </ol>

          <Composer role={thread.role} ownerName={owner} followerCount={thread.follower_count} onSend={onSend} />
        </section>
      </div>
    </div>
  );
}

interface MessageRowProps {
  message: Message;
  ownerName: string;
  showAudience: boolean;
}

function MessageRow({ message: m, ownerName, showAudience }: MessageRowProps) {
  if (m.source === 'system' || m.author === null) {
    return (
      <li className='flex items-center gap-3 text-[13px] text-muted-foreground'>
        <span className='h-px flex-1 bg-border' />
        <span className='text-center'>
          {m.body} · {formatTimestamp(m.created_at)}
        </span>
        <span className='h-px flex-1 bg-border' />
      </li>
    );
  }
  return (
    <li className='flex gap-3'>
      <Avatar name={m.author.name} className='size-9' />
      <div className='flex min-w-0 flex-1 flex-col gap-1'>
        <div className='flex flex-wrap items-center gap-x-2.5 gap-y-1'>
          <strong className='text-[15px]'>{m.mine ? 'You' : m.author.name}</strong>
          <span className='text-[13px] text-muted-foreground'>{formatTimestamp(m.created_at)}</span>
          {showAudience ? (
            <span
              data-testid='audience-label'
              className={cn(
                'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium',
                m.audience === 'guests' ? 'bg-secondary text-secondary-foreground' : 'bg-info text-info-foreground',
              )}
            >
              {m.audience === 'guests' ? <Lock className='size-3' aria-hidden='true' /> : <MessageCircleQuestion className='size-3' aria-hidden='true' />}
              {m.audience === 'guests' ? 'Family only' : `${ownerName} can see`}
            </span>
          ) : null}
          {m.source === 'email' ? (
            <span className='inline-flex items-center gap-1 rounded-full bg-secondary px-2 py-0.5 text-xs font-medium text-secondary-foreground'>
              <Mail className='size-3' aria-hidden='true' />
              by email
            </span>
          ) : null}
        </div>
        <p className='m-0 text-[15px] leading-relaxed break-words whitespace-pre-wrap text-foreground'>{m.body}</p>
      </div>
    </li>
  );
}
