// @ts-check
/**
 * The `test` object used by every spec. It adds to Playwright's own fixtures (which include
 * `request`, an HTTP client without any REDCap login, used for calling the API):
 *
 *   adminPage        a page logged in to REDCap as the administrator
 *   userPage(name)   opens a page logged in as another REDCap user (alice)
 *   snap(page, name) takes a named screenshot and attaches it to the test report
 */
const base = require('@playwright/test');
const { config } = require('./config');
const { loggedInContext } = require('./redcap');

const test = base.test.extend({
    adminPage: async ({ browser }, use) => {
        const context = await loggedInContext(browser, config.users.admin.username);
        const page = await context.newPage();
        await use(page);
        await context.close();
    },

    userPage: async ({ browser }, use) => {
        /** @type {import('@playwright/test').BrowserContext[]} */
        const contexts = [];
        await use(async (/** @type {string} */ username) => {
            const context = await loggedInContext(browser, username);
            contexts.push(context);
            return context.newPage();
        });
        for (const context of contexts) await context.close();
    },

    snap: async ({}, use, testInfo) => {
        let counter = 0;
        await use(async (/** @type {import('@playwright/test').Page} */ page, /** @type {string} */ name) => {
            counter += 1;
            const label = `${String(counter).padStart(2, '0')}-${name.replace(/[^a-z0-9]+/gi, '-').toLowerCase()}`;
            const body = await page.screenshot({ fullPage: true });
            await testInfo.attach(label, { body, contentType: 'image/png' });
        });
    },
});

module.exports = { test, expect: base.expect };
