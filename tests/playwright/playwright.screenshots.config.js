// @ts-check
const { defineConfig, devices } = require('@playwright/test');
const { config } = require('./fixtures/config');

/**
 * Takes the screenshots in the README (docs/screenshots). It is not part of the test run:
 *   npm run screenshots
 * It needs the same seeded server as the end-to-end tests (see tests/README.md).
 */
module.exports = defineConfig({
    testDir: './screenshots',
    testMatch: '*.screenshots.js',
    globalSetup: require.resolve('./global-setup'),
    fullyParallel: false,
    workers: 1,
    forbidOnly: !!process.env.CI,
    timeout: 120000,
    expect: { timeout: 15000 },
    outputDir: `${config.outputDir}-screenshots`,
    reporter: [['list']],
    use: {
        ...devices['Desktop Chrome'],
        // A fixed size and scale, so that the images only change when the pages do
        viewport: { width: 1280, height: 900 },
        deviceScaleFactor: 1,
        timezoneId: 'UTC',
        locale: 'en-US',
        colorScheme: 'light',
        actionTimeout: 20000,
        navigationTimeout: 45000,
        screenshot: 'off',
        video: 'off',
        trace: 'retain-on-failure',
    },
    projects: [
        { name: 'chromium' },
    ],
});
