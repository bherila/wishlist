import { fireEvent, render, screen } from '@testing-library/react';
import React from 'react';

import Navbar from '@/components/navbar';
import { DropdownMenu, DropdownMenuContent, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';

beforeAll(() => {
  // jsdom has no matchMedia; the theme hook reads it.
  window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    onchange: null,
    addEventListener: () => {},
    removeEventListener: () => {},
    addListener: () => {},
    removeListener: () => {},
    dispatchEvent: () => false,
  })) as unknown as typeof window.matchMedia;
});

function renderSignedIn() {
  return render(
    <Navbar
      authenticated
      signInUrl='/login'
      signOutUrl='/logout'
      csrfToken='token'
      userName='Pat Example'
      apps={[{ name: 'Wishlist', url: 'https://wishlist.example.test', current: true, description: null }]}
      currentPath='/'
    />,
  );
}

describe('Navbar menus', () => {
  // Opening a menu used to throw (a Base UI group label outside its group), which unmounted the
  // whole navbar: the click did nothing visible except make the bar disappear.
  it('opens the account menu and keeps the navbar mounted', async () => {
    renderSignedIn();

    fireEvent.click(screen.getByRole('button', { name: /account menu for pat example/i }));

    expect(await screen.findByRole('menuitem', { name: /sign out/i })).toBeInTheDocument();
    expect(screen.getByText('Pat Example')).toBeInTheDocument();
    expect(screen.getByRole('group', { name: 'Appearance' })).toBeInTheDocument();
    expect(screen.getByRole('menuitemradio', { name: 'Dark' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Wishlist' })).toBeInTheDocument();
  });

  it('opens the app switcher with its group named', async () => {
    renderSignedIn();

    fireEvent.click(screen.getByRole('button', { name: /switch app/i }));

    expect(await screen.findByRole('group', { name: 'Family apps' })).toBeInTheDocument();
    expect(screen.getByRole('menuitem', { name: /wishlist/i })).toHaveAttribute('href', 'https://wishlist.example.test');
  });

  it('renders a plain menu label outside any group', async () => {
    render(
      <DropdownMenu>
        <DropdownMenuTrigger>Open</DropdownMenuTrigger>
        <DropdownMenuContent>
          <DropdownMenuLabel>Heading</DropdownMenuLabel>
        </DropdownMenuContent>
      </DropdownMenu>,
    );

    fireEvent.click(screen.getByRole('button', { name: 'Open' }));

    expect(await screen.findByText('Heading')).toBeInTheDocument();
  });
});
