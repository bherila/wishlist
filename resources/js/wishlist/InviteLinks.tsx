import { type FormEvent, useEffect, useState } from 'react';

import type { ListLink } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import type { InviteClient } from './InviteDialog';
import { errorText, Field, fieldClass } from './Sheet';

interface InviteLinksProps {
  client: Pick<InviteClient, 'links' | 'makeLink' | 'cancelLink'>;
}

const day = (iso: string) => new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });

function about(link: ListLink): string {
  if (link.used) return 'Used, but they have not opened the list yet';
  return `Works for one person until ${day(link.expires_at)}${link.url === null ? ' · made by another owner' : ''}`;
}

/** Links an owner sends themselves, by text message say. Each brings one guest onto the list. */
export function InviteLinks({ client }: InviteLinksProps) {
  const [links, setLinks] = useState<ListLink[]>([]);
  const [label, setLabel] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState('');

  useEffect(() => {
    client.links().then(setLinks, (e: unknown) => setError(errorText(e)));
  }, [client]);

  async function attempt(work: () => Promise<unknown>, message: string) {
    setBusy(true);
    setError(null);
    setDone('');
    try {
      await work();
      setDone(message);
    } catch (e) {
      setError(errorText(e));
    }
    setBusy(false);
  }

  const change = (work: () => Promise<unknown>, message: string) =>
    attempt(async () => {
      await work();
      setLinks(await client.links());
    }, message);

  function make(e: FormEvent) {
    e.preventDefault();
    void change(async () => {
      await client.makeLink(label.trim() || null);
      setLabel('');
    }, 'The link is ready. Copy it and send it yourself.');
  }

  function copy(url: string) {
    void attempt(async () => {
      try {
        await navigator.clipboard.writeText(url);
      } catch {
        throw new Error('Could not copy the link. Select it and copy it yourself.');
      }
    }, 'Copied.');
  }

  return (
    <section aria-labelledby='inv-links' className='flex flex-col gap-3 border-t pt-5'>
      <h2 id='inv-links' className='text-lg font-semibold'>
        Or send a link yourself
      </h2>
      <p className='m-0 text-sm text-muted-foreground'>Whoever uses the link first joins this list as a guest, and it shows them your name.</p>
      <form onSubmit={make} className='flex flex-wrap items-end gap-2.5'>
        <div className='min-w-48 flex-1'>
          <Field id='inv-link-label' label='Who is it for?' optional>
            <Input id='inv-link-label' className={fieldClass} maxLength={80} autoComplete='off' value={label} onChange={(e) => setLabel(e.target.value)} />
          </Field>
        </div>
        <Button type='submit' variant='outline' className='h-11' disabled={busy}>
          Make a link
        </Button>
      </form>
      {links.length > 0 ? (
        <ul aria-label='Links' className='m-0 flex list-none flex-col divide-y divide-border p-0'>
          {links.map((link) => {
            const name = link.label ? `Link for ${link.label}` : 'Link';
            const url = link.url;
            return (
              <li key={link.id} className='flex flex-col gap-2 py-2'>
                <span className='flex flex-col'>
                  <span className='text-[15px] font-medium text-foreground'>{name}</span>
                  <span className='text-[13px] text-muted-foreground'>{about(link)}</span>
                </span>
                {link.used ? null : (
                  <span className='flex flex-wrap gap-1.5'>
                    {url === null ? null : (
                      <>
                        <Input readOnly aria-label={name} value={url} onFocus={(e) => e.currentTarget.select()} className='h-11 min-w-40 flex-1 text-base sm:h-9 sm:text-sm' />
                        <Button variant='outline' size='sm' className='h-11 sm:h-9' aria-label={`Copy ${name}`} onClick={() => copy(url)}>
                          Copy
                        </Button>
                      </>
                    )}
                    <Button variant='ghost' size='sm' className='h-11 sm:h-9' disabled={busy} aria-label={`Cancel ${name}`} onClick={() => void change(() => client.cancelLink(link), 'The link no longer works.')}>
                      Cancel
                    </Button>
                  </span>
                )}
              </li>
            );
          })}
        </ul>
      ) : null}
      <p role='status' className='m-0 text-sm text-muted-foreground'>
        {done}
      </p>
      {error ? (
        <p role='alert' className='m-0 text-sm text-destructive'>
          {error}
        </p>
      ) : null}
    </section>
  );
}
