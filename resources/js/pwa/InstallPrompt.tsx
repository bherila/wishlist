import { Download, Plus, Share } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

import { useInstallState } from './useInstallState';

interface InstallPromptProps {
  /** Label of the install button. */
  label?: string;
  className?: string;
}

/**
 * The install button for navbar, account menu or dashboard. Chromium/Android shows the
 * browser's prompt; iOS Safari opens the InstallSheet steps; an installed app renders nothing.
 */
export function InstallPrompt({ label = 'Install app', className }: InstallPromptProps) {
  const state = useInstallState();
  if (!state.canInstall) return null;

  return (
    <Button type="button" variant="outline" size="sm" className={className} onClick={() => void state.install()}>
      <Download aria-hidden="true" />
      {label}
    </Button>
  );
}

/**
 * iOS Safari has no install prompt API: this sheet shows Share, Add to Home Screen. It opens
 * once on its own (dismissal is remembered) and again when an InstallPrompt button asks.
 * Mounted once per page by resources/js/pwa.ts; do not render it elsewhere.
 */
export function InstallSheet() {
  const state = useInstallState();
  if (!state.needsIosSteps) return null;

  return (
    <Dialog open={state.iosSheetOpen} onOpenChange={(open) => !open && state.closeIosSheet()}>
      <DialogContent className="top-auto bottom-0 translate-y-0 rounded-b-none sm:top-[50%] sm:bottom-auto sm:translate-y-[-50%] sm:rounded-b-lg">
        <DialogHeader>
          <DialogTitle>Install Wishlist</DialogTitle>
          <DialogDescription>Add it to your Home Screen to open it like an app and get notifications.</DialogDescription>
        </DialogHeader>
        <ol className="grid gap-3 text-sm">
          <li className="flex items-center gap-3">
            <Share className="size-5 shrink-0 text-primary" aria-hidden="true" />
            <span>
              Tap <strong>Share</strong> in Safari's toolbar.
            </span>
          </li>
          <li className="flex items-center gap-3">
            <Plus className="size-5 shrink-0 text-primary" aria-hidden="true" />
            <span>
              Choose <strong>Add to Home Screen</strong>, then <strong>Add</strong>.
            </span>
          </li>
        </ol>
        <Button type="button" onClick={state.closeIosSheet}>
          Got it
        </Button>
      </DialogContent>
    </Dialog>
  );
}
