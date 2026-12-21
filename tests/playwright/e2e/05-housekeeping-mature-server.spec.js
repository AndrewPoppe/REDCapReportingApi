// @ts-check
/**
 * The Project Housekeeping report on a server that looks like a mature, long-lived REDCap
 * installation: ten thousand projects created over sixteen years, six thousand users,
 * roles, DAGs, API tokens, MLM, eConsent, mobile devices, thirty external modules, ... (see
 * tests/seed/seed-mature-server.php). The report is fetched once, the way a client fetches
 * it, and every column of every seeded project is compared with the row the seed script
 * worked out for it from the data it generated.
 */
const { test, expect } = require('../fixtures/test');
const { config } = require('../fixtures/config');
const { asAdmin, moduleUrl } = require('../fixtures/redcap');
const { callApi, configureModule, generateToken, manifest } = require('../fixtures/reportingApi');
const { compareColumns, describeMismatches } = require('../fixtures/housekeeping');

test.describe.configure({ mode: 'serial' });

/** @type {import('../fixtures/reportingApi').ApiResponse} */
let response;
/** @type {Map<string, Record<string, any>>} report rows by project_id */
let rows = new Map();

test.beforeAll(async ({ browser, playwright }) => {
    // Generous timeouts, so that a slow report fails the budget test below instead of this whole file
    test.setTimeout(20 * 60 * 1000);
    const token = await asAdmin(browser, async (page) => {
        await configureModule(page, { enabled: true, users: ['admin'] });
        return generateToken(page);
    });
    const request = await playwright.request.newContext();
    try {
        response = await callApi(request, { token, params: { report: 'project_housekeeping' }, timeout: 15 * 60 * 1000 });
    } finally {
        await request.dispose();
    }
    if (response.status === 200 && Array.isArray(response.json)) {
        rows = new Map(response.json.map((/** @type {any} */ row) => [String(row.project_id), row]));
    }
});

/** The seeded projects' expected rows */
const expected = () => manifest().projects;

/**
 * Compare columns for the projects of one of the seed's edge cases, which must be represented
 * well enough to mean something
 * @param {string} edgeCase name in the manifest's edgeCases
 * @param {string[]} columns
 * @param {number} [min] fewest projects to compare
 */
function expectEdgeCase(edgeCase, columns, min = 10) {
    const pids = new Set(manifest().edgeCases[edgeCase].map(String));
    const { compared, mismatches } = compareColumns(rows, expected(), columns, (pid) => pids.has(pid));
    expect(compared, `seeded projects of the edge case "${edgeCase}"`).toBeGreaterThanOrEqual(min);
    expect(mismatches, `${edgeCase}: ${describeMismatches(mismatches)}`).toEqual([]);
}

/** Joined length of a list in the manifest */
const joinedLength = (/** @type {string[]} */ list) => list.join(';').length;

test('the report is a JSON list with one row per project', async () => {
    expect(response.status, response.text.slice(0, 500)).toBe(200);
    expect(response.contentType).toContain('application/json');
    expect(Array.isArray(response.json)).toBe(true);
    expect(rows.size, 'project IDs repeat in the report').toBe(response.json.length);

    const seeded = manifest();
    const unknown = [...rows.keys()].filter((pid) => !(pid in seeded.projects) && Number(pid) >= seeded.summary.firstProjectId);
    expect(unknown, 'rows for projects that the seed did not create').toEqual([]);

    test.info().annotations.push({
        type: 'size',
        description: `${rows.size} rows, ${(response.text.length / 1048576).toFixed(1)} MB, ${response.seconds.toFixed(1)} s `
            + `for ${seeded.tableCounts.redcap_projects} projects, ${seeded.tableCounts.redcap_user_information} users, `
            + `${seeded.tableCounts.redcap_user_rights} user rights rows`,
    });
});

test('every project on the server is in the report', async () => {
    const seeded = manifest();
    const missing = Object.keys(seeded.projects).filter((pid) => !rows.has(pid));
    expect(missing, `${missing.length} seeded projects are missing from the report`).toEqual([]);
});

