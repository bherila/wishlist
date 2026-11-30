import { InstallPrompt } from '@/pwa/InstallPrompt';

/**
 * Where the PWA install button sits: in the account menu and on the dashboard. The
 * prompt renders nothing once installed or when the browser can't install.
 */
interface InstallPromptSlotProps {
  variant: 'menu' | 'card';
}

export function InstallPromptSlot({ variant }: InstallPromptSlotProps) {
  if (variant === 'menu') {
    return <InstallPrompt label='Install app' className='m-1 h-11 w-[calc(100%-0.5rem)] justify-start' />;
  }
  return <InstallPrompt label='Install Wishlist on this device' className='h-11 self-start' />;
}
