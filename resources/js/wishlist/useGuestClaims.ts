import { useCallback, useEffect, useRef, useState } from 'react';

import type { GuestItem, Person, RecordingInput, Ulid } from '@/api/types';

import { applyClaim, applyDone, applyRelease } from './projection';
import { errorText } from './Sheet';

export interface ClaimApi {
  recordClaim?: (item: Ulid, input: RecordingInput & { quantity: number; done: boolean }) => Promise<GuestItem>;
  confirmClaim?: (item: Ulid) => Promise<GuestItem>;
  withdrawClaim?: (item: Ulid, recording: string) => Promise<GuestItem>;
  claim: (item: Ulid, quantity?: number) => Promise<GuestItem>;
  release: (item: Ulid) => Promise<GuestItem>;
  setReimbursed?: (item: Ulid, reimbursed: boolean) => Promise<GuestItem>;
  setClaimDone: (item: Ulid, done: boolean) => Promise<GuestItem>;
}

export interface ClaimToast {
  itemId: Ulid;
  name: string;
}

export const TOAST_MS = 8000;

/**
 * Claim and "Put it back" with optimistic updates, an undo toast after a claim, and a
 * rollback to the previous item when the server refuses.
 */
export function useGuestClaims(initial: GuestItem[], me: Pick<Person, 'id' | 'name'>, client: ClaimApi) {
  const [items, setItems] = useState<GuestItem[]>(initial);
  const [toast, setToast] = useState<ClaimToast | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState<ReadonlySet<Ulid>>(new Set());
  const itemsRef = useRef(items);
  useEffect(() => {
    itemsRef.current = items;
  }, [items]);

  useEffect(() => setItems(initial), [initial]);

  useEffect(() => {
    if (!toast) return undefined;
    const t = window.setTimeout(() => setToast(null), TOAST_MS);
    return () => window.clearTimeout(t);
  }, [toast]);

  const replace = useCallback((next: GuestItem) => {
    setItems((prev) => prev.map((i) => (i.id === next.id ? next : i)));
  }, []);

  const mark = useCallback((id: Ulid, on: boolean) => {
    setBusy((prev) => {
      const next = new Set(prev);
      if (on) next.add(id);
      else next.delete(id);
      return next;
    });
  }, []);

  const run = useCallback(
    async (id: Ulid, optimistic: (i: GuestItem) => GuestItem, call: () => Promise<GuestItem>): Promise<boolean> => {
      const before = itemsRef.current.find((i) => i.id === id);
      if (!before) return false;
      setError(null);
      replace(optimistic(before));
      mark(id, true);
      try {
        const fresh = await call();
        if (fresh && typeof fresh === 'object' && 'id' in fresh) replace(fresh);
        return true;
      } catch (e) {
        replace(before);
        setError(errorText(e));
        return false;
      } finally {
        mark(id, false);
      }
    },
    [mark, replace],
  );

  const claim = useCallback(
    async (id: Ulid, quantity = 1) => {
      const item = itemsRef.current.find((i) => i.id === id);
      const ok = await run(id, (i) => applyClaim(i, { id: me.id, name: me.name }, quantity), () => client.claim(id, quantity));
      if (ok && item) setToast({ itemId: id, name: item.name });
      return ok;
    },
    [client, me.id, me.name, run],
  );

  const release = useCallback(
    async (id: Ulid) => {
      setToast((t) => (t?.itemId === id ? null : t));
      return run(id, applyRelease, () => client.release(id));
    },
    [client, run],
  );

  const setDone = useCallback(
    async (id: Ulid, done: boolean) => run(id, (i) => applyDone(i, done), () => client.setClaimDone(id, done)),
    [client, run],
  );

  function reimburse(id: Ulid, value: boolean) {
    const save = client.setReimbursed;
    if (save) return run(id, (i) => ({ ...i, my_claim_reimbursed: value }), () => save(id, value));
    return undefined;
  }

  const undo = useCallback(async () => {
    if (!toast) return false;
    const { itemId } = toast;
    setToast(null);
    return run(itemId, applyRelease, () => client.release(itemId));
  }, [client, run, toast]);

  const dismiss = useCallback(() => setToast(null), []);

  function changeClaim(id: Ulid, call: () => Promise<GuestItem>) {
    return run(id, (item) => item, call);
  }

  return { changeClaim, items, toast, error, busy, claim, release, setDone, reimburse, replace, setError, undo, dismiss, clearError: () => setError(null) };
}
