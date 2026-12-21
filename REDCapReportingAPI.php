<?php

namespace YaleREDCap\REDCapReportingAPI;

/**
 * @property \ExternalModules\Framework $framework
 * @see Framework
 */

 class REDCapReportingAPI extends \ExternalModules\AbstractExternalModule
 {

    public function redcap_module_configuration_settings($project_id, $settings) {
        try {
            $users = $this->getAllUsers();
            $customQueries = $this->getAllCustomQueries();

            $settings = array_map(function($setting) use ($users, $customQueries) {
                if (isset($setting['key']) && $setting['key'] === 'user') {
                    $setting['choices'] = $users;
                }
                if (isset($setting['key']) && $setting['key'] === 'database_query_tool_queries') {
                    $setting['choices'] = $customQueries;
                }
                return $setting;
            }, $settings);
        } catch (\Throwable $e) {
            $this->log("configuration settings error", ['error' => $e->getMessage()]);
        } finally {
            return $settings;
        }
    }

    public function redcap_module_link_check_display($project_id, $link) {
        $username = $this->framework->getUser()->getUserName();
        $userAllowed = $this->isUserAllowed($username);
        $apiEnabled = $this->isApiEnabled();
        if (!$userAllowed || !$apiEnabled) {
            return null;
        }
        return $link;
    }

    public function redcap_module_ajax($action, $payload, $project_id, $record, $instrument, $event_id, $repeat_instance, $survey_hash, $response_id, $survey_queue_hash, $page, $page_full, $user_id, $group_id) {
        try {
            if (!$this->isUserAllowed($user_id)) {
                return null;
            }

            if ($action === 'generate-token') {
                $token = $this->generateAPIToken();
                $truncatedToken = $this->setToken($user_id, $token);
                $this->log("set token", ['token' => $truncatedToken, 'token_holder' => $user_id]);
                return [
                    'token' => $token,
                    'truncated_token' => $truncatedToken
                ];
            } elseif ($action === 'delete-token') {
                $this->setToken($user_id, '');
                $this->log("delete token", ['token_holder' => $user_id]);
                return;
            } else {
                return null;
            }
        } catch (\Throwable $e) {
            $this->log("ajax error", ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function getAllUsers() {
        $users = [];
        $sql = "SELECT username, CONCAT(user_firstname, ' ', user_lastname, ' (', username, ')') name FROM redcap_user_information WHERE super_user = 1 ORDER BY user_lastname, user_firstname, username";
        $result = $this->framework->query($sql, []);
        while ($row = $result->fetch_assoc()) {
            $users[] = [
                'value' => $row['username'],
                'name' => $row['name'],
            ];
        }
        return $this->framework->escape($users);
    }

    public function getAllCustomQueries() {
        try {
            // $sql = "SELECT qid, title FROM redcap_custom_queries";
            $sql = "SELECT q.qid, q.title, q.query, f.name folder FROM redcap_custom_queries q
                    LEFT JOIN redcap_custom_queries_folders_items i 
                    ON i.qid = q.qid
                    LEFT JOIN redcap_custom_queries_folders f
                    ON f.folder_id = i.folder_id
                    ORDER BY position,q.qid";
            $result = $this->framework->query($sql, []);
            $queries = [];
            $index = 1;
            while ($row = $result->fetch_assoc()) {
                $queries[] = [
                    'value' => $row['qid'],
                    'name' => $row['title'] . ' (qid: ' . $row['qid'] . ')',
                    'title' => $row['title'],
                    'folder' => $row['folder'] ?? '',
                ];
            }
            return $this->framework->escape($queries);
        } catch (\Throwable $e) {
            $this->log("getCustomQueries error", ['error' => $e->getMessage()]);
            return [];
        }
    }
    
    public function getAllowedUser(string $username) {
        if (empty($username) || !$this->isUserAllowed($username)) {
            return null;
        }

        $tokens = $this->framework->getSystemSetting('token') ?? [];
        $truncatedTokens = $this->framework->getSystemSetting('truncated_token') ?? [];

        return [
            'user' => $username,
            'token' => $tokens[$username],
            'truncated_token' => $truncatedTokens[$username]
        ];
    }

    public function isUserAllowed(string $username) : bool {
        $users = $this->framework->getSystemSetting('user') ?? [];
        return in_array($username, $users, true);
    }

    public function isQueryAllowed($qid) : bool {
        $queries = $this->framework->getSystemSetting('database_query_tool_queries') ?? [];
        return in_array($qid, $queries, true);
    }

    public function getAllowedQueries() : array {
        $queries = $this->getAllCustomQueries();
        if (empty($queries)) {
            return [];
        }
        return array_filter($queries, function($query) {
            return $this->isQueryAllowed($query['value']);
        });
    }

    public function hasValidToken(string $username) : bool {
        $user = $this->getAllowedUser($username);
        if (empty($user)) {
            return false;
        }
        return !empty($user['token']);
    }

    public function isApiEnabled() : bool {
        return $this->framework->getSystemSetting('api_enabled') ?? false;
    }

    public function areDatabaseQueryToolQueriesAllowed() : bool {
        return $this->framework->getSystemSetting('database_query_tool_queries_enabled') ?? false;
    }

    public function getTruncatedToken(string $username) : string {
        $user = $this->getAllowedUser($username);
        if (empty($user)) {
            return '...';
        }
        return $user['truncated_token'] ?? '...';
    }

    private function generateAPIToken() : string {
        return strtoupper(bin2hex(random_bytes(16)));
    }
    public function setToken(string $username, string $token) : string {

        if (empty($username) || !$this->isUserAllowed($username)) {
            return '';
        }

        if (empty($token)) {
            $truncatedToken = $hashedToken = '';
        } else {
            $truncatedToken = substr($token, 0, 4) . '...';
            $hashedToken = password_hash($token, PASSWORD_DEFAULT);
        }

        $tokens = $this->framework->getSystemSetting('token') ?? [];
        $truncatedTokens = $this->framework->getSystemSetting('truncated_token') ?? [];
        $tokens[$username] = $hashedToken;
        $truncatedTokens[$username] = $truncatedToken;
        $this->framework->setSystemSetting('token', $tokens);
        $this->framework->setSystemSetting('truncated_token', $truncatedTokens);
        
        return $truncatedToken;
    }

    public function getApiUrl() : string {
        $url = $this->framework->getUrl('api.php', true, true);
        return $url;
    }

    public function handleApi($token, $request) {
        $error = null;
        $user = $this->validateUser($token);
        $requestedQuery = trim($request['query'] ?? '');
        $requestedReport = trim($request['report'] ?? '');

        if (!$this->isApiEnabled()) {
            $error = ['error' => 'API is disabled', 'errorCode' => 503];
        } else if (!$user) {
            $error = ['error' => 'Invalid token', 'errorCode' => 403];
        } else if (empty($request)) {
            $error = ['error' => 'No report or query specified', 'errorCode' => 400];
        } else if ($requestedReport !== '' && $requestedQuery !== '') {
            $error = ['error' => 'Cannot specify both report and query', 'errorCode' => 400];
        } else if (!$this->areDatabaseQueryToolQueriesAllowed() && $requestedQuery !== ''){
            $error = ['error' => 'Database query tool queries are not allowed', 'errorCode' => 403];
        } else if ($requestedQuery !== '' && !$this->isQueryAllowed($requestedQuery)) {
            $error = ['error' => 'Query is not allowed', 'errorCode' => 403];
        }

        if ($error) {
            $this->log("Reporting API error", ['error' => $error['error'], 'user' => $user, 'request' => json_encode($request)]);
            return $error;
        }

        if ($requestedReport !== '') {
            $result = $this->getReport($requestedReport);
        } else if ($requestedQuery !== '' && $this->isQueryAllowed($requestedQuery)) {
            $result = $this->getQuery($requestedQuery);
        } else {
            $result = ['error' => 'Invalid request', 'errorCode' => 400];
        }

        if (isset($result['error'])) {
            $this->log("Reporting API error", ['error' => $result['error'], 'user' => $user, 'request' => json_encode($request)]);
        } else {
            $this->log("Reporting API success", ['user' => $user, 'request' => json_encode($request)]);
        }
        return $result;
    }

    public function validateUser($token) : string|bool {
        $tokens = $this->framework->getSystemSetting('token') ?? [];

        foreach ($tokens as $user => $candidateToken) {
            if (password_verify($token, $candidateToken) && $this->isUserAllowed($user)) {
                return $user;
            }
        }
        return false;
    }

    private function getReport($reportName) {
        if ($reportName === 'project_housekeeping') {
            return $this->getProjectsReport();
        } else {
            return ['error' => 'Invalid report name', 'errorCode' => 400];
        }
    }

    /**
     * Returns semicolon separated list of enabled external modules for a project
     * "Enabled" means any of the following:
     * 1. Module is not disabled system-wide and is enabled for the project
     * 2. Module is not disabled system-wide and is enabled for all projects by default and is not disabled for the project
     * 
     * The returned value is the directory prefix of the external module(s)
     * 
     * @param int|string $project_id
     * @return string
     */
    private function getEnabledExternalModules($project_id) {
        $modules = $this->framework->getEnabledModules($project_id) ?? [];
        return implode(';', array_keys($modules));
    }

    private function getProjectsReport() {
        $sql = "SELECT 
                    p.project_id,
                    p.app_title 'project_name',
                    p.online_offline 'project_online',
                    CASE
                        WHEN p.date_deleted IS NOT NULL THEN 4
                        WHEN p.completed_time IS NOT NULL THEN 3
                        ELSE p.status
                    END 'project_status',
                    p.creation_time 'project_created_on',
                    u.username 'project_created_by',
                    p.project_irb_number,
                    p.surveys_enabled 'surveys',
                    COALESCE(e.active, 0) * p.surveys_enabled 'econsent',
                    ur.users 'project_users',
                    ur.design 'project_design',
                    ur.userrights 'project_userrights',
                    (
                        SELECT `value` FROM redcap_config WHERE field_name = 'redcap_base_url'
                    ) 'project_phostid',
                    IF (p.twilio_enabled = 1 AND p.mosio_api_key IS NOT NULL, 1, 0) mosio,
                    IF (p.twilio_enabled = 1 AND p.twilio_account_sid IS NOT NULL, 1, 0) twilio,
                    IF (p.realtime_webservice_enabled AND p.realtime_webservice_type = 'FHIR', 1, 0) cdis,
                    IF (p.mycap_enabled, 1, 0) mycap,
                    IF (mad.mobile, 1, 0) mobile,
                    IF (mlm.active_languages > 1, 1, 0) mlm,
                    IF (api.api = 1, 1, 0) api,
                    IF (em.em = 1, 1, 0) em,
                    rcs.record_count records,
                    p.project_pi_firstname pifname,
                    p.project_pi_lastname pilname,
                    p.project_pi_email piemail,
                    p.project_note projectnotes,
                    p.purpose purpose,
                    IF(purpose = 1, purpose_other, NULL) purpose_oth,
                    IF(purpose = 2 AND purpose_other LIKE '%0%', 1, NULL) researchtype___0,
                    IF(purpose = 2 AND purpose_other LIKE '%1%', 1, NULL) researchtype___1,
                    IF(purpose = 2 AND purpose_other LIKE '%2%', 1, NULL) researchtype___2,
                    IF(purpose = 2 AND purpose_other LIKE '%3%', 1, NULL) researchtype___3,
                    IF(purpose = 2 AND purpose_other LIKE '%4%', 1, NULL) researchtype___4,
                    IF(purpose = 2 AND purpose_other LIKE '%5%', 1, NULL) researchtype___5,
                    IF(purpose = 2 AND purpose_other LIKE '%6%', 1, NULL) researchtype___6,
                    IF(purpose = 2 AND purpose_other LIKE '%7%', 1, NULL) researchtype___7,
                    COALESCE(md.field_count, 0) field_count,
                    COALESCE(md.instrument_count, 0) instrument_count,
                    COALESCE(ev.arm_count, 0) arm_count,
                    COALESCE(ev.event_count, 0) event_count,
                    IF(p.repeatforms = 1 AND ev.event_count > 1, 1, 0) longitudinal,
                    COALESCE(rpt.repeating_instrument_count, 0) repeating_instruments,
                    COALESCE(rpt.repeating_event_count, 0) repeating_events,
                    COALESCE(dag.dag_count, 0) dags,
                    COALESCE(alerts.alert_count, 0) alerts,
                    COALESCE(edocs.file_count, 0) file_count,
                    COALESCE(edocs.file_bytes, 0) file_bytes,
                    p.last_logged_event_exclude_exports last_activity,
                    IF(p.randomization = 1 AND rnd.alloc_rows > 0, 1, 0) randomization,
                    IF(p.data_resolution_enabled = 2, 1, 0) data_resolution_workflow,
                    IF(p.double_data_entry = 1, 1, 0) double_data_entry,
                    IF(p.datamart_enabled = 1, 1, 0) datamart,
                    COALESCE(emc.em_count, 0) external_module_count,
                    req.username project_requested_by,
                    p.production_time,
                    p.completed_time,
                    p.date_deleted,
                    p.count_project

                FROM redcap_projects p
                LEFT JOIN redcap_user_information u
                ON p.created_by = u.ui_id
                LEFT JOIN (
                    -- All three user lists in one pass over redcap_user_rights, one row per project. A user's
                    -- role, if any, decides their privileges. GROUP_CONCAT skips NULLs, so a list is NULL when
                    -- nobody qualifies. (Joining the user rights table once per list multiplied the rows of
                    -- large projects into millions before grouping.)
                    SELECT rights.project_id,
                        GROUP_CONCAT(rights.username ORDER BY rights.username SEPARATOR ';') users,
                        GROUP_CONCAT(
                            IF(COALESCE(roles.design, rights.design) = 1, rights.username, NULL)
                            ORDER BY rights.username SEPARATOR ';'
                        ) design,
                        GROUP_CONCAT(
                            IF(COALESCE(roles.user_rights, rights.user_rights) = 1, rights.username, NULL)
                            ORDER BY rights.username SEPARATOR ';'
                        ) userrights
                    FROM redcap_user_rights rights
                    LEFT JOIN redcap_user_roles roles
                    ON rights.role_id = roles.role_id
                    GROUP BY rights.project_id
                ) AS ur
                ON p.project_id = ur.project_id
                LEFT JOIN (
                    SELECT 
                        project_id, 
                        IF(SUM(active) > 0, 1, 0) 'active'
                    FROM redcap_econsent 
                    GROUP BY project_id
                ) AS e
                ON p.project_id = e.project_id
                LEFT JOIN (
                    SELECT project_id, 1 mobile 
                    FROM redcap_mobile_app_devices
                    WHERE revoked <> 1
                    GROUP BY project_id
                ) AS mad
                ON p.project_id = mad.project_id
                LEFT JOIN (
                    SELECT project_id, 
                    COUNT(value) active_languages 
                    FROM redcap_multilanguage_config
                    WHERE name = 'active'
                    AND project_id IS NOT NULL
                    AND project_id NOT IN (
                        SELECT project_id 
                        FROM redcap_multilanguage_config 
                        WHERE name = 'disabled' 
                        AND value = 1
                    )
                    GROUP BY project_id
                ) AS mlm
                ON p.project_id = mlm.project_id
                LEFT JOIN (
                    SELECT project_id, 
                    1 api 
                    FROM redcap_user_rights
                    WHERE api_token IS NOT NULL
                    GROUP BY project_id
                ) AS api
                ON p.project_id = api.project_id
                LEFT JOIN (
                    SELECT project_id, 1 em 
                    FROM redcap_external_module_settings
                    WHERE `key` = 'enabled'
                    AND `value` = 'true'
                    AND external_module_id IN (
                        SELECT external_module_id 
                        FROM redcap_external_module_settings 
                        WHERE `key` = 'version'
                    )
                    AND project_id IS NOT NULL
                    GROUP BY project_id
                ) em
                ON p.project_id = em.project_id
                -- Every join matches at most one row per project, so the query needs no GROUP BY
                LEFT JOIN redcap_record_counts rcs
                ON p.project_id = rcs.project_id
                LEFT JOIN (
                    -- Excludes descriptive fields and the auto-generated <form>_complete status fields
                    SELECT project_id,
                        SUM(element_type <> 'descriptive' AND field_name <> CONCAT(form_name, '_complete')) field_count,
                        COUNT(DISTINCT form_name) instrument_count
                    FROM redcap_metadata
                    GROUP BY project_id
                ) md
                ON p.project_id = md.project_id
                LEFT JOIN (
                    SELECT arms.project_id,
                        COUNT(DISTINCT arms.arm_id) arm_count,
                        COUNT(events.event_id) event_count
                    FROM redcap_events_arms arms
                    LEFT JOIN redcap_events_metadata events
                    ON arms.arm_id = events.arm_id
                    GROUP BY arms.project_id
                ) ev
                ON p.project_id = ev.project_id
                LEFT JOIN (
                    -- A row with a form_name is a repeating instrument; a row without one is a repeating event
                    SELECT arms.project_id,
                        SUM(er.form_name IS NOT NULL) repeating_instrument_count,
                        SUM(er.form_name IS NULL) repeating_event_count
                    FROM redcap_events_repeat er
                    JOIN redcap_events_metadata events
                    ON er.event_id = events.event_id
                    JOIN redcap_events_arms arms
                    ON events.arm_id = arms.arm_id
                    GROUP BY arms.project_id
                ) rpt
                ON p.project_id = rpt.project_id
                LEFT JOIN (
                    SELECT project_id, COUNT(*) dag_count
                    FROM redcap_data_access_groups
                    GROUP BY project_id
                ) dag
                ON p.project_id = dag.project_id
                LEFT JOIN (
                    -- email_deleted = 1 means the alert has been deactivated
                    SELECT project_id, COUNT(*) alert_count
                    FROM redcap_alerts
                    WHERE email_deleted = 0
                    GROUP BY project_id
                ) alerts
                ON p.project_id = alerts.project_id
                LEFT JOIN (
                    -- Files still on the server: not yet permanently removed by the REDCap cron
                    SELECT project_id, COUNT(*) file_count, SUM(doc_size) file_bytes
                    FROM redcap_edocs_metadata
                    WHERE project_id IS NOT NULL
                    AND date_deleted_server IS NULL
                    GROUP BY project_id
                ) edocs
                ON p.project_id = edocs.project_id
                LEFT JOIN (
                    -- Allocation rows for the table matching the project's current status (dev while in development, prod after)
                    SELECT rz.project_id,
                        SUM(a.project_status = IF(pp.status > 0, 1, 0)) alloc_rows
                    FROM redcap_randomization rz
                    JOIN redcap_projects pp
                    ON rz.project_id = pp.project_id
                    LEFT JOIN redcap_randomization_allocation a
                    ON rz.rid = a.rid
                    GROUP BY rz.project_id
                ) rnd
                ON p.project_id = rnd.project_id
                LEFT JOIN (
                    -- Modules enabled on the project itself (not 'enabled for all projects' defaults), same rule as the em column
                    SELECT ems.project_id, COUNT(DISTINCT ems.external_module_id) em_count
                    FROM redcap_external_module_settings ems
                    WHERE ems.`key` = 'enabled'
                    AND ems.`value` = 'true'
                    AND ems.project_id IS NOT NULL
                    AND ems.external_module_id IN (
                        SELECT external_module_id
                        FROM redcap_external_module_settings
                        WHERE `key` = 'version'
                        AND project_id IS NULL
                    )
                    GROUP BY ems.project_id
                ) emc
                ON p.project_id = emc.project_id
                LEFT JOIN (
                    -- Requester of the first 'new project' or 'copy project' To-Do List request for the project
                    SELECT t.project_id, ui.username
                    FROM redcap_todo_list t
                    JOIN (
                        SELECT project_id, MIN(request_id) request_id
                        FROM redcap_todo_list
                        WHERE todo_type IN ('new project', 'copy project')
                        AND project_id IS NOT NULL
                        GROUP BY project_id
                    ) first_request
                    ON t.request_id = first_request.request_id
                    JOIN redcap_user_information ui
                    ON t.request_from = ui.ui_id
                ) req
                ON p.project_id = req.project_id";
        $groupConcatMaxLen = null;
        try {
            // GROUP_CONCAT output is cut off at group_concat_max_len (1024 bytes by default), which would
            // silently truncate the user lists of large projects
            $groupConcatMaxLen = $this->framework->query('SELECT @@SESSION.group_concat_max_len', [])->fetch_row()[0];
            $this->framework->query('SET SESSION group_concat_max_len = 4294967295', []);

            $result = $this->framework->query($sql, []);
            $projects = [];
            while ($row = $result->fetch_assoc()) {
                // REDCap's cron regularly purges cached record counts, so count the records when the cache is empty
                if ($row['records'] === null) {
                    $recordCount = \Records::getRecordCount($row['project_id']);
                    $row['records'] = $recordCount === false ? null : (string) $recordCount;
                }
                $row['enabled_external_modules'] = $this->getEnabledExternalModules($row['project_id']);
                $projects[] = $row;
            }
            return $projects;
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage(), 'errorCode' => 500];
        } finally {
            if ($groupConcatMaxLen !== null) {
                $this->framework->query('SET SESSION group_concat_max_len = ?', [(int) $groupConcatMaxLen]);
            }
        }
    }

    private static function getProjectStatus($project) {
        if (!empty($project['completed_time'])) {
            return 'Completed';
        }
        $status = $project['status'];
        if ($status == 0) {
            return 'Development';
        } elseif ($status == 1) {
            return 'Production';
        } elseif ($status == 2) {
            return 'Analysis/Cleanup';
        } else {
            return 'Unknown';
        }
    }

    private function getQuery($queryNumber) {
        try {
            $queryNumber = (int)$queryNumber;
            if ($queryNumber < 1) {
                return ['error' => 'Invalid query number', 'errorCode' => 400];
            }
            $query = $this->getQueryByNumber($queryNumber);
            if (empty($query)) {
                return ['error' => 'Invalid query number', 'errorCode' => 400];
            }
            $cleanedQuery = $this->cleanQuery($query);
            if (empty($cleanedQuery)) {
                return ['error' => 'Invalid query', 'errorCode' => 400];
            }
            $result = $this->framework->query($cleanedQuery, []);
            $data = [];
            while ($row = $result->fetch_assoc()) {
                $data[] = $row;
            }
            return ['data' => $data, 'query' => $query];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage(), 'errorCode' => 500];
        }
    }

    private function cleanQuery($sql, $options = []) {
        if (!isset($options['noop'])) {
            $sqlClean = trim($sql);
            if (empty($sqlClean)) {
                return '';
            }
            // Remove all lines that start with a comment
            $sqlClean = preg_replace('/^\s*--.*$/m', '', $sqlClean);
            // Remove all lines that start with a hash
            $sqlClean = preg_replace('/^\s*#.*$/m', '', $sqlClean);
            // Remove all lines that start with a forward slash and asterisk
            $sqlClean = preg_replace('/^\s*\/\*.*?\*\//s', '', $sqlClean);
            // Remove all lines that start with an asterisk
            $sqlClean = preg_replace('/^\s*\*.*$/m', '', $sqlClean);
            if (stripos($sqlClean, 'SELECT ') !== 0) {
                $this->log("cleanQuery error", ['error' => 'SQL query does not start with SELECT']);
                return '';
            }
        }
        return $sqlClean;
    }

    private function getQueryByNumber($queryNumber) {
        try {
            $sql = "SELECT query FROM redcap_custom_queries WHERE qid = ?";
            if (empty($sql)) {
                $this->log("getQueryByNumber error", ['error' => 'SQL query is empty']);
                return null;
            }
            $result = $this->framework->query($sql, [$queryNumber]);
            if (empty($result)) {
                return null;
            }
            $row = $result->fetch_assoc();
            if (empty($row)) {
                return null;
            }
            return $row['query'];
        } catch (\Throwable $e) {
            $this->log("getQueryByNumber error", ['error' => $e->getMessage()]);
            return null;
        }
    }

    /** 
     * Get header Authorization
     * */
    private function getAuthorizationHeader(){
        $headers = '';
        if (isset($_SERVER['Authorization'])) {
            $headers = trim($_SERVER["Authorization"]);
        }
        else if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $headers = trim($_SERVER["HTTP_AUTHORIZATION"]);
        } elseif (function_exists('apache_request_headers')) {
            $requestHeaders = apache_request_headers();
            $requestHeaders = array_combine(array_map('ucwords', array_keys($requestHeaders)), array_values($requestHeaders));
            if (isset($requestHeaders['Authorization'])) {
                $headers = trim($requestHeaders['Authorization']);
            }
        }
        return $headers;
    }

    /**
     * Get access token from header
     * */
    public function getBearerToken() {
        $headers = $this->getAuthorizationHeader();
        if (!empty($headers)) {
            if (preg_match('/Bearer\s+(\S+)/i', $headers, $matches)) {
                return $matches[1];
            }
        }
        return null;
    }

}
