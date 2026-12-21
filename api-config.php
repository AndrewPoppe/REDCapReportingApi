<?php

namespace YaleREDCap\REDCapReportingAPI;

/** @var YaleProjectsApi $module */

$username = $module->framework->getUser()->getUserName();
$hasToken = $module->hasValidToken($username);
$truncatedToken = $module->getTruncatedToken($username);
$customQueriesActive = $module->areDatabaseQueryToolQueriesAllowed();
$allowedQueries = $module->getAllowedQueries();
$module->framework->initializeJavascriptModuleObject();

?>
<h4><i class="fas fa-cloud"></i> REDCap Reporting API</h4>
<div class="container">
    <div class="row">
        <div class="col">
            <p>
                The REDCap Reporting API provides a simple API that allows a user to access data in your REDCap server.
                It is designed to be easy to use and integrate with other applications.
            </p>
        </div>
    </div>
    <div class="row">
        <?php if ($hasToken) { ?>
            <div class="card bg-primary-subtle">
                <div class="card-body">
                    <h5 class="card-title">API Token</h5>
                    <p>
                        The API token is a unique identifier that allows you to access the API. 
                        It is important to keep this token secure and not share it with anyone.
                    </p>
                    <div class="m-2 p-2" id="api-token-container" style="display: none;">
                        <span>Your API Token: </span>
                        <code id="api-token"></code>
                        <br>
                        <span><strong>Store this token someplace secure now, because you will not be able to retrieve it again.</strong></span>
                    </div>
                    <div class="m-2 p-2" id="truncated-token-container">
                        <span>Your API Token: </span>
                        <code id="truncated-token"><?= $truncatedToken ?></code>
                    </div>
                    <div class="row button-row justify-content-end">
                        <div class="col-auto">
                            <button class="btn btn-sm btn-warning" id="generate-token" type="button">
                                <i class="fas fa-arrows-rotate"></i> Regenerate API Token
                            </button>
                        </div>
                        <div class="col-auto">
                            <button class="btn btn-sm btn-danger" id="delete-token" type="button">
                                <i class="fas fa-trash"></i> Delete API Token
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        <?php } else { ?>
            <div id="no-token-card" class="card bg-danger-subtle">
                <div class="card-body">
                    <h5 id="no-token-title" class="card-title">You do not have an active API token</h5>
                    <p>
                        The API token is a unique identifier that allows you to access the API. 
                        It is important to keep this token secure and not share it with anyone.
                    </p>
                    <div class="m-2 p-2" id="api-token-container" style="display: none;">
                        <span>Your API Token: </span>
                        <code id="api-token"></code>
                        <br>
                        <span class="text-dangerrc"><strong>Store this token someplace secure now, because you will not be able to retrieve it again.</strong></span>
                    </div>
                    <div class="row button-row justify-content-center">
                        <div class="col-auto">
                            <button class="btn btn-primary" id="generate-token" type="button">
                                <i class="fas fa-key"></i> Generate API Token
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        <?php } ?>
        <div id="api-documentation" class="card mt-3 bg-light" style="<?= $hasToken ? '' : 'display: none;' ?>">
            <div class="card-body">
                <h5 class="card-title">API Documentation</h5>
                <div>
                    <span>
                        To call the API, send a <code>GET</code> to the following URL with an authorization header 
                        containing your <code>Bearer</code> token and the report/query you want to access set as the 
                        query parameter <code>report</code> or <code>query</code> respectively. 
                    </span>
                    <br>
                    <ul>
                        <li>Base url
                            <ul>
                                <li><span class="api_url"><code><?=$module->getApiUrl()?></code></span></li>
                            </ul>
                        </li>
                        <li><code>report</code> parameter
                            <ul>
                                <li>This is the report whose contents you want to access</li>
                                <li>Example: <code>report=project_housekeeping</code></li>
                            </ul>
                        </li>
                        <li><code>query</code> parameter
                            <ul>
                                <li>This is the query ID whose contents you want to access</li>
                                <li>Example: <code>query=123</code></li>
                            </ul>
                        </li>
                        <li>Authorization header
                            <ul>
                                <li><span>This will contain your API token as a <code>Bearer</code> token</span></li>
                                <li>Example: <code>Authorization: Bearer 12345ABCDE67890FGHIJKL</code></li>
                            </ul>
                        </li>
                    </ul>
                    <p><span><em>Note: You can only specify one of the following parameters:</em></span></p>
                    <ul>
                        <li><code>report</code> - to access a specific report</li>
                        <li><code>query</code> - to access a specific query</li>
                    </ul>
                    <p>
                        The response will be a JSON object containing the requested report or query data. The details of
                        the response will depend on whether you are accessing a report or query. See details below.
                    </p>
                </div>
            </div>
        </div>
        <div class="card mt-3 bg-light" id="apiReportDocumentation" style="<?= $hasToken ? '' : 'display: none;' ?>">
            <div class="card-body">
                <h5 class="card-title">API Built-In Report Documentation</h5>
                <p><span>
                    The following built-in reports are available via the API. 
                    They are designed to provide useful information about your REDCap server and projects.
                </span></p>
                <p><strong>The return value will be a JSON object containing the requested report data.</strong></p>
                <h6><strong>Available Reports:</strong></h6>
                <div class="accordion" id="apiReports">
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="api_housekeeping_heading">
                            <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#api_project_housekeeping" aria-expanded="true" aria-controls="collapseOne">
                                Project Housekeeping
                            </button>
                        </h2>
                        <div id="api_project_housekeeping" class="accordion-collapse collapse show" aria-labelledby="api_housekeeping_heading">
                            <div class="accordion-body">
                                <p>
                                    The Project Housekeeping report provides a list of all projects in the REDCap server, along with their status and other information.
                                </p>
                                <p>
                                    The API token is required to access this report. 
                                    The report is returned as a JSON object.
                                </p>
                                <h4 class="mt-2">Info</h4>
                                    <ul>
                                        <li><strong>Query report value</strong>: <code>project_housekeeping</code></li>
                                        <li><strong>Return Type</strong>: <code>JSON</code></li>
                                        <li><strong>Report URL</strong>: <span class="api_url"><code><?=$module->getApiUrl() . "&report=<mark>project_housekeeping</mark>"?></code></span></li>
                                    </ul>
                                    
                                
                                <h4>Report contents</h4>
                                <table class="table table-striped table-sm align-middle table-bordered table-hover">
                                    <thead>
                                        <tr>
                                            <th>Field Name</th>
                                            <th>Description</th>
                                            <th>Values</th>
                                            <th>Example</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <th scope="row">project_id</th>
                                            <td>The project ID</td>
                                            <td>N/A</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_status</th>
                                            <td>The status of the project</td>
                                            <td><ul><li>0 = Development</li><li>1 = Production</li><li>2 = Analysis/Cleanup</li><li>3 = Completed</li><li>4 = Deleted</li></ul></td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_online</th>
                                            <td>The online/offline status of the project</td>
                                            <td>0 = Offline, 1 = Online</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_name</th>
                                            <td>The name of the project</td>
                                            <td>N/A</td>
                                            <td>My Project</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_created_on</th>
                                            <td>The date the project was created</td>
                                            <td>N/A</td>
                                            <td>1970-01-01 12:00:00</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_created_by</th>
                                            <td>The username of the creator of the project</td>
                                            <td>N/A</td>
                                            <td>jdoe</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_irb_number</th>
                                            <td>The IRB number of the project</td>
                                            <td>N/A</td>
                                            <td>123456</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">surveys</th>
                                            <td>Whether the project has any surveys enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">econsent</th>
                                            <td>Whether the project has any eConsent surveys enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_users</th>
                                            <td>The users associated with the project, formatted as a semicolon-delimited string</td>
                                            <td>N/A</td>
                                            <td>jdoe;jsmith</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_design</th>
                                            <td>The users with design rights associated with the project, formatted as a semicolon-delimited string</td>
                                            <td>N/A</td>
                                            <td>jdoe;jsmith</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_userrights</th>
                                            <td>The users with user rights permissions associated with the project, formatted as a semicolon-delimited string</td>
                                            <td>N/A</td>
                                            <td>jdoe;jsmith</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_phostid</th>
                                            <td>The project host ID</td>
                                            <td><?=SERVER_NAME?></td>
                                            <td><?=SERVER_NAME?></td>
                                        </tr>
                                        <tr>
                                            <th scope="row">mosio</th>
                                            <td>Whether the project has any Mosio integrations enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">twilio</th>
                                            <td>Whether the project has any Twilio integrations enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">cdis</th>
                                            <td>Whether the project has any CDIS integrations enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">mycap</th>
                                            <td>Whether the project has any MyCAP integrations enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">mobile</th>
                                            <td>Whether the project has any Mobile App integrations enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">mlm</th>
                                            <td>Whether the project has any MLM languages enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">api</th>
                                            <td>Whether the project has any API tokens enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">em</th>
                                            <td>Whether the project has any External Modules enabled</td>
                                            <td>0 = No, 1 = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">records</th>
                                            <td>The number of records in the project</td>
                                            <td>N/A</td>
                                            <td>100</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">pifname</th>
                                            <td>For research projects, the first name of the primary investigator</td>
                                            <td>N/A</td>
                                            <td>Jane</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">pilname</th>
                                            <td>For research projects, the last name of the primary investigator</td>
                                            <td>N/A</td>
                                            <td>Jones</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">piemail</th>
                                            <td>For research projects, the email address of the primary investigator</td>
                                            <td>N/A</td>
                                            <td>jane.jones@example.com</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">projectnotes</th>
                                            <td>Notes about the project</td>
                                            <td>N/A</td>
                                            <td>This is a sample project note.</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">purpose</th>
                                            <td>The purpose of the project</td>
                                            <td><ul>
                                                <li>0 = Practice/Just for fun</li>
                                                <li>4 = Operational Support</li>
                                                <li>2 = Research</li>
                                                <li>3 = Quality Improvement</li>
                                                <li>1 = Other</li>
                                            </ul></td>
                                            <td>2</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">purpose_oth</th>
                                            <td>Other purpose details</td>
                                            <td>N/A</td>
                                            <td>Surveys</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">researchtype___0</th>
                                            <td>For research projects, is the project marked as 'Basic or bench research'</td>
                                            <td>NULL = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">researchtype___1</th>
                                            <td>For research projects, is the project marked as 'Clinical research study or trial'</td>
                                            <td>NULL = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">researchtype___2</th>
                                            <td>For research projects, is the project marked as 'Translational research 1 (applying discoveries to the development of trials and studies in humans)'</td>
                                            <td>NULL = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">researchtype___3</th>
                                            <td>For research projects, is the project marked as 'Translational research 2 (enhancing adoption of research findings and best practices into the community)'</td>
                                            <td>NULL = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">researchtype___4</th>
                                            <td>For research projects, is the project marked as 'Behavioral or psychosocial research study'</td>
                                            <td>NULL = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">researchtype___5</th>
                                            <td>For research projects, is the project marked as 'Epidemiology'</td>
                                            <td>NULL = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">researchtype___6</th>
                                            <td>For research projects, is the project marked as 'Repository (developing a data or specimen repository for future use by investigators)'</td>
                                            <td>NULL = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">researchtype___7</th>
                                            <td>For research projects, is the project marked as 'Other'</td>
                                            <td>NULL = No, 1 = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">field_count</th>
                                            <td>The number of fields in the project, excluding descriptive fields and the automatic <code>[instrument]_complete</code> status fields</td>
                                            <td>N/A</td>
                                            <td>150</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">instrument_count</th>
                                            <td>The number of instruments in the project</td>
                                            <td>N/A</td>
                                            <td>12</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">arm_count</th>
                                            <td>The number of arms in the project</td>
                                            <td>N/A</td>
                                            <td>2</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">event_count</th>
                                            <td>The number of events in the project, across all arms</td>
                                            <td>N/A</td>
                                            <td>8</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">longitudinal</th>
                                            <td>Whether the project is longitudinal, determined the same way REDCap does it: longitudinal mode is enabled and the project has more than one event</td>
                                            <td><code>0</code> = No, <code>1</code> = Yes</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">repeating_instruments</th>
                                            <td>The number of repeating instruments configured, counting each instrument once per event it repeats on</td>
                                            <td>N/A</td>
                                            <td>3</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">repeating_events</th>
                                            <td>The number of events configured to repeat as a whole</td>
                                            <td>N/A</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">dags</th>
                                            <td>The number of Data Access Groups in the project</td>
                                            <td>N/A</td>
                                            <td>4</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">alerts</th>
                                            <td>The number of active (not deactivated) Alerts &amp; Notifications in the project</td>
                                            <td>N/A</td>
                                            <td>5</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">file_count</th>
                                            <td>The number of files stored for the project that are still on the server (any file type: file upload fields, File Repository, PDF archives, etc.)</td>
                                            <td>N/A</td>
                                            <td>42</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">file_bytes</th>
                                            <td>The total size in bytes of the files counted in <code>file_count</code>. Files deleted by users are included until REDCap permanently removes them (normally 30 days after deletion)</td>
                                            <td>N/A</td>
                                            <td>10485760</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">last_activity</th>
                                            <td>Timestamp of the project's most recent logged event, not counting data exports and file downloads. Activity logged by REDCap itself (e.g., alerts and automated survey invitations) counts. <code>null</code> if nothing has been logged</td>
                                            <td>N/A</td>
                                            <td>2026-12-01 14:03:22</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">randomization</th>
                                            <td>Whether randomization is in use: the randomization module is enabled and a randomization model has an allocation table for the project's current status (development or production)</td>
                                            <td><code>0</code> = No, <code>1</code> = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">data_resolution_workflow</th>
                                            <td>Whether the Data Resolution Workflow is enabled (as opposed to the Field Comment Log or neither)</td>
                                            <td><code>0</code> = No, <code>1</code> = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">double_data_entry</th>
                                            <td>Whether Double Data Entry is enabled</td>
                                            <td><code>0</code> = No, <code>1</code> = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">datamart</th>
                                            <td>Whether the project is a Clinical Data Mart project (see <code>cdis</code> for Clinical Data Pull)</td>
                                            <td><code>0</code> = No, <code>1</code> = Yes</td>
                                            <td>0</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">external_module_count</th>
                                            <td>The number of external modules enabled on the project itself. Modules an administrator enabled for all projects are not counted (they are listed in <code>enabled_external_modules</code>)</td>
                                            <td>N/A</td>
                                            <td>2</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">project_requested_by</th>
                                            <td>Username of the user who submitted the "new project" or "copy project" request that created the project, if it was created through an administrator request</td>
                                            <td>N/A</td>
                                            <td>jdoe</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">production_time</th>
                                            <td>Timestamp the project was moved to production. <code>null</code> if it never was, or if it was later moved back to development</td>
                                            <td>N/A</td>
                                            <td>2025-03-14 09:30:00</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">completed_time</th>
                                            <td>Timestamp the project was marked as Completed. <code>null</code> if it is not completed</td>
                                            <td>N/A</td>
                                            <td>2026-06-30 16:45:10</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">date_deleted</th>
                                            <td>Timestamp the project was flagged for deletion. REDCap permanently deletes it about 30 days later. <code>null</code> if not deleted</td>
                                            <td>N/A</td>
                                            <td>2026-11-02 11:20:05</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">count_project</th>
                                            <td>Whether REDCap includes the project in its own statistics. REDCap's built-in example projects are <code>0</code></td>
                                            <td><code>0</code> = Excluded, <code>1</code> = Included</td>
                                            <td>1</td>
                                        </tr>
                                        <tr>
                                            <th scope="row">enabled_external_modules</th>
                                            <td>The external modules enabled for the project, formatted as a semicolon-delimited string. The value is the directory prefix of the module, as listed in the <code>redcap_external_modules</code> table.</td>
                                            <td>N/A</td>
                                            <td>module1;module2</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="card mt-3 bg-light" id="apiQueryDocumentation" style="<?= ($hasToken && $customQueriesActive) ? '' : 'display: none;' ?>">
            <div class="card-body">
                <h5 class="card-title">API Custom Query Documentation</h5>
                <p>
                    The Custom Query API allows you to access queries saved in the Database Query Tool via this API.
                </p>
                <p>
                    <span><strong>The return value will be a JSON object with the following structure:</strong></span>
                    <ul>
                        <li><code>data</code> - An array of objects with the query results</li>
                        <li><code>query</code> - The SQL query text</li>
                    </ul>
                </p>
                <h4>Available Custom Queries</h4>
                <table class="table table-striped table-sm align-middle text-center table-bordered table-hover">
                    <thead>
                        <tr>
                            <th>Folder</th>
                            <th>Query Name</th>
                            <th>Query ID (qid) - use this in your API calls</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                            if (empty($allowedQueries)) { ?>
                            <tr>
                                <td colspan="3" class="text-center">No custom queries available</td>
                            </tr>
                        <?php } else {
                        // getAllCustomQueries() has already escaped these values for HTML; escaping them again would show "&amp;" etc.
                        foreach ($allowedQueries as $query) { ?>
                            <tr>
                                <td><?= $query['folder'] ?></td>
                                <td><?= $query['title'] ?></td>
                                <td><?= $query['value'] ?></td>
                            </tr>
                        <?php }} ?>
                    </tbody>
                </table>
            </div>
        </div>
</div>
<style>
    .api_url {
        user-select: all;
        font-size: 1.2em;
        font-family: monospace;
    }
</style>
<script>
    $(function() {
        const module = <?=$module->getJavascriptModuleObjectName()?>;
        const customQueriesActive = <?= json_encode((bool) $customQueriesActive) ?>;

        $('#generate-token').on('click', function() {
            module.ajax('generate-token').then(function(response) {
                $('#truncated-token-container').hide();
                $('#api-token').text(response.token);
                $('#api-token-container').show();
                $('.button-row').hide();
                $('#api-documentation').show();
                $('#apiReportDocumentation').show();
                if (customQueriesActive) {
                    $('#apiQueryDocumentation').show();
                }
                $('.api-url-token').text(response.token);
                $('#no-token-card').toggleClass('bg-danger-subtle bg-success-subtle');
                $('#no-token-title').text('API Token Generated');
            }).catch(function(err) {
                console.error(err);
            });
        });
        $('#delete-token').on('click', function() {
            module.ajax('delete-token').then(function(response) {
                document.location.reload();
            }).catch(function(err) {
                console.error(err);
            });
        });
    })
</script>