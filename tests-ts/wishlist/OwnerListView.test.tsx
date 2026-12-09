import { render, screen } from '@testing-library/react';

import { OwnerListView } from '@/wishlist/OwnerListView';

import { leakyOwnerList, SENTINEL_CLAIMER } from './fixtures';

const noop = () => {};

describe('OwnerListView (defence in depth)', () => {
  it('renders no claim UI even when the payload carries claims', () => {
    const { container } = render(
      <OwnerListView list={leakyOwnerList()} onAddItem={noop} onEditItem={noop} onInvite={noop} />,
    );
    const text = container.textContent ?? '';

    expect(screen.getByText('Surprise mode is on.')).toBeInTheDocument();
    expect(screen.getByText('Ceramic pour-over coffee set')).toBeInTheDocument();

    expect(text).not.toContain(SENTINEL_CLAIMER);
    expect(text).not.toMatch(/claimed by/i);
    expect(text).not.toMatch(/I'll get this/i);
    expect(text).not.toMatch(/put it back/i);
    expect(text).not.toMatch(/you're getting/i);
    expect(text).not.toMatch(/still (available|needed)/i);
    expect(text).not.toMatch(/\d+ messages?/i);
    expect(container.querySelector('[role="progressbar"]')).toBeNull();
  });

  it('offers edit for every item (removing lives in the editor)', () => {
    render(<OwnerListView list={leakyOwnerList()} onAddItem={noop} onEditItem={noop} onInvite={noop} />);
    expect(screen.getByRole('button', { name: 'Edit Ceramic pour-over coffee set' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Edit E-reader with warm light' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Remove / })).toBeNull();
  });
});
