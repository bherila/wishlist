import { Check, Mail, Plus, X } from 'lucide-react';
import { type FormEvent, type KeyboardEvent, useEffect, useRef, useState } from 'react';

import type { InviteFailure, InviteFailureCode, InviteResult, InviteSuggestion, ListLink, Member, MemberInvitation } from '@/api/types';
import { Button } from '@/components/ui/button';
import { ApiError } from '@/fetchWrapper';
import { cn } from '@/lib/utils';

import { Avatar } from './Avatar';
import { InviteLinks } from './InviteLinks';
import { MemberRow } from './MemberRow';
import { errorText, Field, Notice, SheetDialog, textareaClass } from './Sheet';

export interface InviteClient {
  suggest: (q: string) => Promise<InviteSuggestion[]>;
  invite: (emails: string[], note: string | null) => Promise<InviteResult>;
  listMembers: () => Promise<Member[]>;
  resend: (member: Member) => Promise<unknown>;
  remove: (member: Member) => Promise<unknown>;
  /** The web-only invitation state of a pending member, with the sign-up link for the inviter alone. */
  invitation: (member: Member) => Promise<MemberInvitation>;
  /** Links to share by hand, each for one guest. */
  links: () => Promise<ListLink[]>;
  makeLink: (label: string | null) => Promise<unknown>;
  cancelLink: (link: ListLink) => Promise<unknown>;
}

interface InviteDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  listTitle: string;
  client: InviteClient;
}

interface Pending {
  email: string;
  label: string;
  known: boolean;
}

/** What happened to one address in the last send. */
type Outcome = 'invited' | InviteFailureCode | 'unavailable';

interface Result {
  email: string;
  outcome: Outcome;
}

const OUTCOME_TEXT: Record<Outcome, string> = {
  invited: 'Invited',
  already_member: 'Already a member',
  invalid: 'Not a valid address',
  rate_limited: 'Invitation limit reached, try again tomorrow',
  unavailable: 'Sign-in service unavailable, try again shortly',
};

/**
 * Per-address outcomes from a members.invite answer, or from the error that replaced it:
 * an all-refused call is a 422 that still lists each address, a 429 stopped the whole
 * call, and anything else (5xx, network) means none of it is known to have gone out.
 */
export function outcomes(emails: string[], answer: unknown): Result[] {
  const failures = (body: unknown): InviteFailure[] | null => {
    const failed = (body as { data?: { failed?: unknown } } | null)?.data?.failed;
    return Array.isArray(failed) ? (failed as InviteFailure[]) : null;
  };
  const listed = (failed: InviteFailure[]): Result[] => {
    const byEmail = new Map(failed.map((f) => [f.email, f]));
    return emails.map((email) => {
      const f = byEmail.get(email);
      return f ? { email, outcome: f.code } : { email, outcome: 'invited' };
    });
  };

  if (answer instanceof ApiError) {
    const failed = failures(answer.body);
    if (failed) return listed(failed);
    const outcome: Outcome = answer.status === 429 ? 'rate_limited' : 'unavailable';
    return emails.map((email) => ({ email, outcome }));
  }
  if (Array.isArray((answer as InviteResult | null)?.failed)) return listed((answer as InviteResult).failed);
  return emails.map((email) => ({ email, outcome: 'unavailable' as const }));
}

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

function shareLine(s: InviteSuggestion): string {
  if (s.shared_list_count <= 1) return s.shared_list_titles[0] ? `On ${s.shared_list_titles[0]} with you` : 'On a list with you';
  const titles = s.shared_list_titles.slice(0, 2).join(', ');
  return `On ${s.shared_list_count} lists with you${titles ? ` · ${titles}${s.shared_list_count > 2 ? '…' : ''}` : ''}`;
}

/** Pending members whose invitation state is looked up when the dialog opens (the route is rate limited). */
const INVITATION_LOOKUPS = 20;

const isPendingSignup = (m: Member) => m.status === 'pending_signup' || m.status === 'retrying';

