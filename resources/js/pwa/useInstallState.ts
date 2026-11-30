import { useSyncExternalStore } from 'react';

import {
  closeIosSheet,
  getInstallSnapshot,
  getServerInstallSnapshot,
  type InstallSnapshot,
  requestInstall,
  subscribeInstall,
} from './installStore';

export interface InstallState extends InstallSnapshot {
  /** True when some install affordance applies: a Chromium prompt, or iOS Safari steps. */
  canInstall: boolean;
  /** Chromium: show the prompt. iOS: open the Share, Add to Home Screen sheet. */
  install: () => Promise<void>;
  closeIosSheet: () => void;
}

/**
 * Install state for navbar, account menu and dashboard. `canInstall` is false once the app
 * runs installed (display-mode standalone or navigator.standalone), so a button wired to it
 * disappears on its own.
 */
export function useInstallState(): InstallState {
  const snapshot = useSyncExternalStore(subscribeInstall, getInstallSnapshot, getServerInstallSnapshot);
  return {
    ...snapshot,
    canInstall: !snapshot.installed && (snapshot.canPrompt || snapshot.needsIosSteps),
    install: requestInstall,
    closeIosSheet,
  };
}
