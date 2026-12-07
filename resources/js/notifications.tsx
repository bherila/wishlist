import { createRoot } from 'react-dom/client';

import MainTitle from '@/components/MainTitle';
import { NotificationSettings } from '@/push/NotificationSettings';
import { AiKeySettings } from '@/wishlist/AiKeySettings';

const mount = document.getElementById('notification-settings');
if (mount) {
  createRoot(mount).render(
    <div className="mx-auto max-w-md">
      <MainTitle className="text-2xl lg:text-3xl">Notifications</MainTitle>
      <NotificationSettings />
      <AiKeySettings />
    </div>,
  );
}
