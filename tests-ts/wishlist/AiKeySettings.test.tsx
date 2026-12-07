import { fireEvent, render, screen } from '@testing-library/react';

import { api } from '@/api/client';
import { AiKeySettings } from '@/wishlist/AiKeySettings';

jest.mock('@/api/client', () => ({
  api: { getAiKey: jest.fn(), setAiKey: jest.fn(), deleteAiKey: jest.fn() },
}));

const none = { configured: false, provider: null, model: null, region: null, key_ends_with: null, updated_at: null };

describe('AiKeySettings', () => {
  it('saves a key and shows only its last four characters', async () => {
    jest.mocked(api.getAiKey).mockResolvedValue(none);
    jest.mocked(api.setAiKey).mockResolvedValue({ ...none, configured: true, provider: 'anthropic', key_ends_with: '1234', updated_at: '2026-12-07T10:00:00Z' });
    render(<AiKeySettings />);

    fireEvent.change(screen.getByLabelText('Key'), { target: { value: 'sk-ant-secret-1234' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save key' }));

    expect(await screen.findByText('1234')).toBeInTheDocument();
    expect(api.setAiKey).toHaveBeenCalledWith({ provider: 'anthropic', api_key: 'sk-ant-secret-1234' });
    expect(screen.queryByDisplayValue('sk-ant-secret-1234')).toBeNull();
  });
});
