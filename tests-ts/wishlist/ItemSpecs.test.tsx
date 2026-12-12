import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { GuestListView } from '@/wishlist/GuestListView';
import { ItemBadges } from '@/wishlist/ItemBadges';
import { ItemEditorDialog } from '@/wishlist/ItemEditorDialog';
import { ItemSpecList, specsFromRows } from '@/wishlist/ItemSpecs';
import { OwnerListView } from '@/wishlist/OwnerListView';
import { sortItems } from '@/wishlist/projection';

import { guestItem, guestList, leakyOwnerList } from './fixtures';

const noop = () => {};
const row = (key: number, name: string, value: string, flexible = false) => ({ key, name, value, flexible });

describe('specsFromRows', () => {
  it('trims, drops blank rows and keeps order', () => {
    expect(specsFromRows([row(1, ' Size ', ' M '), row(2, '', '  '), row(3, 'Colour', 'Navy', true)])).toEqual([
      { name: 'Size', value: 'M', flexible: false },
      { name: 'Colour', value: 'Navy', flexible: true },
    ]);
  });

  it('refuses half-filled rows and repeated names', () => {
    expect(specsFromRows([row(1, 'Size', '')])).toBe('Fill in Size, or remove it.');
    expect(specsFromRows([row(1, '', 'Navy')])).toMatch(/a name/);
    expect(specsFromRows([row(1, 'Size', 'M'), row(2, 'size', 'L')])).toBe('size is listed twice.');
  });
});

describe('ItemSpecList', () => {
  it('shows each detail as a name and value', () => {
    render(<ItemSpecList specs={[{ name: 'Size', value: 'M' }, { name: 'Colour', value: 'Navy' }]} />);
    expect(screen.getByText('Size')).toBeInTheDocument();
    expect(screen.getByText('Navy')).toBeInTheDocument();
  });

  it('renders nothing without details', () => {
    const { container } = render(<ItemSpecList specs={[]} />);
    expect(container).toBeEmptyDOMElement();
  });

  it('appears on the owner list card', () => {
    const list = leakyOwnerList();
    list.items[0] = { ...list.items[0]!, specs: [{ name: 'Size', value: 'Compact' }] };
    render(<OwnerListView list={list} onAddItem={noop} onEditItem={noop} onInvite={noop} />);
    expect(screen.getByText('Compact')).toBeInTheDocument();
  });
});

