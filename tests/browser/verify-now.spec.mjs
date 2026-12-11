import { createRequire } from 'node:module';

const require = createRequire(`${process.env.WORKFLOW_BROWSER_HOST}/package.json`);
const { test, expect } = require('@playwright/test');
test.use({ channel: 'chrome' });

test('Verify Now waits for the existing order and honors a worker deferral', async ({ page }) => {
    const base = new URL(process.env.WORKFLOW_BROWSER_URL);
    expect(base.hostname).toBe('127.0.0.1');
    const requests = [];
    await page.route('**/x/cockpit/quick-generate/funding-orders/**', async route => {
        if (!route.request().url().endsWith('?verify_now=1')) {
            await route.fulfill({ status: 503, json: {} });
            return;
        }
        requests.push(route.request().url());
        await new Promise(resolve => setTimeout(resolve, 350));
        await route.fulfill({ status: 429, headers: { 'Retry-After': '1' }, json: {} });
    });
    await page.goto(new URL('/verify-now.html', base).href);
    const verify = page.getByTestId('on-demand-payment-check');
    const start = Date.now();
    await verify.click();
    await expect(verify).toBeDisabled();
    await expect(page.getByText(/Payment check temporarily unavailable/).first()).toBeVisible();
    const elapsed = Date.now() - start;
    expect(elapsed).toBeGreaterThanOrEqual(350);
    expect(elapsed).toBeLessThan(8_000);
    await expect(verify).toBeEnabled({ timeout: 7_000 });
    expect(requests).toHaveLength(1);
    expect(requests[0]).toContain('/ORDER-1/verification?verify_now=1');
    console.log(`Fixture click to visible result: ${elapsed} ms`);
});
