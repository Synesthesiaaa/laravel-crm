import { readFile } from 'node:fs/promises';
import { expect, test } from '@playwright/test';

const base = process.env.CHECKPOINT_BROWSER_URL || 'http://127.0.0.1:8887';
const password = 'Wrapped-Fixture-2026!';

if (process.env.CHECKPOINT_BROWSER_EXECUTABLE) {
    test.use({ launchOptions: { executablePath: process.env.CHECKPOINT_BROWSER_EXECUTABLE } });
}

async function login(page, user) {
    await page.goto(`${base}/login`);
    await page.locator('input[name="username"]').fill(`wrapped-${user}`);
    await page.locator('input[name="password"]').fill(password);
    await page.locator('form:has(input[name="password"]) button[type="submit"]').click();
    await expect(page).toHaveURL(/dashboard|admin/);
}

test('announces, resumes, exports and completes the personal story on mobile', async ({ page }) => {
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    await login(page, 'agent');
    await expect(page.getByRole('dialog', { name: /Checkpoint has arrived/ })).toBeVisible();
    await page.getByRole('button', { name: 'Maybe later' }).click();
    await expect(page.getByRole('dialog', { name: /Checkpoint has arrived/ })).toBeHidden();
    await page.getByRole('link', { name: 'Open Checkpoint', exact: true }).click();
    await expect(page).toHaveTitle('2026 · CID Wrapped');
    await expect(page.getByRole('heading', { name: 'Hello, Synthetic Agent.' })).toBeVisible();
    await expect(page.getByText('Interim reporting cutoff')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Start recap' })).toBeVisible();
    const saved = page.waitForResponse((response) => response.url().endsWith('/progress')
        && response.request().postDataJSON()?.event === 'progress' && response.status() === 204);
    await page.keyboard.press('ArrowRight');
    await saved;
    await expect(page.getByRole('heading', { name: 'The year in numbers' })).toBeFocused();
    await page.reload();
    await expect(page.getByRole('heading', { name: 'The year in numbers' })).toBeVisible();
    await page.getByRole('button', { name: 'Auto-play' }).click();
    await page.getByRole('button', { name: 'Pause' }).click();
    await page.getByRole('button', { name: 'Your peak moment', exact: true }).click();
    await page.getByRole('button', { name: /September, 14 recorded calls/i }).click();
    await expect(page.locator('output:visible')).toHaveText('September · 14 recorded calls');

    await page.setViewportSize({ width: 390, height: 844 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.getByRole('button', { name: 'Light mode' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
    await page.getByRole('button', { name: 'Your year at a glance', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Your year at a glance' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390);
    expect(await page.locator('[data-chapter="summary"]').evaluate((element) => getComputedStyle(element).animationName)).toBe('none');
    const download = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Download summary PNG' }).click();
    const file = await download;
    expect(file.suggestedFilename()).toBe('cid-wrapped-2026.png');
    const image = await readFile(await file.path());
    expect(image.subarray(0, 8)).toEqual(Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]));
    expect(image.readUInt32BE(16)).toBe(1080);

    await page.keyboard.press('End');
    await page.getByRole('button', { name: 'Finish recap' }).click();
    await expect(page.getByText('Complete', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Replay' }).click();
    await expect(page.getByRole('heading', { name: 'Hello, Synthetic Agent.' })).toBeVisible();
    await page.getByRole('link', { name: 'Exit recap' }).click();
    await expect(page.getByRole('link', { name: '2026 Checkpoint' })).toBeVisible();
    expect(pageErrors).toEqual([]);
});

test('protects the story and the admin module from another employee', async ({ page }) => {
    await login(page, 'outsider');
    expect((await page.goto(`${base}/checkpoint/2026`)).status()).toBe(404);
    expect((await page.goto(`${base}/admin/checkpoint`)).status()).toBe(403);
});

test('opens an individual Super Admin preview from generation history', async ({ page }) => {
    await login(page, 'admin');
    await page.goto(`${base}/admin/checkpoint?year=2026`);
    await expect(page.getByRole('main').getByRole('heading', { name: 'CRM Checkpoint' })).toBeVisible();
    await page.getByRole('link', { name: /#\d+ Annual/ }).first().click();
    await page.getByRole('link', { name: /Preview user/ }).click();
    await expect(page.getByText('Super Admin preview')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Hello, Synthetic Agent.' })).toBeVisible();
});
