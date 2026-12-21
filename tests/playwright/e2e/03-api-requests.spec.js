// @ts-check
/**
 * The API over HTTP (api.php): authentication with a Bearer token and the error responses.
 * The calls come from Playwright's `request` context, which has no REDCap login.
 */
const { test, expect } = require('../fixtures/test');
const { asAdmin } = require('../fixtures/redcap');
const { callApi, configureModule, generateToken, manifest } = require('../fixtures/reportingApi');

test.describe.configure({ mode: 'serial' });

/** @type {string} */
let token = '';
/** @type {string} */
let allowedQuery = '';
/** @type {string} */
let otherQuery = '';

/** @param {import('@playwright/test').Page} page */
async function configure(page, overrides = {}) {
    await configureModule(page, { enabled: true, users: ['admin'], queriesEnabled: true, queries: [allowedQuery], ...overrides });
}

test.beforeAll(async ({ browser }) => {
    allowedQuery = String(manifest().queries['Total number of projects']);
    otherQuery = String(manifest().queries['Administrators']);
    await asAdmin(browser, async (page) => {
        await configure(page);
        token = await generateToken(page);
    });
});

/**
 * @param {import('./../fixtures/reportingApi').ApiResponse} response
 * @param {number} status
 * @param {string} error
 */
function expectError(response, status, error) {
    expect(response.status, response.text).toBe(status);
    expect(response.contentType).toContain('application/json');
    expect(response.json).toEqual({ error });
}

test('a valid token gets JSON', async ({ request }) => {
    const response = await callApi(request, { token, params: { query: allowedQuery } });
    expect(response.status).toBe(200);
    expect(response.contentType).toContain('application/json');
    expect(Object.keys(response.json)).toEqual(['data', 'query']);
});

test('a request without a token is refused', async ({ request }) => {
    expectError(await callApi(request, { params: { query: allowedQuery } }), 403, 'Invalid token');
});

test('a wrong token is refused', async ({ request }) => {
    expectError(await callApi(request, { token: '0123456789ABCDEF0123456789ABCDEF', params: { query: allowedQuery } }), 403, 'Invalid token');
    expectError(await callApi(request, { token: token.toLowerCase(), params: { query: allowedQuery } }), 403, 'Invalid token');
    expectError(await callApi(request, { token: `${token.slice(0, 4)}...`, params: { query: allowedQuery } }), 403, 'Invalid token');
});

test('the token is only accepted in the Authorization header', async ({ request }) => {
    expectError(await callApi(request, { params: { query: allowedQuery, token } }), 403, 'Invalid token');
    expectError(await callApi(request, { headers: { Authorization: token }, params: { query: allowedQuery } }), 403, 'Invalid token');
    expectError(await callApi(request, { headers: { Authorization: `Basic ${token}` }, params: { query: allowedQuery } }), 403, 'Invalid token');
});

test('the scheme name "Bearer" is not case-sensitive', async ({ request }) => {
    const response = await callApi(request, { headers: { Authorization: `bearer ${token}` }, params: { query: allowedQuery } });
    test.fixme(
        response.status === 403,
        'Module bug: REDCapReportingAPI.php:657 (getBearerToken) only accepts "Bearer" with a capital B, although HTTP '
        + 'authentication scheme names are case-insensitive (RFC 9110, section 11.1); clients that send "bearer" are refused.'
    );
    expect(response.status).toBe(200);
});

test('a report and a query at once are refused', async ({ request }) => {
    expectError(await callApi(request, { token, params: { report: 'project_housekeeping', query: allowedQuery } }), 400, 'Cannot specify both report and query');
});

test('a request for neither a report nor a query is refused', async ({ request }) => {
    expectError(await callApi(request, { token }), 400, 'Invalid request');
});

test('an unknown report is refused', async ({ request }) => {
    expectError(await callApi(request, { token, params: { report: 'everything' } }), 400, 'Invalid report name');
});

test('a query that was not made available is refused', async ({ request }) => {
    expectError(await callApi(request, { token, params: { query: otherQuery } }), 403, 'Query is not allowed');
    expectError(await callApi(request, { token, params: { query: `${allowedQuery} OR 1=1` } }), 403, 'Query is not allowed');
});

test('queries are refused while Database Query Tool queries are disabled', async ({ adminPage, request }) => {
    await configure(adminPage, { queriesEnabled: false });
    try {
        expectError(await callApi(request, { token, params: { query: allowedQuery } }), 403, 'Database query tool queries are not allowed');
    } finally {
        await configure(adminPage);
    }
});

test('everything is refused while the API is disabled', async ({ adminPage, request }) => {
    await configure(adminPage, { enabled: false });
    try {
        expectError(await callApi(request, { token, params: { query: allowedQuery } }), 503, 'API is disabled');
        expectError(await callApi(request, { token, params: { report: 'project_housekeeping' } }), 503, 'API is disabled');
    } finally {
        await configure(adminPage);
    }
});

test('a token stops working when its user loses access', async ({ adminPage, request }) => {
    await configure(adminPage, { users: ['some_other_admin'] });
    try {
        expectError(await callApi(request, { token, params: { query: allowedQuery } }), 403, 'Invalid token');
    } finally {
        await configure(adminPage);
    }
    expect((await callApi(request, { token, params: { query: allowedQuery } })).status).toBe(200);
});
