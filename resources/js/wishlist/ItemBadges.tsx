import { Lightbulb, Shuffle, Star, Target } from 'lucide-react';

import type { ItemPriority, ItemSubstitutes, OwnerItem } from '@/api/types';
import { cn } from '@/lib/utils';

export const PRIORITY_LABELS: Record<ItemPriority, string> = {
  high: 'Most wanted',
  normal: 'Would like',
  low: 'Just an idea',
};

export const SUBSTITUTES_LABELS: Record<ItemSubstitutes, string> = {
  exact_only: 'Exactly this one',
  similar_ok: 'Similar is fine',
};

interface ItemBadgesProps {
  item: Pick<OwnerItem, 'priority' | 'substitutes'>;
  className?: string;
}

/**
 * The item's priority and whether a similar one will do, as small inline badges. A `normal`
 * priority and an unset preference show nothing, so most cards stay quiet.
 */
export function ItemBadges({ item, className }: ItemBadgesProps) {
  const priority = item.priority ?? 'normal';
  const substitutes = item.substitutes ?? null;
  if (priority === 'normal' && substitutes === null) return null;
  return (
    <span className={cn('inline-flex flex-wrap items-center gap-1.5', className)}>
      {priority === 'high' ? (
        <span className='inline-flex items-center gap-1 rounded-full bg-primary/10 px-2.5 py-0.5 text-[13px] font-semibold text-primary'>
          <Star className='size-3.5 fill-current' aria-hidden='true' />
          {PRIORITY_LABELS.high}
        </span>
      ) : null}
      {priority === 'low' ? (
        <span className='inline-flex items-center gap-1 rounded-full border border-input px-2.5 py-0.5 text-[13px] text-muted-foreground'>
          <Lightbulb className='size-3.5' aria-hidden='true' />
          {PRIORITY_LABELS.low}
        </span>
      ) : null}
      {substitutes ? (
        <span className='inline-flex items-center gap-1 rounded-full border border-input px-2.5 py-0.5 text-[13px] text-muted-foreground'>
          {substitutes === 'exact_only' ? <Target className='size-3.5' aria-hidden='true' /> : <Shuffle className='size-3.5' aria-hidden='true' />}
          {SUBSTITUTES_LABELS[substitutes]}
        </span>
      ) : null}
    </span>
  );
}
