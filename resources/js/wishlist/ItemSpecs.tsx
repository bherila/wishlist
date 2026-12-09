import { Plus, X } from 'lucide-react';
import { useEffect, useRef } from 'react';

import type { DetailSuggestion, ItemSpec } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

import { fieldClass } from './Sheet';

/** Server bounds (ItemRules): at most 12 details, names ≤40 and values ≤200 characters. */
export const MAX_SPECS = 12;
export const SPEC_NAME_MAX = 40;
export const SPEC_VALUE_MAX = 200;

/** The details most gifts need, offered as one-tap additions in the editor. */
export const SPEC_PRESETS = ['Size', 'Colour', 'Brand', 'Model', 'Style', 'Material'] as const;

/** Quick-add buttons at most: the presets, then names the owner used before. */
const QUICK_ADD_MAX = 8;

const PLACEHOLDERS: Record<string, string> = {
  size: 'Medium, 10.5 wide, 5.5 qt',
  colour: 'Navy, or "any dark colour"',
  color: 'Navy, or "any dark colour"',
  brand: 'Any, or a favourite',
  model: 'Model number or name',
  style: 'Slim fit, hardback',
  material: 'Cotton, stainless steel',
};

const fold = (s: string): string => s.trim().toLocaleLowerCase();

interface ItemSpecListProps {
  specs: ItemSpec[];
  className?: string;
}

/** An item's details as a row of small name/value chips. Renders nothing when there are none. */
export function ItemSpecList({ specs, className }: ItemSpecListProps) {
  if (specs.length === 0) return null;
  return (
    <dl className={cn('m-0 flex flex-wrap gap-1.5', className)}>
      {specs.map((spec) => (
        <div key={spec.name} className='inline-flex max-w-full items-baseline gap-1.5 rounded-md bg-secondary px-2 py-1 text-sm'>
          <dt className='shrink-0 text-muted-foreground'>{spec.name}</dt>
          <dd className='m-0 min-w-0 font-medium break-words text-foreground'>
            {spec.value}
            {spec.flexible ? <span className='font-normal text-muted-foreground'> or similar</span> : null}
          </dd>
        </div>
      ))}
    </dl>
  );
}

/** A row being edited; `key` keeps React state stable while rows are added and removed. */
export interface SpecRow {
  key: number;
  name: string;
  value: string;
  flexible: boolean;
}

let nextKey = 1;

export function toSpecRows(specs: ItemSpec[] | undefined | null): SpecRow[] {
  return (specs ?? []).map((spec) => ({ key: nextKey++, name: spec.name, value: spec.value, flexible: spec.flexible === true }));
}

/**
 * The rows ready to send: trimmed, fully blank rows dropped. Returns an error message instead
 * when a row is half filled or two rows share a name (the server refuses both too).
 */
export function specsFromRows(rows: SpecRow[]): ItemSpec[] | string {
  const specs: ItemSpec[] = [];
  const seen = new Set<string>();
  for (const row of rows) {
    const name = row.name.trim();
    const value = row.value.trim();
    if (name === '' && value === '') continue;
    if (name === '') return `Give the detail "${value}" a name, like Size.`;
    if (value === '') return `Fill in ${name}, or remove it.`;
    if (seen.has(fold(name))) return `${name} is listed twice.`;
    seen.add(fold(name));
    specs.push({ name, value, flexible: row.flexible });
  }
  return specs;
}

interface SpecsEditorProps {
  rows: SpecRow[];
  onChange: (rows: SpecRow[]) => void;
  /** Details the owner used on other items, offered as quick-adds and past values. */
  suggestions?: DetailSuggestion[];
  /** The whole item already accepts something similar, so per-detail "or similar" is moot. */
  allFlexible?: boolean;
}

