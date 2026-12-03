import { AlertCircle, Check, Clock, Copy, Mail, RefreshCw, UserCheck, X } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';

import type { Member, MemberInvitation } from '@/api/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

import { Avatar } from './Avatar';
import { formatTimestamp } from './format';

interface StatusView {
  label: string;
  icon: ReactNode;
  className: string;
}

const TONE = {
  joined: 'bg-success text-success-foreground',
  waiting: 'bg-info text-info-foreground',
  quiet: 'bg-secondary text-secondary-foreground',
  problem: 'border-destructive/40 bg-transparent text-destructive',
} as const;

/** The member's status as the inviter reads it, refined by the provider's delivery state when known. */
export function memberStatusView(m: Member, invitation?: MemberInvitation | null): StatusView {
  if (m.status === 'joined') {
    return { label: m.role === 'owner' ? 'Owner' : 'Joined', icon: (<UserCheck aria-hidden='true' />), className: TONE.joined };
  }
  if (m.status === 'invited') {
    const when = m.invited_at ? ` ${formatTimestamp(m.invited_at).split(',')[0]}` : '';
    return { label: `Invited${when} · not opened`, icon: (<Mail aria-hidden='true' />), className: TONE.quiet };
  }
  const delivery = invitation?.delivery ?? null;
  if (m.status === 'retrying' || delivery === 'retrying') {
    return { label: 'Retrying sign-up invite', icon: (<RefreshCw aria-hidden='true' />), className: TONE.waiting };
  }
  if (delivery === 'failed') {
    return { label: "Couldn't send sign-up invite", icon: (<AlertCircle aria-hidden='true' />), className: TONE.problem };
  }
  if (delivery === 'link_only') {
    return { label: 'Share the sign-up link', icon: (<Clock aria-hidden='true' />), className: TONE.waiting };
  }
  return { label: 'Sign-up invite sent', icon: (<Clock aria-hidden='true' />), className: TONE.waiting };
}

interface MemberRowProps {
  member: Member;
  /** The web-only invitation state for a pending member; its `link` is set only for the inviter. */
  invitation?: MemberInvitation | null;
  /** Resolves true once the invitation went out again. */
  onResend: (member: Member) => Promise<boolean>;
  onRemove: (member: Member) => void;
}

type Copy = 'idle' | 'copied' | 'manual';

/** One person in the invite dialog's member list: status, Resend, Copy sign-up link, Remove. */
export function MemberRow({ member: m, invitation, onResend, onRemove }: MemberRowProps) {
  const [busy, setBusy] = useState(false);
  const [resent, setResent] = useState(false);
  const [copy, setCopy] = useState<Copy>('idle');
  const timer = useRef<number | undefined>(undefined);
  useEffect(() => () => window.clearTimeout(timer.current), []);

  const pending = m.status === 'pending_signup' || m.status === 'retrying';
  const link = pending ? (invitation?.link ?? null) : null;
  const status = memberStatusView(m, pending ? invitation : null);
  const name = m.name ?? m.email;
  // Joined owners (including you) are managed elsewhere; anyone not joined yet can be resent or withdrawn.
  const manageable = m.status !== 'joined' || m.role !== 'owner';

  function flash(set: () => void, reset: () => void) {
    set();
    window.clearTimeout(timer.current);
    timer.current = window.setTimeout(reset, 2500);
  }

  async function resend() {
    setBusy(true);
    const ok = await onResend(m);
    setBusy(false);
    if (ok) {
      flash(
        () => setResent(true),
        () => setResent(false),
      );
    }
  }

  async function copyLink() {
    if (!link) return;
    try {
      await navigator.clipboard.writeText(link);
      flash(
        () => setCopy('copied'),
        () => setCopy('idle'),
      );
    } catch {
      // No clipboard (an insecure context, a denied permission): show the link to copy by hand.
      setCopy('manual');
    }
  }

  return (
    <li className='flex flex-col gap-2 py-2 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3'>
      <div className='flex min-w-0 flex-1 items-center gap-3'>
        <Avatar name={name} size='lg' className='size-9 shrink-0 text-[13px]' />
        <span className='flex min-w-0 flex-1 flex-col gap-1'>
          <span className='truncate text-[15px] font-medium text-foreground'>{name}</span>
          <span className='truncate text-[13px] text-muted-foreground'>{m.name ? m.email : 'Needs to create an account'}</span>
          <Badge variant='outline' className={cn('h-6 gap-1.5 px-2.5 text-[12px] [&>svg]:size-3.5', status.className)}>
            {status.icon}
            {m.role === 'owner' && m.status !== 'joined' ? `Owner · ${status.label}` : status.label}
          </Badge>
        </span>
      </div>
      {manageable ? (
        <div className='flex flex-wrap items-center gap-1.5 pl-12 sm:pl-0'>
          {m.status !== 'joined' ? (
            <Button variant='outline' size='sm' className='h-11 sm:h-9' disabled={busy} onClick={() => void resend()}>
              {resent ? <Check aria-hidden='true' /> : <RefreshCw aria-hidden='true' className={cn(busy && 'animate-spin')} />}
              {resent ? 'Sent again' : 'Resend'}
            </Button>
          ) : null}
          {link ? (
            <Button
              variant='outline'
              size='sm'
              className='h-11 sm:h-9'
              onClick={() => void copyLink()}
              aria-label={copy === 'copied' ? `Copied the sign-up link for ${name}` : `Copy sign-up link for ${name}`}
            >
              {copy === 'copied' ? <Check aria-hidden='true' /> : <Copy aria-hidden='true' />}
              {copy === 'copied' ? 'Copied' : 'Copy sign-up link'}
            </Button>
          ) : null}
          <Button variant='ghost' size='icon' className='size-11 sm:size-9' aria-label={`Remove ${name} from this list`} onClick={() => onRemove(m)}>
            <X aria-hidden='true' />
          </Button>
        </div>
      ) : null}
      <span className='sr-only' aria-live='polite'>
        {copy === 'copied' ? `Sign-up link for ${name} copied` : resent ? `Invitation to ${name} sent again` : ''}
      </span>
      {link && copy === 'manual' ? (
        <div className='flex w-full flex-col gap-1.5 pl-12'>
          <label htmlFor={`invite-link-${m.id}`} className='text-[13px] text-muted-foreground'>
            Copy this link and send it to {name} yourself. Only you can see it.
          </label>
          <Input id={`invite-link-${m.id}`} readOnly value={link} onFocus={(e) => e.currentTarget.select()} className='h-11 text-base sm:h-9 sm:text-sm' />
        </div>
      ) : null}
    </li>
  );
}
