import { render, screen } from '@testing-library/react';
import React from 'react';

import { Landing } from '@/wishlist/Landing';

describe('Landing (signed-out home page)', () => {
  it('points both sign-in calls to action at the login URL', () => {
    render(<Landing loginUrl="/login" appName="Wishlist" />);

    const links = screen.getAllByRole('link', { name: /sign in/i });
    expect(links.length).toBeGreaterThanOrEqual(2);
    for (const link of links) {
      expect(link).toHaveAttribute('href', '/login');
    }
  });

  it('explains the surprise rule and lists every occasion', () => {
    render(<Landing loginUrl="/login" appName="Wishlist" />);

    expect(screen.getByRole('heading', { level: 1, name: /gift lists for the whole family/i })).toBeInTheDocument();
    expect(screen.getByText(/never see what’s been claimed/i)).toBeInTheDocument();
    for (const occasion of ['Birthday', 'Christmas', 'Wedding registry', 'Baby shower', 'Something else']) {
      expect(screen.getByText(occasion)).toBeInTheDocument();
    }
  });

  it('no longer shows the template placeholder', () => {
    render(<Landing loginUrl="/login" appName="Wishlist" />);

    expect(screen.queryByText(/welcome to your new project/i)).not.toBeInTheDocument();
  });
});
