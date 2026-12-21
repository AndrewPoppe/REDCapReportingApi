// @ts-check
/**
 * The module's Configure dialog (Control Center > External Modules > Manage): the module
 * fills in the choices for "Select the user to give access to" (the server's administrators)
 * and "Available Database Query Tool queries".
 */
const { test, expect } = require('../fixtures/test');
const { config } = require('../fixtures/config');
const { versionUrl, getSystemSettings } = require('../fixtures/redcap');
const { configureModule, manifest } = require('../fixtures/reportingApi');

test.describe.configure({ mode: 'serial' });

/**
 * Open the Configure dialog of the module
 * @param {import('@playwright/test').Page} page logged in as an administrator
 */
async function openConfigureDialog(page) {
    await page.goto(versionUrl('ExternalModules/manager/control_center.php'));
    await page.locator(`#external-modules-enabled tr[data-module="${config.modulePrefix}"] button.external-modules-configure-button`).click();
    const modal = page.locator('#external-modules-configure-modal');
    await modal.locator('select[name="user____0"]').waitFor({ state: 'attached' });
    return modal;
}

/**
 * The choices of a dropdown, without the empty one
 * @param {import('@playwright/test').Locator} select
 * @returns {Promise<{value: string, text: string}[]>}
 */
async function choices(select) {
    const options = await select.locator('option').evaluateAll((els) => els.map((o) => ({
        value: /** @type {HTMLOptionElement} */ (o).value,
        text: (o.textContent || '').trim(),
    })));
    return options.filter((o) => o.value !== '');
}

test.beforeAll(async ({ browser }) => {
    const { asAdmin } = require('../fixtures/redcap');
    await asAdmin(browser, (page) => configureModule(page, { enabled: true, users: ['admin'] }));
});

test('the users to choose from are the administrators, by last name', async ({ adminPage, snap }) => {
    const modal = await openConfigureDialog(adminPage);
    const users = await choices(modal.locator('select[name="user____0"]'));
    const superUsers = manifest().superUsers;

    expect(users.map((u) => u.value).sort()).toEqual(Object.keys(superUsers).sort());
    for (const user of users) expect(user.text).toBe(superUsers[user.value]);
    // "First Last (username)", sorted by last name (compared by first letter only: MySQL's
    // collation and JavaScript do not agree on accents and apostrophes)
    const initials = users.map((u) => u.text.replace(/ \([^)]*\)$/, '').split(' ').slice(1).join(' ')
        .normalize('NFD').replace(/[^A-Za-z]/g, '').charAt(0).toUpperCase());
    expect(initials).toEqual([...initials].sort());
    await snap(adminPage, 'user choices');
});

test('the queries to choose from are all Database Query Tool queries', async ({ adminPage }) => {
    const modal = await openConfigureDialog(adminPage);
    const queries = await choices(modal.locator('select[name="database_query_tool_queries____0"]'));
    const seeded = manifest().queries;

    expect(queries.map((q) => Number(q.value)).sort((a, b) => a - b)).toEqual(Object.values(seeded).sort((a, b) => a - b));
    for (const [title, qid] of Object.entries(seeded)) {
        expect(queries.find((q) => q.value === String(qid))?.text).toBe(`${title} (qid: ${qid})`);
    }
});

test('access can be given through the dialog', async ({ adminPage, snap }) => {
    await configureModule(adminPage, { enabled: false, users: [] });
    const modal = await openConfigureDialog(adminPage);
    await modal.locator('input[name="api_enabled"]').check();
    await modal.locator('select[name="user____0"]').selectOption('admin');
    await snap(adminPage, 'dialog filled in');
    await modal.locator('button.save').click();
    await expect(modal).toBeHidden({ timeout: 30000 });

    const settings = await getSystemSettings(adminPage);
    expect(settings.api_enabled).toBe(true);
    expect(settings.user).toEqual(['admin']);
});
