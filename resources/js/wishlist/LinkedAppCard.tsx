import { ArrowUpRight, Link2 } from 'lucide-react';

import type { SwitcherApp } from '@/api/types';

import { linkDomain, safeHref } from './format';

interface LinkedAppCardProps {
  url: string;
  /** The provider's application registry; a matching origin shows the app's name. */
  apps?: SwitcherApp[];
}

export function LinkedAppCard({ url, apps = [] }: LinkedAppCardProps) {
  const href = safeHref(url);
  if (!href) return null;
  const origin = new URL(href).origin;
  const app = apps.find((a) => {
    try {
      return new URL(a.url).origin === origin;
    } catch {
      return false;
    }
  });
  return (
    <a
      href={href}
      target='_blank'
      rel='noopener noreferrer'
      className='flex min-h-14 items-center gap-3 self-start rounded-2xl border bg-card px-4 py-3 text-foreground no-underline hover:bg-accent hover:no-underline'
    >
      <span className='flex size-9 items-center justify-center rounded-xl bg-info text-info-foreground'>
        <Link2 className='size-4' aria-hidden='true' />
      </span>
      <span className='flex min-w-0 flex-col'>
        <span className='text-[15px] font-semibold'>{app ? app.name : 'Linked page'}</span>
        <span className='truncate text-[13px] text-muted-foreground'>{linkDomain(href)}</span>
      </span>
      <ArrowUpRight className='size-4 text-muted-foreground' aria-hidden='true' />
    </a>
  );
}
