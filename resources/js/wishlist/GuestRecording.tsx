import { type FormEvent, useState } from 'react';

import type { GuestItem, GuestRecording, Member, RecordingInput } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import { formatTimestamp } from './format';
import { errorText, Field, fieldClass, SheetDialog } from './Sheet';

export function formText(data: FormData, key: string): string {
  const value = data.get(key);
  return typeof value === 'string' ? value.trim() : '';
}

interface RecordDialogProps {
  guests: Member[];
  item: GuestItem | null;
  onSave: (input: RecordingInput, name: string, quantity: number, done: boolean) => Promise<void>;
  onClose: () => void;
}

export function RecordDialog({ guests, item, onSave, onClose }: RecordDialogProps) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    const form = new FormData(event.currentTarget);
    const note = formText(form, 'note');
    const name = formText(form, 'name');
    if (!item && !name) return setError('Enter the gift name.');
    setBusy(true);
    try {
      await onSave(
        { on_behalf_of: Number(form.get('giver')), recording_note: note || null },
        name,
        Number(form.get('quantity') ?? 1),
        form.has('done'),
      );
      onClose();
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  }

  return (
    <SheetDialog open onOpenChange={(open) => { if (!open && !busy) onClose(); }}
      title={item ? 'Claim for someone else' : 'Record a gift someone else bought'}
      description='This counts immediately. We’ll notify the giver. You can withdraw it until they confirm or edit it.'>
      <form onSubmit={(event) => void submit(event)} className='flex flex-col gap-4'>
        {item ? <strong>{item.name}</strong> : (
          <Field id='rg-name' label='Gift name'>
            <Input id='rg-name' name='name' required maxLength={200} />
          </Field>
        )}
        <Field id='rg-giver' label='Who is giving it?'>
          <select id='rg-giver' name='giver' className={`${fieldClass} border px-3`} defaultValue='' required>
            <option value='' disabled>Choose a guest</option>
            {guests.map((guest) => <option key={guest.id} value={guest.id}>{guest.name}</option>)}
          </select>
        </Field>
        {item ? (
          <>
            <Field id='rg-quantity' label='Quantity'>
              <Input id='rg-quantity' name='quantity' type='number' required min={1} max={item.available} defaultValue={1} />
            </Field>
            <label className='flex items-center gap-2'><input type='checkbox' name='done' />
              {item.self_purchased ? 'Already handed over' : 'Already bought'}
            </label>
          </>
        ) : null}
        <Field id='rg-note' label='Note for the giver' optional hint='Visible only to you and the giver.'>
          <Input id='rg-note' name='note' maxLength={500} />
        </Field>
        {error ? <p role='alert' className='text-destructive'>{error}</p> : null}
        <Button type='submit' disabled={busy}>{item ? 'Record claim' : 'Record gift'}</Button>
      </form>
    </SheetDialog>
  );
}

interface RecordingInfoProps {
  recording: GuestRecording;
  created: string;
  mine: boolean;
  busy: boolean;
  onConfirm: () => void;
  onWithdraw: () => void;
}

export function RecordingInfo({ recording, created, mine, busy, onConfirm, onWithdraw }: RecordingInfoProps) {
  return (
    <span className='mt-1 block rounded-xl bg-info p-3 text-sm text-info-foreground'>
      Recorded by {recording.by} · {formatTimestamp(created)}
      {recording.note ? <span className='block break-words'>{recording.note}</span> : null}
      {recording.confirmed ? <span className='block'>Confirmed</span> : null}
      {mine && !recording.confirmed ? <Button size='sm' className='mt-2 block' disabled={busy} onClick={onConfirm}>Confirm</Button> : null}
      {recording.can_withdraw ? <Button size='sm' variant='outline' className='mt-2 block' disabled={busy} onClick={onWithdraw}>Withdraw</Button> : null}
    </span>
  );
}
