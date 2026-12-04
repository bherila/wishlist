import { type Browser, type BrowserContext, type BrowserContextOptions, expect, type Page, type TestInfo } from '@playwright/test';

// The accounts database/seeders/E2eSeeder.php creates.
export const OWNER = { name: 'Olive Owner', email: 'olive.owner@example.test' };
export const GUEST = { name: 'Gus Guest', email: 'gus.guest@example.test' };

/** A browser context with the project's viewport and colour scheme, signed in through the test-only route. */
export async function signedInPage(browser: Browser, testInfo: TestInfo, email: string, options: BrowserContextOptions = {}): Promise<{ context: BrowserContext; page: Page }> {
  const context = await browser.newContext({ ...testInfo.project.use, ...options });
  const page = await context.newPage();
  const response = await page.goto(`/__e2e/login/${encodeURIComponent(email)}`);
  expect(response?.ok()).toBe(true);
  return { context, page };
}

/** The page never scrolls sideways. */
export async function expectNoHorizontalOverflow(page: Page): Promise<void> {
  const widths = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    innerWidth: window.innerWidth,
  }));
  expect(widths.scrollWidth, `scrollWidth ${widths.scrollWidth} > innerWidth ${widths.innerWidth}`).toBeLessThanOrEqual(widths.innerWidth);
}
