import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { Composer, defaultAudience } from '@/wishlist/Composer';
import { ItemThreadView } from '@/wishlist/ItemThreadPage';

import { LIST_ID, message, SENTINEL_CLAIMER, thread } from './fixtures';

describe('Composer audience toggle', () => {
  it('defaults to "Family only" for guests', () => {
    render(<Composer role='guest' ownerName='Katherine' onSend={jest.fn()} />);
    expect(screen.getByRole('radio', { name: 'Family only' })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByRole('radio', { name: 'Ask Katherine' })).toHaveAttribute('aria-checked', 'false');
    expect(defaultAudience('guest')).toBe('guests');
  });

  it('sends in the chosen audience, then resets to "Family only"', async () => {
    const onSend = jest.fn(() => Promise.resolve());
    render(<Composer role='guest' ownerName='Katherine' onSend={onSend} />);

    fireEvent.click(screen.getByRole('radio', { name: 'Ask Katherine' }));
    fireEvent.change(screen.getByLabelText('Write a message'), { target: { value: 'Which colour?' } });
    fireEvent.click(screen.getByRole('button', { name: /Send/ }));

    await waitFor(() => expect(onSend).toHaveBeenCalledWith({ body: 'Which colour?', audience: 'everyone' }));
    await waitFor(() => expect(screen.getByRole('radio', { name: 'Family only' })).toHaveAttribute('aria-checked', 'true'));
  });

  it('gives owners no toggle and always posts to everyone', async () => {
    const onSend = jest.fn(() => Promise.resolve());
    render(<Composer role='owner' ownerName='Katherine' onSend={onSend} />);
    expect(screen.queryByRole('radiogroup')).toBeNull();

    fireEvent.change(screen.getByLabelText('Write a message'), { target: { value: 'The sage one.' } });
    fireEvent.click(screen.getByRole('button', { name: /Send/ }));
    await waitFor(() => expect(onSend).toHaveBeenCalledWith({ body: 'The sage one.', audience: 'everyone' }));
  });
});

describe('ItemThreadView', () => {
  const messages = [
    message(),
    message({ id: '01JDEXAMPLE00000000000MSG2', audience: 'everyone', body: 'Is sage OK?', source: 'email' }),
  ];

  it('labels each message with its audience for guests', () => {
    render(<ItemThreadView listId={LIST_ID} thread={thread('guest', messages)} onSend={jest.fn()} onFollowChange={jest.fn()} />);
    const labels = screen.getAllByTestId('audience-label').map((el) => el.textContent);
    expect(labels).toEqual(['Family only', 'Katherine can see']);
    expect(screen.getByText('by email')).toBeInTheDocument();
  });

  it('shows owners only the "everyone" lane and no claims', () => {
    const { container } = render(
      <ItemThreadView listId={LIST_ID} thread={thread('owner', messages)} onSend={jest.fn()} onFollowChange={jest.fn()} />,
    );
    const text = container.textContent ?? '';
    expect(text).toContain('Is sage OK?');
    expect(text).not.toContain('Tom and I are getting this one.');
    expect(text).not.toContain(SENTINEL_CLAIMER);
    expect(text).not.toMatch(/claimed by/i);
  });

  it('checks "Email me new messages" for an owner whose payload has no `following`', () => {
    const owner = thread('owner', messages);
    expect(owner).not.toHaveProperty('following');
    render(<ItemThreadView listId={LIST_ID} thread={owner} onSend={jest.fn()} onFollowChange={jest.fn()} />);
    expect(screen.getByRole('checkbox', { name: /Email me new messages/ })).toHaveAttribute('aria-checked', 'true');
  });

  it('unchecks it for a muted owner and for a muted guest', () => {
    for (const role of ['owner', 'guest'] as const) {
      const { unmount } = render(
        <ItemThreadView listId={LIST_ID} thread={{ ...thread(role, messages), muted: true }} onSend={jest.fn()} onFollowChange={jest.fn()} />,
      );
      expect(screen.getByRole('checkbox', { name: /Email me new messages/ })).toHaveAttribute('aria-checked', 'false');
      unmount();
    }
  });
});
