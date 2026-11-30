import { Baby, Cake, Coffee, Flower, Gem, Heart, type LucideIcon, Sparkles, TreePine } from 'lucide-react';

import type { Occasion } from '@/api/types';
import { cn } from '@/lib/utils';

export interface OccasionMeta {
  value: Occasion;
  label: string;
  Icon: LucideIcon;
}

export const OCCASION_META: readonly OccasionMeta[] = [
  { value: 'birthday', label: 'Birthday', Icon: Cake },
  { value: 'christmas', label: 'Christmas', Icon: TreePine },
  { value: 'wedding', label: 'Wedding registry', Icon: Gem },
  { value: 'baby_shower', label: 'Baby shower', Icon: Baby },
  { value: 'mothers_day', label: "Mother's Day", Icon: Flower },
  { value: 'fathers_day', label: "Father's Day", Icon: Coffee },
  { value: 'anniversary', label: 'Anniversary', Icon: Heart },
  { value: 'other', label: 'Something else', Icon: Sparkles },
];

export function occasionMeta(value: Occasion): OccasionMeta {
  return OCCASION_META.find((o) => o.value === value) ?? (OCCASION_META[OCCASION_META.length - 1] as OccasionMeta);
}

interface OccasionBadgeProps {
  occasion: Occasion;
  className?: string;
}

export function OccasionBadge({ occasion, className }: OccasionBadgeProps) {
  const { label, Icon } = occasionMeta(occasion);
  return (
    <span
      className={cn(
        'inline-flex items-center gap-1.5 self-start rounded-full bg-secondary px-2.5 py-1 text-[13px] font-medium text-secondary-foreground',
        className,
      )}
    >
      <Icon className='size-3.5' aria-hidden='true' />
      {occasion === 'other' ? 'Other' : label}
    </span>
  );
}
