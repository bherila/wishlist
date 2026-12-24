import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import type { InviteResult, ListLink, Member, MemberInvitation } from '@/api/types';
import { ApiError } from '@/fetchWrapper';
import { type InviteClient, InviteDialog } from '@/wishlist/InviteDialog';

function client(invite: InviteClient['invite']): InviteClient {
  return {
    suggest: jest.fn(() => Promise.resolve([])),
    invite,
    listMembers: jest.fn(() => Promise.resolve([])),
    resend: jest.fn(),
    remove: jest.fn(),
    invitation: jest.fn(),
    links: jest.fn(() => Promise.resolve([])),
    makeLink: jest.fn(),
    cancelLink: jest.fn(),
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

describe('InviteDialog member list', () => {
  const at = '2026-11-20T10:00:00Z';
  const member = (id: number, status: Member['status'], extra: Partial<Member> = {}): Member => ({
    id,
    name: status === 'pending_signup' || status === 'retrying' ? null : `Person ${id}`,
    email: `p${id}@example.test`,
    role: 'guest',
    status,
    invited_at: at,
    joined_at: status === 'joined' ? at : null,
    ...extra,
  });
  const invitation = (id: number, delivery: MemberInvitation['delivery'], link: string | null = null): MemberInvitation => ({
    member_id: id,
    status: 'pending_signup',
    delivery,
    retryable: delivery === 'retrying' || delivery === 'failed',
    link,
  });

  function membersClient(members: Member[], invitations: Record<number, MemberInvitation>): InviteClient {
    return {
      suggest: jest.fn(() => Promise.resolve([])),
      invite: jest.fn(),
      listMembers: jest.fn(() => Promise.resolve(members)),
      resend: jest.fn(() => Promise.resolve({})),
      remove: jest.fn(() => Promise.resolve(null)),
      invitation: jest.fn((m: Member) => Promise.resolve(invitations[Number(m.id)] ?? invitation(Number(m.id), 'sent'))),
      links: jest.fn(() => Promise.resolve([])),
      makeLink: jest.fn(),
      cancelLink: jest.fn(),
    };
  }

  const row = (email: string) => screen.getByText(email).closest('li') as HTMLElement;

  it('shows each status, and looks up the invitation only for pending sign-ups', async () => {
    const members = [
      member(1, 'joined', { role: 'owner' }),
      member(2, 'joined'),
      member(3, 'invited'),
      member(4, 'pending_signup'),
      member(5, 'retrying'),
      member(6, 'pending_signup'),
      member(7, 'pending_signup'),
    ];
    const c = membersClient(members, { 4: invitation(4, 'sent'), 5: invitation(5, 'retrying'), 6: invitation(6, 'failed'), 7: invitation(7, 'link_only') });
    render(<InviteDialog open onOpenChange={jest.fn()} listTitle='Wedding' client={c} />);

    expect(await screen.findByText("Couldn't send sign-up invite")).toBeInTheDocument();
    expect(row('p1@example.test')).toHaveTextContent('Owner');
    expect(row('p2@example.test')).toHaveTextContent('Joined');
    expect(row('p3@example.test')).toHaveTextContent('not opened');
    expect(row('p4@example.test')).toHaveTextContent('Sign-up invite sent');
    expect(row('p5@example.test')).toHaveTextContent('Retrying sign-up invite');
    expect(row('p7@example.test')).toHaveTextContent('Share the sign-up link');

    const looked = (c.invitation as jest.Mock).mock.calls.map(([m]: [Member]) => Number(m.id)).sort((a: number, b: number) => a - b);
    expect(looked).toEqual([4, 5, 6, 7]);
    // A joined owner (you) has no actions; a joined guest can be removed but not resent.
    expect(within(row('p1@example.test')).queryByRole('button')).toBeNull();
    expect(within(row('p2@example.test')).queryByRole('button', { name: /Resend/ })).toBeNull();
    expect(within(row('p3@example.test')).getByRole('button', { name: /Resend/ })).toBeInTheDocument();
  });

  it('offers the sign-up link only where the route returned one, and copies it', async () => {
    const writeText = jest.fn(() => Promise.resolve());
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    const c = membersClient([member(4, 'pending_signup'), member(5, 'pending_signup')], {
      4: invitation(4, 'link_only', 'https://id.example.test/invitations/abc'),
      5: invitation(5, 'sent', null),
    });
    render(<InviteDialog open onOpenChange={jest.fn()} listTitle='Wedding' client={c} />);

    const copy = await screen.findByRole('button', { name: 'Copy sign-up link for p4@example.test' });
    expect(within(row('p5@example.test')).queryByRole('button', { name: /Copy sign-up link/ })).toBeNull();
    // The link is never rendered as text unless copying fails.
    expect(screen.queryByDisplayValue('https://id.example.test/invitations/abc')).toBeNull();

    fireEvent.click(copy);
    await waitFor(() => expect(writeText).toHaveBeenCalledWith('https://id.example.test/invitations/abc'));
    expect(await screen.findByRole('button', { name: 'Copied the sign-up link for p4@example.test' })).toHaveTextContent('Copied');
  });

  it('shows the link to copy by hand when the clipboard is unavailable', async () => {
    Object.defineProperty(navigator, 'clipboard', { value: { writeText: jest.fn(() => Promise.reject(new Error('denied'))) }, configurable: true });
    const c = membersClient([member(4, 'pending_signup')], { 4: invitation(4, 'sent', 'https://id.example.test/invitations/abc') });
    render(<InviteDialog open onOpenChange={jest.fn()} listTitle='Wedding' client={c} />);

    fireEvent.click(await screen.findByRole('button', { name: /Copy sign-up link/ }));
    expect(await screen.findByDisplayValue('https://id.example.test/invitations/abc')).toHaveAttribute('readonly');
  });

  it('resends, refreshes the status and confirms only when it went out', async () => {
    const members = [member(5, 'retrying')];
    const c = membersClient(members, { 5: invitation(5, 'retrying') });
    (c.listMembers as jest.Mock).mockImplementationOnce(() => Promise.resolve(members)).mockImplementation(() => Promise.resolve([member(5, 'pending_signup')]));
    (c.invitation as jest.Mock).mockImplementationOnce(() => Promise.resolve(invitation(5, 'retrying'))).mockImplementation(() => Promise.resolve(invitation(5, 'sent')));
    render(<InviteDialog open onOpenChange={jest.fn()} listTitle='Wedding' client={c} />);

    expect(await screen.findByText('Retrying sign-up invite')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /Resend/ }));
    expect(await screen.findByRole('button', { name: /Sent again/ })).toBeInTheDocument();
    expect(c.resend).toHaveBeenCalledWith(expect.objectContaining({ id: 5 }));
    expect(row('p5@example.test')).toHaveTextContent('Sign-up invite sent');
  });

  it('reports a failed resend without claiming it was sent', async () => {
    const c = membersClient([member(3, 'invited')], {});
    (c.resend as jest.Mock).mockImplementation(() => Promise.reject(new ApiError('Too Many Attempts.', 429, null)));
    render(<InviteDialog open onOpenChange={jest.fn()} listTitle='Wedding' client={c} />);

    fireEvent.click(await screen.findByRole('button', { name: /Resend/ }));
    expect(await screen.findByRole('alert')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Sent again/ })).toBeNull();
  });
});

