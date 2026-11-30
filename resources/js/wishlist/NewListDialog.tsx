import { EyeOff } from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';

import type { ListInput, Occasion } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

import { OCCASION_META } from './occasions';
import { errorText, Field, fieldClass, Notice, SheetDialog, textareaClass } from './Sheet';

interface NewListDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onCreate: (input: ListInput) => Promise<{ id: string }>;
}

export function NewListDialog({ open, onOpenChange, onCreate }: NewListDialogProps) {
  const [occasion, setOccasion] = useState<Occasion>('birthday');
  const [title, setTitle] = useState('');
  const [date, setDate] = useState('');
  const [description, setDescription] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (open) setError(null);
  }, [open]);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (title.trim() === '') return setError('Give your list a name.');
    setSaving(true);
    try {
      const created = await onCreate({ title: title.trim(), occasion, event_date: date || null, description: description.trim() || null });
      window.location.assign(`/lists/${encodeURIComponent(created.id)}`);
    } catch (err) {
      setError(errorText(err));
      setSaving(false);
    }
  }

  return (
    <SheetDialog open={open} onOpenChange={onOpenChange} title='Start a new list'>
      <form onSubmit={submit} className='flex flex-col gap-5' noValidate>
        <fieldset className='m-0 flex flex-col gap-2.5 border-0 p-0'>
          <legend className='mb-2.5 text-[15px] font-semibold'>What's it for?</legend>
          <div className='flex flex-wrap gap-2'>
            {OCCASION_META.map(({ value, label, Icon }) => (
              <label
                key={value}
                className={cn(
                  'inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border px-3.5 text-sm font-medium transition-colors has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring/50',
                  occasion === value ? 'border-2 border-primary bg-info text-info-foreground' : 'border-input bg-card text-foreground hover:bg-accent',
                )}
              >
                <input type='radio' name='occasion' value={value} checked={occasion === value} onChange={() => setOccasion(value)} className='sr-only' />
                <Icon className='size-4' aria-hidden='true' />
                {label}
              </label>
            ))}
          </div>
        </fieldset>
        <Field id='nl-name' label='List name'>
          <Input id='nl-name' className={fieldClass} maxLength={120} value={title} onChange={(e) => setTitle(e.target.value)} placeholder="Katherine's birthday list 2027" />
        </Field>
        <Field id='nl-date' label='Date' optional hint='Shown to your family, and used for a gentle reminder a week before.'>
          <Input id='nl-date' className={fieldClass} type='date' value={date} onChange={(e) => setDate(e.target.value)} />
        </Field>
        <Field id='nl-desc' label='A note for your family' optional>
          <textarea
            id='nl-desc'
            rows={3}
            maxLength={2000}
            className={textareaClass}
            value={description}
            onChange={(e) => setDescription(e.target.value)}
            placeholder='Sizes, favourite colours, things you already have…'
          />
        </Field>
        <Notice icon={<EyeOff />}>
          <p className='m-0'>You won't see what people claim or what they say about each item. That's what keeps it a surprise.</p>
        </Notice>
        {error ? (
          <p role='alert' className='m-0 text-sm text-destructive'>
            {error}
          </p>
        ) : null}
        <div className='grid grid-cols-2 gap-2.5 sm:flex sm:justify-end'>
          <Button type='button' variant='outline' className='h-11' onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button type='submit' className='h-11 font-semibold' disabled={saving}>
            Create list
          </Button>
        </div>
      </form>
    </SheetDialog>
  );
}
