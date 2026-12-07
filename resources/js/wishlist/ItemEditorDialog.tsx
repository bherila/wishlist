import { Trash2 } from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';

import type { ItemInput, OwnerItem } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import { parsePriceToCents } from './format';
import { type SpecRow, SpecsEditor, specsFromRows, toSpecRows } from './ItemSpecs';
import { errorText, Field, fieldClass, SheetDialog, textareaClass } from './Sheet';

interface ItemEditorDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  listTitle: string;
  /** Null to add a new item. */
  item: OwnerItem | null;
  onSave: (input: ItemInput) => Promise<unknown>;
  onRemove?: (item: OwnerItem) => Promise<unknown>;
}

export function ItemEditorDialog({ open, onOpenChange, listTitle, item, onSave, onRemove }: ItemEditorDialogProps) {
  const [name, setName] = useState('');
  const [url, setUrl] = useState('');
  const [price, setPrice] = useState('');
  const [notes, setNotes] = useState('');
  const [specRows, setSpecRows] = useState<SpecRow[]>([]);
  const [quantity, setQuantity] = useState('1');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!open) return;
    setName(item?.name ?? '');
    setUrl(item?.url ?? '');
    setPrice(item?.price_estimate_cents != null ? String(item.price_estimate_cents / 100) : '');
    setNotes(item?.notes ?? '');
    setSpecRows(toSpecRows(item?.specs));
    setQuantity(String(item?.quantity ?? 1));
    setError(null);
  }, [open, item]);

  async function submit(e: FormEvent) {
    e.preventDefault();
    const cents = parsePriceToCents(price);
    const qty = Number.parseInt(quantity, 10);
    if (name.trim() === '') return setError('Give it a name.');
    if (cents === undefined) return setError('Enter the price as a number, like 420 or 19.99.');
    if (!Number.isFinite(qty) || qty < 1) return setError('Quantity must be 1 or more.');
    if (url.trim() !== '' && !/^https?:\/\//i.test(url.trim())) return setError('Links start with https://');
    const specs = specsFromRows(specRows);
    if (typeof specs === 'string') return setError(specs);
    setSaving(true);
    try {
      await onSave({ name: name.trim(), url: url.trim() || null, price_estimate_cents: cents, notes: notes.trim() || null, specs, quantity: qty });
      onOpenChange(false);
    } catch (err) {
      setError(errorText(err));
    } finally {
      setSaving(false);
    }
  }

  return (
    <SheetDialog open={open} onOpenChange={onOpenChange} title={item ? 'Edit item' : 'Add an item'} description={listTitle}>
      <form onSubmit={submit} className='flex flex-col gap-5' noValidate>
        <Field id='ie-name' label='What is it?'>
          <Input id='ie-name' className={fieldClass} value={name} maxLength={200} onChange={(e) => setName(e.target.value)} required />
        </Field>
        <Field id='ie-link' label='Link' optional hint='Paste the page for the exact one you want. It opens as-is, with nothing added.'>
          <Input id='ie-link' className={fieldClass} type='url' inputMode='url' maxLength={2048} value={url} onChange={(e) => setUrl(e.target.value)} />
        </Field>
        <div className='grid grid-cols-[1fr_7rem] gap-4'>
          <Field id='ie-price' label='Estimated price' optional>
            <div className='relative'>
              <span aria-hidden='true' className='pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground'>
                $
              </span>
              <Input id='ie-price' className={`${fieldClass} pl-7`} inputMode='decimal' value={price} onChange={(e) => setPrice(e.target.value)} />
            </div>
          </Field>
          <Field id='ie-qty' label='How many'>
            <Input id='ie-qty' className={fieldClass} type='number' inputMode='numeric' min={1} max={999} value={quantity} onChange={(e) => setQuantity(e.target.value)} />
          </Field>
        </div>
        <SpecsEditor rows={specRows} onChange={setSpecRows} />
        <Field id='ie-notes' label='Anything else they should know?' optional hint='For example "any of these is fine" or where you saw it.'>
          <textarea id='ie-notes' className={textareaClass} rows={4} maxLength={5000} value={notes} onChange={(e) => setNotes(e.target.value)} />
        </Field>
        {error ? (
          <p role='alert' className='m-0 text-sm text-destructive'>
            {error}
          </p>
        ) : null}
        <div className='flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between'>
          {item && onRemove ? (
            <Button
              type='button'
              variant='ghost'
              className='h-11 text-destructive hover:text-destructive'
              onClick={() => {
                void onRemove(item).then(() => onOpenChange(false), (err: unknown) => setError(errorText(err)));
              }}
            >
              <Trash2 aria-hidden='true' />
              Remove from list
            </Button>
          ) : (
            <span />
          )}
          <div className='grid grid-cols-2 gap-2.5 sm:flex'>
            <Button type='button' variant='outline' className='h-11' onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type='submit' className='h-11 font-semibold' disabled={saving}>
              {item ? 'Save item' : 'Add item'}
            </Button>
          </div>
        </div>
      </form>
    </SheetDialog>
  );
}
