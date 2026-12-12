import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import type { GuestItem } from '@/api/types';
import { GuestListView } from '@/wishlist/GuestListView';
import { applyClaim, applyDone, applyRelease, matchesFilter } from '@/wishlist/projection';
import { TOAST_MS } from '@/wishlist/useGuestClaims';

import { claimedByOther, guestItem, guestList, LIST_ID, ME, SENTINEL_CLAIMER } from './fixtures';

function fakeClient(
  overrides: Partial<{ claim: jest.Mock; release: jest.Mock; setClaimDone: jest.Mock; addGift: jest.Mock; removeGift: jest.Mock; linkGift: jest.Mock }> = {},
) {
  return {
    claim: overrides.claim ?? jest.fn((id: string) => Promise.resolve(applyClaim(guestItem({ id }), ME))),
    release: overrides.release ?? jest.fn((id: string) => Promise.resolve(guestItem({ id }))),
    setClaimDone:
      overrides.setClaimDone ??
      jest.fn((id: string, done: boolean) => Promise.resolve(applyDone(applyClaim(guestItem({ id }), ME), done))),
    addGift:
      overrides.addGift ??
      jest.fn((_list: string, input: { name: string }) =>
        Promise.resolve({ id: 'GIFT2', name: input.name, notes: null, user: ME, mine: true, created_at: '2026-12-07T10:00:00Z' }),
      ),
    removeGift: overrides.removeGift ?? jest.fn(() => Promise.resolve({ removed: true })),
    linkGift: overrides.linkGift ?? jest.fn((_gift: string, item: string) => Promise.resolve(applyDone(applyClaim(guestItem({ id: item }), ME), true))),
    dismissMatch: jest.fn(() => Promise.resolve({})),
  };
}

function card(name: string): HTMLElement {
  return screen.getByRole('heading', { name }).closest('li') as HTMLElement;
}

