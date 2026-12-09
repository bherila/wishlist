import { fireEvent, render, screen } from '@testing-library/react';

import { api } from '@/api/client';
import type { DeploymentSettings } from '@/api/types';
import { AdminSettings } from '@/wishlist/AdminSettings';

jest.mock('@/api/client', () => ({ api: { getAdminSettings: jest.fn() } }));

const report: DeploymentSettings = {
  release: { id: 'r1', commit: '094e692f2ace591ae437a1999e2a0d1dfab06938', created_at: '2026-12-07T18:16:30Z' },
  runtime: { php: '8.5.1', laravel: '13.0.0', environment: 'production', debug: false, config_cached: true, env_file: true },
  features: [{ name: 'Duplicate check', status: 'partial', detail: 'No deployment provider.' }],
  settings: [
    { key: 'ANTHROPIC_API_KEY', set: true, value: null, hidden: true, in_file: true },
    { key: 'ANTHROPIC_MODEL', set: false, value: null, hidden: false, in_file: false },
    { key: 'MAIL_MAILER', set: true, value: 'brevo', hidden: false, in_file: true },
  ],
};

describe('AdminSettings', () => {
  it('shows harmless values, only "set" for hidden ones, and filters by key', async () => {
    jest.mocked(api.getAdminSettings).mockResolvedValue(report);
    render(<AdminSettings />);

    expect(await screen.findByText('brevo')).toBeInTheDocument();
    expect(screen.getByText('Set (hidden)')).toBeInTheDocument();
    expect(screen.getByText('Not set')).toBeInTheDocument();
    expect(screen.getByText('Partly on')).toBeInTheDocument();
    expect(screen.getByText(/094e692f2ace/)).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText('Filter settings'), { target: { value: 'mail' } });
    expect(screen.queryByText('ANTHROPIC_API_KEY')).toBeNull();
    expect(screen.getByText('MAIL_MAILER')).toBeInTheDocument();
  });
});
