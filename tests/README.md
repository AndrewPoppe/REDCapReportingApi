# REDCap Reporting API tests

There are three parts:

| Part | What it covers | Where |
| --- | --- | --- |
| Seed script | Fills a throwaway REDCap database so that it looks like a mature, long-lived server, and writes down what the Project Housekeeping report should return for every project it created | `tests/seed/seed-mature-server.php` |
| Unit tests (PHPUnit) | The module class: settings, tokens, request handling, Database Query Tool queries, hooks, and the housekeeping report column by column | `tests/*Test.php`, `phpunit.xml` |
| End-to-end tests (Playwright) | The Control Center page, the Configure dialog, the API over HTTP, and the housekeeping report on the seeded server | `tests/playwright` |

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
- **Record counts** for most projects. About 12% have no cached count, as after REDCap's cron has purged it; those projects have real records in `redcap_data` (or `redcap_data2` to `redcap_data6`).
- **Titles and notes** in many scripts (accented Latin, CJK, Arabic, Hebrew, Cyrillic, Devanagari) and with quotes, markup, tabs, newlines and emoji.
- **17 Database Query Tool queries** in folders, including one with a comment line at the top, one written in lowercase, one that fails, and one with `&` and `<` in its title.
- Every project also gets an arm, an event and a record ID field, as real projects have.

The data is random but repeatable: the same `--seed` gives the same data. The script writes a
JSON **manifest** to standard output. For each project it holds the report row the project should
get, worked out from the generated data (not by querying the database), plus lists of edge-case
projects (`edgeCases`), the query IDs and the administrators. The end-to-end tests compare the
report with it.

Seeding takes about 20 seconds. Run it once per database: it refuses to run on a database that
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

On the seeded server, one Project Housekeeping report takes about two minutes with the current
code (see "Known module bugs"). `HousekeepingReportTest` and `05-housekeeping-mature-server.spec.js`
each fetch it once, so the unit tests take about 3.5 minutes and the end-to-end tests about 5.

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

Conventions:

- Each spec sets all of the module's settings it depends on (`configureModule()`), so files do not depend on each other and can be run alone. A test that changes a setting puts it back when it is done.
- API calls use Playwright's `request` context, which has no REDCap login, as an API client would.
- `snap(page, 'label')` stores a screenshot in the report. Every test also gets a screenshot of its final state.

## Known module bugs

Tests that describe the correct behaviour of a bug that has not been fixed yet do not fail the
run. Each one first checks for the bug's symptom. While the symptom is there, the test is marked
**incomplete** (PHPUnit, `markTestIncomplete`) or **fixme** (Playwright, `test.fixme(condition, ...)`),
with a message that starts with `Module bug:`, names the source file and line, and says what
should happen instead. Once the bug is fixed, the same test runs its assertions, so it checks
the fix with nothing to edit. `grep -rn 'Module bug:' tests` lists them.

The bugs found so far:

| Bug | Where | Tests |
| --- | --- | --- |
| The housekeeping report leaves out every project in which nobody holds User Rights or Project Design, and projects without users (23% of the seeded projects) | `REDCapReportingAPI.php` `getProjectsReport()`, `WHERE r2.user_rights = 1 AND r3.design = 1` | `HousekeepingReportTest`, `05-housekeeping` |
| `project_users`, `project_design` and `project_userrights` are cut off at 1024 bytes for large projects (MySQL's default `group_concat_max_len`) | `getProjectsReport()`, `GROUP_CONCAT` | `HousekeepingReportTest`, `05-housekeeping` |
| The report takes about two minutes on the seeded server: three joins on `redcap_user_rights` multiply about 75,000 rows into about 10 million before grouping | `getProjectsReport()` | `05-housekeeping` |
| `records` is null for projects whose cached record count REDCap's cron has purged | `getProjectsReport()`, `redcap_record_counts` only | `HousekeepingReportTest`, `05-housekeeping` |
| `em` ignores modules enabled on all projects by default, so it disagrees with `enabled_external_modules` and the README | `getProjectsReport()`, the `em` subquery | `HousekeepingReportTest`, `05-housekeeping` |
| The README and the Control Center page call two fields `status` and `online_offline`; the report returns `project_status` and `project_online` | `README.md`, `api-config.php` | `HousekeepingReportTest`, `05-housekeeping` |
| Every API request writes the caller's API token in plain text to the module log | `getAuthorizationHeader()` logs the `Authorization` header | `BearerTokenTest` |
| A Database Query Tool query whose first line is a comment, or that has `SELECT` on a line of its own, is refused as "Invalid query" | `cleanQuery()` | `CustomQueryTest`, `04-database-query-tool` |
| Query titles containing `&`, `<` or `"` are escaped twice on the Control Center page | `api-config.php` (titles from `getAllCustomQueries()` are already escaped) | `01-control-center-page` |
| After a token is generated, the report and query documentation stay hidden until the page is reloaded | `api-config.php` script | `01-control-center-page` |
| `bearer` (lowercase) is refused, although HTTP authentication schemes are case-insensitive | `getBearerToken()` | `03-api-requests` |
