import '../bootstrap';

import { ItemThreadPage } from '@/wishlist/ItemThreadPage';

import { mountPage } from './mount';

mountPage('item-page', (data) => <ItemThreadPage listId={data.listId ?? ''} itemId={data.itemId ?? ''} />);