test('project details', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), [
        'project_name', 'project_online', 'project_status', 'project_created_on', 'project_created_by',
        'project_irb_number', 'project_phostid',
    ]);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('titles in many scripts, with quotes and markup, come through unchanged', async () => {
    const unusual = new Set(manifest().edgeCases.unusualTitle.map(String));
    const { compared, mismatches } = compareColumns(rows, expected(), ['project_name'], (pid) => unusual.has(pid));
    expect(compared).toBeGreaterThan(10);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('user lists, with role rights taking precedence over the users\' own', async () => {
    // Lists longer than MySQL's default GROUP_CONCAT limit are the next test
    const fits = (/** @type {string} */ _pid, /** @type {any} */ row) =>
        joinedLength(row.project_users) <= 1024 && joinedLength(row.project_design) <= 1024 && joinedLength(row.project_userrights) <= 1024;
    const { compared, mismatches } = compareColumns(rows, expected(), ['project_users', 'project_design', 'project_userrights'], fits);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);

    const withRoles = new Set(manifest().edgeCases.roleOverridesOwnRights.map(String));
    expect([...withRoles].filter((pid) => rows.has(pid)).length, 'projects where roles override the users\' own rights').toBeGreaterThan(100);
});

test('long user lists are complete', async () => {
    const long = (/** @type {string} */ _pid, /** @type {any} */ row) =>
        joinedLength(row.project_users) > 1024 || joinedLength(row.project_design) > 1024 || joinedLength(row.project_userrights) > 1024;
    const { compared, mismatches } = compareColumns(rows, expected(), ['project_users', 'project_design', 'project_userrights'], long);
    expect(compared).toBeGreaterThan(10);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('features count only when they are in use', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), [
        'surveys', 'econsent', 'mosio', 'twilio', 'cdis', 'mycap', 'mobile', 'mlm', 'api',
    ]);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('PI, notes, purpose and research types', async () => {
    const columns = ['pifname', 'pilname', 'piemail', 'projectnotes', 'purpose', 'purpose_oth'];
    for (let type = 0; type <= 7; type++) columns.push(`researchtype___${type}`);
    const { compared, mismatches } = compareColumns(rows, expected(), columns);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('enabled external modules', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['enabled_external_modules']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('em is set for projects with modules switched on in the project', async () => {
    const projectLevel = Object.fromEntries(Object.entries(expected()).map(([pid, row]) => [pid, { em: row.em_project_level }]));
    const { mismatches } = compareColumns(rows, projectLevel, ['em']);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('em agrees with enabled_external_modules', async () => {
    const { mismatches } = compareColumns(rows, expected(), ['em']);
    const defaultsOnly = new Set(manifest().edgeCases.defaultModulesOnly.map(String));
    test.fixme(
        mismatches.length > 0 && mismatches.every((m) => defaultsOnly.has(m.pid)),
        'Module bug: REDCapReportingAPI.php:406-419 (getProjectsReport) sets em only for modules switched on in the project itself, while '
        + 'enabled_external_modules (and the README: "Whether the project has any External Modules enabled") also counts '
        + `modules enabled on all projects by default. ${mismatches.length} projects have em = 0 and modules in enabled_external_modules.`
    );
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('record counts', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['records'], (_pid, row) => row.records_cached);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('record counts of projects whose cached count was purged', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['records'], (_pid, row) => !row.records_cached);
    expect(compared).toBeGreaterThan(100);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('the seed knows the expected value of every column the report returns', async () => {
    // So that a new column cannot go untested on the seeded server
    const known = Object.keys(Object.values(expected())[0]);
    const unknown = Object.keys(response.json[0]).filter((column) => !known.includes(column));
    expect(unknown, 'report columns without an expected value in the seed manifest').toEqual([]);
});

test('instruments and fields', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['field_count', 'instrument_count']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    // Only "<instrument>_complete" is a status field; another field whose name ends in _complete counts
    expectEdgeCase('fieldNamedLikeStatusField', ['field_count']);
});

test('arms, events and longitudinal mode', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['arm_count', 'event_count', 'longitudinal']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    expect(Object.values(expected()).filter((row) => row.longitudinal === '1').length, 'longitudinal projects').toBeGreaterThan(100);
    // Longitudinal mode with a single event, and events left over after longitudinal mode was switched off
    expectEdgeCase('longitudinalOneEvent', ['event_count', 'longitudinal']);
    expectEdgeCase('eventsNotLongitudinal', ['event_count', 'longitudinal']);
});

test('repeating instruments and events', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['repeating_instruments', 'repeating_events']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    expect(Object.values(expected()).filter((row) => row.repeating_instruments !== '0').length, 'projects with repeating instruments').toBeGreaterThan(100);
    expectEdgeCase('repeatingEvents', ['repeating_instruments', 'repeating_events']);
});

test('data access groups', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['dags']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    expect(Object.values(expected()).filter((row) => row.dags !== '0').length, 'projects with DAGs').toBeGreaterThan(100);
});

test('only active alerts count', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['alerts']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    expectEdgeCase('deactivatedAlerts', ['alerts']);
});

test('files count until REDCap removes them from the server', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['file_count', 'file_bytes']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    // Deleted by a user but still on the server (they count), and already removed (they don't)
    expectEdgeCase('filesAwaitingRemoval', ['file_count', 'file_bytes']);
    expectEdgeCase('filesRemoved', ['file_count', 'file_bytes']);
});

test('randomization counts only with an allocation table for the project\'s current status', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['randomization']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    expectEdgeCase('randomizationInUse', ['randomization']);
    // Switched on without an allocation table for the current status, switched on without a
    // model, and a model with randomization switched off
    expectEdgeCase('randomizationWrongTable', ['randomization'], 5);
    expectEdgeCase('randomizationNoModel', ['randomization'], 5);
    expectEdgeCase('randomizationOff', ['randomization'], 5);
});

test('data quality, double data entry, Data Mart and statistics settings', async () => {
    const columns = ['data_resolution_workflow', 'double_data_entry', 'datamart', 'count_project'];
    const { compared, mismatches } = compareColumns(rows, expected(), columns);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    for (const column of columns) {
        expect(Object.values(expected()).filter((row) => row[column] === '1').length, `projects with ${column} = 1`).toBeGreaterThan(5);
        expect(Object.values(expected()).filter((row) => row[column] === '0').length, `projects with ${column} = 0`).toBeGreaterThan(5);
    }
});

test('external modules enabled on the project itself', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['external_module_count']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    // Neither modules enabled on all projects by default, nor modules disabled system-wide, count
    expectEdgeCase('defaultModulesOnly', ['external_module_count']);
    expectEdgeCase('moduleDisabledSystemWide', ['external_module_count']);
    expectEdgeCase('moduleOverriddenOff', ['external_module_count']);
});

test('who requested the project', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['project_requested_by']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    expect(Object.values(expected()).filter((row) => row.project_requested_by !== null).length, 'projects created by request').toBeGreaterThan(1000);
    // The requester's account was deleted since; the first of several requests counts;
    // other kinds of To-Do List requests don't count
    expectEdgeCase('requestedByDeletedUser', ['project_requested_by']);
    expectEdgeCase('laterRequests', ['project_requested_by']);
    expectEdgeCase('otherTodoRequests', ['project_requested_by']);
});

test('last activity and lifecycle dates', async () => {
    const { compared, mismatches } = compareColumns(rows, expected(), ['last_activity', 'production_time', 'completed_time', 'date_deleted']);
    expect(compared).toBeGreaterThan(1000);
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
    expectEdgeCase('neverLogged', ['last_activity']);
    expectEdgeCase('completed', ['completed_time', 'project_status']);
    expectEdgeCase('deleted', ['date_deleted', 'project_status']);
});

test('the report is fast enough for a server this size', async () => {
    const budget = config.reportBudgetSeconds;
    expect(response.seconds).toBeLessThan(budget);
});

test('the Control Center page documents the fields the report returns', async ({ adminPage }) => {
    await adminPage.goto(moduleUrl('api-config'));
    const documented = (await adminPage.locator('#api_project_housekeeping th[scope="row"]').allTextContents()).map((t) => t.trim()).sort();
    const returned = Object.keys(response.json[0]).sort();
    const onlyDocumented = documented.filter((f) => !returned.includes(f));
    const onlyReturned = returned.filter((f) => !documented.includes(f));
    expect({ onlyDocumented, onlyReturned }).toEqual({ onlyDocumented: [], onlyReturned: [] });
});
