import { Bell, BellOff, Share } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { fetchWrapper } from '@/fetchWrapper';
import { getPushStatus, type PushStatus, readBrowserEnv } from '@/pwa/detect';
import { InstallPrompt } from '@/pwa/InstallPrompt';

import { currentSubscription, subscribeToPush, unsubscribeFromPush } from './index';

type TypeKey = 'messages' | 'invitations' | 'new_items' | 'reminders';
type Preferences = Record<TypeKey, { email: boolean; push: boolean }>;

const TYPES: { key: TypeKey; label: string }[] = [
  { key: 'messages', label: 'Messages on items I follow' },
  { key: 'invitations', label: "I'm invited to a list" },
  { key: 'new_items', label: 'New items on lists shared with me' },
  { key: 'reminders', label: "A week before a list's date" },
];

export function NotificationSettings() {
  const [status, setStatus] = useState<PushStatus>(() => getPushStatus(readBrowserEnv()));
  const [subscribed, setSubscribed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [prefs, setPrefs] = useState<Preferences | null>(null);

  const refresh = useCallback(async () => {
    const next = getPushStatus(readBrowserEnv());
    setStatus(next);
    if (next === 'granted') setSubscribed((await currentSubscription()) !== null);
  }, []);

  useEffect(() => {
    void refresh();
    fetchWrapper
      .get('/notifications/preferences')
      .then((data: { preferences: Preferences }) => setPrefs(data.preferences))
      .catch(() => setError('Could not load your notification settings.'));
  }, [refresh]);

  async function turnOn() {
    setBusy(true);
    setError(null);
    try {
      const result = await subscribeToPush();
      if (result === 'unavailable') setError('Notifications are not set up on this server yet.');
    } catch {
      setError('Could not turn on notifications. Try again.');
    } finally {
      setBusy(false);
      await refresh();
    }
  }

  async function turnOff() {
    setBusy(true);
    setError(null);
    try {
      await unsubscribeFromPush();
    } catch {
      setError('Could not turn off notifications. Try again.');
    } finally {
      setBusy(false);
      await refresh();
    }
  }

  async function toggle(key: TypeKey, push: boolean) {
    if (!prefs) return;
    const previous = prefs;
    setPrefs({ ...prefs, [key]: { ...prefs[key], push } });
    try {
      const data: { preferences: Preferences } = await fetchWrapper.put('/notifications/preferences', {
        preferences: { [key]: { push } },
      });
      setPrefs(data.preferences);
    } catch {
      setPrefs(previous);
      setError('Could not save that change.');
    }
  }

  const on = status === 'granted' && subscribed;

  return (
    <div className="mx-auto flex max-w-md flex-col gap-4">
      <section className="flex flex-col gap-3 rounded-2xl border bg-card p-5 text-card-foreground">
        <h2 className="text-xl font-semibold">Get notified on this phone</h2>
        <p className="text-sm leading-relaxed text-muted-foreground">
          New messages, invites and reminders show up like any other app's notifications.
        </p>

        {status === 'needs-install' && (
          <div className="flex items-start gap-2.5 rounded-xl bg-muted p-3 text-sm leading-relaxed">
            <Share className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden="true" />
            <div className="flex flex-col gap-2">
              <p>
                <strong>On iPhone:</strong> first tap Share, then <strong>Add to Home Screen</strong>. Open Wishlist from your Home
                Screen and turn notifications on there.
              </p>
              <InstallPrompt label="Show me how" className="self-start" />
            </div>
          </div>
        )}

        {status === 'default' && (
          <Button type="button" size="lg" className="min-h-12 text-base" disabled={busy} onClick={() => void turnOn()}>
            <Bell aria-hidden="true" />
            Turn on notifications
          </Button>
        )}

        {status === 'granted' && !on && (
          <Button type="button" size="lg" className="min-h-12 text-base" disabled={busy} onClick={() => void turnOn()}>
            <Bell aria-hidden="true" />
            Finish turning on notifications
          </Button>
        )}

        {on && (
          <div className="flex items-center justify-between gap-3 text-sm">
            <span className="flex items-center gap-2 font-medium">
              <Bell className="size-4 text-primary" aria-hidden="true" />
              Notifications are on for this device
            </span>
            <Button type="button" variant="outline" size="sm" disabled={busy} onClick={() => void turnOff()}>
              Turn off
            </Button>
          </div>
        )}

        {status === 'denied' && (
          <p className="flex items-start gap-2 text-sm text-muted-foreground">
            <BellOff className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            Notifications are blocked for Wishlist. Allow them in your browser or phone settings, then come back.
          </p>
        )}

        {status === 'unsupported' && (
          <p className="text-sm text-muted-foreground">This browser can't show notifications. You'll still get email.</p>
        )}

        {error && (
          <p role="alert" className="text-sm text-destructive">
            {error}
          </p>
        )}
      </section>

      <fieldset className="rounded-2xl border bg-card px-5 py-1.5 text-card-foreground">
        <legend className="px-1 text-sm font-semibold text-muted-foreground">Notify me about</legend>
        {TYPES.map(({ key, label }, index) => (
          <label
            key={key}
            className={`flex min-h-13 items-center justify-between gap-3 text-[15px] ${index < TYPES.length - 1 ? 'border-b' : ''}`}
          >
            {label}
            <Switch
              checked={prefs?.[key].push ?? false}
              disabled={prefs === null}
              onCheckedChange={(checked) => void toggle(key, checked)}
              aria-label={label}
            />
          </label>
        ))}
      </fieldset>

      <p className="px-1 text-[13px] leading-relaxed text-muted-foreground">
        You'll never get a notification about claims on your own lists, so they stay a surprise.
      </p>
    </div>
  );
}
