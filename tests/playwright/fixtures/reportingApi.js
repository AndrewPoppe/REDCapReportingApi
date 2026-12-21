// @ts-check
/**
 * Helpers for the REDCap Reporting API module: its settings, its Control Center page, its
 * HTTP API, and the manifest of the seeded "mature server" data.
 */
const fs = require('fs');
const { config } = require('./config');
const { moduleUrl, saveSystemSettings } = require('./redcap');

/**
 * URL of the module's API (what the Control Center page shows as the "Base url"),
 * with optional report/query parameters.
 * @param {Record<string, string>} [params] e.g. { report: 'project_housekeeping' }
 */
function apiUrl(params = {}) {
    const query = new URLSearchParams({ type: 'module', prefix: config.modulePrefix, page: 'api' });
    let url = `${config.redcapUrl}/api/?${query.toString()}&NOAUTH`;
    for (const [key, value] of Object.entries(params)) url += `&${encodeURIComponent(key)}=${encodeURIComponent(value)}`;
    return url;
}

/**
 * @typedef {Object} ApiResponse
 * @property {number} status
 * @property {string} contentType
 * @property {string} text   raw body
 * @property {any} json      parsed body, or undefined when it is not JSON
 * @property {number} seconds time until the whole body had arrived
 */

/**
 * Call the module's API the way a client does: a GET with the token in an
 * "Authorization: Bearer" header.
 * @param {import('@playwright/test').APIRequestContext} request a context without a REDCap login
 * @param {Object} options
 * @param {string|null} [options.token] sent as "Bearer <token>"; null sends no Authorization header
 * @param {Record<string, string>} [options.params] report / query parameters
 * @param {Record<string, string>} [options.headers] extra or replacement headers
 * @param {number} [options.timeout] milliseconds (default 60 s)
 * @returns {Promise<ApiResponse>}
 */
async function callApi(request, { token = null, params = {}, headers = {}, timeout = 60000 }) {
    /** @type {Record<string, string>} */
    const allHeaders = { ...headers };
    if (token !== null && !('Authorization' in headers)) allHeaders.Authorization = `Bearer ${token}`;
    const started = Date.now();
    const response = await request.get(apiUrl(params), { headers: allHeaders, timeout, failOnStatusCode: false });
    const text = await response.text();
    const seconds = (Date.now() - started) / 1000;
    let json;
    try {
        json = JSON.parse(text);
    } catch (error) {
        json = undefined;
    }
    return { status: response.status(), contentType: response.headers()['content-type'] || '', text, json, seconds };
}

/**
 * Set the module's system settings. Settings that are not given are set to "off/empty", so
 * that every spec starts from a known state, whatever the spec before it did.
 * @param {import('@playwright/test').Page} page logged in as an administrator
 * @param {Object} settings
 * @param {boolean} [settings.enabled] "Enable REDCap Reporting API"
 * @param {string[]} [settings.users] users who may use the API
 * @param {boolean} [settings.queriesEnabled] "Enable fetching Database Query Tool queries"
 * @param {(number|string)[]} [settings.queries] qids of the queries that may be fetched
 */
async function configureModule(page, { enabled = false, users = [], queriesEnabled = false, queries = [] }) {
    await saveSystemSettings(page, {
        api_enabled: enabled,
        user: users.length ? users : [null],
        database_query_tool_queries_enabled: queriesEnabled,
        database_query_tool_queries: queries.length ? queries.map(String) : [null],
    });
}

/**
 * Generate (or regenerate) the logged-in user's API token with the button on the module's
 * Control Center page, and return the token the page shows.
 * @param {import('@playwright/test').Page} page logged in as an allowed user
 * @returns {Promise<string>}
 */
async function generateToken(page) {
    await page.goto(moduleUrl('api-config'));
    await page.locator('#generate-token').click();
    const token = page.locator('#api-token');
    await token.waitFor({ state: 'visible' });
    const value = (await token.textContent() || '').trim();
    if (!/^[0-9A-F]{32}$/.test(value)) throw new Error(`The page showed "${value}" as the new API token`);
    return value;
}

/** @type {any} */
let manifestCache = null;

/**
 * The manifest written by tests/seed/seed-mature-server.php: the expected Project Housekeeping
 * row of every seeded project, plus lists of edge-case projects and the seeded query IDs.
 * @returns {{summary: any, baseUrl: string, projectsBefore: number, tableCounts: Record<string, number>,
 *   queries: Record<string, number>, edgeCases: Record<string, number[]>, projects: Record<string, Record<string, any>>}}
 */
function manifest() {
    if (!manifestCache) {
        if (!fs.existsSync(config.manifestPath)) {
            throw new Error(`No seed manifest at ${config.manifestPath}. Seed the server first (see tests/README.md).`);
        }
        manifestCache = JSON.parse(fs.readFileSync(config.manifestPath, 'utf8'));
    }
    return manifestCache;
}

module.exports = { apiUrl, callApi, configureModule, generateToken, manifest };
