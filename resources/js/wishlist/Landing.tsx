import type { LucideIcon } from 'lucide-react';
import { Bell, Check, EyeOff, Gift, Mail, MessageCircle, Smartphone, UserPlus } from 'lucide-react';
import React from 'react';

import { buttonVariants } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { OCCASION_META } from '@/wishlist/occasions';

interface Step {
  Icon: LucideIcon;
  title: string;
  body: string;
}

const STEPS: readonly Step[] = [
  {
    Icon: Gift,
    title: 'Make a list',
    body: 'Add what you’d love, with a link, a rough price and any details that help: size, colour, “anything but red”.',
  },
  {
    Icon: UserPlus,
    title: 'Invite your family',
    body: 'Type their email addresses. Anyone new gets an invitation to set up an account, then lands right on your list.',
  },
  {
    Icon: Check,
    title: 'They claim the gifts',
    body: 'Whoever’s buying taps “I’ll get this”, so nobody doubles up. Changed their mind? They put it back.',
  },
];

interface Feature {
  Icon: LucideIcon;
  title: string;
  body: string;
}

const FEATURES: readonly Feature[] = [
  {
    Icon: EyeOff,
    title: 'The surprise stays a surprise',
    body: 'You never see what’s been claimed or who’s getting what. Your family sees everything, so they can coordinate.',
  },
  {
    Icon: MessageCircle,
    title: 'Talk it over, item by item',
    body: 'Split a big gift or swap ideas in a family-only conversation, or ask the list’s owner a question directly.',
  },
  {
    Icon: Mail,
    title: 'Reply straight from email',
    body: 'New messages arrive by email, and a reply lands in the conversation. No need to open the app.',
  },
  {
    Icon: Smartphone,
    title: 'Made for your phone',
    body: 'Add it to your home screen like an app, in light or dark, and turn on notifications if you’d like them.',
  },
];

interface LandingProps {
  loginUrl: string;
  appName: string;
}

export function Landing({ loginUrl, appName }: LandingProps) {
  return (
    <div className="mx-auto flex max-w-5xl flex-col gap-16 px-4 pt-10 pb-16 sm:gap-20 sm:pt-16">
      <section aria-labelledby="home-title" className="flex flex-col items-start gap-6 sm:items-center sm:text-center">
        <span className="inline-flex items-center gap-2 rounded-full bg-secondary px-3 py-1 text-sm font-medium text-secondary-foreground">
          <Gift className="size-4" aria-hidden="true" />
          {appName}
        </span>
        <h1 id="home-title" className="max-w-3xl text-4xl font-bold tracking-tight text-balance sm:text-5xl">
          Gift lists for the whole family
        </h1>
        <p className="max-w-2xl text-lg text-muted-foreground text-pretty">
          Make a list for a birthday, a wedding or the holidays and share it with the people who shop for you. They
          claim what they’ll get, so nothing is bought twice, and you never find out what’s coming.
        </p>
        <div className="flex w-full flex-col gap-3 sm:w-auto sm:flex-row">
          <a href={loginUrl} className={cn(buttonVariants({ size: 'lg' }), 'h-12 px-6 text-base')}>
            Sign in to get started
          </a>
          <a href="#how-it-works" className={cn(buttonVariants({ variant: 'outline', size: 'lg' }), 'h-12 px-6 text-base')}>
            How it works
          </a>
        </div>
        <p className="text-sm text-muted-foreground">Invited to a list? Use the link in your email, or sign in here.</p>
      </section>

      <section aria-labelledby="occasions-title" className="flex flex-col gap-4 sm:items-center">
        <h2 id="occasions-title" className="text-sm font-semibold tracking-wide text-muted-foreground uppercase">
          For every occasion
        </h2>
        <ul className="flex flex-wrap gap-2 sm:justify-center">
          {OCCASION_META.map(({ value, label, Icon }) => (
            <li
              key={value}
              className="inline-flex items-center gap-2 rounded-full border border-border bg-card px-3.5 py-2 text-sm font-medium"
            >
              <Icon className="size-4 text-primary" aria-hidden="true" />
              {label}
            </li>
          ))}
        </ul>
      </section>

      <section id="how-it-works" aria-labelledby="how-title" className="flex scroll-mt-20 flex-col gap-8">
        <h2 id="how-title" className="text-2xl font-semibold tracking-tight sm:text-center sm:text-3xl">
          How it works
        </h2>
        <ol className="grid gap-4 sm:grid-cols-3">
          {STEPS.map(({ Icon, title, body }, index) => (
            <li key={title} className="flex flex-col gap-3 rounded-2xl border border-border bg-card p-6">
              <span className="flex items-center gap-3">
                <span
                  className="flex size-10 items-center justify-center rounded-full bg-primary text-primary-foreground"
                  aria-hidden="true"
                >
                  <Icon className="size-5" />
                </span>
                <span className="text-sm font-semibold text-muted-foreground">Step {index + 1}</span>
              </span>
              <h3 className="text-lg font-semibold">{title}</h3>
              <p className="text-muted-foreground">{body}</p>
            </li>
          ))}
        </ol>
      </section>

      <section aria-labelledby="features-title" className="flex flex-col gap-8">
        <h2 id="features-title" className="text-2xl font-semibold tracking-tight sm:text-center sm:text-3xl">
          Built for families
        </h2>
        <ul className="grid gap-4 sm:grid-cols-2">
          {FEATURES.map(({ Icon, title, body }) => (
            <li key={title} className="flex gap-4 rounded-2xl border border-border bg-card p-6">
              <span
                className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-secondary-foreground"
                aria-hidden="true"
              >
                <Icon className="size-5" />
              </span>
              <span className="flex flex-col gap-1.5">
                <h3 className="text-base font-semibold">{title}</h3>
                <p className="text-muted-foreground">{body}</p>
              </span>
            </li>
          ))}
        </ul>
      </section>

      <section
        aria-labelledby="cta-title"
        className="flex flex-col items-start gap-4 rounded-3xl bg-secondary p-8 sm:items-center sm:p-12 sm:text-center"
      >
        <Bell className="size-7 text-primary" aria-hidden="true" />
        <h2 id="cta-title" className="text-2xl font-semibold tracking-tight sm:text-3xl">
          Start your first list
        </h2>
        <p className="max-w-xl text-secondary-foreground/80">
          Sign in with your family account. One account works across the family’s apps, and you only set it up once.
        </p>
        <a href={loginUrl} className={cn(buttonVariants({ size: 'lg' }), 'h-12 w-full px-6 text-base sm:w-auto')}>
          Sign in
        </a>
      </section>
    </div>
  );
}
