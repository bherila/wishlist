import { type BrowserEnv, getPushStatus, installPlatform, isIos, isStandalone, needsIosInstallHint } from './detect';

const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1';
const ANDROID = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Mobile Safari/537.36';
const MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15';

function env(overrides: Partial<BrowserEnv> = {}): BrowserEnv {
  return {
    userAgent: ANDROID,
    platform: 'Linux armv8l',
    maxTouchPoints: 5,
    navigatorStandalone: undefined,
    displayModeStandalone: false,
    hasServiceWorker: true,
    hasPushManager: true,
    notificationPermission: 'default',
    ...overrides,
  };
}

describe('isIos', () => {
  it('detects iPhone and iPad user agents', () => {
    expect(isIos(env({ userAgent: IPHONE, platform: 'iPhone' }))).toBe(true);
    expect(isIos(env({ userAgent: 'Mozilla/5.0 (iPad; CPU OS 17_4 like Mac OS X)', platform: 'iPad' }))).toBe(true);
  });

  it('detects iPadOS posing as a Mac, but not a real Mac', () => {
    expect(isIos(env({ userAgent: MAC, platform: 'MacIntel', maxTouchPoints: 5 }))).toBe(true);
    expect(isIos(env({ userAgent: MAC, platform: 'MacIntel', maxTouchPoints: 0 }))).toBe(false);
  });

  it('is false on Android', () => {
    expect(isIos(env())).toBe(false);
    expect(installPlatform(env())).toBe('other');
  });
});

describe('isStandalone', () => {
  it('is true for navigator.standalone or the display-mode query', () => {
    expect(isStandalone(env({ navigatorStandalone: true }))).toBe(true);
    expect(isStandalone(env({ displayModeStandalone: true }))).toBe(true);
  });

  it('is false in a browser tab, including navigator.standalone === false', () => {
    expect(isStandalone(env({ navigatorStandalone: false }))).toBe(false);
    expect(isStandalone(env())).toBe(false);
  });
});

describe('getPushStatus', () => {
  const ios = { userAgent: IPHONE, platform: 'iPhone' };

  it('asks iOS Safari users to Add to Home Screen first, even though PushManager is missing there', () => {
    const tab = env({ ...ios, navigatorStandalone: false, hasPushManager: false });
    expect(needsIosInstallHint(tab)).toBe(true);
    expect(getPushStatus(tab)).toBe('needs-install');
  });

  it('offers push once the iOS app runs standalone', () => {
    expect(getPushStatus(env({ ...ios, navigatorStandalone: true }))).toBe('default');
    expect(getPushStatus(env({ ...ios, displayModeStandalone: true, notificationPermission: 'granted' }))).toBe('granted');
  });

  it('maps permission states on other platforms', () => {
    expect(getPushStatus(env())).toBe('default');
    expect(getPushStatus(env({ notificationPermission: 'granted' }))).toBe('granted');
    expect(getPushStatus(env({ notificationPermission: 'denied' }))).toBe('denied');
  });

  it('reports unsupported when an API is missing', () => {
    expect(getPushStatus(env({ hasServiceWorker: false }))).toBe('unsupported');
    expect(getPushStatus(env({ hasPushManager: false }))).toBe('unsupported');
    expect(getPushStatus(env({ notificationPermission: null }))).toBe('unsupported');
  });
});
