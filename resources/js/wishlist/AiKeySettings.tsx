import { KeyRound } from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';

import { api } from '@/api/client';
import type { AiKeyStatus, AiProvider } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

import { errorText } from './Sheet';

const PROVIDERS: { value: AiProvider; label: string }[] = [
  { value: 'anthropic', label: 'Anthropic (Claude)' },
  { value: 'gemini', label: 'Google Gemini' },
  { value: 'bedrock', label: 'AWS Bedrock' },
];

/**
 * Your own model key for the duplicate check: whether an item a list's owner adds is a gift you
 * already got. Used when the site's own key is blank or over its monthly budget. Never shown again.
 */
export function AiKeySettings() {
  const [status, setStatus] = useState<AiKeyStatus | null>(null);
  const [provider, setProvider] = useState<AiProvider>('anthropic');
  const [key, setKey] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    api.getAiKey().then(setStatus, (e: unknown) => setError(errorText(e)));
  }, []);

  const save = async (e: FormEvent) => {
    e.preventDefault();
    if (busy || key.trim() === '') return;
    setBusy(true);
    setError(null);
    try {
      setStatus(await api.setAiKey({ provider, api_key: key.trim() }));
      setKey('');
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    setBusy(true);
    setError(null);
    try {
      setStatus(await api.deleteAiKey());
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section aria-labelledby='ai-key' className='mt-6 flex flex-col gap-3 rounded-2xl border bg-card p-5 text-card-foreground'>
      <h2 id='ai-key' className='flex items-center gap-2 text-xl font-semibold'>
        <KeyRound className='size-5' aria-hidden='true' />
        Your AI key
      </h2>
      <p className='m-0 text-sm text-muted-foreground'>
        When a list's owner adds an item, Wishlist checks whether it's one of the other gifts you already got. If the site's own AI
        allowance runs out, it uses your key instead. Without either, the check waits for an AI assistant you connect.
      </p>
      {status?.configured ? (
        <div className='flex items-center justify-between gap-3 text-[15px]'>
          <span>
            {PROVIDERS.find((p) => p.value === status.provider)?.label ?? status.provider} key ending in{' '}
            <span className='font-mono'>{status.key_ends_with}</span>
          </span>
          <Button variant='outline' size='sm' disabled={busy} onClick={() => void remove()}>
            Remove
          </Button>
        </div>
      ) : null}
      <form onSubmit={(e) => void save(e)} className='flex flex-col gap-2'>
        <Label htmlFor='ai-provider'>Provider</Label>
        <select
          id='ai-provider'
          value={provider}
          onChange={(e) => setProvider(e.target.value as AiProvider)}
          className='h-11 rounded-md border border-input bg-background px-3 text-[15px]'
        >
          {PROVIDERS.map((p) => (
            <option key={p.value} value={p.value}>
              {p.label}
            </option>
          ))}
        </select>
        <Label htmlFor='ai-key-value'>{status?.configured ? 'Replace key' : 'Key'}</Label>
        <Input id='ai-key-value' type='password' autoComplete='off' maxLength={500} value={key} onChange={(e) => setKey(e.target.value)} />
        <Button type='submit' disabled={busy || key.trim() === ''} className='self-start'>
          Save key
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
