/**
 * Pure platform detection for install and push, fed by a BrowserEnv snapshot so it can be
 * tested without a browser. `readBrowserEnv(window)` builds the snapshot.
 */
export interface BrowserEnv {
  userAgent: string;
  platform: string;
  maxTouchPoints: number;
  /** `navigator.standalone`: only iOS Safari defines it. */
  navigatorStandalone: boolean | undefined;
  /** `matchMedia('(display-mode: standalone)')` (also true for fullscreen/minimal-ui installs). */
  displayModeStandalone: boolean;
  hasServiceWorker: boolean;
  hasPushManager: boolean;
  notificationPermission: NotificationPermission | null;
}

export type PushStatus =
  | 'unsupported' // no service worker / Push API / Notification (or insecure context)
  | 'needs-install' // iOS Safari outside the Home Screen app: push only works once installed
  | 'default' // can ask
  | 'granted'
  | 'denied';

export type InstallPlatform = 'ios' | 'other';

export function isIos(env: Pick<BrowserEnv, 'userAgent' | 'platform' | 'maxTouchPoints'>): boolean {
  if (/iPad|iPhone|iPod/.test(env.userAgent)) return true;
  // iPadOS 13+ reports itself as a Mac with a touch screen.
  return env.platform === 'MacIntel' && env.maxTouchPoints > 1;
}

export function isStandalone(env: Pick<BrowserEnv, 'navigatorStandalone' | 'displayModeStandalone'>): boolean {
  return env.navigatorStandalone === true || env.displayModeStandalone;
}

export function installPlatform(env: BrowserEnv): InstallPlatform {
  return isIos(env) ? 'ios' : 'other';
}

/** iOS Safari: the only place the "Share, Add to Home Screen" instructions apply. */
export function needsIosInstallHint(env: BrowserEnv): boolean {
  return isIos(env) && !isStandalone(env);
}

export function getPushStatus(env: BrowserEnv): PushStatus {
  // Check iOS first: Safari in a tab hides PushManager, and "unsupported" would be the wrong advice.
  if (needsIosInstallHint(env)) return 'needs-install';
  if (!env.hasServiceWorker || !env.hasPushManager || env.notificationPermission === null) return 'unsupported';
  switch (env.notificationPermission) {
    case 'granted':
      return 'granted';
    case 'denied':
      return 'denied';
    default:
      return 'default';
  }
}

export function readBrowserEnv(win: Window = window): BrowserEnv {
  const nav = win.navigator as Navigator & { standalone?: boolean };
  return {
    userAgent: nav.userAgent,
    platform: nav.platform,
    maxTouchPoints: nav.maxTouchPoints ?? 0,
    navigatorStandalone: nav.standalone,
    displayModeStandalone: typeof win.matchMedia === 'function' && win.matchMedia('(display-mode: standalone)').matches,
    hasServiceWorker: 'serviceWorker' in nav,
    hasPushManager: 'PushManager' in win,
    notificationPermission: 'Notification' in win ? (win as unknown as { Notification: { permission: NotificationPermission } }).Notification.permission : null,
  };
}
