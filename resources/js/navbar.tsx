import { createRoot } from 'react-dom/client';

import type { SwitcherApp } from '@/api/types';
import Navbar from '@/components/navbar';

function parseApps(raw: string | null): SwitcherApp[] {
  if (!raw) return [];
  try {
    const value: unknown = JSON.parse(raw);
    return Array.isArray(value) ? (value as SwitcherApp[]) : [];
  } catch {
    return [];
  }
}

const mount = document.getElementById('navbar');
if (mount) {
  const authenticated = (mount.getAttribute('data-authenticated') || 'false') === 'true';
  const signInUrl = mount.getAttribute('data-sign-in-url') || null;
  const signOutUrl = mount.getAttribute('data-sign-out-url') || '/logout';
  const userName = mount.getAttribute('data-user-name') || null;
  const apps = parseApps(mount.getAttribute('data-apps'));
  const adminSettingsUrl = mount.getAttribute('data-admin-settings-url') || null;
  const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
  createRoot(mount).render(
    <Navbar
      authenticated={authenticated}
      signInUrl={signInUrl}
      signOutUrl={signOutUrl}
      csrfToken={csrfToken}
      userName={userName}
      apps={apps}
      adminSettingsUrl={adminSettingsUrl}
    />,
  );
}
