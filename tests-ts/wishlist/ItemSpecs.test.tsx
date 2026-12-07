import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { ItemEditorDialog } from '@/wishlist/ItemEditorDialog';
import { ItemSpecList, specsFromRows } from '@/wishlist/ItemSpecs';
import { OwnerListView } from '@/wishlist/OwnerListView';

import { guestItem, leakyOwnerList } from './fixtures';

const noop = () => {};
const row = (key: number, name: string, value: string) => ({ key, name, value });

describe('specsFromRows', () => {
  it('trims, drops blank rows and keeps order', () => {
    expect(specsFromRows([row(1, ' Size ', ' M '), row(2, '', '  '), row(3, 'Colour', 'Navy')])).toEqual([
      { name: 'Size', value: 'M' },
      { name: 'Colour', value: 'Navy' },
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
    render(<OwnerListView list={list} onAddItem={noop} onEditItem={noop} onRemoveItem={noop} onInvite={noop} />);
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
    expect(onSave.mock.calls[0][0].specs).toEqual([{ name: 'Colour', value: 'Navy' }]);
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
