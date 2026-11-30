/**
 * Slot for the PWA stream's `InstallPrompt` (`resources/js/pwa/InstallPrompt.tsx`).
 * Until that lands this renders nothing; swap the body for
 * `<InstallPrompt variant={variant} />` once it is on main.
 */
interface InstallPromptSlotProps {
  variant: 'menu' | 'card';
}

export function InstallPromptSlot(_props: InstallPromptSlotProps) {
  return null;
}
