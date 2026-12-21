// @ts-check
/**
 * Runs once before the test run:
 *   1. works out the REDCap version when REDCAP_VERSION was not given,
 *   2. checks that the server has been seeded (the manifest of tests/seed/seed-mature-server.php),
 *   3. logs each REDCap test user in and saves the browser state, so tests start logged in,
 *   4. enables the module system-wide.
 */
const fs = require('fs');
const { chromium } = require('@playwright/test');
const { config } = require('./fixtures/config');
const { login, storageStatePath, enableModuleSystemWide } = require('./fixtures/redcap');
const { manifest } = require('./fixtures/reportingApi');

async function waitForRedcap() {
    const deadline = Date.now() + 180000;
    let lastError = '';
    while (Date.now() < deadline) {
        try {
            const response = await fetch(`${config.redcapUrl}/`);
            const html = await response.text();
            if (response.ok && /name=['"]username['"]/.test(html)) return html;
            lastError = `HTTP ${response.status}`;
        } catch (error) {
            lastError = String(error);
        }
        await new Promise((resolve) => setTimeout(resolve, 2000));
    }
    throw new Error(`REDCap did not show its login page at ${config.redcapUrl}/ within 3 minutes (${lastError})`);
}

module.exports = async () => {
    const html = await waitForRedcap();
    if (!process.env.REDCAP_VERSION) {
        const match = html.match(/redcap_v(\d+\.\d+\.\d+)/);
        if (!match) throw new Error(`Could not find the REDCap version on ${config.redcapUrl}/; set REDCAP_VERSION`);
        process.env.REDCAP_VERSION = match[1];
    }
    process.env.REDCAP_VERSION = process.env.REDCAP_VERSION.replace(/^redcap_v/, '');

    const seeded = manifest();
    console.log(
        `REDCap ${process.env.REDCAP_VERSION} at ${config.redcapUrl}, seeded with ${seeded.summary.projects} projects `
        + `and ${seeded.summary.users} users (seed ${seeded.summary.seed}, ${seeded.summary.seededAt})`
    );

    fs.mkdirSync(config.authDir, { recursive: true });
    const browser = await chromium.launch();
    try {
        for (const user of Object.values(config.users)) {
            const context = await browser.newContext();
            const page = await context.newPage();
            await login(page, user.username, user.password);
            if (user.username === config.users.admin.username) {
                await enableModuleSystemWide(page);
            }
            await context.storageState({ path: storageStatePath(user.username) });
            await context.close();
        }
    } finally {
        await browser.close();
    }
};
