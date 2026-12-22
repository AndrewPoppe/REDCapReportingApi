# REDCap Reporting API

The REDCap Reporting API provides a simple and secure way to access data in your REDCap server. It is designed for easy integration with external applications and systems.

---

## Setup

An administrator enables the module in **Control Center > External Modules > Manage** and opens its **Configure** dialog to:

- check **Enable REDCap Reporting API**,
- select the users who may use the API (only REDCap administrators are offered),
- optionally check **Enable fetching Database Query Tool queries** and select the queries that may be fetched.

<img src="docs/screenshots/configure-dialog.png" alt="The module's Configure dialog, with the API enabled, one user given access, and five Database Query Tool queries selected" width="600">

---

## API Token

To access the API, you must use an **API Token**, which acts as your authorization credential.

- Keep your token secure and do not share it.
- You can regenerate or delete your API token via the interface.

A user who has been given access gets a token on the **REDCap Reporting API** page, linked from the Control Center menu:

![The REDCap Reporting API page before a token has been generated](docs/screenshots/no-token.png)

The whole token is shown only once, right after it is generated. The page also documents the API, with the base URL of your server:

![The page right after generating a token, showing the token and the API documentation](docs/screenshots/token-generated.png)

Afterwards the page shows the start of the token, and buttons to regenerate or delete it:

![The API Token card with Regenerate API Token and Delete API Token buttons](docs/screenshots/token-active.png)

---

## API Usage

### Base URL

```
https://YOUR-REDCAP-URL.org/api/?type=module&prefix=redcap_reporting_api&page=api&NOAUTH
```

### Parameters

Only **one** of the following parameters can be used in a request:

- `report` — to access a **built-in report**
- `query` — to access a **custom SQL query** defined in the Database Query Tool

### Authorization Header

All requests must include a `Bearer` token:

```
Authorization: Bearer YOUR_API_TOKEN
```

---

## Built-In Report: Project Housekeeping

This report returns a list of all projects on the REDCap server, along with additional information such as status, creators, and associated users.

### Report name
Use the report parameter value of "project_housekeeping" to access this report.
```
https://YOUR-REDCAP-URL.org/api/?type=module&prefix=redcap_reporting_api&page=api&NOAUTH&report=project_housekeeping
```

### Return Type

Returns a JSON object containing the requested report data.

The REDCap Reporting API page documents the report too:

![The built-in report documentation on the REDCap Reporting API page](docs/screenshots/housekeeping-report-documentation.png)

### Report Fields

