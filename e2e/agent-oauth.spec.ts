import { createHash } from 'node:crypto';
import { createServer } from 'node:http';

import { expect, request as apiRequest, test } from '@playwright/test';

import { OWNER, signedInPage } from './support';

for (const approve of [true, false]) {
  test(`agent OAuth consent ${approve ? 'authorizes and connects MCP' : 'cancels'} across origins`, async ({ browser }, testInfo) => {
    const { context, page } = await signedInPage(browser, testInfo, OWNER.email);
    const origin = new URL(page.url()).origin;
    // Use a real second origin. Request interception does not cover every redirect hop.
    const callbackServer = createServer((incoming, response) => {
      if (incoming.method !== 'GET' || !incoming.url?.startsWith('/oauth/callback?')) {
        response.writeHead(404).end();
        return;
      }
      response.writeHead(200, { 'Content-Type': 'text/html' }).end('<!doctype html><title>Synthetic agent callback</title><p>Callback received</p>');
    });
    await new Promise<void>((resolve) => callbackServer.listen(0, '127.0.0.1', resolve));
    const address = callbackServer.address();
    if (address === null || typeof address === 'string') throw new Error('The callback listener did not bind a TCP port.');
    const callbackOrigin = `http://127.0.0.1:${address.port}`;
    const redirectUri = `${callbackOrigin}/oauth/callback`;
    try {
      await page.waitForLoadState('networkidle');
      const registration = await context.request.post('/oauth/register', {
        data: {
          client_name: 'Synthetic browser agent', redirect_uris: [redirectUri],
          grant_types: ['authorization_code', 'refresh_token'], response_types: ['code'],
          token_endpoint_auth_method: 'none', scope: 'mcp:use lists:read',
        },
      });
      expect(registration.status()).toBe(201);
      const { client_id: clientId } = await registration.json() as { client_id: string };
      const verifier = 'synthetic-agent-pkce-verifier-which-is-longer-than-forty-three-characters';
      const state = `synthetic-${testInfo.project.name}-${approve}`;
      const resource = `${origin}/api/v1/mcp`;
      await page.goto(`/oauth/authorize?${new URLSearchParams({
        response_type: 'code', client_id: clientId, redirect_uri: redirectUri,
        scope: 'mcp:use lists:read', resource, state,
        code_challenge: createHash('sha256').update(verifier).digest('base64url'), code_challenge_method: 'S256',
      })}`);
      await page.getByRole('button', { name: approve ? 'Authorize' : 'Cancel', exact: true }).click();
      await expect(page).toHaveURL((url) => url.origin === callbackOrigin && url.pathname === '/oauth/callback');
      const callback = new URL(page.url());
      expect(callback.searchParams.get('state')).toBe(state);
      if (!approve) {
        expect(callback.searchParams.get('error')).toBe('access_denied');
        expect(callback.searchParams.has('code')).toBe(false);
        return;
      }
      const code = callback.searchParams.get('code');
      expect(code).toBeTruthy();
      if (code === null) throw new Error('The authorized callback has no code.');
      const agent = await apiRequest.newContext({ baseURL: origin });
      try {
        const exchanged = await agent.post('/oauth/token', { form: {
          grant_type: 'authorization_code', client_id: clientId, redirect_uri: redirectUri,
          code, code_verifier: verifier, resource,
        } });
        expect(exchanged.ok()).toBe(true);
        const tokens = await exchanged.json() as { access_token: string; refresh_token: string };
        const connect = async (token: string): Promise<void> => {
          const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json, text/event-stream' };
          const initialized = await agent.post('/api/v1/mcp', { headers, data: {
            jsonrpc: '2.0', id: 1, method: 'initialize', params: {
              protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'Synthetic browser agent', version: '1' },
            },
          } });
          expect(initialized.ok()).toBe(true);
          expect((await initialized.json()).result.serverInfo.name).toBeTruthy();
          const session = initialized.headers()['mcp-session-id'];
          const tools = await agent.post('/api/v1/mcp', {
            headers: { ...headers, 'Mcp-Protocol-Version': '2025-06-18', ...(session ? { 'Mcp-Session-Id': session } : {}) },
            data: { jsonrpc: '2.0', id: 2, method: 'tools/list' },
          });
          expect(tools.ok()).toBe(true);
          expect((await tools.json()).result.tools.length).toBeGreaterThan(0);
          // The callback exception must not bypass the REST/MCP audience boundary.
          expect((await agent.get('/api/v1/context', { headers })).status()).toBe(401);
        };
        await connect(tokens.access_token);
        const refreshed = await agent.post('/oauth/token', { form: {
          grant_type: 'refresh_token', client_id: clientId, refresh_token: tokens.refresh_token, resource,
        } });
        expect(refreshed.ok()).toBe(true);
        await connect((await refreshed.json() as { access_token: string }).access_token);
      } finally {
        await agent.dispose();
      }
    } finally {
      await context.close();
      await new Promise<void>((resolve, reject) => callbackServer.close((error) => error ? reject(error) : resolve()));
    }
  });
}
