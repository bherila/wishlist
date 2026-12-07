import { Plus, Trash2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';

import type { Gift, GiftInput, GuestItem, Ulid } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import { errorText } from './Sheet';

export interface GiftApi {
  addGift: (list: Ulid, input: GiftInput) => Promise<Gift>;
  removeGift: (gift: Ulid) => Promise<unknown>;
  linkGift: (gift: Ulid, item: Ulid) => Promise<GuestItem>;
  dismissMatch: (match: Ulid) => Promise<unknown>;
}

interface OtherGiftsProps {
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
export function OtherGifts({ listId, owner, gifts, client, onChange }: OtherGiftsProps) {
  const [name, setName] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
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
            <li key={g.id} className='flex items-start justify-between gap-3 text-[15px]'>
              <span>
                {g.name}
                <span className='block text-[13px] text-muted-foreground'>{g.mine ? 'You' : g.user.name}</span>
              </span>
              {g.mine ? (
                <Button variant='ghost' size='icon-sm' aria-label={`Remove ${g.name}`} onClick={() => void remove(g)}>
                  <Trash2 />
                </Button>
              ) : null}
            </li>
          ))}
        </ul>
      ) : null}
      <form onSubmit={(e) => void add(e)} className='flex gap-2'>
        <Input aria-label='Another gift' placeholder='What did you get?' maxLength={200} value={name} onChange={(e) => setName(e.target.value)} />
        <Button type='submit' variant='outline' disabled={busy || name.trim() === ''}>
          <Plus aria-hidden='true' />
          Add
        </Button>
      </form>
      {error ? (
        <p role='alert' className='m-0 text-sm text-destructive'>
          {error}
        </p>
      ) : null}
    </section>
  );
}
