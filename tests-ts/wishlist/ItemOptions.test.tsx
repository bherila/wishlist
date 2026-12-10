import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { GuestListView } from '@/wishlist/GuestListView';
import { ItemEditorDialog } from '@/wishlist/ItemEditorDialog';
import { ItemOptionList, optionsFromRows } from '@/wishlist/ItemOptions';
import { toOwnerItem } from '@/wishlist/projection';

import { guestItem, guestList } from './fixtures';

const noop = () => {};
const row = (key: number, name: string, url = '', price = '', notes = '') => ({ key, name, url, price, notes });

const dryers = [
  { name: 'DryGuy Force Dry', url: 'https://www.scheels.com/p/force-dry', price_estimate_cents: 4999, notes: null },
  { name: 'Dryguy 4-port', url: null, price_estimate_cents: null, notes: 'used is fine' },
];

describe('optionsFromRows', () => {
  it('trims, drops blank rows, parses prices and keeps order', () => {
    expect(optionsFromRows([row(1, ' DryGuy Force Dry ', ' https://www.scheels.com/p/force-dry ', '$49.99'), row(2, ' ', ' '), row(3, 'Dryguy 4-port', '', '', ' used ')])).toEqual([
      { name: 'DryGuy Force Dry', url: 'https://www.scheels.com/p/force-dry', price_estimate_cents: 4999, notes: null },
      { name: 'Dryguy 4-port', url: null, price_estimate_cents: null, notes: 'used' },
    ]);
  });

  it('refuses a row without a name, a non-http link or a bad price', () => {
    expect(optionsFromRows([row(1, '', 'https://example.com')])).toMatch(/Give option 1 a name/);
    expect(optionsFromRows([row(1, 'Dryer', 'javascript:alert(1)')])).toMatch(/should start with https/);
    expect(optionsFromRows([row(1, 'Dryer', '', 'about 40')])).toMatch(/price for Dryer/);
  });
});

describe('ItemOptionList', () => {
  it('lists each option with its shop, price and note, linking only http(s)', () => {
    render(<ItemOptionList options={[...dryers, { name: 'Sketchy', url: 'javascript:alert(1)', price_estimate_cents: null, notes: null }]} currency='USD' />);
    expect(screen.getByText('Also fine')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /DryGuy Force Dry/ })).toHaveAttribute('href', 'https://www.scheels.com/p/force-dry');
    expect(screen.getByText('scheels.com · about $49.99')).toBeInTheDocument();
    expect(screen.getByText('— used is fine')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Sketchy/ })).toBeNull();
  });

  it('renders nothing without options', () => {
    const { container } = render(<ItemOptionList options={[]} currency='USD' />);
    expect(container).toBeEmptyDOMElement();
  });

  it('appears on the guest card', () => {
    const list = guestList([guestItem({ name: 'Ski boot dryer', options: dryers })]);
    render(<GuestListView list={list} me={{ id: 7, name: 'Ben Example' }} client={{} as never} />);
    const card = screen.getByText('Ski boot dryer').closest('li')!;
    expect(within(card).getByText('Dryguy 4-port')).toBeInTheDocument();
  });

  it('survives the owner projection', () => {
    expect(toOwnerItem(guestItem({ options: dryers })).options).toEqual(dryers);
  });
});

describe('ItemEditorDialog options', () => {
  it('adds an option and saves it with the item', async () => {
    const onSave = jest.fn().mockResolvedValue(undefined);
    render(<ItemEditorDialog open onOpenChange={noop} listTitle='Ski trip' item={null} onSave={onSave} />);

    fireEvent.change(screen.getByLabelText('What is it?'), { target: { value: 'Ski boot dryer' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add an option' }));
    fireEvent.change(screen.getByRole('textbox', { name: 'Option 1 name' }), { target: { value: 'DryGuy Force Dry' } });
    fireEvent.change(screen.getByRole('textbox', { name: 'DryGuy Force Dry price' }), { target: { value: '49.99' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add item' }));

    await waitFor(() => expect(onSave).toHaveBeenCalled());
    expect(onSave.mock.calls[0][0].options).toEqual([{ name: 'DryGuy Force Dry', url: null, price_estimate_cents: 4999, notes: null }]);
  });

  it('loads, removes and clears an item’s options', async () => {
    const onSave = jest.fn().mockResolvedValue(undefined);
    render(<ItemEditorDialog open onOpenChange={noop} listTitle='Ski trip' item={guestItem({ options: dryers })} onSave={onSave} />);

    expect(screen.getByRole('textbox', { name: 'Option 1 name' })).toHaveValue('DryGuy Force Dry');
    fireEvent.click(screen.getByRole('button', { name: 'Remove DryGuy Force Dry' }));
    fireEvent.click(screen.getByRole('button', { name: 'Remove Dryguy 4-port' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save item' }));

    await waitFor(() => expect(onSave).toHaveBeenCalled());
    expect(onSave.mock.calls[0][0].options).toEqual([]);
  });
});
