// @ts-check
/**
 * Test configuration. Everything that differs between environments comes from
 * environment variables, so nothing in this file has to be edited to run the suite
 * locally or in GitHub Actions.
 *
 *   REDCAP_URL      Base URL of the REDCap webroot            (default http://localhost)
 *   REDCAP_VERSION  REDCap version, e.g. 17.6.7. When it is not set, global-setup.js
 *                   reads it from the REDCap home page.
 *   MODULE_PREFIX   External module prefix                    (default redcap_reporting_api)
 *   SEED_MANIFEST   The JSON file written by tests/seed/seed-mature-server.php
 *                                                              (default .seed/manifest.json)
 *   REPORT_BUDGET_SECONDS  How long the Project Housekeeping report may take on the seeded
 *                   server                                    (default 30)
 *   RUN_NAME        Optional label. When set, login states, test results and the report go
 *                   to ".auth-<label>", "test-results-<label>" and "playwright-report-<label>",
 *                   so that runs against different REDCap servers can go on at the same time.
 */
const path = require('path');

const trimSlash = (/** @type {string} */ s) => s.replace(/\/+$/, '');

const runSuffix = process.env.RUN_NAME ? `-${process.env.RUN_NAME.replace(/[^a-z0-9_.-]/gi, '_')}` : '';

const config = {
    redcapUrl: trimSlash(process.env.REDCAP_URL || 'http://localhost'),
    redcapVersion: (process.env.REDCAP_VERSION || '').replace(/^redcap_v/, ''),
    modulePrefix: process.env.MODULE_PREFIX || 'redcap_reporting_api',
    manifestPath: path.resolve(__dirname, '..', process.env.SEED_MANIFEST || '.seed/manifest.json'),
    reportBudgetSeconds: Number(process.env.REPORT_BUDGET_SECONDS || 30),

    /** Where global-setup.js keeps login states */
    authDir: path.join(__dirname, '..', `.auth${runSuffix}`),
    outputDir: `test-results${runSuffix}`,
    reportDir: `playwright-report${runSuffix}`,

    /** REDCap users created by the redcap-docker testing container (admin is the only administrator) */
    users: {
        admin: { username: 'admin', password: 'password' },
        alice: { username: 'alice', password: 'password' },
    },
};

module.exports = { config };
