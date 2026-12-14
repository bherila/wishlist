import { generateKeyPairSync } from 'node:crypto';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import { defineConfig, devices } from '@playwright/test';

const PORT = 8765;
const baseURL = `http://127.0.0.1:${PORT}`;
// A throwaway database, recreated on every run. Never the development database.
const database = join(tmpdir(), 'wishlist-e2e.sqlite');
// Ephemeral keys belong only to this disposable HTTP server, never storage/ or a deployed app.
const oauthKeys = generateKeyPairSync('rsa', {
  modulusLength: 2048,
  privateKeyEncoding: { type: 'pkcs8', format: 'pem' },
  publicKeyEncoding: { type: 'spki', format: 'pem' },
});

// The server is PHP's built-in server, exec'd so Playwright's stop signal reaches it and its
// PHP_CLI_SERVER_WORKERS workers (`artisan serve` from Laravel 13.46 left them running and hung
// teardown), with the environment below, on a
// fresh, seeded SQLite file. The test-only sign-in route (routes/e2e.php) exists only
// because both APP_ENV=testing and E2E_LOGIN_ENABLED=true are set here.
const serverEnv: Record<string, string> = {
  APP_ENV: 'testing',
  E2E_LOGIN_ENABLED: 'true',
  APP_DEBUG: 'false',
  APP_URL: baseURL,
  PASSPORT_PRIVATE_KEY: oauthKeys.privateKey,
  PASSPORT_PUBLIC_KEY: oauthKeys.publicKey,
  DB_CONNECTION: 'sqlite',
  DB_DATABASE: database,
  SESSION_DRIVER: 'database',
  CACHE_STORE: 'database',
  QUEUE_CONNECTION: 'sync',
  MAIL_MAILER: 'array',
  BROADCAST_CONNECTION: 'null',
  PULSE_ENABLED: 'false',
  TELESCOPE_ENABLED: 'false',
  NIGHTWATCH_ENABLED: 'false',
  PHP_CLI_SERVER_WORKERS: '4',
};

export default defineConfig({
  testDir: './e2e',
  // One flow per project, run in order: the projects share one seeded database.
  fullyParallel: false,
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['github'], ['list']] : 'list',
  timeout: 60_000,
  expect: { timeout: 10_000 },
  outputDir: 'test-results',
  use: {
    baseURL,
    trace: 'retain-on-failure',
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'] } },
    { name: 'phone', use: { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 } } },
    { name: 'dark', use: { ...devices['Desktop Chrome'], colorScheme: 'dark' } },
  ],
  webServer: {
    command: `rm -f "${database}" && touch "${database}" && php artisan migrate:fresh --seeder=E2eSeeder --seed --force --no-interaction && cd public && exec php -S 127.0.0.1:${PORT} ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`,
    url: `${baseURL}/up`,
    env: serverEnv,
    reuseExistingServer: false,
    timeout: 120_000,
    stdout: 'ignore',
    stderr: 'pipe',
  },
});
