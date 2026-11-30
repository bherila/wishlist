import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import type { InviteResult } from '@/api/types';
import { ApiError } from '@/fetchWrapper';
import { type InviteClient, InviteDialog } from '@/wishlist/InviteDialog';

function client(invite: InviteClient['invite']): InviteClient {
  return {
    suggest: jest.fn(() => Promise.resolve([])),
    invite,
    listMembers: jest.fn(() => Promise.resolve([])),
    resend: jest.fn(),
    remove: jest.fn(),
  };
}

async function sendTo(c: InviteClient, emails: string[]) {
  render(<InviteDialog open onOpenChange={jest.fn()} listTitle='Wedding' client={c} />);
  const input = screen.getByRole('combobox');
  for (const email of emails) {
    fireEvent.change(input, { target: { value: email } });
    fireEvent.keyDown(input, { key: 'Enter' });
  }
  fireEvent.click(screen.getByRole('button', { name: /^Send/ }));
  await waitFor(() => expect(c.invite).toHaveBeenCalled());
}

const failure = (email: string, code: 'already_member' | 'invalid' | 'rate_limited') => ({ email, code, message: code });

describe('InviteDialog results', () => {
  it('reports each address and keeps the failed ones for a retry', async () => {
    const result: InviteResult = {
      members: [],
      failed: [failure('member@example.test', 'already_member'), failure('late@example.test', 'rate_limited')],
    };
    const c = client(jest.fn(() => Promise.resolve(result)));
    await sendTo(c, ['new@example.test', 'member@example.test', 'late@example.test']);

    const list = await screen.findByRole('list', { name: 'Invitation results' });
    expect(list).toHaveTextContent('new@example.testInvited');
    expect(list).toHaveTextContent('member@example.testAlready a member');
    expect(list).toHaveTextContent('late@example.testInvitation limit reached');

    // The invited address left the input; the two that failed are still there.
    expect(screen.queryByRole('button', { name: 'Remove new@example.test' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Remove member@example.test' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Remove late@example.test' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Send 2 invites' })).toBeInTheDocument();
  });

  it('shows an all-refused 422 per address, and keeps them', async () => {
    const body = { data: { members: [], failed: [failure('a@example.test', 'already_member')] } };
    const c = client(jest.fn(() => Promise.reject(new ApiError('Unprocessable Content', 422, body))));
    await sendTo(c, ['a@example.test']);

    expect(await screen.findByRole('list', { name: 'Invitation results' })).toHaveTextContent('a@example.testAlready a member');
    expect(screen.getByRole('button', { name: 'Remove a@example.test' })).toBeInTheDocument();
  });

  it('marks everything unavailable when the call itself fails, and keeps it all', async () => {
    const c = client(jest.fn(() => Promise.reject(new ApiError('Service Unavailable', 503, null))));
    await sendTo(c, ['a@example.test', 'b@example.test']);

    expect(await screen.findByRole('list', { name: 'Invitation results' })).toHaveTextContent('a@example.testSign-in service unavailable');
    expect(screen.getByRole('button', { name: 'Send 2 invites' })).toBeInTheDocument();
  });

  it('marks a whole-call 429 as rate limited', async () => {
    const c = client(jest.fn(() => Promise.reject(new ApiError('Too Many Attempts.', 429, null))));
    await sendTo(c, ['a@example.test']);
    expect(await screen.findByRole('list', { name: 'Invitation results' })).toHaveTextContent('Invitation limit reached');
  });
});
