const fs = require('node:fs/promises');
const path = require('node:path');

const directory = process.env.VERIFY_NOW_BROWSER_BRIDGE;
const base = new URL(process.env.WORKFLOW_BROWSER_URL);
if (!directory || base.hostname !== '127.0.0.1') {
    throw new Error('A fixture directory and loopback server are required.');
}

const { chromium } = require(path.join(process.env.WORKFLOW_BROWSER_HOST, 'node_modules/playwright'));

async function backendResponse(file) {
    const deadline = Date.now() + 20_000;
    while (Date.now() < deadline) {
        try {
            return JSON.parse(await fs.readFile(file + '.response', 'utf8'));
        } catch (error) {
            if (error.code !== 'ENOENT') throw error;
        }
        await new Promise(resolve => setTimeout(resolve, 20));
    }
    throw new Error('Timed out waiting for the fixture backend.');
}

async function run() {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    try {
        const page = await browser.newPage();
        let nextRequest = 0;
        await page.route(url => url.origin === base.origin && (
            url.pathname === '/fixture-order' ||
            url.pathname.startsWith('/x/cockpit/quick-generate/funding-orders/')
        ), async route => {
            const request = route.request();
            const url = new URL(request.url());
            const file = path.join(directory, ++nextRequest + '.request');
            await fs.writeFile(file + '.stage', JSON.stringify([request.method(), url.pathname + url.search]));
            await fs.rename(file + '.stage', file);

            const { status, body, retry } = await backendResponse(file);
            console.log(request.method(), status, body?.order?.status);
            await route.fulfill({ status, json: body, headers: retry ? { 'Retry-After': retry } : {} });
        });

        await page.goto(new URL('/verify-now-backend.html', base).href);
        await page.getByRole('button', { name: 'Pay & Issue' }).click();
        await page.getByRole('tab', { name: 'QR Ph' }).click({ timeout: 12_000 });
        await page.getByTestId('on-demand-fixed-qr-ph').waitFor({ timeout: 8_000 });
        await page.getByTestId('on-demand-payment-check').click({ timeout: 12_000 });
        await page.getByText(/temporarily unavailable/).first().waitFor({ timeout: 8_000 });
        await page.getByText(/Your Pay Code is ready/i).first().waitFor({ timeout: 18_000 });

        const codes = await page.getByTestId('funding-issued-code').allTextContents();
        if (codes.length !== 1 || !codes[0].trim()) {
            throw new Error('Expected one visible Pay Code.');
        }
        console.log('Displayed', codes[0].trim());
        await fs.writeFile(path.join(directory, 'done'), '');
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
