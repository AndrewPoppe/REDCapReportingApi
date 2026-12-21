// @ts-check
/**
 * Helpers for REDCap itself: logging in, URLs, and enabling/configuring the external module.
 * (Taken from the REDCap-PRO test suite, trimmed to what this module needs.)
 */
const path = require('path');
const { config } = require('./config');

/** REDCap version (e.g. "17.6.7"); global-setup.js fills in REDCAP_VERSION when it was not given */
function redcapVersion() {
    const version = (process.env.REDCAP_VERSION || config.redcapVersion).replace(/^redcap_v/, '');
    if (!version) throw new Error('REDCAP_VERSION is not known yet: global-setup.js has not run');
    return version;
}

/**
 * Absolute URL of a file in the REDCap version directory
 * @param {string} [relativePath] e.g. "ControlCenter/index.php"
 */
function versionUrl(relativePath = '') {
    return `${config.redcapUrl}/redcap_v${redcapVersion()}/${relativePath.replace(/^\//, '')}`;
}

/**
 * Absolute URL of a page of this module (a Control Center page when no pid is given).
 * @param {string} page module page without extension, e.g. "api-config"
 * @param {Record<string, string|number>} [params] extra query parameters
 */
function moduleUrl(page, params = {}) {
    const query = new URLSearchParams({ prefix: config.modulePrefix, page });
    for (const [key, value] of Object.entries(params)) query.set(key, String(value));
    return `${config.redcapUrl}/redcap_v${redcapVersion()}/ExternalModules/?${query.toString()}`;
}

/** Path of the saved browser login state of a REDCap user (written by global-setup.js) */
function storageStatePath(/** @type {string} */ username) {
    return path.join(config.authDir, `${username}.json`);
}

/**
 * Log in to REDCap through the login form.
 * @param {import('@playwright/test').Page} page
 * @param {string} username
 * @param {string} password
 */
async function login(page, username, password) {
    await page.goto(`${config.redcapUrl}/`);
    await page.locator('#username').fill(username);
    await page.locator('#password').fill(password);
    await page.locator('#login_btn').click();
    await page.locator('#username-reference, a[href*="logout=1"]').first().waitFor({ state: 'attached', timeout: 30000 });
}

/**
 * Open a browser context with a REDCap user's saved login state (see global-setup.js).
 * If the saved session has expired, the user is logged in again and the new state is saved.
 * @param {import('@playwright/test').Browser} browser
 * @param {string} username
 * @returns {Promise<import('@playwright/test').BrowserContext>}
 */
async function loggedInContext(browser, username) {
    const context = await browser.newContext({ storageState: storageStatePath(username) });
    const home = await context.request.get(`${config.redcapUrl}/`);
    if (/id=['"]username['"]/.test(await home.text())) {
        const user = Object.values(config.users).find((u) => u.username === username);
        if (!user) throw new Error(`No password known for REDCap user ${username}`);
        const page = await context.newPage();
        await login(page, user.username, user.password);
        await page.close();
        await context.storageState({ path: storageStatePath(username) });
    }
    return context;
}

/**
 * Run a callback with a page logged in as the administrator, in a context of its own
 * that is closed afterwards. For beforeAll/afterAll hooks, where adminPage is not available.
 * @template T
 * @param {import('@playwright/test').Browser} browser
 * @param {(page: import('@playwright/test').Page) => Promise<T>} run
 * @returns {Promise<T>}
 */
async function asAdmin(browser, run) {
    const context = await loggedInContext(browser, config.users.admin.username);
    try {
        return await run(await context.newPage());
    } finally {
        await context.close();
    }
}

/**
 * REDCap's CSRF token for the page that is currently loaded.
 * @param {import('@playwright/test').Page} page
 * @returns {Promise<string>}
 */
async function csrfToken(page) {
    const token = await page.evaluate(() => /** @type {any} */(window).redcap_csrf_token);
    if (!token) throw new Error(`No redcap_csrf_token on ${page.url()}`);
    return token;
}

/**
 * Enable the module for the whole system in Control Center > External Modules > Manage.
 * Does nothing when it is already enabled.
 * @param {import('@playwright/test').Page} page logged in as an administrator
 */
async function enableModuleSystemWide(page) {
    await page.goto(versionUrl('ExternalModules/manager/control_center.php'));
    const enabledRow = page.locator(`#external-modules-enabled tr[data-module="${config.modulePrefix}"]`);
    await page.locator('#external-modules-enable-modules-button').waitFor({ state: 'visible' });
    if (await enabledRow.isVisible()) return;

    await page.locator('#external-modules-enable-modules-button').click();
    const enableButton = page.locator(`#external-modules-disabled-table tr[data-module="${config.modulePrefix}"] button.enable-button`);
    await enableButton.waitFor({ state: 'visible', timeout: 30000 });
    await enableButton.click();
    const confirmButton = page.locator('#external-modules-enable-modal .modal-footer button.enable-button');
    await confirmButton.waitFor({ state: 'visible' });
    await confirmButton.click();
    await enabledRow.waitFor({ state: 'visible', timeout: 60000 });
}

/**
 * Save the module's system settings the way the External Modules "Configure" dialog does,
 * without driving the dialog. Only the given keys change.
 * @param {import('@playwright/test').Page} page logged in as an administrator
 * @param {Record<string, any>} settings setting key -> value (checkboxes: true/false, repeatable: arrays)
 */
async function saveSystemSettings(page, settings) {
    // The CSRF token is taken from a Control Center page of the same login, opened in a tab
    // of its own, so that the caller's page stays where it is
    const managerPage = await page.context().newPage();
    let response;
    let text;
    try {
        await managerPage.goto(versionUrl('ExternalModules/manager/control_center.php'));
        response = await managerPage.request.post(
            versionUrl(`ExternalModules/manager/ajax/save-settings.php?pid=&moduleDirectoryPrefix=${config.modulePrefix}`),
            { form: { settings: JSON.stringify(settings), redcap_csrf_token: await csrfToken(managerPage) } }
        );
        text = await response.text();
    } finally {
        await managerPage.close();
    }
    let status;
    try {
        status = JSON.parse(text).status;
    } catch (error) {
        status = null;
    }
    if (status !== 'success') {
        throw new Error(`Saving module settings ${JSON.stringify(settings)} failed (${response.status()}): ${text.slice(0, 500)}`);
    }
}

/**
 * Read the module's saved system settings as the External Modules "Configure" dialog sees them.
 * @param {import('@playwright/test').Page} page logged in as an administrator
 * @returns {Promise<Record<string, any>>} setting key -> value
 */
async function getSystemSettings(page) {
    if (!/\/redcap_v/.test(page.url())) {
        await page.goto(versionUrl('ExternalModules/manager/control_center.php'));
    }
    const response = await page.request.get(versionUrl('ExternalModules/manager/ajax/get-settings.php'), {
        params: { moduleDirectoryPrefix: config.modulePrefix },
    });
    const body = JSON.parse(await response.text());
    if (body.status !== 'success') throw new Error(`Reading module settings failed: ${JSON.stringify(body).slice(0, 500)}`);
    /** @type {Record<string, any>} */
    const result = {};
    for (const [key, entry] of Object.entries(body.settings || {})) {
        result[key] = /** @type {any} */ (entry).value;
    }
    return result;
}

module.exports = {
    redcapVersion,
    versionUrl,
    moduleUrl,
    storageStatePath,
    login,
    loggedInContext,
    asAdmin,
    csrfToken,
    enableModuleSystemWide,
    saveSystemSettings,
    getSystemSettings,
};