| Field Name                 | Description                                                                                                                                                                                 | Values                                                                                                         | Example                        |
| -------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------- | ------------------------------ |
| `project_id`               | Unique identifier for the project                                                                                                                                                           | N/A                                                                                                            | 101                            |
| `project_status`           | Project status (Development, Production, etc.)                                                                                                                                              | `0` = Development, `1` = Production, `2` = Analysis/Cleanup, `3` = Completed, `4` = Deleted                    | 1                              |
| `project_online`           | Project availability                                                                                                                                                                        | `0` = Offline, `1` = Online                                                                                    | 1                              |
| `project_name`             | Name of the project                                                                                                                                                                         | N/A                                                                                                            | My Project                     |
| `project_created_on`       | Timestamp the project was created                                                                                                                                                           | N/A                                                                                                            | 12:00:00                       |
| `project_created_by`       | Username of the creator                                                                                                                                                                     | N/A                                                                                                            | jdoe                           |
| `project_irb_number`       | IRB number associated with the project                                                                                                                                                      | N/A                                                                                                            | 123456                         |
| `surveys`                  | Whether the project has any surveys enabled                                                                                                                                                 | `0` = No, `1` = Yes                                                                                            | 1                              |
| `econsent`                 | Whether the project has any eConsent surveys enabled                                                                                                                                        | `0` = No, `1` = Yes                                                                                            | 0                              |
| `project_users`            | The users associated with the project, formatted as a semicolon-delimited string                                                                                                            | N/A                                                                                                            | jdoe;jsmith;jlo                |
| `project_design`           | The users with design rights associated with the project, formatted as a semicolon-delimited string                                                                                         | N/A                                                                                                            | jdoe;jsmith                    |
| `project_userrights`       | The users with user rights associated with the project, formatted as a semicolon-delimited string                                                                                           | N/A                                                                                                            | jdoe;jsmith                    |
| `project_phostid`          | The project host ID                                                                                                                                                                         | N/A                                                                                                            | YOUR-REDCAP-URL.org            |
| `mosio`                    | Whether the project has Mosio integration enabled                                                                                                                                           | `0` = No, `1` = Yes                                                                                            | 0                              |
| `twilio`                   | Whether the project has Twilio integration enabled                                                                                                                                          | `0` = No, `1` = Yes                                                                                            | 1                              |
| `cdis`                     | Whether the project has CDIS integration enabled                                                                                                                                            | `0` = No, `1` = Yes                                                                                            | 0                              |
| `mycap`                    | Whether the project has MyCap integration enabled                                                                                                                                           | `0` = No, `1` = Yes                                                                                            | 1                              |
| `mobile`                   | Whether the project has Mobile App integration enabled                                                                                                                                      | `0` = No, `1` = Yes                                                                                            | 1                              |
| `mlm`                      | Whether the project has any MLM languages enabled                                                                                                                                           | `0` = No, `1` = Yes                                                                                            | 0                              |
| `api`                      | Whether the project has any API tokens enabled                                                                                                                                              | `0` = No, `1` = Yes                                                                                            | 1                              |
| `em`                       | Whether the project has any External Modules enabled                                                                                                                                        | `0` = No, `1` = Yes                                                                                            | 1                              |
| `records`                  | The number of records in the project                                                                                                                                                        | N/A                                                                                                            | 100                            |
| `pifname`                  | For research projects, the first name of the primary investigator                                                                                                                           | N/A                                                                                                            | Jane                           |
| `pilname`                  | For research projects, the last name of the primary investigator                                                                                                                            | N/A                                                                                                            | Jones                          |
| `piemail`                  | For research projects, the email of the primary investigator                                                                                                                                | N/A                                                                                                            | jane.jones@example.com         |
| `projectnotes`             | Notes about the project                                                                                                                                                                     | N/A                                                                                                            | This is a sample project note. |
| `purpose`                  | The purpose of the project                                                                                                                                                                  | `0` = Practice/Just for fun , `4` = Operational Support, `2` = Research, `3` = Quality Improvement,`1` = Other | 2                              |
| `purpose_oth`              | Other purpose details                                                                                                                                                                       | N/A                                                                                                            | Surveys                        |
| `researchtype___0`         | For research projects, is the project marked as 'Basic or bench research'                                                                                                                   | `1` = Yes, `NULL` = No                                                                                         | 1                              |
| `researchtype___1`         | For research projects, is the project marked as 'Clinical research study or trial'                                                                                                          | `1` = Yes, `NULL` = No                                                                                         | 1                              |
| `researchtype___2`         | For research projects, is the project marked as 'Translational research 1 (applying discoveries to the development of trials and studies in humans)'                                        | `1` = Yes, `NULL` = No                                                                                         | 1                              |
| `researchtype___3`         | For research projects, is the project marked as 'Translational research 2 (enhancing adoption of research findings and best practices into the community)'                                  | `1` = Yes, `NULL` = No                                                                                         | 1                              |
| `researchtype___4`         | For research projects, is the project marked as 'Behavioral or psychosocial research study'                                                                                                 | `1` = Yes, `NULL` = No                                                                                         | 1                              |
| `researchtype___5`         | For research projects, is the project marked as 'Epidemiology'                                                                                                                              | `1` = Yes, `NULL` = No                                                                                         | 1                              |
| `researchtype___6`         | For research projects, is the project marked as 'Repository (developing a data or specimen repository for future use by investigators)'                                                     | `1` = Yes, `NULL` = No                                                                                         | 1                              |
| `researchtype___7`         | For research projects, is the project marked as 'Other'                                                                                                                                     | `1` = Yes, `NULL` = No                                                                                         | 1                              |
| `field_count`              | The number of fields in the project, excluding descriptive fields and the automatic `[instrument]_complete` status fields                                                                    | N/A                                                                                                            | 150                            |
| `instrument_count`         | The number of instruments in the project                                                                                                                                                    | N/A                                                                                                            | 12                             |
| `arm_count`                | The number of arms in the project                                                                                                                                                           | N/A                                                                                                            | 2                              |
| `event_count`              | The number of events in the project, across all arms                                                                                                                                        | N/A                                                                                                            | 8                              |
| `longitudinal`             | Whether the project is longitudinal, determined the same way REDCap does it: longitudinal mode is enabled and the project has more than one event                                           | `0` = No, `1` = Yes                                                                                            | 1                              |
| `repeating_instruments`    | The number of repeating instruments configured, counting each instrument once per event it repeats on                                                                                      | N/A                                                                                                            | 3                              |
| `repeating_events`         | The number of events configured to repeat as a whole                                                                                                                                        | N/A                                                                                                            | 1                              |
| `dags`                     | The number of Data Access Groups in the project                                                                                                                                             | N/A                                                                                                            | 4                              |
| `alerts`                   | The number of active (not deactivated) Alerts & Notifications in the project                                                                                                                | N/A                                                                                                            | 5                              |
| `file_count`               | The number of files stored for the project that are still on the server (any file type: file upload fields, File Repository, PDF archives, etc.)                                            | N/A                                                                                                            | 42                             |
| `file_bytes`               | The total size in bytes of the files counted in `file_count`. Files deleted by users are included until REDCap permanently removes them (normally 30 days after deletion)                  | N/A                                                                                                            | 10485760                       |
| `last_activity`            | Timestamp of the project's most recent logged event, not counting data exports and file downloads. Activity logged by REDCap itself (e.g., alerts and automated survey invitations) counts. `null` if nothing has been logged | N/A                                                                                                            | 2026-12-01 14:03:22            |
| `randomization`            | Whether randomization is in use: the randomization module is enabled and a randomization model has an allocation table for the project's current status (development or production)       | `0` = No, `1` = Yes                                                                                            | 0                              |
| `data_resolution_workflow` | Whether the Data Resolution Workflow is enabled (as opposed to the Field Comment Log or neither)                                                                                            | `0` = No, `1` = Yes                                                                                            | 0                              |
| `double_data_entry`        | Whether Double Data Entry is enabled                                                                                                                                                        | `0` = No, `1` = Yes                                                                                            | 0                              |
| `datamart`                 | Whether the project is a Clinical Data Mart project (see `cdis` for Clinical Data Pull)                                                                                                     | `0` = No, `1` = Yes                                                                                            | 0                              |
| `external_module_count`    | The number of external modules enabled on the project itself. Modules an administrator enabled for all projects are not counted (they are listed in `enabled_external_modules`)            | N/A                                                                                                            | 2                              |
| `project_requested_by`     | Username of the user who submitted the "new project" or "copy project" request that created the project, if it was created through an administrator request                                | N/A                                                                                                            | jdoe                           |
| `production_time`          | Timestamp the project was moved to production. `null` if it never was, or if it was later moved back to development                                                                        | N/A                                                                                                            | 2025-03-14 09:30:00            |
| `completed_time`           | Timestamp the project was marked as Completed. `null` if it is not completed                                                                                                                | N/A                                                                                                            | 2026-06-30 16:45:10            |
| `date_deleted`             | Timestamp the project was flagged for deletion. REDCap permanently deletes it about 30 days later. `null` if not deleted                                                                     | N/A                                                                                                            | 2026-11-02 11:20:05            |
| `count_project`            | Whether REDCap includes the project in its own statistics. REDCap's built-in example projects are `0`                                                                                       | `0` = Excluded, `1` = Included                                                                                 | 1                              |
| `enabled_external_modules` | The external modules enabled for the project, formatted as a semicolon-delimited string. The value is the directory prefix of the module, as listed in the `redcap_external_modules` table. | N/A                                                                                                            | module1;module2                |

---

## Custom Query API

Allows access to saved SQL queries from the Database Query Tool.

### Return Structure

Returns a JSON object with the following structure:

```json
{
  "data": [ /* query results */ ],
  "query": "SQL statement"
}
```

### Available Queries

The available queries can be configured on the module configuration page. The REDCap Reporting API page lists them with their IDs:

![The list of available custom queries, with folder, name and query ID](docs/screenshots/custom-query-documentation.png)

Use the `query` parameter in the URL to access a query by its ID:

```
...&query=1
```

---

## Example Request

### Fetch the Project Housekeeping Report

```bash
curl -X GET "https://YOUR-REDCAP-URL.org/api/?type=module&prefix=redcap_reporting_api&page=api&NOAUTH&report=project_housekeeping" \
  -H "Authorization: Bearer YOUR_API_TOKEN"
```

### Fetch Custom Query with ID 1

```bash
curl -X GET "https://YOUR-REDCAP-URL.org/api/?type=module&prefix=redcap_reporting_api&page=api&NOAUTH&query=1" \
  -H "Authorization: Bearer YOUR_API_TOKEN"
```
