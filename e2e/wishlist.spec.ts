import { expect, test } from '@playwright/test';

import { expectNoHorizontalOverflow, GUEST, OWNER, signedInPage } from './support';

// One flow, run once per project (desktop, phone viewport, dark mode): the owner builds and
// shares a list, a guest claims from it and talks with the family, and the owner sees none
// of the claims and only the message addressed to them.
test('owner shares a list, a guest claims and talks, the owner stays blind', async ({ browser }, testInfo) => {
  const listTitle = `Birthday list (${testInfo.project.name})`;
  const owner = await signedInPage(browser, testInfo, OWNER.email);
  const guest = await signedInPage(browser, testInfo, GUEST.email);
  const o = owner.page;
  const g = guest.page;

  await test.step('owner creates a list', async () => {
    await o.goto('/');
    await o.getByRole('button', { name: 'Start a new list' }).click();
    await o.getByLabel('List name').fill(listTitle);
    await o.getByRole('button', { name: 'Create list' }).click();
    await expect(o.getByRole('heading', { level: 1, name: listTitle })).toBeVisible();
  });
  const listUrl = o.url();

  await test.step('owner adds items', async () => {
    for (const name of ['Teapot', 'Cast iron pan']) {
      await o.getByRole('button', { name: 'Add item' }).first().click();
      await o.getByLabel('What is it?').fill(name);
      await o.getByRole('dialog').getByRole('button', { name: 'Add item' }).click();
      await expect(o.getByRole('heading', { level: 2, name })).toBeVisible();
    }
  });

  await test.step('owner invites the guest', async () => {
    await o.getByRole('button', { name: 'Invite people' }).click();
    await o.getByRole('combobox').fill(GUEST.email);
    await o.getByRole('combobox').press('Enter');
    await o.getByRole('button', { name: 'Send 1 invite' }).click();
    await expect(o.getByRole('dialog').getByText(GUEST.email)).toBeVisible();
    await o.keyboard.press('Escape');
  });

  await test.step('the owner page shows no claim UI', async () => {
    await o.reload();
    await expect(o.getByRole('heading', { level: 2, name: 'Teapot' })).toBeVisible();
    await expect(o.getByRole('button', { name: /I'll get/ })).toHaveCount(0);
    await expect(o.getByText(/getting this|Claimed by|Put it back/)).toHaveCount(0);
  });

  await test.step('the guest sees the list', async () => {
    await g.goto(listUrl);
    await expect(g.getByRole('heading', { level: 1, name: listTitle })).toBeVisible();
    await expect(g.getByRole('heading', { level: 2, name: 'Teapot' })).toBeVisible();
    await expect(g.getByRole('heading', { level: 2, name: 'Cast iron pan' })).toBeVisible();
    await expectNoHorizontalOverflow(g);
    if (testInfo.project.name === 'dark') await expect(g.locator('html')).toHaveClass(/\bdark\b/);
  });

  const teapot = g.getByRole('listitem').filter({ has: g.getByRole('heading', { name: 'Teapot' }) });
  const toast = g.getByRole('status');

  await test.step('the guest claims, undoes, claims again and puts it back', async () => {
    await teapot.getByRole('button', { name: "I'll get this" }).click();
    await expect(toast).toContainText(/You.re getting .Teapot./);
    await expect(teapot.getByText("You're getting this")).toBeVisible();
    await expectNoHorizontalOverflow(g);

    await toast.getByRole('button', { name: 'Undo' }).click();
    await expect(teapot.getByRole('button', { name: "I'll get this" })).toBeVisible();
    await expect(toast).toHaveCount(0);

    await teapot.getByRole('button', { name: "I'll get this" }).click();
    await expect(teapot.getByText("You're getting this")).toBeVisible();

    // While it is claimed, the owner's page still shows nothing of it.
    await o.reload();
    await expect(o.getByRole('heading', { level: 2, name: 'Teapot' })).toBeVisible();
    await expect(o.getByText(/getting this|Claimed by|Put it back|still needed/)).toHaveCount(0);

    await teapot.getByRole('button', { name: 'Put it back' }).click();
    await expect(teapot.getByRole('button', { name: "I'll get this" })).toBeVisible();
  });

  await test.step('the guest posts a family-only message and an ask-owner message', async () => {
    await teapot.getByRole('link', { name: /message|conversation|Ask|comment/i }).click();
    await expect(g.getByRole('heading', { name: 'Conversation' })).toBeVisible();

    const familyOnly = `Family only note (${testInfo.project.name})`;
    await g.getByRole('radio', { name: 'Family only' }).click();
    await g.getByLabel('Write a message').fill(familyOnly);
    await g.getByRole('button', { name: 'Send' }).click();
    await expect(g.getByText(familyOnly)).toBeVisible();

    const question = `Ask owner question (${testInfo.project.name})`;
    await g.getByRole('radio', { name: `Ask ${OWNER.name.split(' ')[0]}` }).click();
    await g.getByLabel('Write a message').fill(question);
    await g.getByRole('button', { name: 'Send' }).click();
    await expect(g.getByText(question)).toBeVisible();
    await expectNoHorizontalOverflow(g);

    await test.step('the owner sees only the ask-owner message', async () => {
      await o.goto(g.url());
      await expect(o.getByRole('heading', { name: 'Questions' })).toBeVisible();
      await expect(o.getByText(question)).toBeVisible();
      await expect(o.getByText(familyOnly)).toHaveCount(0);
    });
  });

  await owner.context.close();
  await guest.context.close();
});
