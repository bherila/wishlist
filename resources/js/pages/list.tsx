import '../bootstrap';

import { ListPage } from '@/wishlist/ListPage';

import { currentUser, mountPage } from './mount';

mountPage('list-page', (data) => <ListPage listId={data.listId ?? ''} me={currentUser(data)} />);
