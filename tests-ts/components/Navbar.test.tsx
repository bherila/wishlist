import { fireEvent, render, screen, waitFor } from '@testing-library/react';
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
  it('opens AI Agent from the account menu and copies a Muse chat message with OAuth and the current endpoint', async () => {
    const writeText = jest.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
    renderSignedIn();
    fireEvent.click(screen.getByRole('button', { name: /account menu/i }));
    fireEvent.click(await screen.findByRole('menuitem', { name: 'AI Agent' }));

    expect(await screen.findByRole('dialog')).toHaveAccessibleName('Meet your gifting sidekick');
    fireEvent.click(screen.getByRole('radio', { name: /Muse AI/i }));
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    expect(screen.getByText(/there is no Muse setting/i)).toBeInTheDocument();
    const setup = (screen.getByLabelText('Paste this into Muse chat') as HTMLTextAreaElement).value;
    expect(setup).toContain(`Create a Wishlist add-in via OAuth to ${window.location.origin}/api/v1/mcp`);
    expect(setup).toContain('keep gift claims and family-only messages hidden from list owners');
    fireEvent.click(screen.getByRole('button', { name: 'Copy setup message' }));
    await waitFor(() => expect(writeText).toHaveBeenCalledWith(setup));
    expect(await screen.findByText('Copied! Ready to paste.')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Try it out' }));
    expect(screen.getByText(/list owners cannot see gift claims/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /Find the perfect gift/ }));
    await waitFor(() => expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining('before claiming it')));
    fireEvent.click(screen.getByRole('button', { name: 'Done' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(screen.getByRole('button', { name: /account menu/i })).toBeInTheDocument();
  });

  it.each([
    ['ChatGPT', /open Plugins/, /choose OAuth authentication/],
    ['Claude', /Customize → Connectors/, /choose Register automatically/],
  ])('provides %s setup and a manual fallback when clipboard permission is denied', async (name, location, auth) => {
    const writeText = jest.fn().mockRejectedValue(new Error('Clipboard denied'));
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
    renderSignedIn();
    fireEvent.click(screen.getByRole('button', { name: /account menu/i }));
    fireEvent.click(await screen.findByRole('menuitem', { name: 'AI Agent' }));
    fireEvent.click(await screen.findByRole('radio', { name: new RegExp(name) }));
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
    expect(screen.getByText(location, { selector: 'li' })).toBeInTheDocument();
    expect(screen.getByText(auth, { selector: 'li' })).toBeInTheDocument();
    expect(screen.getByLabelText('MCP server URL')).toHaveValue(`${window.location.origin}/api/v1/mcp`);
    fireEvent.click(screen.getByRole('button', { name: 'Copy setup instructions' }));
    expect(await screen.findByLabelText('Text to copy manually')).toHaveValue((screen.getByLabelText('Your setup instructions') as HTMLTextAreaElement).value);
    fireEvent.click(screen.getByRole('button', { name: 'Back' }));
    expect(screen.queryByText(/Clipboard access is unavailable/)).not.toBeInTheDocument();
    expect(screen.getByRole('radio', { name: new RegExp(name) })).toBeChecked();
  });

  it('keeps agent setup out of the signed-out menu', () => {
    render(<Navbar authenticated={false} signInUrl='/login' signOutUrl='/logout' csrfToken='' />);
    expect(screen.queryByText('AI Agent')).not.toBeInTheDocument();
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });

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
