// @ts-check
/**
 * The screenshots in the README. Run with `npm run screenshots` (playwright.screenshots.config.js)
 * against the seeded test server; the images go to docs/screenshots at the top of the repository,
 * or to SCREENSHOT_DIR when it is set.
 *
 * The images should only change when the pages do, so the viewport is fixed, the API token the
 * page shows is replaced with a made-up one, and the queries offered are always the same seeded ones.
 */
const fs = require('fs');
const path = require('path');
const { test, expect } = require('../fixtures/test');
const { config } = require('../fixtures/config');
const { moduleUrl, versionUrl, asAdmin } = require('../fixtures/redcap');
const { configureModule, manifest } = require('../fixtures/reportingApi');

const outDir = path.resolve(process.env.SCREENSHOT_DIR || path.join(__dirname, '..', '..', '..', 'docs', 'screenshots'));

/** Shown instead of the real (random) token */
const EXAMPLE_TOKEN = '8F3A6C1E9B2D47A5C0E81F6B3D9A2C74';

/** Shown instead of the test server's address */
const EXAMPLE_URL = 'https://redcap.example.edu';

/** Seeded Database Query Tool queries offered through the API in the screenshots */
const QUERY_TITLES = ['Projects by status', 'Projects created per year', 'Total number of projects', 'Production projects with PI', 'Module usage'];

test.describe.configure({ mode: 'serial' });

/** @param {string} name file name without extension */
function file(name) {
    return path.join(outDir, `${name}.png`);
}

/**
 * Screenshot of the part of the page from the top of `from` to the bottom of `to` (default: `from`),
 * at most `maxHeight` pixels high.
 * @param {import('@playwright/test').Page} page
 * @param {string} name
 * @param {import('@playwright/test').Locator} from
 * @param {{ to?: import('@playwright/test').Locator, maxHeight?: number, padding?: number }} [options]
 */
async function shootRegion(page, name, from, { to = from, maxHeight = 2000, padding = 8 } = {}) {
    await page.evaluate(() => window.scrollTo(0, 0));
    const box = async (/** @type {import('@playwright/test').Locator} */ locator) => {
        const b = await locator.evaluate((el) => {
            const r = el.getBoundingClientRect();
            return { x: r.left + window.scrollX, y: r.top + window.scrollY, right: r.right + window.scrollX, bottom: r.bottom + window.scrollY };
        });
        return b;
    };
    const a = await box(from);
    const b = await box(to);
    const x = Math.max(0, Math.min(a.x, b.x) - padding);
    const y = Math.max(0, a.y - padding);
    const width = Math.max(a.right, b.right) + padding - x;
    const height = Math.min(b.bottom + padding - y, maxHeight);
    await page.screenshot({ path: file(name), fullPage: true, clip: { x, y, width, height } });
}

/**
 * Replace the test server's address with EXAMPLE_URL in the text of the page.
 * @param {import('@playwright/test').Page} page
 */
async function useExampleUrl(page) {
    await page.evaluate(([from, to]) => {
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            if (node.nodeValue && node.nodeValue.includes(from)) node.nodeValue = node.nodeValue.split(from).join(to);
        }
    }, [config.redcapUrl, EXAMPLE_URL]);
}

/** @param {import('@playwright/test').Page} page */
async function deleteTokenIfAny(page) {
    await page.goto(moduleUrl('api-config'));
    if (await page.locator('#delete-token').isVisible()) {
        await Promise.all([page.waitForEvent('load'), page.locator('#delete-token').click()]);
    }
    await expect(page.locator('#no-token-card')).toBeVisible();
}

test.beforeAll(async ({ browser }) => {
    fs.mkdirSync(outDir, { recursive: true });
    const seeded = manifest();
    const queries = QUERY_TITLES.map((title) => {
        if (!(title in seeded.queries)) throw new Error(`The seed manifest has no query called "${title}"`);
        return seeded.queries[title];
    });
    await asAdmin(browser, (page) => configureModule(page, { enabled: true, users: ['admin'], queriesEnabled: true, queries }));
});

test.afterAll(async ({ browser }) => {
    await asAdmin(browser, async (page) => {
        await deleteTokenIfAny(page);
        await configureModule(page, {});
    });
});

test('Control Center page and API token', async ({ adminPage: page }) => {
    await deleteTokenIfAny(page);

    const main = page.locator('#control_center_window');
    await shootRegion(page, 'no-token', main.locator('h4').first(), { to: page.locator('#no-token-card') });

    await page.locator('#generate-token').click();
    const token = page.locator('#api-token');
    await expect(token).toHaveText(/^[0-9A-F]{32}$/);
    await token.evaluate((el, example) => { el.textContent = example; }, EXAMPLE_TOKEN);
    await useExampleUrl(page);
    await shootRegion(page, 'token-generated', page.locator('#no-token-card'), { to: page.locator('#api-documentation') });

    // The start of the field table is enough
    const reports = page.locator('#apiReportDocumentation');
    await shootRegion(page, 'housekeeping-report-documentation', reports, { to: reports.locator('tbody tr').nth(6) });

    const queries = page.locator('#apiQueryDocumentation');
    await expect(queries.locator('tbody tr')).toHaveCount(QUERY_TITLES.length);
    await shootRegion(page, 'custom-query-documentation', queries);

    // After a reload the page shows only the start of the token
    await page.reload();
    await page.locator('#truncated-token').evaluate((el, example) => { el.textContent = `${example.slice(0, 4)}...`; }, EXAMPLE_TOKEN);
    await shootRegion(page, 'token-active', main.locator('.card').first());
});

test('Configure dialog', async ({ adminPage: page }) => {
    // Tall enough for the whole dialog, which otherwise scrolls inside the window
    await page.setViewportSize({ width: 1280, height: 1800 });
    await page.goto(versionUrl('ExternalModules/manager/control_center.php'));
    await page.locator(`#external-modules-enabled tr[data-module="${config.modulePrefix}"] button.external-modules-configure-button`).click();
    const modal = page.locator('#external-modules-configure-modal');
    await modal.locator('select[name="user____0"]').waitFor({ state: 'attached' });
    await expect(modal.locator('select[name="database_query_tool_queries____0"]')).not.toHaveValue('');
    // Wait for the fade-in and the autocomplete widgets. The page behind the dialog shows through
    // a strip at the bottom of it, so the backdrop is made opaque
    await page.waitForTimeout(1000);
    await page.addStyleTag({ content: '.modal-backdrop.show { opacity: 1; background: #fff; }' });
    await modal.locator('.modal-content').screenshot({ path: file('configure-dialog') });
});
