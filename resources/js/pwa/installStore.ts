/**
 * Shared install state. `beforeinstallprompt` can fire before React mounts, so the listener
 * is attached when this module loads (resources/js/pwa.ts runs on every page) and every
 * component reads the same store.
 */
import { installPlatform, isStandalone, readBrowserEnv } from './detect';

/** Chromium's install prompt event (not in lib.dom). */
export interface BeforeInstallPromptEvent extends Event {
  prompt(): Promise<void>;
  userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

export interface InstallSnapshot {
  platform: 'ios' | 'other';
  /** Running as an installed app (or Home Screen web app): hide every install affordance. */
  installed: boolean;
  /** Chromium has an install prompt ready to show. */
  canPrompt: boolean;
  /** iOS Safari tab: there is no prompt API, only the Share, Add to Home Screen steps. */
  needsIosSteps: boolean;
  /** The iOS steps sheet is open (once automatically, then only on request). */
  iosSheetOpen: boolean;
}

const DISMISSED_KEY = 'wishlist.install.ios-dismissed';

function readDismissed(): boolean {
  try {
    return window.localStorage.getItem(DISMISSED_KEY) === '1';
  } catch {
    return false;
  }
}

let deferred: BeforeInstallPromptEvent | null = null;
let snapshot: InstallSnapshot | null = null;
let installedLater = false;
let sheetOpen: boolean | null = null;
let attached = false;
const listeners = new Set<() => void>();

function compute(): InstallSnapshot {
  const env = readBrowserEnv();
  const installed = installedLater || isStandalone(env);
  const platform = installPlatform(env);
  const needsIosSteps = platform === 'ios' && !installed;
  if (sheetOpen === null) sheetOpen = needsIosSteps && !readDismissed();
  return {
    platform,
    installed,
    canPrompt: !installed && deferred !== null,
    needsIosSteps,
    iosSheetOpen: needsIosSteps && sheetOpen === true,
  };
}

function emit(): void {
  snapshot = compute();
  listeners.forEach((listener) => listener());
}

export function initInstallCapture(): void {
  if (attached || typeof window === 'undefined') return;
  attached = true;
  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    deferred = event as BeforeInstallPromptEvent;
    emit();
  });
  window.addEventListener('appinstalled', () => {
    installedLater = true;
    deferred = null;
    emit();
  });
  window.matchMedia?.('(display-mode: standalone)').addEventListener?.('change', emit);
}

export function subscribeInstall(listener: () => void): () => void {
  initInstallCapture();
  listeners.add(listener);
  return () => listeners.delete(listener);
}

export function getInstallSnapshot(): InstallSnapshot {
  snapshot ??= compute();
  return snapshot;
}

export function getServerInstallSnapshot(): InstallSnapshot {
  return { platform: 'other', installed: true, canPrompt: false, needsIosSteps: false, iosSheetOpen: false };
}

/** Chromium: show the browser's prompt. iOS: open the steps sheet. */
export async function requestInstall(): Promise<void> {
  if (deferred) {
    const event = deferred;
    deferred = null; // a prompt event can be used once
    emit();
    await event.prompt();
    await event.userChoice;
    return;
  }
  if (getInstallSnapshot().needsIosSteps) {
    sheetOpen = true;
    emit();
  }
}

/** Closes the iOS sheet; the automatic open happens once, so a close is remembered. */
export function closeIosSheet(): void {
  sheetOpen = false;
  try {
    window.localStorage.setItem(DISMISSED_KEY, '1');
  } catch {
    /* private mode: the sheet may reappear next visit */
  }
  emit();
}
