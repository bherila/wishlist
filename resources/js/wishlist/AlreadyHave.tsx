import { Link as LinkIcon, Plus, Trash2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';

import type { AlreadyHave, AlreadyHaveInput, Ulid } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import { linkDomain, safeHref } from './format';
import { errorText } from './Sheet';

export interface AlreadyHaveApi {
  addAlreadyHave: (list: Ulid, input: AlreadyHaveInput) => Promise<AlreadyHave>;
  removeAlreadyHave: (entry: Ulid) => Promise<unknown>;
}

/** Mirrors AlreadyHaveRules::MAX_PER_LIST. */
export const MAX_ALREADY_HAVE = 100;

interface AlreadyHaveListProps {
  entries: AlreadyHave[];
  /** Renders a remove button for each entry. */
  onRemove?: ((entry: AlreadyHave) => void) | undefined;
}

function AlreadyHaveList({ entries, onRemove }: AlreadyHaveListProps) {
  return (
    <ul className='m-0 flex list-none flex-col gap-2.5 p-0'>
      {entries.map((entry) => {
        const href = safeHref(entry.url);
        return (
          <li key={entry.id} className='flex items-start justify-between gap-3 text-[15px] text-foreground'>
            <span className='min-w-0'>
              {entry.name}
              {entry.notes ? <span className='block text-[13px] text-muted-foreground'>{entry.notes}</span> : null}
              {href ? (
                <a href={href} target='_blank' rel='noopener noreferrer nofollow' className='inline-flex items-center gap-1 text-[13px] font-medium'>
                  <LinkIcon className='size-3.5' aria-hidden='true' />
                  {linkDomain(href)}
                </a>
              ) : null}
            </span>
            {onRemove ? (
              <Button variant='ghost' size='icon-sm' aria-label={`Remove ${entry.name}`} onClick={() => onRemove(entry)}>
                <Trash2 />
              </Button>
            ) : null}
          </li>
        );
      })}
    </ul>
  );
}

interface OwnerAlreadyHaveProps {
  listId: Ulid;
  entries: AlreadyHave[];
  client: AlreadyHaveApi;
  onChange: (entries: AlreadyHave[]) => void;
  /** An archived list is read-only. */
  readOnly?: boolean;
}

/** The owner's "Already have": things they own, so guests don't buy them again. */
export function OwnerAlreadyHave({ listId, entries, client, onChange, readOnly = false }: OwnerAlreadyHaveProps) {
  const [name, setName] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const full = entries.length >= MAX_ALREADY_HAVE;

  const add = async (e: FormEvent) => {
    e.preventDefault();
    const trimmed = name.trim();
    if (!trimmed || busy || full) return;
    setBusy(true);
    setError(null);
    try {
      const entry = await client.addAlreadyHave(listId, { name: trimmed });
      onChange([...entries, entry]);
      setName('');
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  const remove = async (entry: AlreadyHave) => {
    setError(null);
    const before = entries;
    onChange(entries.filter((x) => x.id !== entry.id));
    try {
      await client.removeAlreadyHave(entry.id);
    } catch (err) {
      onChange(before);
      setError(errorText(err));
    }
  };

  if (readOnly && entries.length === 0) return null;

  return (
    <section aria-labelledby='already-have' className='flex flex-col gap-3 rounded-2xl border bg-card p-5'>
      <h2 id='already-have' className='text-lg font-semibold'>
        Already have
      </h2>
      <p className='m-0 text-sm text-muted-foreground'>Things you own already, so nobody buys them again. Everyone on the list sees these.</p>
      {entries.length > 0 ? <AlreadyHaveList entries={entries} onRemove={readOnly ? undefined : (entry) => void remove(entry)} /> : null}
      {readOnly ? null : (
        <form onSubmit={(e) => void add(e)} className='flex gap-2'>
          <Input
            aria-label='Something you already have'
            placeholder={full ? 'The list is full' : 'For example, a stand mixer'}
            maxLength={200}
            value={name}
            disabled={full}
            onChange={(e) => setName(e.target.value)}
          />
          <Button type='submit' variant='outline' disabled={busy || full || name.trim() === ''}>
            <Plus aria-hidden='true' />
            Add
          </Button>
        </form>
      )}
      {error ? (
        <p role='alert' className='m-0 text-sm text-destructive'>
          {error}
        </p>
      ) : null}
    </section>
  );
}

interface GuestAlreadyHaveProps {
  owner: string;
  entries: AlreadyHave[];
}

/** What a guest sees: the owners already have these. Nothing to claim. Hidden when empty. */
export function GuestAlreadyHave({ owner, entries }: GuestAlreadyHaveProps) {
  if (entries.length === 0) return null;
  return (
    <section aria-labelledby='already-have' className='flex flex-col gap-3 rounded-2xl border bg-card p-5'>
      <h2 id='already-have' className='text-lg font-semibold'>
        {owner} already has
      </h2>
      <p className='m-0 text-sm text-muted-foreground'>Please don't buy these again.</p>
      <AlreadyHaveList entries={entries} />
    </section>
  );
}
