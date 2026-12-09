import { createRoot } from 'react-dom/client';

import MainTitle from '@/components/MainTitle';
import { AdminSettings } from '@/wishlist/AdminSettings';

const mount = document.getElementById('admin-settings');
if (mount) {
  createRoot(mount).render(
    <div className='mx-auto max-w-3xl'>
      <MainTitle className='text-2xl lg:text-3xl'>Admin settings</MainTitle>
      <AdminSettings />
    </div>,
  );
}
