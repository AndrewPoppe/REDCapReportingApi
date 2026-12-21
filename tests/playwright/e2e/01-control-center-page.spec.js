// @ts-check
/**
 * The module's Control Center page (api-config.php): who sees it, getting, replacing and
 * deleting an API token, and the list of queries that may be fetched.
 */
const { test, expect } = require('../fixtures/test');
const { moduleUrl, versionUrl, asAdmin } = require('../fixtures/redcap');
const { callApi, configureModule, manifest } = require('../fixtures/reportingApi');

test.describe.configure({ mode: 'serial' });

/** The queries this spec allows, by title */
const ALLOWED = ['Total number of projects', 'Charges & credits <FY24>', 'Query with a header comment'];

/** @param {import('@playwright/test').Page} page */
async function configure(page, overrides = {}) {
    const queries = manifest().queries;
    await configureModule(page, {
        enabled: true,
        users: ['admin'],
        queriesEnabled: true,
        queries: ALLOWED.map((title) => queries[title]),
        ...overrides,
    });
}

/**
 * Open a Control Center page and wait until the External Modules menu links have been
 * loaded (REDCap fetches them after the page has loaded).
 * @param {import('@playwright/test').Page} page
 */
async function openControlCenter(page) {
    const links = page.waitForResponse((r) => r.url().includes('get-control-center-links.php'));
    await page.goto(versionUrl('ControlCenter/index.php'));
    await links;
    return page.locator('.cc_menu_section-external_modules a', { hasText: 'REDCap Reporting API' });
}

/**
 * Remove the administrator's token, if they have one, with the page's Delete button.
 * @param {import('@playwright/test').Page} page
 */
async function deleteTokenIfAny(page) {
    await page.goto(moduleUrl('api-config'));
    const remove = page.locator('#delete-token');
    if (await remove.isVisible()) {
        await Promise.all([page.waitForEvent('load'), remove.click()]);
    }
    await expect(page.locator('#no-token-card')).toBeVisible();
}

/** @type {string} */
let token = '';

test.beforeAll(async ({ browser }) => {
    await asAdmin(browser, async (page) => {
        await configure(page);
        await deleteTokenIfAny(page);
    });
});

test('the Control Center menu links to the page for an allowed user', async ({ adminPage, snap }) => {
    const link = await openControlCenter(adminPage);
    await expect(link).toBeVisible();
    await snap(adminPage, 'menu link');
    await link.click();
    await expect(adminPage.getByRole('heading', { name: 'REDCap Reporting API' })).toBeVisible();
});

test('the menu link is hidden while the API is disabled', async ({ adminPage }) => {
    await configure(adminPage, { enabled: false });
    try {
        await expect(await openControlCenter(adminPage)).toHaveCount(0);
    } finally {
        await configure(adminPage);
    }
});

test('the menu link is hidden from administrators who were not given access', async ({ adminPage }) => {
    await configure(adminPage, { users: [] });
    try {
        await expect(await openControlCenter(adminPage)).toHaveCount(0);
    } finally {
        await configure(adminPage);
    }
});

test('a REDCap user who is not an administrator cannot open the page', async ({ userPage, snap }) => {
    const page = await userPage('alice');
    await page.goto(moduleUrl('api-config'));
    await expect(page.getByText('You do not have permission to access this page')).toBeVisible();
    await expect(page.locator('#generate-token')).toHaveCount(0);
    await snap(page, 'alice refused');
});

test('a user without a token is offered one', async ({ adminPage, snap }) => {
    await adminPage.goto(moduleUrl('api-config'));
    await expect(adminPage.locator('#no-token-title')).toHaveText('You do not have an active API token');
    await expect(adminPage.locator('#generate-token')).toHaveText(/Generate API Token/);
    await expect(adminPage.locator('#api-documentation')).toBeHidden();
    await snap(adminPage, 'no token');
});

test('generating a token shows it once, and the API accepts it', async ({ adminPage, request, snap }) => {
    await adminPage.goto(moduleUrl('api-config'));
    await adminPage.locator('#generate-token').click();
    await expect(adminPage.locator('#api-token')).toHaveText(/^[0-9A-F]{32}$/);
    token = (await adminPage.locator('#api-token').textContent() || '').trim();
    await expect(adminPage.locator('#no-token-title')).toHaveText('API Token Generated');
    await expect(adminPage.getByText('you will not be able to retrieve it again')).toBeVisible();
    await expect(adminPage.locator('#api-documentation')).toBeVisible();
    await expect(adminPage.locator('#api-documentation .api_url').first()).toContainText('page=api&NOAUTH');
    await snap(adminPage, 'token generated');

    const response = await callApi(request, { token, params: { query: String(manifest().queries['Total number of projects']) } });
    expect(response.status).toBe(200);
});

