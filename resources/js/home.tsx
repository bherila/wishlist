import './bootstrap';

import React from 'react';
import { createRoot } from 'react-dom/client';

import { Landing } from '@/wishlist/Landing';

const homeElement = document.getElementById('home');
if (homeElement) {
  createRoot(homeElement).render(
    <Landing loginUrl={homeElement.dataset.loginUrl ?? '/login'} appName={homeElement.dataset.appName ?? 'Wishlist'} />,
  );
}