describe('GuestListView claim flow', () => {
  it('offers a handoff instead of a shopping link for an owner purchase', () => {
    const item = guestItem({ self_purchased: true, amount_paid_cents: 1250, purchase_notes: 'In the hall', url: 'https://shop.example.test' });
    render(<GuestListView list={guestList([item])} me={ME} client={fakeClient()} />);
    expect(screen.getByText('Already bought by the owner')).toBeInTheDocument();
    expect(screen.getByText('In the hall')).toBeInTheDocument();
    expect(screen.getByText('$12.50 paid per unit')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Claim to give' })).toBeInTheDocument();
    expect(screen.queryByText('shop.example.test')).toBeNull();
  });

  it('records an immediate claim for another guest and lets the recorder withdraw', async () => {
    const item = guestItem();
    const guest = { id: 34, name: 'Robin', role: 'guest' as const, email: '', invited_at: null, joined_at: null, status: 'joined' as const };
    const recording = { id: '18', by: ME.name, note: 'By text', confirmed: false, can_withdraw: true };
    const taken = { ...item, available: 0, claims: [{ recording, user: { id: 42, name: 'Robin' }, mine: false, quantity: 1, done: true, created_at: '2026-12-01T10:00:00Z' }] };
    const recordClaim = jest.fn().mockResolvedValue(taken);
    const withdrawClaim = jest.fn().mockResolvedValue(item);
    render(<GuestListView guests={[guest]} list={guestList([item])} me={ME} client={{ ...fakeClient(), recordClaim, withdrawClaim }} />);
    fireEvent.click(screen.getByRole('button', { name: 'Claim for someone else' }));
    fireEvent.change(screen.getByLabelText('Who is giving it?'), { target: { value: '34' } });
    fireEvent.change(screen.getByLabelText(/Note for the giver/), { target: { value: 'By text' } });
    fireEvent.click(screen.getByLabelText('Already bought'));
    fireEvent.click(screen.getByRole('button', { name: 'Record claim' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Withdraw' }));
    expect(recordClaim).toHaveBeenCalledWith(item.id, { quantity: 1, done: true, on_behalf_of: 34, recording_note: 'By text' });
    expect(withdrawClaim).toHaveBeenCalledWith(item.id, '18');
    expect(await screen.findByRole('button', { name: "I'll get this" })).toBeInTheDocument();
  });

  it('shows the giver a private note and a confirmation button on another gift', async () => {
    const recording = { id: 'GIFT', by: 'Robin', note: 'By text', confirmed: false, can_withdraw: false };
    const gift = { id: 'GIFT', name: 'Grinder', notes: null, user: ME, mine: true, created_at: '2026-12-01T10:00:00Z', recording };
    const updateGift = jest.fn().mockResolvedValue({ ...gift, recording: { ...recording, confirmed: true } });
    render(<GuestListView list={{ ...guestList(), gifts: [gift] }} me={ME} client={{ ...fakeClient(), updateGift }} />);
    expect(screen.getByText('By text')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Confirm' }));
    expect(await screen.findByText('Confirmed')).toBeInTheDocument();
    expect(updateGift).toHaveBeenCalledWith('GIFT', { confirm: true });
  });

  it('claims, shows the undo toast, and undo puts it back', async () => {
    const client = fakeClient();
    render(<GuestListView list={guestList()} me={ME} client={client} />);

    fireEvent.click(within(card('E-reader with warm light')).getByRole('button', { name: /I'll get this/ }));

    expect(await screen.findByRole('status')).toHaveTextContent('You\'re getting “E-reader with warm light”');
    expect(within(card('E-reader with warm light')).getByText("You're getting this")).toBeInTheDocument();
    expect(client.claim).toHaveBeenCalledWith('01JDEXAMPLE0000000000ITEM1', 1);
    expect(within(screen.getByRole('complementary', { name: 'Your gifts' })).getByText('E-reader with warm light')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Undo' }));
    await waitFor(() => expect(client.release).toHaveBeenCalledWith('01JDEXAMPLE0000000000ITEM1'));
    expect(screen.queryByRole('status')).toBeNull();
    expect(within(card('E-reader with warm light')).getByRole('button', { name: /I'll get this/ })).toBeInTheDocument();
  });

  it('"Put it back" releases a claim of mine', async () => {
    const mine = applyClaim(guestItem(), ME);
    const client = fakeClient();
    render(<GuestListView list={guestList([mine])} me={ME} client={client} />);

    fireEvent.click(screen.getByRole('button', { name: /Put it back/ }));
    await waitFor(() => expect(client.release).toHaveBeenCalledTimes(1));
    expect(screen.getByRole('button', { name: /I'll get this/ })).toBeInTheDocument();
  });

  it('rolls back and reports when the server refuses a claim', async () => {
    const client = fakeClient({ claim: jest.fn(() => Promise.reject('Someone just claimed this.')) });
    render(<GuestListView list={guestList()} me={ME} client={client} />);

    fireEvent.click(within(card('E-reader with warm light')).getByRole('button', { name: /I'll get this/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Someone just claimed this.');
    expect(within(card('E-reader with warm light')).getByRole('button', { name: /I'll get this/ })).toBeInTheDocument();
    expect(screen.queryByRole('status')).toBeNull();
  });

  it('dismisses the toast on its own', async () => {
    jest.useFakeTimers();
    try {
      render(<GuestListView list={guestList()} me={ME} client={fakeClient()} />);
      fireEvent.click(within(card('E-reader with warm light')).getByRole('button', { name: /I'll get this/ }));
      await act(async () => {});
      expect(screen.getByRole('status')).toBeInTheDocument();
      act(() => jest.advanceTimersByTime(TOAST_MS + 1));
      expect(screen.queryByRole('status')).toBeNull();
    } finally {
      jest.useRealTimers();
    }
  });

  it('shows who claimed an item and filters by status', () => {
    render(<GuestListView list={guestList()} me={ME} client={fakeClient()} />);
    expect(within(card('Ceramic pour-over coffee set')).getByText(`Claimed by ${SENTINEL_CLAIMER}`)).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /Available · 1/ }));
    expect(screen.queryByRole('heading', { name: 'Ceramic pour-over coffee set' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: /Claimed · 1/ }));
    expect(screen.queryByRole('heading', { name: 'E-reader with warm light' })).toBeNull();
  });

  it('shows a progress bar for quantity > 1', () => {
    const settings: GuestItem = claimedByOther({ name: 'Place settings', quantity: 8, available: 5, claims: [{ user: { id: 3, name: 'Sam' }, quantity: 3, created_at: '2026-11-28T10:00:00Z', mine: false, done: false }] });
    render(<GuestListView list={guestList([settings])} me={ME} client={fakeClient()} />);
    const bar = screen.getByRole('progressbar');
    expect(bar).toHaveAttribute('aria-valuenow', '3');
    expect(bar).toHaveAttribute('aria-valuemax', '8');
    expect(screen.getByText(/5 of 8 still needed/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /I'll get one/ })).toBeInTheDocument();
  });

  it('marks my claim done, and shows a done claim by someone else as got', async () => {
    const client = fakeClient();
    const mine = applyClaim(guestItem(), ME);
    const bought = claimedByOther({
      claims: [{ user: { id: 99, name: 'Sam' }, quantity: 1, created_at: '2026-11-28T10:00:00Z', mine: false, done: true }],
    });
    render(<GuestListView list={guestList([mine, bought])} me={ME} client={client} />);

    fireEvent.click(within(card('E-reader with warm light')).getByRole('button', { name: /Mark as done/ }));

    expect(await within(card('E-reader with warm light')).findByText('You got this')).toBeInTheDocument();
    expect(client.setClaimDone).toHaveBeenCalledWith('01JDEXAMPLE0000000000ITEM1', true);
    expect(within(card('E-reader with warm light')).getByRole('button', { name: /Not done yet/ })).toHaveAttribute('aria-pressed', 'true');
    expect(within(card('Ceramic pour-over coffee set')).getByText(/Got by Sam/)).toBeInTheDocument();
  });

  it('warns about an owned gift before saving and lets its giver dismiss the saved warning', async () => {
    const entry = { id: 'ENTRY', created_at: '2026-12-01T10:00:00Z', name: 'Coffee grinder', notes: null, url: null };
    const gift = { id: 'GIFT', name: 'Grinder', notes: null, user: ME, mine: true, created_at: '2026-12-01T10:00:00Z' };
    const updateGift = jest.fn().mockResolvedValue(gift);
    render(<GuestListView list={{ ...guestList(), already_have: [entry], gifts: [{ ...gift, already_have_warning: { name: entry.name, token: 'token' } }] }} me={ME} client={{ ...fakeClient(), updateGift }} />);
    const section = within(screen.getByRole('region', { name: 'Other gifts' }));
    fireEvent.click(section.getByRole('button', { name: 'Dismiss' }));
    await waitFor(() => expect(section.queryByRole('note')).toBeNull());
    expect(updateGift).toHaveBeenCalledWith('GIFT', { dismiss_warning: 'token' });
    fireEvent.change(section.getByRole('textbox'), { target: { value: 'coffee  GRINDER' } });
    expect(section.getByRole('status')).toHaveTextContent('Coffee grinder');
  });

  it('lists other gifts and adds one', async () => {
    const client = fakeClient();
    const theirs = { id: 'GIFT1', name: 'Wool scarf', notes: null, user: { id: 99, name: 'Sam' }, mine: false, created_at: '2026-12-01T10:00:00Z' };
    render(<GuestListView list={{ ...guestList(), gifts: [theirs] }} me={ME} client={client} />);
    const section = screen.getByRole('region', { name: 'Other gifts' });
    expect(within(section).getByText('Wool scarf')).toBeInTheDocument();
    expect(within(section).queryByRole('button', { name: /Remove Wool scarf/ })).toBeNull();

    fireEvent.change(within(section).getByRole('textbox', { name: 'Another gift' }), { target: { value: 'Rain boots' } });
    fireEvent.click(within(section).getByRole('button', { name: /Add/ }));

    expect(await within(section).findByText('Rain boots')).toBeInTheDocument();
    expect(client.addGift).toHaveBeenCalledWith(LIST_ID, { name: 'Rain boots' });
    expect(within(section).getByRole('button', { name: /Remove Rain boots/ })).toBeInTheDocument();
  });

  it('asks the giver about a match and links it', async () => {
    const client = fakeClient();
    const mineGift = { id: 'GIFT1', name: 'E-reader', notes: null, user: ME, mine: true, created_at: '2026-12-01T10:00:00Z' };
    const match = { id: 'M1', gift_id: 'GIFT1', item_id: '01JDEXAMPLE0000000000ITEM1', source: 'check' as const, reason: null, dismissed: false, created_at: '2026-12-02T10:00:00Z' };
    render(<GuestListView list={{ ...guestList(), gifts: [mineGift], gift_matches: [match] }} me={ME} client={client} />);

    const row = card('E-reader with warm light');
    expect(within(row).getByRole('note')).toHaveTextContent('Is this the “E-reader” you already got?');
    fireEvent.click(within(row).getByRole('button', { name: "Yes, that's it" }));

    expect(await within(card('E-reader with warm light')).findByText('You got this')).toBeInTheDocument();
    expect(client.linkGift).toHaveBeenCalledWith('GIFT1', '01JDEXAMPLE0000000000ITEM1');
    expect(screen.queryByRole('note')).toBeNull();
    expect(within(screen.getByRole('region', { name: 'Other gifts' })).queryByText('E-reader')).toBeNull();
  });
});

describe('claim state helpers', () => {
  it('claim then release restores availability', () => {
    const item = guestItem({ quantity: 3, available: 3 });
    const claimed = applyClaim(item, ME, 2);
    expect(claimed).toMatchObject({ available: 1, my_claim_quantity: 2 });
    expect(matchesFilter(claimed, 'claimed')).toBe(true);
    expect(applyRelease(claimed)).toMatchObject({ available: 3, my_claim_quantity: 0, claims: [] });
  });

  it('never claims more than is available', () => {
    expect(applyClaim(claimedByOther(), ME)).toEqual(claimedByOther());
  });
});
