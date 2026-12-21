// @ts-check
const { test, expect } = require('../fixtures/test');
const { config } = require('../fixtures/config');
const { versionUrl, moduleUrl } = require('../fixtures/redcap');
const { configureModule } = require('../fixtures/reportingApi');

test.describe('smoke', () => {
    test('the module is enabled system-wide', async ({ adminPage, snap }) => {
        await adminPage.goto(versionUrl('ExternalModules/manager/control_center.php'));
        await expect(adminPage.locator(`#external-modules-enabled tr[data-module="${config.modulePrefix}"]`)).toBeVisible();
        await snap(adminPage, 'module enabled');
    });

    test('the Control Center page opens for an allowed administrator', async ({ adminPage, snap }) => {
        await configureModule(adminPage, { enabled: true, users: ['admin'] });
        await adminPage.goto(moduleUrl('api-config'));
        await expect(adminPage.getByRole('heading', { name: 'REDCap Reporting API' })).toBeVisible();
        await snap(adminPage, 'api config page');
    });
});
