import { ExternalLink, Plus, X } from 'lucide-react';
import { useEffect, useRef } from 'react';

import type { ItemOption } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

import { formatPrice, linkDomain, parsePriceToCents, safeHref } from './format';
import { fieldClass } from './Sheet';

/** Server bounds (ItemRules): at most 10 options, names ≤200 and notes ≤300 characters. */
export const MAX_OPTIONS = 10;
export const OPTION_NAME_MAX = 200;
export const OPTION_NOTES_MAX = 300;

interface ItemOptionListProps {
  options: ItemOption[];
  /** The item's currency; options are priced in it. */
  currency: string;
  className?: string;
}

/** An item's other options, any of which will do. Renders nothing when there are none. */
export function ItemOptionList({ options, currency, className }: ItemOptionListProps) {
  if (options.length === 0) return null;
  return (
    <div className={cn('flex flex-col gap-1', className)}>
      <span className='text-[13px] font-semibold text-muted-foreground'>Also fine</span>
      <ul className='m-0 flex list-none flex-col gap-1 p-0'>
        {options.map((option, i) => {
          const href = safeHref(option.url);
          const meta = [linkDomain(href), formatPrice(option.price_estimate_cents, currency)].filter((part): part is string => part !== null);
          return (
            <li key={`${i}-${option.name}`} className='flex flex-wrap items-baseline gap-x-2 text-[15px] leading-snug'>
              {href ? (
                <a href={href} target='_blank' rel='noopener noreferrer nofollow' className='inline-flex min-h-8 items-center gap-1 font-medium break-words'>
                  {option.name}
                  <ExternalLink className='size-3.5 shrink-0' aria-hidden='true' />
                </a>
              ) : (
                <span className='font-medium break-words'>{option.name}</span>
              )}
              {meta.length > 0 ? <span className='text-muted-foreground'>{meta.join(' · ')}</span> : null}
              {option.notes ? <span className='text-muted-foreground'>— {option.notes}</span> : null}
            </li>
          );
        })}
      </ul>
    </div>
  );
}

/** An option being edited; `key` keeps React state stable while rows are added and removed. */
export interface OptionRow {
  key: number;
  name: string;
  url: string;
  price: string;
  notes: string;
}

let nextKey = 1;

export function toOptionRows(options: ItemOption[] | undefined | null): OptionRow[] {
  return (options ?? []).map((option) => ({
    key: nextKey++,
    name: option.name,
    url: option.url ?? '',
    price: option.price_estimate_cents != null ? String(option.price_estimate_cents / 100) : '',
    notes: option.notes ?? '',
  }));
}

/**
 * The rows ready to send: trimmed, fully blank rows dropped. Returns an error message instead
 * when a row has no name, a link that is not http(s), or a price that is not a number.
 */
export function optionsFromRows(rows: OptionRow[]): ItemOption[] | string {
  const options: ItemOption[] = [];
  for (const [i, row] of rows.entries()) {
    const name = row.name.trim();
    const url = row.url.trim();
    const notes = row.notes.trim();
    if (name === '' && url === '' && row.price.trim() === '' && notes === '') continue;
    const label = name || `Option ${i + 1}`;
    if (name === '') return `Give option ${i + 1} a name, like the model or shop.`;
    if (url !== '' && !/^https?:\/\//i.test(url)) return `The link for ${label} should start with https://`;
    const cents = parsePriceToCents(row.price);
    if (cents === undefined) return `Enter the price for ${label} as a number, like 49.99.`;
    options.push({ name, url: url || null, price_estimate_cents: cents, notes: notes || null });
  }
  return options;
}

interface OptionsEditorProps {
  rows: OptionRow[];
  onChange: (rows: OptionRow[]) => void;
}

/** Rows of other options (name, link, price, note) with an add button. */
export function OptionsEditor({ rows, onChange }: OptionsEditorProps) {
  // The name input to focus once a newly added row has rendered.
  const pendingFocus = useRef<string | null>(null);
  const container = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (pendingFocus.current === null) return;
    container.current?.querySelector<HTMLInputElement>(`#${pendingFocus.current}`)?.focus();
    pendingFocus.current = null;
  });

  function add() {
    const row: OptionRow = { key: nextKey++, name: '', url: '', price: '', notes: '' };
    onChange([...rows, row]);
    pendingFocus.current = `ie-option-${row.key}-name`;
  }

  function update(key: number, patch: Partial<Omit<OptionRow, 'key'>>) {
    onChange(rows.map((r) => (r.key === key ? { ...r, ...patch } : r)));
  }

  return (
    <div ref={container} role='group' aria-labelledby='ie-options-label' aria-describedby='ie-options-hint' className='flex flex-col gap-2'>
      <span id='ie-options-label' className='text-[15px] font-semibold text-foreground'>
        Other options
        <span className='ml-1 font-normal text-muted-foreground'>(optional)</span>
      </span>
      <span id='ie-options-hint' className='-mt-1 text-[13px] text-muted-foreground'>
        Other models, shops or used listings that would do just as well. Any one of them counts.
      </span>
      {rows.length > 0 ? (
        <ul className='m-0 flex list-none flex-col gap-2 p-0'>
          {rows.map((row, i) => {
            const label = row.name.trim() || `Option ${i + 1}`;
            return (
              <li key={row.key} className='grid grid-cols-[minmax(0,1fr)_auto] items-start gap-2 rounded-xl border border-input p-2.5'>
                <div className='grid grid-cols-[minmax(0,1fr)_6.5rem] gap-2'>
                  <Input
                    id={`ie-option-${row.key}-name`}
                    className={fieldClass}
                    aria-label={`Option ${i + 1} name`}
                    placeholder='Name or model'
                    maxLength={OPTION_NAME_MAX}
                    value={row.name}
                    onChange={(e) => update(row.key, { name: e.target.value })}
                  />
                  <div className='relative'>
                    <span aria-hidden='true' className='pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground'>
                      $
                    </span>
                    <Input
                      className={`${fieldClass} pl-7`}
                      aria-label={`${label} price`}
                      placeholder='Price'
                      inputMode='decimal'
                      value={row.price}
                      onChange={(e) => update(row.key, { price: e.target.value })}
                    />
                  </div>
                  <Input
                    className={cn(fieldClass, 'col-span-2')}
                    aria-label={`${label} link`}
                    placeholder='Link (optional)'
                    type='url'
                    inputMode='url'
                    maxLength={2048}
                    value={row.url}
                    onChange={(e) => update(row.key, { url: e.target.value })}
                  />
                  <Input
                    className={cn(fieldClass, 'col-span-2')}
                    aria-label={`${label} note`}
                    placeholder='Note (optional), like "used is fine"'
                    maxLength={OPTION_NOTES_MAX}
                    value={row.notes}
                    onChange={(e) => update(row.key, { notes: e.target.value })}
                  />
                </div>
                <Button
                  type='button'
                  variant='ghost'
                  size='icon-lg'
                  className='size-11'
                  aria-label={`Remove ${label}`}
                  onClick={() => onChange(rows.filter((r) => r.key !== row.key))}
                >
                  <X className='size-5' />
                </Button>
              </li>
            );
          })}
        </ul>
      ) : null}
      {rows.length >= MAX_OPTIONS ? (
        <span className='text-[13px] text-muted-foreground'>That is the most options one item can have.</span>
      ) : (
        <Button type='button' variant='outline' size='sm' className='h-9 self-start rounded-full' onClick={add}>
          <Plus aria-hidden='true' />
          {rows.length === 0 ? 'Add an option' : 'Add another option'}
        </Button>
      )}
    </div>
  );
}
