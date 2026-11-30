import { cn } from '@/lib/utils';

import { initials } from './format';

// Pastel pairs with dark-mode counterparts; picked by a stable hash of the name.
const TONES = [
  'bg-emerald-100 text-emerald-900 dark:bg-emerald-900/50 dark:text-emerald-100',
  'bg-violet-100 text-violet-900 dark:bg-violet-900/50 dark:text-violet-100',
  'bg-indigo-100 text-indigo-900 dark:bg-indigo-900/50 dark:text-indigo-100',
  'bg-rose-100 text-rose-900 dark:bg-rose-900/50 dark:text-rose-100',
  'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100',
  'bg-sky-100 text-sky-900 dark:bg-sky-900/50 dark:text-sky-100',
  'bg-pink-100 text-pink-900 dark:bg-pink-900/50 dark:text-pink-100',
] as const;

function tone(seed: string): string {
  let h = 0;
  for (let i = 0; i < seed.length; i++) h = (h * 31 + seed.charCodeAt(i)) | 0;
  return TONES[Math.abs(h) % TONES.length] ?? TONES[0];
}

interface AvatarProps {
  name: string | null | undefined;
  size?: 'sm' | 'md' | 'lg';
  className?: string;
  /** Text instead of initials, e.g. "+2". */
  label?: string;
}

export function Avatar({ name, size = 'md', className, label }: AvatarProps) {
  const sizes = { sm: 'size-7 text-[11px]', md: 'size-8 text-[13px]', lg: 'size-11 text-[15px]' };
  return (
    <span
      aria-hidden='true'
      className={cn(
        'inline-flex shrink-0 items-center justify-center rounded-full font-semibold',
        label ? 'bg-secondary text-secondary-foreground' : tone(name ?? ''),
        sizes[size],
        className,
      )}
    >
      {label ?? initials(name)}
    </span>
  );
}
