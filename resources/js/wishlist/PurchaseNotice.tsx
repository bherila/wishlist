import type { OwnerItem } from '@/api/types';

import { ItemOptionList } from './ItemOptions';

interface PurchaseNoticeProps {
  item: OwnerItem;
}

export function PurchaseNotice({ item }: PurchaseNoticeProps) {
  if (!item.self_purchased) return <ItemOptionList options={item.options ?? []} currency={item.currency} />;
  return (
    <div className='rounded-xl bg-info px-3 py-2 text-sm text-info-foreground'>
      <strong>Already bought by the owner</strong>
      <p>Claim to give it and arrange reimbursement. Please don’t buy another.</p>
      {item.purchase_notes ? <p className='mt-1 whitespace-pre-wrap'>{item.purchase_notes}</p> : null}
    </div>
  );
}