describe('ItemEditorDialog details', () => {
  it('adds a preset detail and saves it with the item', async () => {
    const onSave = jest.fn().mockResolvedValue(undefined);
    render(<ItemEditorDialog open onOpenChange={noop} listTitle='Birthday' item={null} onSave={onSave} />);

    fireEvent.change(screen.getByLabelText('What is it?'), { target: { value: 'Rain jacket' } });
    fireEvent.click(screen.getByRole('button', { name: 'Size' }));
    fireEvent.change(screen.getByRole('textbox', { name: 'Size' }), { target: { value: 'M' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add item' }));

    await waitFor(() => expect(onSave).toHaveBeenCalled());
    expect(onSave.mock.calls[0][0]).toMatchObject({ name: 'Rain jacket', specs: [{ name: 'Size', value: 'M' }] });
  });

  it('loads an item\'s details for editing and can remove one', async () => {
    const onSave = jest.fn().mockResolvedValue(undefined);
    const item = guestItem({ specs: [{ name: 'Size', value: 'M' }, { name: 'Colour', value: 'Navy' }] });
    render(<ItemEditorDialog open onOpenChange={noop} listTitle='Birthday' item={item} onSave={onSave} />);

    const group = screen.getByRole('group', { name: /Details/ });
    expect(within(group).getByDisplayValue('Navy')).toBeInTheDocument();
    expect(within(group).queryByRole('button', { name: 'Size' })).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Remove Size' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save item' }));

    await waitFor(() => expect(onSave).toHaveBeenCalled());
    expect(onSave.mock.calls[0][0].specs).toEqual([{ name: 'Colour', value: 'Navy', flexible: false }]);
  });

  it('blocks saving a detail without a value', () => {
    const onSave = jest.fn();
    render(<ItemEditorDialog open onOpenChange={noop} listTitle='Birthday' item={null} onSave={onSave} />);
    fireEvent.change(screen.getByLabelText('What is it?'), { target: { value: 'Jacket' } });
    fireEvent.click(screen.getByRole('button', { name: 'Colour' }));
    fireEvent.click(screen.getByRole('button', { name: 'Add item' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Fill in Colour, or remove it.');
    expect(onSave).not.toHaveBeenCalled();
  });
});

describe('ItemEditorDialog priority, exactness and suggestions', () => {
  it('saves priority and the exact-or-similar choice, which a second tap clears', async () => {
    const onSave = jest.fn().mockResolvedValue(undefined);
    render(<ItemEditorDialog open onOpenChange={noop} listTitle='Birthday' item={null} onSave={onSave} />);
    fireEvent.change(screen.getByLabelText('What is it?'), { target: { value: 'Kettle' } });

    expect(screen.getByRole('button', { name: 'Would like' })).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(screen.getByRole('button', { name: 'Most wanted' }));
    fireEvent.click(screen.getByRole('button', { name: 'Exactly this one' }));
    fireEvent.click(screen.getByRole('button', { name: 'Similar is fine' }));
    fireEvent.click(screen.getByRole('button', { name: 'Add item' }));
    await waitFor(() => expect(onSave).toHaveBeenCalledTimes(1));
    expect(onSave.mock.calls[0][0]).toMatchObject({ priority: 'high', substitutes: 'similar_ok' });
  });

  it('clears the exact-or-similar choice when the selected option is tapped again', async () => {
    const onSave = jest.fn().mockResolvedValue(undefined);
    render(<ItemEditorDialog open onOpenChange={noop} listTitle='Birthday' item={guestItem({ substitutes: 'exact_only' })} onSave={onSave} />);
    fireEvent.click(screen.getByRole('button', { name: 'Exactly this one' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save item' }));
    await waitFor(() => expect(onSave).toHaveBeenCalled());
    expect(onSave.mock.calls[0][0].substitutes).toBeNull();
  });

  it('offers details and values used before, and marks a detail flexible', async () => {
    const onSave = jest.fn().mockResolvedValue(undefined);
    const suggestions = [
      { name: 'Shoe size', values: ['10.5 wide', '10'] },
      { name: 'Size', values: ['M'] },
    ];
    render(<ItemEditorDialog open onOpenChange={noop} listTitle='Birthday' item={null} onSave={onSave} detailSuggestions={suggestions} />);
    fireEvent.change(screen.getByLabelText('What is it?'), { target: { value: 'Trail runners' } });

    fireEvent.click(screen.getByRole('button', { name: 'Shoe size' }));
    fireEvent.click(screen.getByRole('button', { name: 'Use 10.5 wide for Shoe size' }));
    expect(screen.getByRole('textbox', { name: 'Shoe size' })).toHaveValue('10.5 wide');
    fireEvent.click(screen.getByRole('checkbox', { name: /Or similar is fine for Shoe size/ }));

    fireEvent.click(screen.getByRole('button', { name: 'Add item' }));
    await waitFor(() => expect(onSave).toHaveBeenCalled());
    expect(onSave.mock.calls[0][0].specs).toEqual([{ name: 'Shoe size', value: '10.5 wide', flexible: true }]);
  });

  it('confirms a move separately from removal and keeps the editor open on failure', async () => {
    const onMove = jest.fn().mockRejectedValueOnce(new Error('List full')).mockResolvedValue(undefined);
    const onRemove = jest.fn();
    const onOpenChange = jest.fn();
    const item = guestItem();
    render(<ItemEditorDialog open onOpenChange={onOpenChange} listTitle='Birthday' item={item} onSave={jest.fn()} onMove={onMove} onRemove={onRemove} />);
    fireEvent.click(screen.getByRole('button', { name: 'Remove from list' }));
    fireEvent.click(screen.getByRole('button', { name: 'Already have it' }));
    expect(onMove).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Yes, move it' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('List full');
    expect(onOpenChange).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Yes, move it' }));
    await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false));
    expect(onMove).toHaveBeenCalledWith(item);
    expect(onRemove).not.toHaveBeenCalled();
  });

  it('asks before removing an item', async () => {
    const onRemove = jest.fn().mockResolvedValue(undefined);
    const item = guestItem();
    render(<ItemEditorDialog open onOpenChange={noop} listTitle='Birthday' item={item} onSave={jest.fn()} onRemove={onRemove} />);
    fireEvent.click(screen.getByRole('button', { name: 'Remove from list' }));
    expect(onRemove).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Yes, remove it' }));
    await waitFor(() => expect(onRemove).toHaveBeenCalledWith(item));
  });
});

describe('ItemBadges and sorting', () => {
  it('shows most wanted, just an idea and the exactness, and nothing for a plain item', () => {
    const { rerender, container } = render(<ItemBadges item={{ priority: 'high', substitutes: 'exact_only' }} />);
    expect(screen.getByText('Most wanted')).toBeInTheDocument();
    expect(screen.getByText('Exactly this one')).toBeInTheDocument();
    rerender(<ItemBadges item={{ priority: 'low', substitutes: null }} />);
    expect(screen.getByText('Just an idea')).toBeInTheDocument();
    rerender(<ItemBadges item={{ priority: 'normal', substitutes: null }} />);
    expect(container).toBeEmptyDOMElement();
  });

  it('sorts by priority or price, keeping the owner order on ties', () => {
    const a = guestItem({ id: 'A', priority: 'low', price_estimate_cents: 100 });
    const b = guestItem({ id: 'B', priority: 'normal', price_estimate_cents: null });
    const c = guestItem({ id: 'C', priority: 'high', price_estimate_cents: 5000 });
    const d = guestItem({ id: 'D', priority: 'normal', price_estimate_cents: 100 });
    const ids = (items: { id: string }[]) => items.map((i) => i.id);
    expect(ids(sortItems([a, b, c, d], 'list'))).toEqual(['A', 'B', 'C', 'D']);
    expect(ids(sortItems([a, b, c, d], 'priority'))).toEqual(['C', 'B', 'D', 'A']);
    expect(ids(sortItems([a, b, c, d], 'price'))).toEqual(['A', 'D', 'C', 'B']);
  });

  it('lets guests sort most wanted first', () => {
    const list = guestList([guestItem({ id: 'A', name: 'Socks' }), guestItem({ id: 'B', name: 'Telescope', priority: 'high' })]);
    const client = { claim: jest.fn(), release: jest.fn(), setClaimDone: jest.fn(), addGift: jest.fn(), removeGift: jest.fn(), linkGift: jest.fn(), dismissMatch: jest.fn() };
    render(<GuestListView list={list} me={{ id: 7, name: 'Ben Example' }} client={client as never} />);
    const names = () => screen.getAllByRole('heading', { level: 2 }).map((h) => h.textContent).filter((t) => t === 'Socks' || t === 'Telescope');
    expect(names()).toEqual(['Socks', 'Telescope']);
    fireEvent.change(screen.getByRole('combobox', { name: /Sort/ }), { target: { value: 'priority' } });
    expect(names()).toEqual(['Telescope', 'Socks']);
  });
});
