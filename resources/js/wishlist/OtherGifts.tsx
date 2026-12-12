import { Plus, Trash2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';

import type { AlreadyHave, Gift, GiftInput, GuestItem, Ulid } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import { formText, RecordingInfo } from './GuestRecording';
import { errorText } from './Sheet';

export interface GiftApi {
  addGift: (list: Ulid, input: GiftInput) => Promise<Gift>;
  updateGift?: (gift: Ulid, input: Partial<Pick<GiftInput, 'name' | 'notes'>> & { dismiss_warning?: string; confirm?: boolean }) => Promise<Gift>;
  removeGift: (gift: Ulid) => Promise<unknown>;
  linkGift: (gift: Ulid, item: Ulid) => Promise<GuestItem>;
  dismissMatch: (match: Ulid) => Promise<unknown>;
}

interface OtherGiftsProps {
  onRecord?: (() => void) | undefined;
  entries?: AlreadyHave[];
  listId: Ulid;
  owner: string;
  gifts: Gift[];
  client: GiftApi;
  onChange: (gifts: Gift[]) => void;
}

/**
 * "Other gifts": what guests got the owner that is not on the list, so nobody buys it twice.
 * Guests only; the owner's view never has these.
 */
export function OtherGifts({ onRecord, entries = [], listId, owner, gifts, client, onChange }: OtherGiftsProps) {
  const [editing, setEditing] = useState<Gift | null>(null);
  const [name, setName] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const normalize = (value: string) => value.trim().replace(/\s+/g, ' ').toLowerCase();
  const duplicate = entries.find((entry) => normalize(entry.name) === normalize(name));

  const update = async (gift: Gift, input: { name?: string; notes?: string | null; dismiss_warning?: string; confirm?: boolean }) => {
    if (!client.updateGift || busy) return;
    setBusy(true);
    setError(null);
    try {
      const updated = await client.updateGift(gift.id, input);
      setEditing(null);
      onChange(gifts.map((g) => g.id === gift.id ? updated : g));
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  const add = async (e: FormEvent) => {
    e.preventDefault();
    const trimmed = name.trim();
    if (!trimmed || busy) return;
    setBusy(true);
    setError(null);
    try {
      const gift = await client.addGift(listId, { name: trimmed });
      onChange([...gifts, gift]);
      setName('');
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  const remove = async (gift: Gift) => {
    setError(null);
    const before = gifts;
    onChange(gifts.filter((g) => g.id !== gift.id));
    try {
      await client.removeGift(gift.id);
    } catch (err) {
      onChange(before);
      setError(errorText(err));
    }
  };

  return (
    <section aria-labelledby='other-gifts' className='flex flex-col gap-3 rounded-2xl border bg-card p-5'>
      <h2 id='other-gifts' className='text-lg font-semibold'>
        Other gifts
      </h2>
      <p className='m-0 text-sm text-muted-foreground'>Got {owner} something that isn't on the list? Add it so nobody buys it twice.</p>
      {gifts.length > 0 ? (
        <ul className='m-0 flex list-none flex-col gap-2.5 p-0'>
          {gifts.map((g) => (
            <li id={`gift-${g.id}`} key={g.id} className='flex items-start justify-between gap-3 text-[15px]'>
              <div className='min-w-0 break-words'>
                {g.name}
                {g.notes ? <p className='text-sm'>{g.notes}</p> : null}
                <span className='block text-[13px] text-muted-foreground'>{g.mine ? 'You' : g.user.name}</span>
                {g.recording ? (
                  <RecordingInfo recording={g.recording} created={g.created_at} mine={g.mine} busy={busy}
                    onConfirm={() => void update(g, { confirm: true })} onWithdraw={() => void remove(g)} />
                ) : null}
                {g.mine && client.updateGift && editing?.id !== g.id ? (
                  <Button size='sm' variant='ghost' disabled={busy} onClick={() => setEditing(g)}>Edit gift</Button>
                ) : null}
                {editing?.id === g.id ? (
                  <form className='flex flex-col gap-2' onSubmit={(event) => {
                    event.preventDefault();
                    const data = new FormData(event.currentTarget);
                    void update(g, { name: formText(data, 'name'), notes: formText(data, 'notes') || null });
                  }}>
                    <Input name='name' aria-label='Gift name' defaultValue={g.name} maxLength={200} required />
                    <Input name='notes' aria-label='Gift notes' defaultValue={g.notes ?? ''} maxLength={1000} />
                    <Button disabled={busy} type='submit'>Save gift</Button>
                    <Button variant='ghost' type='button' onClick={() => setEditing(null)}>Cancel</Button>
                  </form>
                ) : null}
                {g.mine && g.already_have_warning ? (
                  <span role='note' className='mt-1 block rounded-lg bg-info px-3 py-2 text-sm text-info-foreground'>
                    {owner} may already have this: {g.already_have_warning.name}
                    <Button size='sm' variant='ghost' disabled={busy} onClick={() => void update(g, { dismiss_warning: g.already_have_warning!.token })}>Dismiss</Button>
                  </span>
                ) : null}
              </div>
              {g.mine ? (
                <Button variant='ghost' size='icon-sm' disabled={busy} aria-label={`Remove ${g.name}`} onClick={() => void remove(g)}>
                  <Trash2 />
                </Button>
              ) : null}
            </li>
          ))}
        </ul>
      ) : null}
      {duplicate ? <p role='status' className='text-sm font-medium'>{owner} may already have this: {duplicate.name}</p> : null}
      <form onSubmit={(e) => void add(e)} className='flex gap-2'>
        <Input aria-label='Another gift' placeholder='What did you get?' maxLength={200} value={name} onChange={(e) => setName(e.target.value)} />
        <Button type='submit' variant='outline' disabled={busy || name.trim() === ''}>
          <Plus aria-hidden='true' />
          Add
        </Button>
      </form>
      {onRecord ? (
        <Button variant='ghost' className='h-auto whitespace-normal' disabled={busy} onClick={onRecord}>Record a gift someone else bought</Button>
      ) : null}
      {error ? (
        <p role='alert' className='m-0 text-sm text-destructive'>
          {error}
        </p>
      ) : null}
    </section>
  );
}
