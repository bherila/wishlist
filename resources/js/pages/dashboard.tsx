import '../bootstrap';

import { Dashboard } from '@/wishlist/Dashboard';

import { mountPage } from './mount';

mountPage('dashboard', (data) => (
  <Dashboard userName={data.userName ?? ''} startNew={new URLSearchParams(window.location.search).get('new') === '1'} />
));
