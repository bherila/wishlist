import { type ReactNode, StrictMode } from 'react';
import { createRoot } from 'react-dom/client';

/** Mounts a screen into `#<id>` and hands it the element's `data-*` attributes. */
export function mountPage(id: string, render: (data: DOMStringMap) => ReactNode): void {
  const el = document.getElementById(id);
  if (el) createRoot(el).render(<StrictMode>{render(el.dataset)}</StrictMode>);
}

export function currentUser(data: DOMStringMap): { id: string; name: string } {
  return { id: data.userId ?? '', name: data.userName ?? '' };
}
