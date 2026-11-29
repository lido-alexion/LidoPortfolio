import React from 'react';
import { beforeEach, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import api from '../../../resources/js/src/api';
import GoogleIdentitySettings from '../../../resources/js/src/components/GoogleIdentitySettings';

vi.mock('../../../resources/js/src/api', () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }));
vi.mock('../../../resources/js/src/auth/csrf', () => ({ ensureCsrfCookie: vi.fn().mockResolvedValue(undefined) }));

beforeEach(() => {
    cleanup();
    vi.clearAllMocks();
    document.querySelectorAll('script[data-google-identity]').forEach(script => script.remove());
    delete window.google;
});

it('keeps Google identity controls and the provider script absent while disabled', async () => {
    api.get.mockImplementation(async path => path.endsWith('/config')
        ? { data: { enabled: false } }
        : { data: { linked: false, email: null } });
    render(<GoogleIdentitySettings />);
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
    expect(screen.getByRole('region', { name: 'Google sign-in settings', hidden: true })).toHaveClass('d-none');
    expect(document.querySelector('script[data-google-identity]')).toBeNull();
});
