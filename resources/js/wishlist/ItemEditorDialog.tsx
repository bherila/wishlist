import { Lightbulb, Shuffle, Star, Target, Trash2 } from 'lucide-react';
import { type FormEvent, type ReactNode, useEffect, useState } from 'react';

import type { DetailSuggestion, ItemInput, ItemPriority, ItemSubstitutes, OwnerItem } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

import { parsePriceToCents } from './format';
import { PRIORITY_LABELS, SUBSTITUTES_LABELS } from './ItemBadges';
import { type OptionRow, OptionsEditor, optionsFromRows, toOptionRows } from './ItemOptions';
import { type SpecRow, SpecsEditor, specsFromRows, toSpecRows } from './ItemSpecs';
import { errorText, Field, fieldClass, SheetDialog, textareaClass } from './Sheet';

interface ItemEditorDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  listTitle: string;
  /** Null to add a new item. */
  item: OwnerItem | null;
  onSave: (input: ItemInput) => Promise<unknown>;
  onMove?: (item: OwnerItem) => Promise<unknown>;
  onRemove?: (item: OwnerItem) => Promise<unknown>;
  /** Details the owner used before, offered again (items.suggest_details). */
  detailSuggestions?: DetailSuggestion[];
}

export function ItemEditorDialog({ open, onOpenChange, listTitle, item, onSave, onMove, onRemove, detailSuggestions }: ItemEditorDialogProps) {
  const [name, setName] = useState('');
  const [url, setUrl] = useState('');
  const [purchased, setPurchased] = useState(false);
  const [paid, setPaid] = useState('');
  const [handoff, setHandoff] = useState('');
  const [price, setPrice] = useState('');
  const [notes, setNotes] = useState('');
  const [specRows, setSpecRows] = useState<SpecRow[]>([]);
  const [optionRows, setOptionRows] = useState<OptionRow[]>([]);
  const [priority, setPriority] = useState<ItemPriority>('normal');
  const [substitutes, setSubstitutes] = useState<ItemSubstitutes | null>(null);
  const [quantity, setQuantity] = useState('1');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [confirm, setConfirm] = useState<'move' | 'remove' | null>(null);

  useEffect(() => {
    if (!open) return;
    setName(item?.name ?? '');
    setUrl(item?.url ?? '');
    setPurchased(item?.self_purchased ?? false);
    setPaid(item?.amount_paid_cents != null ? String(item.amount_paid_cents / 100) : '');
    setHandoff(item?.purchase_notes ?? '');
    setPrice(item?.price_estimate_cents != null ? String(item.price_estimate_cents / 100) : '');
    setNotes(item?.notes ?? '');
    setSpecRows(toSpecRows(item?.specs));
    setOptionRows(toOptionRows(item?.options));
    setPriority(item?.priority ?? 'normal');
    setSubstitutes(item?.substitutes ?? null);
    setQuantity(String(item?.quantity ?? 1));
    setError(null);
    setConfirm(null);
  }, [open, item]);

  async function finish(action: () => Promise<unknown>) {
    setSaving(true);
    setError(null);
    try {
      await action();
      onOpenChange(false);
    } catch (err) {
      setError(errorText(err));
    } finally {
      setSaving(false);
    }
  }

  function confirmAction(kind: 'move' | 'remove', action: (item: OwnerItem) => Promise<unknown>) {
    if (!item) return;
    if (confirm !== kind) return setConfirm(kind);
    void finish(() => action(item));
  }

  function submit(e: FormEvent) {
    e.preventDefault();
    const amount = purchased ? parsePriceToCents(paid) : null;
    if (purchased && amount == null) return setError('Enter the amount paid per unit.');
    const cents = purchased ? item?.price_estimate_cents ?? null : parsePriceToCents(price);
    const qty = Number.parseInt(quantity, 10);
    if (name.trim() === '') return setError('Give it a name.');
    if (cents === undefined) return setError('Enter the price as a number, like 420 or 19.99.');
    if (!Number.isFinite(qty) || qty < 1) return setError('Quantity must be 1 or more.');
    if (url.trim() !== '' && !/^https?:\/\//i.test(url.trim())) return setError('Links start with https://');
    const specs = specsFromRows(specRows);
    if (typeof specs === 'string') return setError(specs);
    const options = optionsFromRows(optionRows);
    if (typeof options === 'string') return setError(options);
    void finish(() =>
      onSave({
        name: name.trim(),
        url: url.trim() || null,
        price_estimate_cents: cents,
        self_purchased: purchased,
        amount_paid_cents: amount ?? null,
        purchase_notes: purchased ? handoff.trim() || null : null,
        notes: notes.trim() || null,
        specs,
        options,
        priority,
        substitutes,
        quantity: qty,
      }),
    );
  }

  return (
    <SheetDialog open={open} onOpenChange={onOpenChange} title={item ? 'Edit item' : 'Add an item'} description={listTitle}>
      <form onSubmit={submit} className='flex flex-col gap-5' noValidate>
        <Field id='ie-name' label='What is it?'>
          <Input id='ie-name' className={fieldClass} value={name} maxLength={200} onChange={(e) => setName(e.target.value)} required />
        </Field>

        <ChoiceGroup<ItemPriority>
          label='How much do you want it?'
          value={priority}
          onChange={(v) => setPriority(v ?? 'normal')}
          options={[
            ['high', PRIORITY_LABELS.high, <Star key='i' className='fill-current' aria-hidden='true' />],
            ['normal', PRIORITY_LABELS.normal, null],
            ['low', PRIORITY_LABELS.low, <Lightbulb key='i' aria-hidden='true' />],
          ]}
        />

        <Field id='ie-link' label='Link' optional hint='Paste the page for the one you mean. It opens as-is, with nothing added.'>
          <Input id='ie-link' className={fieldClass} type='url' inputMode='url' maxLength={2048} value={url} onChange={(e) => setUrl(e.target.value)} />
        </Field>

        <ChoiceGroup<ItemSubstitutes>
          label='Does it have to be this exact one?'
          optional
          value={substitutes}
          onChange={setSubstitutes}
          options={[
            ['exact_only', SUBSTITUTES_LABELS.exact_only, <Target key='i' aria-hidden='true' />],
            ['similar_ok', SUBSTITUTES_LABELS.similar_ok, <Shuffle key='i' aria-hidden='true' />],
          ]}
        />

        <label className='flex items-center gap-2 text-sm font-semibold'>
          <input type='checkbox' checked={purchased} onChange={(e) => setPurchased(e.target.checked)} />
          I already bought this and someone can give it to me
        </label>
        {purchased ? (
          <Field id='ie-handoff' label='Purchase and handoff notes' optional hint='Everyone on the list can see these details.'>
            <textarea id='ie-handoff' className={textareaClass} rows={2} maxLength={1000} value={handoff} onChange={(e) => setHandoff(e.target.value)} />
          </Field>
        ) : null}
        <div className='grid grid-cols-[1fr_7rem] gap-4'>
          <Field id='ie-price' label={purchased ? 'Amount paid per unit' : 'Estimated price'} optional={!purchased}>
            <div className='relative'>
              <span aria-hidden='true' className='pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground'>
                {item?.currency && item.currency !== 'USD' ? item.currency : '$'}
              </span>
              <Input id='ie-price' className={cn(fieldClass, item?.currency && item.currency !== 'USD' ? 'pl-14' : 'pl-7')} inputMode='decimal' value={purchased ? paid : price} onChange={(e) => (purchased ? setPaid : setPrice)(e.target.value)} />
            </div>
          </Field>
          <Field id='ie-qty' label='How many'>
            <Input id='ie-qty' className={fieldClass} type='number' inputMode='numeric' min={1} max={999} value={quantity} onChange={(e) => setQuantity(e.target.value)} />
          </Field>
        </div>

        <OptionsEditor rows={optionRows} onChange={setOptionRows} />

        <SpecsEditor rows={specRows} onChange={setSpecRows} suggestions={detailSuggestions ?? []} allFlexible={substitutes === 'similar_ok'} />

        <Field id='ie-notes' label='Anything else they should know?' optional hint='For example where you saw it, or what it is for.'>
          <textarea id='ie-notes' className={textareaClass} rows={3} maxLength={5000} value={notes} onChange={(e) => setNotes(e.target.value)} />
        </Field>
        {error ? (
          <p role='alert' className='m-0 text-sm text-destructive'>
            {error}
          </p>
        ) : null}
        {confirm === 'move' ? (
          <p className='text-sm text-muted-foreground'>
            Guests will see that you already have this and can no longer claim it. Only the saved name, link and first 500 characters of notes will move. Unsaved edits will be lost.
          </p>
        ) : null}
        <div className='flex flex-col-reverse gap-3'>
          {item ? (
            <div className='flex flex-wrap justify-between gap-2'>
              {onMove ? (
                <Button type='button' variant='outline' className='h-11' disabled={saving} onClick={() => confirmAction('move', onMove)}>
                  {confirm === 'move' ? 'Yes, move it' : 'Already have it'}
                </Button>
              ) : null}
              {onRemove ? (
                <Button
                  type='button'
                  variant={confirm === 'remove' ? 'destructive' : 'ghost'}
                  className={cn('h-11', confirm !== 'remove' && 'text-destructive hover:text-destructive')}
                  disabled={saving}
                  onClick={() => confirmAction('remove', onRemove)}
                >
                  <Trash2 aria-hidden='true' />
                  {confirm === 'remove' ? 'Yes, remove it' : 'Remove from list'}
                </Button>
              ) : null}
            </div>
          ) : null}
          <div className='grid grid-cols-2 gap-2.5 sm:flex sm:justify-end'>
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

interface ChoiceGroupProps<T extends string> {
  label: string;
  optional?: boolean;
  value: T | null;
  /** With `optional`, choosing the selected option again clears it (null). */
  onChange: (value: T | null) => void;
  options: Array<[T, string, ReactNode]>;
}

/** A row of toggle pills, one selected at most. */
function ChoiceGroup<T extends string>({ label, optional, value, onChange, options }: ChoiceGroupProps<T>) {
  const id = `ie-choice-${label.replace(/\W+/g, '-').toLowerCase()}`;
  return (
    <div role='group' aria-labelledby={id} className='flex flex-col gap-2'>
      <span id={id} className='text-[15px] font-semibold text-foreground'>
        {label}
        {optional ? <span className='ml-1 font-normal text-muted-foreground'>(optional)</span> : null}
      </span>
      <div className='flex flex-wrap gap-2'>
        {options.map(([option, text, icon]) => {
          const selected = value === option;
          return (
            <button
              key={option}
              type='button'
              aria-pressed={selected}
              onClick={() => onChange(selected && optional ? null : option)}
              className={cn(
                'inline-flex min-h-11 items-center gap-1.5 rounded-full border px-4 text-sm font-semibold transition-colors [&_svg]:size-4',
                selected ? 'border-inverse bg-inverse text-inverse-foreground' : 'border-input bg-card text-foreground hover:bg-accent',
              )}
            >
              {icon}
              {text}
            </button>
          );
        })}
      </div>
    </div>
  );
}