describe('InviteLinks', () => {
  const url = 'https://lists.example.test/join/ABCD-EFGH';
  const link = (id: number, extra: Partial<ListLink> = {}): ListLink => ({ id, url, label: null, used: false, expires_at: '2027-01-06T12:00:00+00:00', ...extra });

  it('makes a link, copies it, and cancels it', async () => {
    let links: ListLink[] = [];
    const c: InviteClient = {
      ...client(jest.fn()),
      links: jest.fn(() => Promise.resolve(links)),
      makeLink: jest.fn((label: string | null) => {
        links = [link(1, { label })];
        return Promise.resolve();
      }),
      cancelLink: jest.fn(() => {
        links = [];
        return Promise.resolve();
      }),
    };
    const writeText = jest.fn().mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error('no'));
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    render(<InviteDialog open onOpenChange={jest.fn()} listTitle='Wedding' client={c} />);

    fireEvent.change(screen.getByLabelText(/Who is it for/), { target: { value: ' Kath ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Make a link' }));
    expect(await screen.findByLabelText('Link for Kath')).toHaveValue(url);
    expect(c.makeLink).toHaveBeenCalledWith('Kath');

    fireEvent.click(screen.getByRole('button', { name: 'Copy Link for Kath' }));
    await screen.findByText('Copied.');
    expect(writeText).toHaveBeenCalledWith(url);
    fireEvent.click(screen.getByRole('button', { name: 'Copy Link for Kath' }));
    await screen.findByText('Could not copy the link. Select it and copy it yourself.');

    fireEvent.click(screen.getByRole('button', { name: 'Cancel Link for Kath' }));
    await screen.findByText('The link no longer works.');
    expect(screen.queryByLabelText('Link for Kath')).toBeNull();
  });

  it('offers no address for a used link or one another owner made', async () => {
    const c = { ...client(jest.fn()), links: jest.fn(() => Promise.resolve([link(1, { label: 'Ann', url: null, used: true }), link(2, { label: 'Bo', url: null })])) };
    render(<InviteDialog open onOpenChange={jest.fn()} listTitle='Wedding' client={c} />);

    const list = await screen.findByRole('list', { name: 'Links' });
    expect(list).toHaveTextContent('Used, but they have not opened the list yet');
    expect(list).toHaveTextContent('made by another owner');
    expect(within(list).queryByRole('button', { name: /^Copy/ })).toBeNull();
    expect(within(list).getAllByRole('button').map((b) => b.getAttribute('aria-label'))).toEqual(['Cancel Link for Bo']);
  });
});