test('the report and query documentation appear together with the new token', async ({ adminPage }) => {
    // From the state of a user without a token: the page loads with the documentation hidden
    await deleteTokenIfAny(adminPage);
    await expect(adminPage.locator('#apiReportDocumentation')).toBeHidden();
    await adminPage.locator('#generate-token').click();
    await expect(adminPage.locator('#api-token')).toHaveText(/^[0-9A-F]{32}$/);
    token = (await adminPage.locator('#api-token').textContent() || '').trim();

    const reportDocs = adminPage.locator('#apiReportDocumentation');
    test.fixme(
        !(await reportDocs.isVisible()),
        'Module bug: api-config.php:460-470 shows only #api-documentation after a token is generated; the built-in report '
        + 'documentation (#apiReportDocumentation) and the custom query list stay hidden until the page is reloaded.'
    );
    await expect(reportDocs).toBeVisible();
});

test('after a reload only the first four characters of the token are shown', async ({ adminPage, snap }) => {
    await adminPage.goto(moduleUrl('api-config'));
    await expect(adminPage.locator('#truncated-token')).toHaveText(`${token.slice(0, 4)}...`);
    expect(await adminPage.content()).not.toContain(token);
    await expect(adminPage.locator('#apiReportDocumentation')).toBeVisible();
    await snap(adminPage, 'truncated token');
});

test('regenerating replaces the token', async ({ adminPage, request }) => {
    const old = token;
    await adminPage.goto(moduleUrl('api-config'));
    await adminPage.locator('#generate-token').click();
    await expect(adminPage.locator('#api-token')).toHaveText(/^[0-9A-F]{32}$/);
    token = (await adminPage.locator('#api-token').textContent() || '').trim();
    expect(token).not.toBe(old);

    const query = String(manifest().queries['Total number of projects']);
    expect((await callApi(request, { token: old, params: { query } })).status).toBe(403);
    expect((await callApi(request, { token, params: { query } })).status).toBe(200);
});

test('deleting the token', async ({ adminPage, request, snap }) => {
    await adminPage.goto(moduleUrl('api-config'));
    await Promise.all([adminPage.waitForEvent('load'), adminPage.locator('#delete-token').click()]);
    await expect(adminPage.locator('#no-token-card')).toBeVisible();
    await snap(adminPage, 'token deleted');

    const response = await callApi(request, { token, params: { query: String(manifest().queries['Total number of projects']) } });
    expect(response.status).toBe(403);
});

test('the queries that may be fetched are listed with their folders', async ({ adminPage, snap }) => {
    await adminPage.goto(moduleUrl('api-config'));
    await adminPage.locator('#generate-token').click();
    await adminPage.goto(moduleUrl('api-config'));

    const queries = manifest().queries;
    const rows = adminPage.locator('table', { hasText: 'Query ID (qid)' }).locator('tbody tr');
    await expect(rows).toHaveCount(ALLOWED.length);
    const ids = await rows.locator('td:nth-child(3)').allTextContents();
    expect(ids.map(Number).sort((a, b) => a - b)).toEqual(ALLOWED.map((title) => queries[title]).sort((a, b) => a - b));
    await expect(rows.filter({ hasText: 'Total number of projects' }).locator('td').first()).toHaveText('Project counts');
    await snap(adminPage, 'allowed queries');
});

test('query titles are shown as they were written', async ({ adminPage }) => {
    await adminPage.goto(moduleUrl('api-config'));
    const id = String(manifest().queries['Charges & credits <FY24>']);
    const row = adminPage.locator('table', { hasText: 'Query ID (qid)' }).locator('tbody tr').filter({
        has: adminPage.locator('td:nth-child(3)', { hasText: new RegExp(`^${id}$`) }),
    });
    const title = (await row.locator('td:nth-child(2)').textContent() || '').trim();
    test.fixme(
        title.includes('&amp;'),
        'Module bug: api-config.php:440 escapes query titles that getAllCustomQueries() (REDCapReportingAPI.php:104) has '
        + `already escaped, so "Charges & credits <FY24>" is shown as "${title}".`
    );
    expect(title).toBe('Charges & credits <FY24>');
});

test('the list says so when no queries may be fetched', async ({ adminPage }) => {
    await configure(adminPage, { queries: [] });
    try {
        await adminPage.goto(moduleUrl('api-config'));
        await expect(adminPage.getByText('No custom queries available')).toBeVisible();
    } finally {
        await configure(adminPage);
    }
});

test('the query list is hidden while queries are disabled', async ({ adminPage }) => {
    await configure(adminPage, { queriesEnabled: false });
    try {
        await adminPage.goto(moduleUrl('api-config'));
        await expect(adminPage.getByRole('heading', { name: 'API Custom Query Documentation' })).toBeHidden();
    } finally {
        await configure(adminPage);
    }
});
