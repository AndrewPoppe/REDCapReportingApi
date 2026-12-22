# REDCap Reporting API tests

There are three parts:

| Part | What it covers | Where |
| --- | --- | --- |
| Seed script | Fills a throwaway REDCap database so that it looks like a mature, long-lived server, and writes down what the Project Housekeeping report should return for every project it created | `tests/seed/seed-mature-server.php` |
| Unit tests (PHPUnit) | The module class: settings, tokens, request handling, Database Query Tool queries, hooks, and the housekeeping report column by column | `tests/*Test.php`, `phpunit.xml` |
| End-to-end tests (Playwright) | The Control Center page, the Configure dialog, the API over HTTP, and the housekeeping report on the seeded server | `tests/playwright` |

The tests, `phpunit.xml` and the CI configuration are marked `export-ignore` in `.gitattributes`, so
they are not part of release archives: they are not installed with the module and not included
in the External Module security scan.

GitHub Actions runs all three against three REDCap versions. `test-dev.yml`, `test-standard.yml` and
`test-lts.yml` in `.github/workflows` each call `redcap-tests.yml`, which starts the
[redcap-docker testing container](https://github.com/AndrewPoppe/redcap-docker/tree/main/testing_container),
installs the module, seeds the database, then runs the unit tests and the end-to-end tests. The
workflow needs the repository secret `ALL_REPOS_TOKEN`, a token that can download REDCap
releases from `vanderbilt-redcap/REDCap`.

The setup follows the REDCap-PRO and Security Access Groups modules.

## The seeded "mature server"

The Project Housekeeping report always covers every project on the server, so the size and
shape of the database decide whether it is correct and fast enough. A fresh test server has no
projects at all. The seed script creates:

- **10,000 projects** created over 16 years (more every year). Most are in development or production; some are in analysis, completed, or deleted in the last 30 days. Purposes include practice, research (with research types), quality improvement, operational support and "other".
- **6,000 users**, including administrators, suspended accounts, users who never logged in, and external collaborators whose usernames are e-mail addresses.
- **About 75,000 user rights rows** with a long tail. Most projects have 1 to 5 users; a few dozen have 60 to 400. A few users are in hundreds of projects. Some projects have no users at all, or nobody with User Rights or Project Design. About 2% of the usernames with rights never logged in, so they have no `redcap_user_information` row.
- **Roles** in about a fifth of the multi-user projects. The users' own rights columns keep stale values that differ from their role's rights, as they do on real servers.
- **DAGs, API tokens** (and API rights without tokens), **eConsent** (active, inactive, and on projects without surveys), **mobile app devices** (some revoked), **Multi-Language Management** (one or several languages, sometimes switched off), **Twilio/Mosio** (including credentials left behind after switching it off), **CDIS** (FHIR, custom DDP, switched off) and **MyCap**.
- **30 external modules**. Two are enabled on all projects by default, five were disabled system-wide but still have project-level settings, and some projects switch a default module off.
- **Record counts** for most projects. About 12% have no cached count, as after REDCap's cron has purged it; those projects have real records in their data table. The seed asks REDCap which `redcap_data*` and `redcap_log_event*` tables the server has and spreads the projects over them, older projects in the legacy table.
- **Titles and notes** in many scripts (accented Latin, CJK, Arabic, Hebrew, Cyrillic, Devanagari) and with quotes, markup, tabs, newlines and emoji.
- **17 Database Query Tool queries** in folders, including one with a comment line at the top, one written in lowercase, one that fails, and one with `&` and `<` in its title.
- **Instruments and fields**: 1 to 30 instruments per project (about 540,000 `redcap_metadata` rows), with descriptive fields, each instrument's status field, and now and then a real field whose name also ends in `_complete`.
- **Arms and events**: every project has at least one of each. Longitudinal projects have several events and sometimes several arms. Some have longitudinal mode switched on with a single event, or several events left over after it was switched off.
- **Repeating instruments and events**, **Alerts & Notifications** (some deactivated), and **files** (about 60,000), including files a user deleted that are still on the server, files REDCap has already removed, and files that belong to no project.
- **Randomization**: in use, switched on without an allocation table for the project's current status, switched on without a model, and a model with randomization switched off.
- **To-Do List requests**: the "new project" or "copy project" request behind about a third of the projects, sometimes followed by later requests, sometimes from an account deleted since. Other kinds of requests, and pending requests for projects that don't exist yet.
- **Project settings**: the Data Resolution Workflow or Field Comment Log, double data entry, Clinical Data Mart, projects excluded from REDCap's statistics, and last activity (sometimes never).

The data is random but repeatable: the same `--seed` gives the same data. The script writes a
JSON **manifest** to standard output. For each project it holds the report row the project should
get, worked out from the generated data (not by querying the database), plus lists of edge-case
projects (`edgeCases`), the query IDs and the administrators. The end-to-end tests compare the
report with it. They also check that the manifest has an expected value for every column the
report returns, so a new column must be added to the seed script too.

Seeding takes about 50 seconds. Run it once per database: it refuses to run on a database that
has been seeded already, or that has more than 500 projects, unless you pass `--force`.

```bash
# inside the REDCap container; standard output is the manifest
php /var/www/html/modules/redcap_reporting_api_v99/tests/seed/seed-mature-server.php [--projects=N] [--users=N] [--seed=N] [--force]
```

## Running everything locally

```bash
# 1. Start REDCap: redcap-docker/testing_container, with a REDCap zip unpacked into data/
docker compose up -d --wait

# 2. Put the module in data/redcap/modules/redcap_reporting_api_v99

# 3. Seed the database and keep the manifest where the end-to-end tests look for it
docker compose exec -T redcap php /var/www/html/modules/redcap_reporting_api_v99/tests/seed/seed-mature-server.php \
    > <this repo>/tests/playwright/.seed/manifest.json

# 4. Unit tests
docker compose exec -T redcap php /var/www/html/redcap_v<version>/UnitTests/vendor/bin/phpunit \
    -c /var/www/html/modules/redcap_reporting_api_v99/phpunit.xml --testdox

# 5. End-to-end tests
cd tests/playwright
npm ci
npx playwright install chromium
npx playwright test                    # everything
npx playwright test e2e/05-*.spec.js   # one file
npx playwright show-report             # screenshots, steps and traces of the last run
```

On the seeded server, one Project Housekeeping report takes about a second (about 3.5 seconds
when REDCap has no cached record counts). The unit tests take about 30 seconds and the
end-to-end tests about 2 minutes.

End-to-end settings come from environment variables (defaults in `playwright/fixtures/config.js`):

| Variable | Default | Meaning |
| --- | --- | --- |
| `REDCAP_URL` | `http://localhost` | REDCap webroot |
| `REDCAP_VERSION` | read from the home page | e.g. `17.6.7` |
| `MODULE_PREFIX` | `redcap_reporting_api` | External module prefix (directory name without the version) |
| `SEED_MANIFEST` | `.seed/manifest.json` | The seed script's manifest, relative to `tests/playwright` |
| `REPORT_BUDGET_SECONDS` | `30` | How long the housekeeping report may take on the seeded server |
| `RUN_NAME` | (none) | Label that keeps the results of simultaneous runs against different servers apart |

## Unit tests

The PHPUnit tests are `tests/*Test.php`. They must sit directly in `tests/`, because the External
Module Framework's `ModuleBaseTest` works out the module from the test file's location. They run
inside REDCap with the PHPUnit that REDCap bundles. `ModuleBaseTest` keeps the module's settings
(allowed users, token hashes, ...) in memory. Everything else a test writes to the database runs
inside a transaction that is rolled back afterwards (`ReportingApiTestCase`).

`HousekeepingReportTest` is the exception. It creates about 30 hand-made edge-case projects
(roles that override the users' own rights, features configured but switched off, a project with
160 users, a purged record count, and so on) among the seeded projects. It runs the report once
for the whole class, inside one class-wide transaction, and checks each column. It fails its
first test when the database has not been seeded.

| File | Covers |
| --- | --- |
| `SmokeTest.php` | The module loads; fixtures are rolled back |
| `SettingsTest.php` | API on/off, allowed users, allowed queries, the query list |
| `TokenTest.php` | Token hashing, validation, regeneration, deletion |
| `ApiRequestTest.php` | `handleApi()`: every refusal and its error code, logging |
| `CustomQueryTest.php` | Which Database Query Tool queries run (SELECT only, comments) |
| `HooksTest.php` | Configure dialog choices, the Control Center link, the Ajax token actions |
| `BearerTokenTest.php` | Reading the token from the `Authorization` header |
| `HousekeepingReportTest.php` | The housekeeping report, column by column, on the seeded server |

## End-to-end tests

| Path | Contents |
| --- | --- |
| `e2e/00-smoke.spec.js` | The module is enabled and its page opens |
| `e2e/01-control-center-page.spec.js` | Menu link, who may open the page, generating, regenerating and deleting tokens, the query list |
| `e2e/02-configure-dialog.spec.js` | The administrators and queries offered in the Configure dialog; giving access through it |
| `e2e/03-api-requests.spec.js` | The API over HTTP: Bearer authentication and every error response |
| `e2e/04-database-query-tool.spec.js` | Fetching the seeded Database Query Tool queries |
| `e2e/05-housekeeping-mature-server.spec.js` | The housekeeping report on the seeded server, compared with the manifest column by column; response time |
| `global-setup.js` | Runs once: checks for the manifest, logs the users in, enables the module system-wide |
| `fixtures/test.js` | The `test` object the specs use: `adminPage`, `userPage()`, `snap()` |
| `fixtures/redcap.js` | REDCap helpers: logging in, URLs, enabling the module, saving its settings |
| `fixtures/reportingApi.js` | Module helpers: `configureModule()`, `generateToken()`, `callApi()`, `manifest()` |
| `fixtures/housekeeping.js` | Comparing report rows with the manifest |
| `screenshots/readme.screenshots.js` | Not a test: takes the README screenshots (see [README screenshots](#readme-screenshots)) |

Conventions:

- Each spec sets all of the module's settings it depends on (`configureModule()`), so files do not depend on each other and can be run alone. A test that changes a setting puts it back when it is done.
- API calls use Playwright's `request` context, which has no REDCap login, as an API client would.
- `snap(page, 'label')` stores a screenshot in the report. Every test also gets a screenshot of its final state.

## README screenshots

The screenshots in the main README (`docs/screenshots`) are taken by Playwright from the seeded
server, with a configuration of their own, so they are not part of the test run:

```bash
cd tests/playwright
npm run screenshots    # playwright.screenshots.config.js, screenshots/readme.screenshots.js
```

It takes about 20 seconds and needs the same setup as the end-to-end tests (seeded server and
manifest). It sets the module's settings it needs, and afterwards deletes the administrator's
token and switches the API off again. Set `SCREENSHOT_DIR` to write the images somewhere other
than `docs/screenshots`.

The images only change when the pages do: the viewport and scale are fixed, the page shows a
made-up API token and `https://redcap.example.edu` instead of the real token and the test
server's address, and the same five seeded queries are always offered. Fonts differ between
machines, so images taken on another machine differ slightly even when the pages have not changed.

The standard lane in GitHub Actions also takes them and uploads them as the `readme-screenshots`
artifact, so they can be updated from a CI run instead. A changed page that the script can no
longer find its way around fails that step.

When a screenshot is added, removed or renamed, update the README too.

## Known module bugs

Tests that describe the correct behaviour of a bug that has not been fixed yet do not fail the
run. Each one first checks for the bug's symptom. While the symptom is there, the test is marked
**incomplete** (PHPUnit, `markTestIncomplete`) or **fixme** (Playwright, `test.fixme(condition, ...)`),
with a message that starts with `Module bug:`, names the source file and line, and says what
should happen instead. Once the bug is fixed, the same test runs its assertions, so it checks
the fix with nothing to edit. `grep -rn 'Module bug:' tests` lists them.

When you fix one of these bugs, also delete its `markTestIncomplete` or `test.fixme` guard and its
row in the table below. Otherwise the guard would skip the test again if the bug came back, and
the run would still pass.

The bugs still open:

| Bug | Where | Tests |
| --- | --- | --- |
| `em` ignores modules enabled on all projects by default, so it disagrees with `enabled_external_modules` and the README | `getProjectsReport()`, the `em` subquery | `HousekeepingReportTest`, `05-housekeeping` |