/** Name/value rows with quick-add buttons for the common details and the owner's own. */
export function SpecsEditor({ rows, onChange, suggestions = [], allFlexible = false }: SpecsEditorProps) {
  // The input to focus once a newly added row has rendered.
  const pendingFocus = useRef<string | null>(null);
  const container = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (pendingFocus.current === null) return;
    container.current?.querySelector<HTMLInputElement>(`#${pendingFocus.current}`)?.focus();
    pendingFocus.current = null;
  });

  const pastValues = new Map(suggestions.map((s) => [fold(s.name), s.values]));
  const used = new Set(rows.map((r) => fold(r.name)));
  const names = [...SPEC_PRESETS, ...suggestions.map((s) => s.name)].filter(
    (name, i, all) => all.findIndex((other) => fold(other) === fold(name)) === i,
  );
  const quickAdds = names.filter((name) => !used.has(fold(name))).slice(0, QUICK_ADD_MAX);
  const full = rows.length >= MAX_SPECS;

  function add(name: string) {
    const row: SpecRow = { key: nextKey++, name, value: '', flexible: false };
    onChange([...rows, row]);
    pendingFocus.current = `ie-spec-${row.key}-${name === '' ? 'name' : 'value'}`;
  }

  function update(key: number, patch: Partial<Omit<SpecRow, 'key'>>) {
    onChange(rows.map((r) => (r.key === key ? { ...r, ...patch } : r)));
  }

  return (
    <div ref={container} role='group' aria-labelledby='ie-specs-label' aria-describedby='ie-specs-hint' className='flex flex-col gap-2'>
      <span id='ie-specs-label' className='text-[15px] font-semibold text-foreground'>
        Details
        <span className='ml-1 font-normal text-muted-foreground'>(optional)</span>
      </span>
      <span id='ie-specs-hint' className='-mt-1 text-[13px] text-muted-foreground'>
        The exact size, colour or model, so nobody has to guess.
      </span>
      {rows.length > 0 ? (
        <ul className='m-0 flex list-none flex-col gap-2 p-0'>
          {rows.map((row, i) => {
            const label = row.name.trim() || `Detail ${i + 1}`;
            const past = (pastValues.get(fold(row.name)) ?? []).filter((v) => fold(v) !== fold(row.value));
            return (
              <li key={row.key} className='flex flex-col gap-1.5 text-foreground'>
                <div className='grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)_auto] items-center gap-2'>
                  <Input
                    id={`ie-spec-${row.key}-name`}
                    className={fieldClass}
                    aria-label={`Detail ${i + 1} name`}
                    placeholder='Name'
                    list='ie-spec-names'
                    maxLength={SPEC_NAME_MAX}
                    value={row.name}
                    onChange={(e) => update(row.key, { name: e.target.value })}
                  />
                  <Input
                    id={`ie-spec-${row.key}-value`}
                    className={fieldClass}
                    aria-label={label}
                    placeholder={PLACEHOLDERS[fold(row.name)] ?? 'Value'}
                    maxLength={SPEC_VALUE_MAX}
                    value={row.value}
                    onChange={(e) => update(row.key, { value: e.target.value })}
                  />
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
                </div>
                {row.value.trim() === '' && past.length > 0 ? (
                  <div className='flex flex-wrap items-center gap-1.5 text-[13px] text-muted-foreground'>
                    <span>You used:</span>
                    {past.map((v) => (
                      <button
                        key={v}
                        type='button'
                        aria-label={`Use ${v} for ${label}`}
                        onClick={() => update(row.key, { value: v })}
                        className='min-h-8 rounded-full border border-input bg-card px-2.5 text-[13px] font-medium text-foreground hover:bg-accent'
                      >
                        {v}
                      </button>
                    ))}
                  </div>
                ) : null}
                {row.value.trim() !== '' && !allFlexible ? (
                  <label className='ml-[calc(40%-0.4rem)] inline-flex min-h-7 cursor-pointer items-center gap-2 self-start text-[13px] text-muted-foreground'>
                    <input
                      type='checkbox'
                      className='size-4 accent-primary'
                      checked={row.flexible}
                      onChange={(e) => update(row.key, { flexible: e.target.checked })}
                    />
                    Or similar
                    <span className='sr-only'> is fine for {label}</span>
                  </label>
                ) : null}
              </li>
            );
          })}
        </ul>
      ) : null}
      <datalist id='ie-spec-names'>
        {names.map((p) => (
          <option key={p} value={p} />
        ))}
      </datalist>
      {full ? (
        <span className='text-[13px] text-muted-foreground'>That is the most details one item can have.</span>
      ) : (
        <div className='flex flex-wrap gap-2'>
          {quickAdds.map((p) => (
            <Button key={p} type='button' variant='outline' size='sm' className='h-9 rounded-full' onClick={() => add(p)}>
              <Plus aria-hidden='true' />
              {p}
            </Button>
          ))}
          <Button type='button' variant='ghost' size='sm' className='h-9 rounded-full' onClick={() => add('')}>
            <Plus aria-hidden='true' />
            Other detail
          </Button>
        </div>
      )}
    </div>
  );
}
