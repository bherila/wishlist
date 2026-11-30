import { expect, test } from '@playwright/test';

// The server this suite starts has both switches on. The test-only sign-in must still refuse
// an account that does not exist; its absence without the switches is covered by
// tests/Feature/E2e/E2eLoginRouteTest.php.
test('the test-only sign-in answers 404 for an unknown account', async ({ request }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', 'Does not depend on the viewport or colour scheme.');
  const response = await request.get('/__e2e/login/nobody@example.test', { maxRedirects: 0 });
  expect(response.status()).toBe(404);
});
