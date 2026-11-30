/** Web Push client: service worker registration, subscribing and unsubscribing. */
import { fetchWrapper } from '@/fetchWrapper';

export function urlBase64ToUint8Array(base64: string): Uint8Array<ArrayBuffer> {
  const padded = base64 + '='.repeat((4 - (base64.length % 4)) % 4);
  const raw = atob(padded.replace(/-/g, '+').replace(/_/g, '/'));
  const out = new Uint8Array(new ArrayBuffer(raw.length));
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
  return out;
}

export function vapidPublicKey(): string | null {
  const key = document.querySelector<HTMLMetaElement>('meta[name="vapid-public-key"]')?.content;
  return key ? key : null;
}

export async function registerServiceWorker(): Promise<ServiceWorkerRegistration | null> {
  if (!('serviceWorker' in navigator)) return null;
  try {
    return await navigator.serviceWorker.register('/sw.js', { scope: '/' });
  } catch {
    return null;
  }
}

export async function currentSubscription(): Promise<PushSubscription | null> {
  if (!('serviceWorker' in navigator)) return null;
  const registration = await navigator.serviceWorker.ready;
  return registration.pushManager.getSubscription();
}

export type SubscribeResult = 'subscribed' | 'denied' | 'unavailable';

/** Asks permission (must run from a user gesture), subscribes, and tells the server. */
export async function subscribeToPush(): Promise<SubscribeResult> {
  const key = vapidPublicKey();
  if (!key || !('serviceWorker' in navigator) || !('PushManager' in window)) return 'unavailable';

  const permission = await Notification.requestPermission();
  if (permission !== 'granted') return 'denied';

  const registration = await navigator.serviceWorker.ready;
  const subscription =
    (await registration.pushManager.getSubscription()) ??
    (await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlBase64ToUint8Array(key) }));

  await fetchWrapper.post('/push/subscriptions', subscription.toJSON());
  return 'subscribed';
}

export async function unsubscribeFromPush(): Promise<void> {
  const subscription = await currentSubscription();
  if (!subscription) return;
  await fetchWrapper.delete('/push/subscriptions', { endpoint: subscription.endpoint });
  await subscription.unsubscribe();
}
