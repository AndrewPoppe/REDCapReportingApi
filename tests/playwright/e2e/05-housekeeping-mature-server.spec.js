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
    // On a server this size the report takes a while (see the budget test below)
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
    // The known bug leaves out projects in which nobody holds User Rights or Design (or that have no users)
    const explained = new Set([...seeded.edgeCases.orphaned, ...seeded.edgeCases.noUserRightsHolder, ...seeded.edgeCases.noDesignHolder].map(String));
    const unexplained = missing.filter((pid) => !explained.has(pid));
    test.fixme(
        missing.length > 0 && unexplained.length === 0,
        `Module bug: REDCapReportingAPI.php:403-404 (getProjectsReport) keeps only projects where someone holds User Rights `
        + `and someone holds Project Design, although the README says the report lists all projects. ${missing.length} of `
        + `${Object.keys(seeded.projects).length} seeded projects are missing (${seeded.edgeCases.orphaned.length} without users, `
        + `${seeded.edgeCases.noUserRightsHolder.length} without a User Rights holder, ${seeded.edgeCases.noDesignHolder.length} `
        + 'without a Design holder).'
    );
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
    const truncated = mismatches.every((m) => String(rows.get(m.pid)?.[m.column] ?? '').length <= 1024);
    test.fixme(
        mismatches.length > 0 && truncated,
        'Module bug: REDCapReportingAPI.php:292-294 builds the user lists with GROUP_CONCAT, which MySQL cuts off at '
        + 'group_concat_max_len (1024 bytes by default; REDCap does not raise it), so the lists of large projects are '
        + `silently truncated: ${describeMismatches(mismatches, 3)}`
    );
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
        'Module bug: REDCapReportingAPI.php:411-423 sets em only for modules switched on in the project itself, while '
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
    test.fixme(
        mismatches.length > 0 && mismatches.every((m) => m.actual === null),
        'Module bug: REDCapReportingAPI.php:306 reads record counts only from redcap_record_counts, a cache that REDCap\'s '
        + `cron empties for recently active projects, so ${mismatches.length} projects get records = null.`
    );
    expect(mismatches, describeMismatches(mismatches)).toEqual([]);
});

test('the report is fast enough for a server this size', async () => {
    const budget = config.reportBudgetSeconds;
    test.fixme(
        response.seconds > budget,
        `Module bug: the report took ${response.seconds.toFixed(0)} s (budget ${budget} s). REDCapReportingAPI.php:347-372 `
        + 'joins redcap_user_rights three times per project (all users x User Rights holders x Design holders) before '
        + `grouping; on the seeded server that is about ${Math.round(manifest().tableCounts.redcap_user_rights / 1000)} thousand `
        + 'user rights rows multiplied into millions of rows, most of them from the few projects with hundreds of users.'
    );
    expect(response.seconds).toBeLessThan(budget);
});

test('the Control Center page documents the fields the report returns', async ({ adminPage }) => {
    await adminPage.goto(moduleUrl('api-config'));
    const documented = (await adminPage.locator('#api_project_housekeeping th[scope="row"]').allTextContents()).map((t) => t.trim()).sort();
    const returned = Object.keys(response.json[0]).sort();
    const onlyDocumented = documented.filter((f) => !returned.includes(f));
    const onlyReturned = returned.filter((f) => !documented.includes(f));
    test.fixme(
        JSON.stringify(onlyDocumented) === JSON.stringify(['online_offline', 'status'])
            && JSON.stringify(onlyReturned) === JSON.stringify(['project_online', 'project_status']),
        'Module bug: the Control Center page (api-config.php) and the README document the fields "status" and '
        + '"online_offline", but the report returns them as "project_status" and "project_online".'
    );
    expect({ onlyDocumented, onlyReturned }).toEqual({ onlyDocumented: [], onlyReturned: [] });
});
