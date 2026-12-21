// @ts-check
/**
 * Fetching Database Query Tool queries on the seeded server: the administrators' saved
 * queries (tests/seed/seed-mature-server.php) run against ten thousand projects.
 */
const { test, expect } = require('../fixtures/test');
const { asAdmin } = require('../fixtures/redcap');
const { callApi, configureModule, generateToken, manifest } = require('../fixtures/reportingApi');

test.describe.configure({ mode: 'serial' });

/** @type {string} */
let token = '';

/** @param {string} title */
const qid = (title) => String(manifest().queries[title]);

test.beforeAll(async ({ browser }) => {
    await asAdmin(browser, async (page) => {
        await configureModule(page, { enabled: true, users: ['admin'], queriesEnabled: true, queries: Object.values(manifest().queries) });
        token = await generateToken(page);
    });
});

test('a query returns its rows and its SQL', async ({ request }) => {
    const response = await callApi(request, { token, params: { query: qid('Total number of projects') } });
    expect(response.status).toBe(200);
    expect(response.json.query).toBe('SELECT COUNT(*) AS projects FROM redcap_projects');
    const seeded = manifest();
    expect(response.json.data).toEqual([{ projects: String(seeded.projectsBefore + seeded.summary.projects) }]);
});

test('grouped results add up', async ({ request }) => {
    const total = Number((await callApi(request, { token, params: { query: qid('Total number of projects') } })).json.data[0].projects);
    const byStatus = (await callApi(request, { token, params: { query: qid('Projects by status') } })).json.data;
    expect(byStatus.map((/** @type {any} */ r) => r.status)).toEqual(['0', '1', '2']);
    expect(byStatus.reduce((/** @type {number} */ sum, /** @type {any} */ r) => sum + Number(r.projects), 0)).toBe(total);
});

test('a query with thousands of rows', async ({ request }) => {
    const response = await callApi(request, { token, params: { query: qid('Production projects with PI') } });
    expect(response.status).toBe(200);
    expect(response.json.data.length).toBeGreaterThan(2000);
    expect(Object.keys(response.json.data[0])).toEqual(['project_id', 'app_title', 'project_pi_firstname', 'project_pi_lastname']);
    test.info().annotations.push({ type: 'size', description: `${response.json.data.length} rows, ${response.text.length} bytes in ${response.seconds.toFixed(1)} s` });
});

test('the administrators query lists the administrators', async ({ request }) => {
    const response = await callApi(request, { token, params: { query: qid('Administrators') } });
    expect(response.json.data.map((/** @type {any} */ r) => r.username).sort()).toEqual(Object.keys(manifest().superUsers).sort());
});

test('a query written in lowercase runs', async ({ request }) => {
    const response = await callApi(request, { token, params: { query: qid('Lowercase query') } });
    expect(response.status).toBe(200);
    expect(response.json.data).toHaveLength(5);
});

test('a query that fails returns the database error', async ({ request }) => {
    const response = await callApi(request, { token, params: { query: qid('Broken query') } });
    expect(response.status).toBe(500);
    expect(response.json.error).toContain('nonexistent_column');
});

test('a query with a comment on its first line runs', async ({ request }) => {
    const response = await callApi(request, { token, params: { query: qid('Query with a header comment') } });
    test.fixme(
        response.status === 400 && response.json?.error === 'Invalid query',
        'Module bug: REDCapReportingAPI.php:598 (cleanQuery) leaves the line break of a removed comment line, so the '
        + '"starts with SELECT" check refuses a query whose first line is a comment.'
    );
    expect(response.status).toBe(200);
    expect(response.json.data).toHaveLength(10);
});
