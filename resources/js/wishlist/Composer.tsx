import { Lock, MessageCircleQuestion, Send } from 'lucide-react';
import { type FormEvent, useState } from 'react';

import type { Audience, ListRole, MessageInput } from '@/api/types';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

import { errorText, textareaClass } from './Sheet';

interface ComposerProps {
  role: ListRole;
  /** "Katherine", or "Ben & Alex" for a registry. */
  ownerName: string;
  followerCount?: number | undefined;
  onSend: (input: MessageInput) => Promise<unknown>;
}

/** Default audience for a new message: guests write "Family only"; owners always write to everyone. */
export function defaultAudience(role: ListRole): Audience {
  return role === 'owner' ? 'everyone' : 'guests';
}

export function Composer({ role, ownerName, followerCount, onSend }: ComposerProps) {
  const [audience, setAudience] = useState<Audience>(defaultAudience(role));
  const [body, setBody] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [sending, setSending] = useState(false);
  const effective: Audience = role === 'owner' ? 'everyone' : audience;

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (body.trim() === '') return;
    setSending(true);
    setError(null);
    try {
      await onSend({ body: body.trim(), audience: effective });
      setBody('');
      setAudience(defaultAudience(role));
    } catch (err) {
      setError(errorText(err));
    } finally {
      setSending(false);
    }
  }

  return (
    <form onSubmit={submit} className='flex flex-col gap-3 rounded-2xl border bg-card p-4'>
      {role === 'guest' ? (
        <div role='radiogroup' aria-label='Who can see this message' className='grid grid-cols-2 gap-1 rounded-xl bg-secondary p-1'>
          {(
            [
              ['guests', 'Family only', Lock],
              ['everyone', `Ask ${ownerName}`, MessageCircleQuestion],
            ] as const
          ).map(([value, label, Icon]) => (
            <button
              key={value}
              type='button'
              role='radio'
              aria-checked={audience === value}
              onClick={() => setAudience(value)}
              className={cn(
                'inline-flex min-h-11 items-center justify-center gap-2 rounded-lg px-3 text-sm font-semibold transition-colors',
                audience === value ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
              )}
            >
              <Icon className='size-4' aria-hidden='true' />
              <span className='truncate'>{label}</span>
            </button>
          ))}
        </div>
      ) : null}
      <label htmlFor='reply' className='text-[15px] font-semibold'>
        Write a message
      </label>
      <textarea
        id='reply'
        rows={3}
        maxLength={5000}
        className={textareaClass}
        value={body}
        onChange={(e) => setBody(e.target.value)}
        placeholder={
          effective === 'guests' ? 'Ask a question, offer to split it, share an idea…' : role === 'owner' ? 'Answer a question…' : `Ask ${ownerName} something…`
        }
      />
      {error ? (
        <p role='alert' className='m-0 text-sm text-destructive'>
          {error}
        </p>
      ) : null}
      <div className='flex flex-wrap items-center justify-between gap-3'>
        <span className='flex-1 text-[13px] text-muted-foreground' data-testid='audience-hint'>
          {effective === 'guests'
            ? `Only people on the list can see this. ${ownerName} can't.`
            : role === 'owner'
              ? 'Everyone on the list can see your answer.'
              : `${ownerName} and everyone on the list can see this.`}
          {followerCount ? ` Emailed to ${followerCount === 1 ? '1 other' : `${followerCount} others`} following this item.` : ''}
        </span>
        <Button type='submit' className='h-11 px-5 font-semibold max-sm:w-full' disabled={sending || body.trim() === ''}>
          <Send aria-hidden='true' />
          Send
        </Button>
      </div>
    </form>
  );
}
