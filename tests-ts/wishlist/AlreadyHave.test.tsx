import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';

import type { AlreadyHave } from '@/api/types';
import { type AlreadyHaveApi, GuestAlreadyHave, OwnerAlreadyHave } from '@/wishlist/AlreadyHave';
import { GuestListView } from '@/wishlist/GuestListView';

import { guestList, LIST_ID } from './fixtures';

function entry(overrides: Partial<AlreadyHave> = {}): AlreadyHave {
  return { id: '01JDEXAMPLE0000000000HAVE1', name: 'Stand mixer', url: null, notes: null, created_at: '2026-12-10T10:00:00.000Z', ...overrides };
}

function Harness({ initial, client, readOnly = false }: { initial: AlreadyHave[]; client: AlreadyHaveApi; readOnly?: boolean }) {
  const [entries, setEntries] = useState(initial);
  return <OwnerAlreadyHave listId={LIST_ID} entries={entries} client={client} onChange={setEntries} readOnly={readOnly} />;
}

describe('Already have', () => {
  it('lets an owner add and remove entries', async () => {
    const client: AlreadyHaveApi = {
      addAlreadyHave: jest.fn((_list: string, input: { name: string }) => Promise.resolve(entry({ id: '01JDEXAMPLE0000000000HAVE2', name: input.name }))),
      removeAlreadyHave: jest.fn(() => Promise.resolve({ removed: true })),
    };
    render(<Harness initial={[entry({ url: 'https://shop.example.test/mixer' })]} client={client} />);

    expect(screen.getByRole('link', { name: 'shop.example.test' })).toHaveAttribute('href', 'https://shop.example.test/mixer');
    fireEvent.change(screen.getByRole('textbox', { name: 'Something you already have' }), { target: { value: '  Waffle iron ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));
    await screen.findByText('Waffle iron');
    expect(client.addAlreadyHave).toHaveBeenCalledWith(LIST_ID, { name: 'Waffle iron' });

    fireEvent.click(screen.getByRole('button', { name: 'Remove Stand mixer' }));
    await waitFor(() => expect(screen.queryByText('Stand mixer')).toBeNull());
    expect(client.removeAlreadyHave).toHaveBeenCalledWith('01JDEXAMPLE0000000000HAVE1');
  });

  it('puts an entry back when removing fails', async () => {
    const client: AlreadyHaveApi = {
      addAlreadyHave: jest.fn(),
      removeAlreadyHave: jest.fn(() => Promise.reject(new Error('This list is archived.'))),
    };
    render(<Harness initial={[entry()]} client={client} />);

    fireEvent.click(screen.getByRole('button', { name: 'Remove Stand mixer' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('This list is archived.');
    expect(screen.getByText('Stand mixer')).toBeInTheDocument();
  });

  it('is read-only on an archived list', () => {
    render(<Harness initial={[entry()]} client={{ addAlreadyHave: jest.fn(), removeAlreadyHave: jest.fn() }} readOnly />);
    expect(screen.getByText('Stand mixer')).toBeInTheDocument();
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByRole('button', { name: /Remove/ })).toBeNull();
  });

  it('shows guests what the owner already has, with nothing to claim, and hides when empty', () => {
    const { container, rerender } = render(<GuestAlreadyHave owner='Katherine' entries={[]} />);
    expect(container).toBeEmptyDOMElement();

    rerender(<GuestAlreadyHave owner='Katherine' entries={[entry({ notes: 'The red one' })]} />);
    expect(screen.getByRole('heading', { name: 'Katherine already has' })).toBeInTheDocument();
    expect(screen.getByText('The red one')).toBeInTheDocument();
    expect(screen.queryByRole('button')).toBeNull();
  });

  it('appears in the guest list view', () => {
    const client = {
      claim: jest.fn(),
      release: jest.fn(),
      setClaimDone: jest.fn(),
      addGift: jest.fn(),
      removeGift: jest.fn(),
      linkGift: jest.fn(),
      dismissMatch: jest.fn(),
    };
    render(<GuestListView list={{ ...guestList(), already_have: [entry()] }} me={{ id: 2, name: 'Linda Example' }} client={client} />);
    expect(screen.getByRole('heading', { name: /already has$/ })).toBeInTheDocument();
    expect(screen.getByText('Stand mixer')).toBeInTheDocument();
  });
});
