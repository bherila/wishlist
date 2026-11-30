/** Loaded on every page (layouts/partials/pwa.blade.php): service worker + install capture. */
import { registerServiceWorker } from '@/push';
import { needsIosInstallHint, readBrowserEnv } from '@/pwa/detect';
import { initInstallCapture } from '@/pwa/installStore';

initInstallCapture();
void registerServiceWorker();

// iOS Safari has no install prompt, so a one-time steps sheet is mounted there (and only
// there: the dialog code stays out of every other page). Pages place <InstallPrompt /> for the button.
if (needsIosInstallHint(readBrowserEnv())) {
  void Promise.all([import('react'), import('react-dom/client'), import('@/pwa/InstallPrompt')]).then(
    ([{ createElement }, { createRoot }, { InstallSheet }]) => {
      const host = document.createElement('div');
      host.id = 'pwa-install-sheet';
      document.body.appendChild(host);
      createRoot(host).render(createElement(InstallSheet));
    },
  );
}
