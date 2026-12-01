import { expect, test } from '@playwright/test';

import { expectNoHorizontalOverflow, OWNER, signedInPage } from './support';

test('connect an AI Agent from the account menu', async ({ browser }, testInfo) => {
  const { page, context } = await signedInPage(browser, testInfo, OWNER.email);
  await page.goto('/');
  await page.getByRole('button', { name: /Account menu/ }).click();
  await page.getByRole('menuitem', { name: 'AI Agent', exact: true }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  await dialog.getByRole('radio', { name: /Muse AI/ }).check();
  await dialog.getByRole('button', { name: 'Continue' }).click();
  await expect(dialog.getByRole('heading', { name: 'One message, a whole new way to gift' })).toBeInViewport();
  await expect(dialog.getByRole('button', { name: 'Try it out' })).toBeInViewport();
  expect(await dialog.getByLabel('Paste this into Muse chat').inputValue()).toContain(`Create a Wishlist add-in via OAuth to ${new URL(page.url()).origin}/api/v1/mcp`);
  await expectNoHorizontalOverflow(page);
  await dialog.getByRole('button', { name: 'Try it out' }).click();
  await expect(dialog.getByRole('heading', { name: 'Let the gift ideas flow' })).toBeInViewport();
  await expect(dialog.getByRole('button', { name: 'Done' })).toBeInViewport();
  await expectNoHorizontalOverflow(page);
  await dialog.getByRole('button', { name: 'Done' }).click();
  await expect(dialog).toHaveCount(0);
  await expect(page.getByRole('button', { name: /Account menu/ })).toBeVisible();
  await context.close();
});