export function InviteDialog({ open, onOpenChange, listTitle, client }: InviteDialogProps) {
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<InviteSuggestion[]>([]);
  const [suggested, setSuggested] = useState<InviteSuggestion[]>([]);
  const [active, setActive] = useState(0);
  const [pending, setPending] = useState<Pending[]>([]);
  const [note, setNote] = useState('');
  const [members, setMembers] = useState<Member[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [sending, setSending] = useState(false);
  const [sent, setSent] = useState<Result[]>([]);
  const [invitations, setInvitations] = useState<Record<string, MemberInvitation>>({});

  useEffect(() => {
    if (!open) return;
    setError(null);
    client.listMembers().then(setMembers, (e: unknown) => setError(errorText(e)));
    client.suggest('').then(setSuggested, () => setSuggested([]));
  }, [open, client]);

  // Each pending sign-up's delivery state, and its link when this viewer asked for it: looked up
  // once per member while the dialog is open (a resend refreshes its own).
  const looked = useRef(new Set<string>());
  useEffect(() => {
    if (!open) {
      looked.current = new Set();
      return;
    }
    for (const m of members.filter(isPendingSignup).slice(0, INVITATION_LOOKUPS)) {
      const id = String(m.id);
      if (looked.current.has(id)) continue;
      looked.current.add(id);
      client.invitation(m).then(
        (inv) => setInvitations((prev) => ({ ...prev, [id]: inv })),
        () => looked.current.delete(id),
      );
    }
  }, [open, client, members]);

  /** Resends, then refreshes the list and this member's invitation state. False when it failed. */
  async function resend(m: Member): Promise<boolean> {
    try {
      await client.resend(m);
      const fresh = await client.listMembers();
      setMembers(fresh);
      const row = fresh.find((x) => x.id === m.id);
      if (row && isPendingSignup(row)) {
        const inv = await client.invitation(row);
        setInvitations((prev) => ({ ...prev, [String(row.id)]: inv }));
      }
      return true;
    } catch (e) {
      setError(errorText(e));
      return false;
    }
  }

  function remove(m: Member) {
    client.remove(m).then(
      () => setMembers((prev) => prev.filter((x) => x.id !== m.id)),
      (e: unknown) => setError(errorText(e)),
    );
  }

  useEffect(() => {
    const q = query.trim();
    if (q === '') {
      setResults([]);
      return undefined;
    }
    let live = true;
    const t = window.setTimeout(() => {
      client.suggest(q).then(
        (r) => {
          if (live) {
            setResults(r.slice(0, 8));
            setActive(0);
          }
        },
        () => live && setResults([]),
      );
    }, 150);
    return () => {
      live = false;
      window.clearTimeout(t);
    };
  }, [query, client]);

  const isPending = (email: string) => pending.some((p) => p.email === email.toLowerCase());

  function add(email: string, label: string, known: boolean) {
    const normalized = email.trim().toLowerCase();
    if (!EMAIL.test(normalized) || isPending(normalized)) return;
    setPending((prev) => [...prev, { email: normalized, label, known }]);
    setQuery('');
    setResults([]);
  }

  function toggleSuggested(s: InviteSuggestion) {
    if (isPending(s.email)) setPending((prev) => prev.filter((p) => p.email !== s.email.toLowerCase()));
    else add(s.email, s.name, true);
  }

  function onKeyDown(e: KeyboardEvent<HTMLInputElement>) {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setActive((a) => Math.min(a + 1, Math.max(0, results.length - 1)));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setActive((a) => Math.max(0, a - 1));
    } else if (e.key === 'Enter' || e.key === ',') {
      const pick = results[active];
      if (pick) {
        e.preventDefault();
        add(pick.email, pick.name, true);
      } else if (EMAIL.test(query.trim())) {
        e.preventDefault();
        add(query, query.trim(), false);
      }
    } else if (e.key === 'Backspace' && query === '' && pending.length > 0) {
      setPending((prev) => prev.slice(0, -1));
    }
  }

  async function submit(e: FormEvent) {
    e.preventDefault();
    const emails = pending.map((p) => p.email);
    if (EMAIL.test(query.trim()) && !isPending(query)) emails.push(query.trim().toLowerCase());
    if (emails.length === 0) return setError('Add at least one person.');
    setSending(true);
    setError(null);
    let answer: unknown;
    try {
      answer = await client.invite(emails, note.trim() || null);
    } catch (err) {
      answer = err;
    }
    const sentResults = outcomes(emails, answer);
    setSent(sentResults);
    // Invited addresses are done; the rest stay in the input so they can be retried.
    const failed = new Set(sentResults.filter((r) => r.outcome !== 'invited').map((r) => r.email));
    setPending(emails.filter((email) => failed.has(email)).map((email) => pending.find((p) => p.email === email) ?? { email, label: email, known: false }));
    setQuery('');
    if (failed.size < emails.length) {
      try {
        setMembers(await client.listMembers());
      } catch (err) {
        setError(errorText(err));
      }
    }
    setSending(false);
  }

  const n = pending.length + (EMAIL.test(query.trim()) ? 1 : 0);
  const showList = query.trim() !== '';
  const visibleSuggested = suggested.filter((s) => !members.some((m) => m.email === s.email.toLowerCase())).slice(0, 8);

  return (
    <SheetDialog open={open} onOpenChange={onOpenChange} title='Invite people' description={listTitle}>
      <form onSubmit={submit} className='flex flex-col gap-5' noValidate>
        <Field id='inv-to' label='Name or email'>
          <div className='relative'>
            <div className='flex min-h-11 flex-wrap items-center gap-1.5 rounded-lg border border-input bg-card px-2 py-1.5 focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/50'>
              {pending.map((p) => (
                <span key={p.email} className='inline-flex items-center gap-1 rounded-full bg-info py-1 pr-1 pl-3 text-sm font-medium text-info-foreground'>
                  {p.known ? p.label : `${p.email} · new`}
                  <button
                    type='button'
                    aria-label={`Remove ${p.label}`}
                    onClick={() => setPending((prev) => prev.filter((x) => x.email !== p.email))}
                    className='flex size-7 items-center justify-center rounded-full hover:bg-background/40'
                  >
                    <X className='size-3.5' aria-hidden='true' />
                  </button>
                </span>
              ))}
              <input
                id='inv-to'
                type='text'
                inputMode='email'
                autoComplete='off'
                role='combobox'
                aria-autocomplete='list'
                aria-controls='inv-suggest'
                aria-expanded={showList}
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                onKeyDown={onKeyDown}
                className='min-w-32 flex-1 bg-transparent px-1 py-1 text-base outline-none'
              />
            </div>
            {showList ? (
              <ul
                id='inv-suggest'
                role='listbox'
                aria-label='Suggestions'
                className='absolute inset-x-0 top-full z-10 m-0 mt-1.5 flex list-none flex-col overflow-hidden rounded-xl border bg-popover p-1 shadow-lg'
              >
                {results.map((s, i) => (
                  <li
                    key={s.email}
                    role='option'
                    aria-selected={i === active}
                    onMouseDown={(e) => {
                      e.preventDefault();
                      add(s.email, s.name, true);
                    }}
                    className={cn('flex min-h-12 cursor-pointer items-center gap-3 rounded-lg px-3 py-2', i === active && 'bg-accent')}
                  >
                    <Avatar name={s.name} />
                    <span className='flex min-w-0 flex-col'>
                      <span className='truncate text-[15px] font-medium text-foreground'>
                        {s.name} <span className='font-normal text-muted-foreground'>{s.email}</span>
                      </span>
                      <span className='truncate text-[13px] text-muted-foreground'>{shareLine(s)}</span>
                    </span>
                  </li>
                ))}
                <li role='option' aria-selected={false} aria-disabled='true' className='flex min-h-11 items-center gap-3 px-3 py-2 text-[13px] text-muted-foreground'>
                  <Mail className='size-4' aria-hidden='true' />
                  {EMAIL.test(query.trim()) ? `Press Enter to invite ${query.trim()}` : 'Keep typing a full email address to invite anyone'}
                </li>
              </ul>
            ) : null}
          </div>
        </Field>

        {visibleSuggested.length > 0 ? (
          <div className='flex flex-col gap-2.5'>
            <span className='text-sm font-semibold text-muted-foreground'>People you've shared lists with</span>
            <div className='flex flex-wrap gap-2'>
              {visibleSuggested.map((s) => {
                const on = isPending(s.email);
                return (
                  <button
                    key={s.email}
                    type='button'
                    aria-pressed={on}
                    onClick={() => toggleSuggested(s)}
                    className={cn(
                      'inline-flex min-h-11 items-center gap-2 rounded-full pr-3 pl-2 text-sm font-medium',
                      on ? 'border-2 border-primary bg-info text-info-foreground' : 'border border-input bg-card text-foreground hover:bg-accent',
                    )}
                  >
                    <Avatar name={s.name} size='sm' />
                    {s.name}
                    {on ? <Check className='size-4' aria-hidden='true' /> : <Plus className='size-4' aria-hidden='true' />}
                  </button>
                );
              })}
            </div>
          </div>
        ) : null}

        <Field id='inv-note' label='Add a note' optional>
          <textarea id='inv-note' rows={2} maxLength={2000} className={textareaClass} value={note} onChange={(e) => setNote(e.target.value)} />
        </Field>
        <Notice icon={<Mail />}>
          <p className='m-0'>
            Everyone gets an email with a link to the list. Anyone without an account is invited to make one first, using the address you
            entered.
          </p>
        </Notice>
        {sent.length > 0 ? (
          <ul aria-label='Invitation results' className='m-0 flex list-none flex-col gap-1 p-0 text-sm'>
            {sent.map((r) => (
              <li key={r.email} className={cn('flex flex-wrap gap-x-2', r.outcome === 'invited' ? 'text-foreground' : 'text-destructive')}>
                <span className='font-medium'>{r.email}</span>
                <span>{OUTCOME_TEXT[r.outcome]}</span>
              </li>
            ))}
          </ul>
        ) : null}
        {error ? (
          <p role='alert' className='m-0 text-sm text-destructive'>
            {error}
          </p>
        ) : null}
        <div className='grid grid-cols-2 gap-2.5 sm:flex sm:justify-end'>
          <Button type='button' variant='outline' className='h-11' onClick={() => onOpenChange(false)}>
            Done
          </Button>
          <Button type='submit' className='h-11 font-semibold' disabled={sending}>
            {n === 0 ? 'Send invites' : n === 1 ? 'Send 1 invite' : `Send ${n} invites`}
          </Button>
        </div>
      </form>

      {open ? <InviteLinks client={client} /> : null}

      <section aria-labelledby='inv-people' className='flex flex-col gap-3 border-t pt-5'>
        <h2 id='inv-people' className='text-lg font-semibold'>
          On this list · {members.length}
        </h2>
        <ul className='m-0 flex list-none flex-col divide-y divide-border p-0'>
          {members.map((m) => (
            <MemberRow
              key={m.id}
              member={m}
              invitation={invitations[String(m.id)] ?? null}
              onResend={resend}
              onRemove={remove}
            />
          ))}
        </ul>
      </section>
    </SheetDialog>
  );
}
