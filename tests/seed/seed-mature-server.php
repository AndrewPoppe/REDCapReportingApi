<?php
/**
 * Fills a disposable REDCap database so that it looks like a mature, long-lived REDCap server:
 * about 10,000 projects created over 16 years and 6,000 users, with the long tails such a server
 * has (projects with hundreds of users, users in hundreds of projects, orphaned projects, roles
 * whose rights differ from the users' own, modules that were disabled system-wide years ago,
 * record counts that REDCap's cron has purged, titles in many scripts, ...).
 *
 * It fills the tables that the Project Housekeeping report reads, plus the structure every real
 * project has (an arm, an event, a record ID field). Each project's expected report row is worked
 * out from the generated data, not by querying the database, and written to standard output as
 * JSON (the "manifest"). The end-to-end tests compare the report against it.
 *
 * Run it inside the REDCap container, once, on a throwaway server (never one with real data):
 *
 *   php /var/www/html/modules/redcap_reporting_api_v99/tests/seed/seed-mature-server.php > manifest.json
 *
 * Options:
 *   --projects=N  number of projects            (default 10000)
 *   --users=N     number of users                (default 6000)
 *   --seed=N      random seed                    (default 20261221; same seed, same data)
 *   --force       seed again although the database has been seeded already
 *
 * Progress messages go to standard error.
 */

// A namespace keeps this script's helper functions from clashing with REDCap's global functions
namespace YaleREDCap\REDCapReportingAPI\Tests\Seed;

const SEED_MARKER = 'reporting_api_test_seed';

// ---------------------------------------------------------------------------------------------
// Options and database connection
// ---------------------------------------------------------------------------------------------

$options = getopt('', [ 'projects::', 'users::', 'seed::', 'force' ]);
$numProjects = (int) ($options['projects'] ?? 10000);
$numUsers    = (int) ($options['users'] ?? 6000);
$seed        = (int) ($options['seed'] ?? 20261221);
$force       = isset($options['force']);

if ( $numProjects < 50 || $numUsers < 50 ) {
    fail('--projects and --users must each be at least 50');
}

// database.php sits in the REDCap webroot: <webroot>/modules/<module>/tests/seed/this-file
$databasePhp = dirname(__DIR__, 4) . '/database.php';
if ( !is_file($databasePhp) ) {
    fail("Cannot find REDCap's database.php at {$databasePhp}");
}
$hostname = $db = $username = $password = null;
require $databasePhp;

// REDCap's own classes say which data and log tables this server has (the list grows with new
// REDCap versions), so that the seeded projects are spread over them the way REDCap does it
require dirname(__DIR__, 4) . '/redcap_connect.php';
$dataTables = \Records::getDataTables();
$legacyDataTables = array_values(array_diff($dataTables, \Records::getDataTables(true)));
$logEventTables = \Logging::getLogEventTables();
if ( empty($dataTables) || empty($legacyDataTables) || empty($logEventTables) ) {
    fail('REDCap did not report its data and log tables');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
[ $host, $port ] = array_pad(explode(':', $hostname, 2), 2, null);
$mysqli = new \mysqli($host, $username, $password, $db, $port ? (int) $port : 3306);
$mysqli->set_charset('utf8mb4');

$existing = scalar("SELECT value FROM redcap_config WHERE field_name = '" . SEED_MARKER . "'");
if ( $existing !== null && !$force ) {
    fail('This database has been seeded already (' . $existing . '). Use --force to add another set of projects.');
}
$projectsBefore = (int) scalar('SELECT COUNT(*) FROM redcap_projects');
if ( $projectsBefore > 500 && !$force ) {
    fail("The database already has {$projectsBefore} projects. This script is meant for a throwaway test server; use --force if that is what this is.");
}

mt_srand($seed);
$now       = time();
$baseUrl   = scalar("SELECT value FROM redcap_config WHERE field_name = 'redcap_base_url'");
$startedAt = microtime(true);

// ---------------------------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------------------------

function fail(string $message) : void
{
    fwrite(STDERR, "seed-mature-server: {$message}\n");
    exit(1);
}

function progress(string $message) : void
{
    global $startedAt;
    fwrite(STDERR, sprintf("[%6.1fs] %s\n", microtime(true) - $startedAt, $message));
}

function scalar(string $sql)
{
    global $mysqli;
    $row = $mysqli->query($sql)->fetch_row();
    return $row === null ? null : $row[0];
}

/** Uniform random float in [0, 1) */
function rnd() : float
{
    return mt_rand() / (mt_getrandmax() + 1);
}

function chance(float $p) : bool
{
    return rnd() < $p;
}

function between(int $min, int $max) : int
{
    return mt_rand($min, $max);
}

/** @param array $items */
function pick(array $items)
{
    return $items[mt_rand(0, count($items) - 1)];
}

/**
 * Pick a key of $weights with probability proportional to its value.
 * @param array<string|int, float> $weights
 */
function weighted(array $weights)
{
    $r = rnd() * array_sum($weights);
    foreach ( $weights as $key => $weight ) {
        $r -= $weight;
        if ( $r < 0 ) {
            return $key;
        }
    }
    return array_key_last($weights);
}

/** Pick $n distinct elements of $items */
function sample(array $items, int $n) : array
{
    $n = min($n, count($items));
    $keys = $n === 0 ? [] : (array) array_rand($items, $n);
    shuffle($keys);
    return array_map(fn ($k) => $items[$k], $keys);
}

function datetime(int $timestamp) : string
{
    return date('Y-m-d H:i:s', $timestamp);
}

function hex(int $bytes) : string
{
    $s = '';
    for ( $i = 0; $i < $bytes; $i++ ) {
        $s .= sprintf('%02X', mt_rand(0, 255));
    }
    return $s;
}

/**
 * Buffers rows for one table and writes them with multi-row INSERTs when flush() is called.
 * Rows are only written by flush(), so that parent rows (projects) can be written before the
 * rows that refer to them.
 */
class BulkInserter
{
    private array $rows = [];
    public int $total = 0;

    public function __construct(private \mysqli $mysqli, private string $table, private array $columns, private int $batch = 1000)
    {
    }

    public function add(array $row) : void
    {
        $this->rows[] = $row;
    }

    public function flush() : void
    {
        $columns = implode(',', array_map(fn ($c) => "`{$c}`", $this->columns));
        foreach ( array_chunk($this->rows, $this->batch) as $chunk ) {
            $values = [];
            foreach ( $chunk as $row ) {
                $cells = [];
                foreach ( $this->columns as $column ) {
                    $value = $row[$column] ?? null;
                    $cells[] = $value === null ? 'NULL' : "'" . $this->mysqli->real_escape_string((string) $value) . "'";
                }
                $values[] = '(' . implode(',', $cells) . ')';
            }
            $this->mysqli->query("INSERT INTO `{$this->table}` ({$columns}) VALUES " . implode(',', $values));
            $this->total += count($chunk);
        }
        $this->rows = [];
    }
}

// ---------------------------------------------------------------------------------------------
// Vocabulary
// ---------------------------------------------------------------------------------------------

$firstNames = [ 'James', 'Mary', 'Robert', 'Patricia', 'John', 'Jennifer', 'Michael', 'Linda', 'David', 'Elizabeth',
    'William', 'Barbara', 'Richard', 'Susan', 'Joseph', 'Jessica', 'Thomas', 'Sarah', 'Wei', 'Priya', 'Mohammed',
    'Fatima', 'Hiroshi', 'Yuki', 'Olga', 'Sven', 'Chidi', 'Ngozi', 'Mateo', 'Sofía', 'José', 'Zoë', 'François',
    'Søren', 'Ana', 'Lucía', 'Aarav', 'Ananya', 'Dmitri', 'Ingrid', 'Kwame', 'Amara', 'Liam', 'Noah', 'Emma',
    'Olivia', 'Ava', 'Isabella', 'Ethan', 'Mia', 'Jun', 'Mei', 'Tariq', 'Leila', 'Björn', 'Siobhán', 'Rafael', 'Camila' ];
$lastNames = [ 'Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Garcia', 'Miller', 'Davis', 'Rodriguez', 'Martinez',
    'Hernandez', 'Lopez', 'Gonzalez', 'Wilson', 'Anderson', 'Thomas', 'Taylor', 'Moore', 'Jackson', 'Martin', 'Lee',
    'Perez', 'Thompson', 'White', 'Harris', 'Sanchez', 'Clark', 'Ramirez', 'Lewis', 'Robinson', 'Walker', 'Young',
    'Allen', 'King', 'Wright', 'Scott', 'Torres', 'Nguyen', 'Hill', 'Flores', 'Green', 'Adams', 'Nelson', 'Baker',
    'Chen', 'Wang', 'Li', 'Zhang', 'Patel', 'Shah', 'Kim', 'Park', 'Okafor', 'Mensah', 'Müller', 'Schmidt', 'Novak',
    "O'Brien", 'Kowalski', 'Ivanova', 'Tanaka', 'Suzuki', 'Rossi', 'Haddad', 'Cohen', 'Silva', 'Pereira', 'Dubois' ];
$topics = [ 'Diabetes', 'Hypertension', 'Asthma', 'COVID-19', 'Influenza', 'Breast Cancer', 'Lung Cancer', 'Prostate Cancer',
    'Heart Failure', 'Stroke', 'Depression', 'Anxiety', 'Opioid Use', 'Alcohol Use', 'Smoking Cessation', 'Obesity',
    'Pediatric Asthma', 'Sickle Cell', 'HIV', 'Hepatitis C', 'Kidney Transplant', 'Liver Transplant', 'Sepsis',
    'Delirium', 'Dementia', 'Parkinson\'s', 'Multiple Sclerosis', 'Epilepsy', 'Migraine', 'Chronic Pain', 'Long COVID',
    'Prenatal Care', 'Neonatal ICU', 'Vaccine Hesitancy', 'Telehealth', 'Medication Adherence', 'Falls Prevention',
    'Hand Hygiene', 'Surgical Site Infection', 'Readmissions', 'Emergency Department', 'Sleep Apnea', 'Glaucoma' ];
$studyTypes = [ 'Registry', 'Cohort Study', 'Pilot', 'RCT', 'Survey', 'Biobank', 'Chart Review', 'Feasibility Study',
    'QI Project', 'Needs Assessment', 'Database', 'Follow-up Study', 'Screening Program', 'Natural History Study',
    'Phase II Trial', 'Phase III Trial', 'Outcomes Study', 'Tracker', 'Evaluation', 'Intake Form' ];
$operational = [ 'Staff Onboarding', 'Equipment Inventory', 'Room Booking', 'Training Sign-up', 'Course Evaluation',
    'Grand Rounds Feedback', 'Event Registration', 'Volunteer Tracking', 'Lab Sample Log', 'Incident Reports',
    'Annual Retreat RSVP', 'Fellowship Applications', 'Seminar Attendance', 'IT Requests', 'Badge Requests' ];
$practice = [ 'Test project', 'My first project', 'Practice', 'REDCap training', 'Sandbox', 'test', 'Copy of test',
    'Demo database', 'Workshop exercise', 'Untitled', 'Playground', 'Example survey', 'Training - delete me' ];
// Titles and notes in other scripts, with quotes, markup and emoji
$unusualTitles = [ 'Étude sur la santé des aînés', 'Estudio de nutrición en niños – Fase II', '糖尿病患者の生活の質に関する調査',
    '慢性肾病患者登记', 'دراسة صحة القلب', 'מחקר שינה בקרב מתבגרים', 'Исследование качества сна', 'Γρίπη και εμβόλια',
    'Patients\' & Families\' "Voices" <Pilot>', 'COVID-19 🦠 Symptom Tracker', '🧪 Lab QC log', 'Ünïcödé — test ✓',
    'Back\\slash and 100% "quoted"', "Tab\tseparated title", 'Survey: <b>bold</b> &amp; escaped', 'Ăn uống và sức khỏe',
    'स्वास्थ्य सर्वेक्षण', '건강 설문조사 2024' ];
$notes = [ 'Funded by NIH R01.', 'Contact the PI before moving to production.', 'Data used for dissertation.',
    'Do not delete - needed for audit.', 'Migrated from Access database in 2012.', 'Department of Medicine pilot.',
    "Line one of the note.\nLine two of the note.\nLine three.", 'Moved to analysis after DSMB review.',
    'Billing code 4410-22.', 'Notes contain "quotes", <angle brackets> & ampersands.', 'Für Rückfragen: Studienbüro.',
    '研究室の内部プロジェクト', 'Sponsor: Acme Pharma 💊', '', 'See protocol v3.2 (2019-04-01).' ];
$purposeOther = [ 'Teaching', 'Surveys', 'Admin', 'Departmental tracking', 'Grant management', 'Student project', 'Other' ];
$roleTemplates = [
    [ 'name' => 'Principal Investigator', 'design' => 1, 'user_rights' => 1 ],
    [ 'name' => 'Study Coordinator',      'design' => 0, 'user_rights' => 1 ],
    [ 'name' => 'Data Manager',           'design' => 1, 'user_rights' => 0 ],
    [ 'name' => 'Data Entry',             'design' => 0, 'user_rights' => 0 ],
    [ 'name' => 'Statistician',           'design' => 0, 'user_rights' => 0 ],
    [ 'name' => 'Monitor (read-only)',    'design' => 0, 'user_rights' => 0 ],
    [ 'name' => 'Site Lead',              'design' => 0, 'user_rights' => 1 ],
    [ 'name' => 'Builder',                'design' => 1, 'user_rights' => 1 ],
];
$languages = [ 'en' => 'English', 'es' => 'Español', 'fr' => 'Français', 'zh' => '中文', 'ar' => 'العربية', 'pt' => 'Português', 'vi' => 'Tiếng Việt' ];
$emailDomains = [ 'example.edu', 'med.example.edu', 'example.org', 'partner-hospital.example', 'example.com' ];

// External modules installed over the years. Most are enabled system-wide (they have a
// 'version' row); some were disabled system-wide but still have project-level 'enabled' rows;
// a few are enabled on every project by default.
$moduleDefs = [];
$modulePrefixes = [ 'data_quality_dashboard', 'auto_record_generation', 'email_alerts', 'hide_submit', 'instance_table',
    'date_calculated_fields', 'vizr', 'big_data_import', 'form_render_skip_logic', 'survey_ui_tweaks', 'image_map',
    'econsent_framework', 'record_home_dashboard', 'unique_action_tag', 'multi_signature_consent', 'api_sync',
    'smart_variable_extras', 'field_annotation_tags', 'mycap_helper', 'project_ownership', 'redcap_mlm_helper',
    'cross_project_piping', 'randomization_helper', 'add_new_record_shortcut', 'sendgrid_mailer', 'legacy_pdf_tools',
    'old_survey_reminders', 'retired_alerts_plugin', 'flash_uploader', 'deprecated_calendar_sync' ];
foreach ( $modulePrefixes as $i => $prefix ) {
    $moduleDefs[$prefix] = [
        // The last 5 were disabled system-wide long ago
        'systemEnabled' => $i < count($modulePrefixes) - 5,
        // Two modules are enabled on all projects by default
        'enabledByDefault' => in_array($prefix, [ 'project_ownership', 'add_new_record_shortcut' ], true),
        // Popularity, for choosing modules to enable on projects
        'weight' => 1 / ($i + 1),
    ];
}

// ---------------------------------------------------------------------------------------------
// Starting IDs (the server may already hold a few projects and users)
// ---------------------------------------------------------------------------------------------

$nextUiId    = (int) scalar('SELECT COALESCE(MAX(ui_id), 0) + 1 FROM redcap_user_information');
$nextPid     = (int) scalar('SELECT COALESCE(MAX(project_id), 0) + 1 FROM redcap_projects');
$nextRoleId  = (int) scalar('SELECT COALESCE(MAX(role_id), 0) + 1 FROM redcap_user_roles');
$nextGroupId = (int) scalar('SELECT COALESCE(MAX(group_id), 0) + 1 FROM redcap_data_access_groups');
$nextArmId   = (int) scalar('SELECT COALESCE(MAX(arm_id), 0) + 1 FROM redcap_events_arms');
$nextEventId = (int) scalar('SELECT COALESCE(MAX(event_id), 0) + 1 FROM redcap_events_metadata');
$nextRid     = (int) scalar('SELECT COALESCE(MAX(rid), 0) + 1 FROM redcap_randomization');
$nextQid     = (int) scalar('SELECT COALESCE(MAX(qid), 0) + 1 FROM redcap_custom_queries');
$nextFolder  = (int) scalar('SELECT COALESCE(MAX(folder_id), 0) + 1 FROM redcap_custom_queries_folders');

$mysqli->query('SET SESSION foreign_key_checks = 1');

// ---------------------------------------------------------------------------------------------
// Users
// ---------------------------------------------------------------------------------------------

progress("Creating {$numUsers} users");
$userIns = new BulkInserter($mysqli, 'redcap_user_information', [ 'ui_id', 'username', 'user_email', 'user_firstname',
    'user_lastname', 'super_user', 'account_manager', 'admin_rights', 'user_creation', 'user_firstvisit',
    'user_lastactivity', 'user_lastlogin', 'user_suspended_time', 'user_expiration', 'user_sponsor', 'allow_create_db' ]);

$existingUsernames = [];
$r = $mysqli->query('SELECT username FROM redcap_user_information');
while ( $row = $r->fetch_row() ) {
    $existingUsernames[strtolower((string) $row[0])] = true;
}

$users = [];          // index => [ui_id, username]
$taken = $existingUsernames;
for ( $i = 0; $i < $numUsers; $i++ ) {
    $first = pick($firstNames);
    $last  = pick($lastNames);
    $style = weighted([ 'netid' => 75, 'dotted' => 15, 'email' => 10 ]);
    do {
        $ascii = fn ($s) => strtolower(preg_replace('/[^a-z]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $s)) ?: 'x');
        if ( $style === 'netid' ) {
            $candidate = substr($ascii($first), 0, 1) . substr($ascii($last), 0, 1) . between(2, 9999);
        } elseif ( $style === 'dotted' ) {
            $candidate = $ascii($first) . '.' . $ascii($last) . (chance(0.5) ? between(1, 99) : '');
        } else {
            // External collaborators often have their e-mail address as their username
            $candidate = substr($ascii($first), 0, 1) . $ascii($last) . between(1, 999) . '@' . pick($emailDomains);
        }
    } while ( isset($taken[$candidate]) );
    $taken[$candidate] = true;

    $created   = $now - (int) (rnd() ** 0.8 * 16 * 365 * 86400);
    $lastLogin = chance(0.06) ? null : min($now - 3600, $created + (int) (rnd() * ($now - $created)));
    $users[] = [ 'ui_id' => $nextUiId, 'username' => $candidate ];
    $userIns->add([
        'ui_id'               => $nextUiId++,
        'username'            => $candidate,
        'user_email'          => str_contains($candidate, '@') ? $candidate : $candidate . '@' . pick($emailDomains),
        'user_firstname'      => $first,
        'user_lastname'       => $last,
        'super_user'          => $i < 18 ? 1 : 0,
        'account_manager'     => $i < 25 ? 1 : 0,
        'admin_rights'        => $i < 18 ? 1 : 0,
        'user_creation'       => datetime($created),
        'user_firstvisit'     => $lastLogin === null ? null : datetime($created + 600),
        'user_lastactivity'   => $lastLogin === null ? null : datetime($lastLogin),
        'user_lastlogin'      => $lastLogin === null ? null : datetime($lastLogin),
        'user_suspended_time' => chance(0.12) ? datetime(min($now - 60, $created + (int) (rnd() * ($now - $created)))) : null,
        'user_expiration'     => chance(0.03) ? datetime($now + between(1, 400) * 86400) : null,
        'user_sponsor'        => str_contains($candidate, '@') && $i > 0 ? $users[between(0, $i - 1)]['username'] : null,
        'allow_create_db'     => chance(0.9) ? 1 : 0,
    ]);
}
$userIns->flush();

// Usernames that have project rights but never logged in (no redcap_user_information row),
// as happens with LDAP/Shibboleth users added to a project before their first login
$ghostUsers = [];
for ( $i = 0; $i < max(20, intdiv($numUsers, 40)); $i++ ) {
    do {
        $candidate = 'nl' . between(10000, 99999);
    } while ( isset($taken[$candidate]) );
    $taken[$candidate] = true;
    $ghostUsers[] = $candidate;
}

/**
 * A user, chosen so that a few users (data managers, biostatisticians) appear in hundreds of
 * projects and most in only a handful.
 */
function skewedUser(array $users) : array
{
    return $users[(int) (count($users) * (rnd() ** 2.4))];
}

// ---------------------------------------------------------------------------------------------
// External modules (server-wide part)
// ---------------------------------------------------------------------------------------------

progress('Registering ' . count($moduleDefs) . ' external modules');
$moduleIds = [];
foreach ( $moduleDefs as $prefix => $def ) {
    $id = scalar("SELECT external_module_id FROM redcap_external_modules WHERE directory_prefix = '" . $mysqli->real_escape_string($prefix) . "'");
    if ( $id === null ) {
        $mysqli->query("INSERT INTO redcap_external_modules (directory_prefix) VALUES ('" . $mysqli->real_escape_string($prefix) . "')");
        $id = $mysqli->insert_id;
    }
    $moduleIds[$prefix] = (int) $id;
}
$emSettingsIns = new BulkInserter($mysqli, 'redcap_external_module_settings', [ 'external_module_id', 'project_id', 'key', 'type', 'value' ]);
foreach ( $moduleDefs as $prefix => $def ) {
    if ( $def['systemEnabled'] ) {
        $emSettingsIns->add([ 'external_module_id' => $moduleIds[$prefix], 'project_id' => null, 'key' => 'version', 'type' => 'string', 'value' => 'v' . between(1, 9) . '.' . between(0, 20) . '.' . between(0, 9) ]);
    }
    if ( $def['enabledByDefault'] ) {
        $emSettingsIns->add([ 'external_module_id' => $moduleIds[$prefix], 'project_id' => null, 'key' => 'enabled', 'type' => 'boolean', 'value' => 'true' ]);
    }
    // System settings that every installed module accumulates
    $emSettingsIns->add([ 'external_module_id' => $moduleIds[$prefix], 'project_id' => null, 'key' => 'discoverable-in-project', 'type' => 'boolean', 'value' => chance(0.7) ? 'true' : 'false' ]);
}
$emSettingsIns->flush();
$moduleWeights = array_map(fn ($d) => $d['weight'], $moduleDefs);
$defaultModules = array_keys(array_filter($moduleDefs, fn ($d) => $d['enabledByDefault'] && $d['systemEnabled']));

// ---------------------------------------------------------------------------------------------
// Projects and everything that hangs off them
// ---------------------------------------------------------------------------------------------

progress("Creating {$numProjects} projects");

$projectIns = new BulkInserter($mysqli, 'redcap_projects', [ 'project_id', 'project_name', 'app_title', 'status',
    'creation_time', 'production_time', 'inactive_time', 'completed_time', 'completed_by', 'date_deleted', 'created_by',
    'online_offline', 'project_irb_number', 'surveys_enabled', 'twilio_enabled', 'mosio_api_key', 'twilio_account_sid',
    'realtime_webservice_enabled', 'realtime_webservice_type', 'mycap_enabled', 'project_pi_firstname',
    'project_pi_lastname', 'project_pi_email', 'project_note', 'purpose', 'purpose_other', 'repeatforms',
    'last_logged_event', 'last_logged_event_exclude_exports', 'count_project', 'data_table', 'log_event_table',
    'auto_inc_set', 'project_language', 'data_resolution_enabled', 'double_data_entry', 'randomization',
    'datamart_enabled' ], 500);
$armIns      = new BulkInserter($mysqli, 'redcap_events_arms', [ 'arm_id', 'project_id', 'arm_num', 'arm_name' ]);
$eventIns    = new BulkInserter($mysqli, 'redcap_events_metadata', [ 'event_id', 'arm_id', 'day_offset', 'descrip' ]);
$metadataIns = new BulkInserter($mysqli, 'redcap_metadata', [ 'project_id', 'field_name', 'form_name', 'form_menu_description',
    'field_order', 'element_type', 'element_label', 'element_enum', 'element_preceding_header' ]);
$roleIns     = new BulkInserter($mysqli, 'redcap_user_roles', [ 'role_id', 'project_id', 'role_name', 'unique_role_name',
    'design', 'user_rights', 'data_export_tool', 'data_entry' ]);
$dagIns      = new BulkInserter($mysqli, 'redcap_data_access_groups', [ 'group_id', 'project_id', 'group_name' ]);
$rightsIns   = new BulkInserter($mysqli, 'redcap_user_rights', [ 'project_id', 'username', 'expiration', 'role_id', 'group_id',
    'design', 'user_rights', 'data_export_tool', 'data_entry', 'api_token', 'api_export', 'api_import', 'mobile_app' ]);
$econsentIns = new BulkInserter($mysqli, 'redcap_econsent', [ 'project_id', 'survey_id', 'version', 'active', 'type_label' ]);
$deviceIns   = new BulkInserter($mysqli, 'redcap_mobile_app_devices', [ 'uuid', 'project_id', 'nickname', 'revoked' ]);
$mlmIns      = new BulkInserter($mysqli, 'redcap_multilanguage_config', [ 'project_id', 'lang_id', 'name', 'value' ]);
$countIns    = new BulkInserter($mysqli, 'redcap_record_counts', [ 'project_id', 'record_count', 'time_of_count', 'record_list_status' ]);
$repeatIns   = new BulkInserter($mysqli, 'redcap_events_repeat', [ 'event_id', 'form_name' ]);
$alertIns    = new BulkInserter($mysqli, 'redcap_alerts', [ 'project_id', 'alert_title', 'alert_type', 'email_deleted' ]);
$edocIns     = new BulkInserter($mysqli, 'redcap_edocs_metadata', [ 'stored_name', 'mime_type', 'doc_name', 'doc_size',
    'file_extension', 'project_id', 'stored_date', 'delete_date', 'date_deleted_server' ]);
$randIns     = new BulkInserter($mysqli, 'redcap_randomization', [ 'rid', 'project_id', 'target_field' ]);
$allocIns    = new BulkInserter($mysqli, 'redcap_randomization_allocation', [ 'rid', 'project_status', 'target_field' ]);
$todoIns     = new BulkInserter($mysqli, 'redcap_todo_list', [ 'request_from', 'todo_type', 'project_id', 'request_time', 'status' ]);
$dataInserters = [];

$manifestProjects = [];
$edgeCases = [
    'orphaned'              => [], // no users at all
    'noUserRightsHolder'    => [], // users, but none with the User Rights privilege
    'noDesignHolder'        => [], // users, but none with Project Design
    'roleOverridesOwnRights'=> [], // a user's own design/user_rights differ from their role's
    'manyUsers'             => [], // project_users longer than MySQL's default GROUP_CONCAT limit (1024 bytes)
    'missingRecordCount'    => [], // no redcap_record_counts row (purged by REDCap's cron or never counted)
    'defaultModulesOnly'    => [], // only modules that are enabled on all projects by default
    'moduleDisabledSystemWide' => [], // project-level 'enabled' row for a module disabled system-wide
    'moduleOverriddenOff'   => [], // a default-enabled module switched off for the project
    'unusualTitle'          => [],
    'deleted'               => [],
    'completed'             => [],
    'econsentWithoutSurveys'=> [],
    'mlmDisabled'           => [],
    'twilioCredentialsButDisabled' => [],
    // Size and complexity
    'fieldNamedLikeStatusField' => [], // a real field whose name ends in _complete (it counts)
    'longitudinalOneEvent'  => [], // longitudinal mode on, but a single event: not longitudinal
    'eventsNotLongitudinal' => [], // several events left over after longitudinal mode was switched off
    'repeatingEvents'       => [], // events that repeat as a whole
    'deactivatedAlerts'     => [],
    'filesAwaitingRemoval'  => [], // deleted by a user, still on the server (they count)
    'filesRemoved'          => [], // already removed from the server (they don't count)
    'randomizationInUse'    => [],
    'randomizationWrongTable' => [], // randomization on, but no allocation table for the current status
    'randomizationNoModel'  => [], // randomization on without a model
    'randomizationOff'      => [], // a model and allocation table, but randomization switched off
    'requestedByDeletedUser'=> [], // the requester's account was deleted since
    'laterRequests'         => [], // more than one new/copy project request: the first counts
    'otherTodoRequests'     => [], // To-Do List requests of other types (they don't count)
    'neverLogged'           => [], // no last activity
];
$apiTokensUsed = [];
$totalRightsRows = 0;

for ( $p = 0; $p < $numProjects; $p++ ) {
    $pid = $nextPid++;

    // ---- When the project was created: more projects every year ----
    $yearsAgo = 16 * (1 - sqrt(rnd()));
    $created  = (int) ($now - $yearsAgo * 365 * 86400 - between(1, 86400));
    $age      = $now - $created;

    // ---- Purpose ----
    $purpose = weighted([ '0' => 25, '1' => 5, '2' => 45, '3' => 12, '4' => 12, 'null' => 1 ]);
    $purpose = $purpose === 'null' ? null : (int) $purpose;
    $purposeOtherValue = null;
    $researchTypes = [];
    if ( $purpose === 1 ) {
        $purposeOtherValue = pick($purposeOther);
    } elseif ( $purpose === 2 ) {
        $researchTypes = sample(range(0, 7), weighted([ 1 => 60, 2 => 28, 3 => 9, 4 => 3 ]));
        sort($researchTypes);
        $purposeOtherValue = implode(',', $researchTypes);
    } elseif ( $purpose !== null && chance(0.05) ) {
        // Purpose changed from Research to something else: REDCap leaves the old research types behind
        $purposeOtherValue = implode(',', sample(range(0, 7), between(1, 2)));
    }

    // ---- Title ----
    $title = match (true) {
        chance(0.025)  => pick($unusualTitles),
        $purpose === 0 => pick($practice) . (chance(0.4) ? ' ' . between(1, 99) : ''),
        $purpose === 4 => pick($operational) . ' ' . date('Y', $created),
        default        => pick($topics) . ' ' . pick($studyTypes) . (chance(0.5) ? ' ' . date('Y', $created) : ''),
    };
    if ( in_array($title, $unusualTitles, true) ) {
        $edgeCases['unusualTitle'][] = $pid;
    }

    // ---- Lifecycle: status, production, completion, deletion ----
    $status = weighted([ 0 => $purpose === 0 ? 85 : 40, 1 => $purpose === 0 ? 10 : 48, 2 => 6 + min(10, $age / (365 * 86400)) ]);
    $productionTime = $status >= 1 ? $created + (int) (rnd() * min($age, 200 * 86400)) : null;
    $inactiveTime   = $status == 2 ? $productionTime + (int) (rnd() * ($now - $productionTime)) : null;
    $completedTime  = null;
    $dateDeleted    = null;
    if ( chance(min(0.25, 0.02 + $age / (365 * 86400) * 0.012)) ) {
        $completedTime = $created + (int) ((0.3 + 0.7 * rnd()) * $age);
        $edgeCases['completed'][] = $pid;
    }
    // REDCap's cron removes deleted projects for good after 30 days (by default), so the deleted
    // projects still on a server were all deleted recently
    if ( chance($purpose === 0 ? 0.02 : 0.006) ) {
        $dateDeleted = min($now - 60, max($created + 3600, $now - between(1, 28 * 86400)));
        $edgeCases['deleted'][] = $pid;
    }
    $reportStatus = $dateDeleted !== null ? 4 : ($completedTime !== null ? 3 : $status);
    $lastEvent = $created + (int) (rnd() ** 0.3 * $age);
    if ( chance(0.15) ) {
        $lastEvent = $now - between(60, 25 * 86400); // active this month
    }
    $online = chance(0.004) ? 0 : 1;

    // ---- Features ----
    $surveys = chance($purpose === 0 ? 0.35 : 0.55) ? 1 : 0;
    $twilioMode = weighted([ 'none' => 960, 'twilio' => 20, 'mosio' => 10, 'leftover' => 10 ]);
    $twilioEnabled = in_array($twilioMode, [ 'twilio', 'mosio' ], true) ? 1 : 0;
    $twilioSid = in_array($twilioMode, [ 'twilio', 'leftover' ], true) ? 'AC' . strtolower(hex(16)) : null;
    $mosioKey  = $twilioMode === 'mosio' ? strtolower(hex(20)) : null;
    if ( $twilioMode === 'leftover' ) {
        $edgeCases['twilioCredentialsButDisabled'][] = $pid;
    }
    $rtws = weighted([ 'none' => 970, 'fhir' => 15, 'custom' => 5, 'fhirOff' => 10 ]);
    $rtwsEnabled = in_array($rtws, [ 'fhir', 'custom' ], true) ? 1 : 0;
    $rtwsType = in_array($rtws, [ 'fhir', 'fhirOff' ], true) ? 'FHIR' : 'CUSTOM';
    $mycap = chance(0.03) ? 1 : 0;

    // ---- PI, IRB, notes ----
    $hasPi = $purpose === 2 ? chance(0.85) : chance(0.08);
    $piFirst = $hasPi ? pick($firstNames) : null;
    $piLast  = $hasPi ? pick($lastNames) : null;
    $piEmail = $hasPi ? strtolower(preg_replace('/[^a-z]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $piFirst . '.' . $piLast))) . '@' . pick($emailDomains) : null;
    $irb = null;
    if ( $purpose === 2 && chance(0.75) ) {
        $irb = weighted([ 'num' => 60, 'hic' => 25, 'pending' => 5, 'blank' => 10 ]);
        $irb = match ($irb) {
            'num'     => (string) between(1000000000, 2099999999),
            'hic'     => 'HIC#' . between(100000, 9999999),
            'pending' => 'Pending',
            'blank'   => '',
        };
    }
    $note = chance(0.35) ? pick($notes) : null;
    if ( $note !== null && chance(0.02) ) {
        $note = str_repeat("Long project note with history of changes. ", between(50, 250));
    }

    // ---- Users ----
    $band = weighted([ 0 => 5, 1 => 28, 2 => 42, 3 => 19, 4 => 5, 5 => 0.8, 6 => 0.2 ]);
    $userCount = match ((int) $band) {
        0 => 0, 1 => 1, 2 => between(2, 5), 3 => between(6, 20), 4 => between(21, 60), 5 => between(61, 150), 6 => between(151, 400),
    };
    $creator = chance(0.05) ? null : skewedUser($users); // null: creator's account was deleted
    $members = [];
    if ( $userCount > 0 ) {
        if ( $creator !== null && chance(0.8) ) {
            $members[$creator['username']] = true;
        }
        $guard = 0;
        while ( count($members) < $userCount && $guard++ < $userCount * 20 ) {
            $name = chance(0.02) ? pick($ghostUsers) : skewedUser($users)['username'];
            $members[$name] = true;
        }
    }
    $members = array_keys($members);

    // ---- Roles ----
    $roles = [];
    if ( count($members) >= 3 && chance(0.22) ) {
        foreach ( sample($roleTemplates, between(2, 6)) as $template ) {
            $roles[] = $template + [ 'role_id' => $nextRoleId++ ];
        }
        foreach ( $roles as $role ) {
            $roleIns->add([
                'role_id' => $role['role_id'], 'project_id' => $pid, 'role_name' => $role['name'],
                'unique_role_name' => 'U-' . strtoupper(hex(5)), 'design' => $role['design'],
                'user_rights' => $role['user_rights'], 'data_export_tool' => between(0, 3), 'data_entry' => '[form_1,1]',
            ]);
        }
    }

    // ---- Data access groups ----
    $dags = [];
    if ( count($members) >= 4 && chance(0.12) ) {
        for ( $g = 0, $n = between(2, 25); $g < $n; $g++ ) {
            $dags[] = $nextGroupId;
            $dagIns->add([ 'group_id' => $nextGroupId++, 'project_id' => $pid, 'group_name' => 'Site ' . chr(65 + $g % 26) . ($g >= 26 ? intdiv($g, 26) : '') ]);
        }
    }

    // ---- Rights ----
    // Some projects are deliberately set up without anyone holding User Rights or Design
    $lockedDown = count($members) > 0 ? weighted([ 'normal' => 90, 'noUserRights' => 5, 'noDesign' => 4, 'neither' => 1 ]) : 'normal';
    $big = count($members) > 60;
    $expectedDesign = [];
    $expectedUserRights = [];
    $hasApiToken = false;
    $projectHasTokens = chance(0.12);
    $tokenHolders = $projectHasTokens ? array_flip(sample($members, between(1, 3))) : [];
    $roleOverrideSeen = false;
    // The project's owner gets full rights: the creator, or when the creator is not (or no
    // longer) a user of the project, usually whoever was added first
    $owner = $creator !== null && in_array($creator['username'], $members, true)
        ? $creator['username']
        : (chance(0.85) ? ($members[0] ?? null) : null);
    foreach ( $members as $index => $member ) {
        $isCreator = $member === $owner;
        if ( $isCreator ) {
            $own = weighted([ 'both' => 90, 'design' => 5, 'rights' => 5 ]);
            $ownDesign = $own !== 'rights' ? 1 : 0;
            $ownRights = $own !== 'design' ? 1 : 0;
        } else {
            $ownDesign = chance($big ? 0.10 : 0.14) ? 1 : 0;
            $ownRights = chance($big ? 0.08 : 0.11) ? 1 : 0;
        }
        if ( in_array($lockedDown, [ 'noUserRights', 'neither' ], true) ) {
            $ownRights = 0;
        }
        if ( in_array($lockedDown, [ 'noDesign', 'neither' ], true) ) {
            $ownDesign = 0;
        }
        $role = null;
        if ( !empty($roles) && (!$isCreator || chance(0.3)) && chance(0.65) ) {
            $role = pick($roles);
            if ( in_array($lockedDown, [ 'noUserRights', 'neither' ], true) && $role['user_rights'] ) {
                $role = null;
            } elseif ( in_array($lockedDown, [ 'noDesign', 'neither' ], true) && $role && $role['design'] ) {
                $role = null;
            }
        }
        if ( $role !== null ) {
            // A user's own columns keep stale values once they are put in a role; the role's
            // rights are the ones that count
            $staleDesign = chance(0.5) ? 1 - $role['design'] : $role['design'];
            $staleRights = chance(0.5) ? 1 - $role['user_rights'] : $role['user_rights'];
            if ( in_array($lockedDown, [ 'noUserRights', 'neither' ], true) ) {
                $staleRights = chance(0.5) ? 1 : 0; // stale, so it must not count
            }
            if ( $staleDesign !== $role['design'] || $staleRights !== $role['user_rights'] ) {
                $roleOverrideSeen = true;
            }
            $ownDesign = $staleDesign;
            $ownRights = $staleRights;
            $effectiveDesign = $role['design'];
            $effectiveRights = $role['user_rights'];
        } else {
            $effectiveDesign = $ownDesign;
            $effectiveRights = $ownRights;
        }
        if ( $effectiveDesign ) {
            $expectedDesign[] = $member;
        }
        if ( $effectiveRights ) {
            $expectedUserRights[] = $member;
        }
        $token = null;
        if ( isset($tokenHolders[$member]) ) {
            do {
                $token = hex(16);
            } while ( isset($apiTokensUsed[$token]) );
            $apiTokensUsed[$token] = true;
            $hasApiToken = true;
        }
        $rightsIns->add([
            'project_id' => $pid, 'username' => $member,
            'expiration' => chance(0.07) ? date('Y-m-d', $created + (int) (rnd() * $age)) : null,
            'role_id' => $role['role_id'] ?? null,
            'group_id' => !empty($dags) && chance(0.5) ? pick($dags) : null,
            'design' => $ownDesign, 'user_rights' => $ownRights, 'data_export_tool' => between(0, 3), 'data_entry' => '[form_1,1]',
            'api_token' => $token,
            // API rights without a token are common and must not count as "API in use"
            'api_export' => $token !== null || chance(0.04) ? 1 : 0, 'api_import' => $token !== null && chance(0.4) ? 1 : 0,
            'mobile_app' => chance(0.03) ? 1 : 0,
        ]);
        $totalRightsRows++;
    }
    if ( $roleOverrideSeen ) {
        $edgeCases['roleOverridesOwnRights'][] = $pid;
    }
    if ( count($members) === 0 ) {
        $edgeCases['orphaned'][] = $pid;
    } else {
        if ( empty($expectedUserRights) ) {
            $edgeCases['noUserRightsHolder'][] = $pid;
        }
        if ( empty($expectedDesign) ) {
            $edgeCases['noDesignHolder'][] = $pid;
        }
    }
    if ( strlen(implode(';', $members)) > 1024 ) {
        $edgeCases['manyUsers'][] = $pid;
    }

    // ---- Arms and events: every project has at least one of each ----
    // Longitudinal mode (repeatforms) and having several events usually go together, but not always
    $eventMode = weighted([ 'classic' => 875, 'longitudinal' => 110, 'longitudinalOneEvent' => 10, 'eventsNotLongitudinal' => 5 ]);
    $repeatforms = in_array($eventMode, [ 'longitudinal', 'longitudinalOneEvent' ], true) ? 1 : 0;
    $severalEvents = in_array($eventMode, [ 'longitudinal', 'eventsNotLongitudinal' ], true);
    if ( $eventMode !== 'classic' && $eventMode !== 'longitudinal' ) {
        $edgeCases[$eventMode][] = $pid;
    }
    $arms = $severalEvents && chance(0.2) ? between(2, 4) : 1;
    $eventIds = [];
    for ( $a = 1; $a <= $arms; $a++ ) {
        $armId = $nextArmId++;
        $armIns->add([ 'arm_id' => $armId, 'project_id' => $pid, 'arm_num' => $a, 'arm_name' => "Arm {$a}" ]);
        $events = $severalEvents ? between(2, 12) : 1;
        for ( $e = 1; $e <= $events; $e++ ) {
            $eventIds[] = $nextEventId;
            $eventIns->add([ 'event_id' => $nextEventId++, 'arm_id' => $armId, 'day_offset' => ($e - 1) * 30, 'descrip' => $events === 1 ? 'Event 1' : ($e === 1 ? 'Baseline' : 'Month ' . (($e - 1) * 1)) ]);
        }
    }
    $firstEventId = $eventIds[0];

    // ---- Instruments and fields: the record ID comes first; every instrument ends with its status field ----
    $instrumentCount = (int) ($purpose === 0
        ? weighted([ 1 => 60, 2 => 25, 3 => 10, 5 => 5 ])
        : weighted([ 1 => 18, 2 => 17, 3 => 15, 4 => 12, 5 => 10, 6 => 7, 8 => 8, 10 => 6, 14 => 4, 20 => 2, 30 => 1 ]));
    $forms = [];
    $fieldCount = 0;
    $fieldOrder = 1;
    for ( $i = 1; $i <= $instrumentCount; $i++ ) {
        $form = "form_{$i}";
        $forms[] = $form;
        for ( $f = 1, $n = between(1, $purpose === 0 ? 8 : 25); $f <= $n; $f++ ) {
            if ( $i === 1 && $f === 1 ) {
                [ $fieldName, $type ] = [ 'record_id', 'text' ];
            } else {
                $type = weighted([ 'text' => 45, 'radio' => 12, 'select' => 10, 'checkbox' => 6, 'yesno' => 5, 'calc' => 4,
                    'textarea' => 4, 'file' => 2, 'slider' => 1, 'descriptive' => 8 ]);
                $fieldName = "{$form}_q{$f}";
                if ( $type !== 'descriptive' && chance(0.0008) ) {
                    // Only "<instrument>_complete" is the status field; other names ending in _complete are real fields
                    $fieldName = "{$form}_visit{$f}_complete";
                    $edgeCases['fieldNamedLikeStatusField'][] = $pid;
                }
            }
            if ( $type !== 'descriptive' ) {
                $fieldCount++;
            }
            $metadataIns->add([ 'project_id' => $pid, 'field_name' => $fieldName, 'form_name' => $form,
                'form_menu_description' => $f === 1 ? 'Form ' . $i : null, 'field_order' => $fieldOrder++,
                'element_type' => $type, 'element_label' => $fieldName === 'record_id' ? 'Record ID' : 'Question ' . $f ]);
        }
        $metadataIns->add([ 'project_id' => $pid, 'field_name' => "{$form}_complete", 'form_name' => $form, 'field_order' => $fieldOrder++,
            'element_type' => 'select', 'element_label' => 'Complete?', 'element_enum' => '0, Incomplete \n 1, Unverified \n 2, Complete',
            'element_preceding_header' => 'Form Status' ]);
    }

    // ---- Repeating instruments and events ----
    // A classic project can only repeat instruments (on its one event); a longitudinal one can
    // also repeat whole events
    $repeatingInstruments = 0;
    $repeatingEvents = 0;
    if ( chance($repeatforms ? 0.25 : 0.12) ) {
        foreach ( $repeatforms ? $eventIds : [ $firstEventId ] as $index => $eventId ) {
            if ( $repeatforms && $index > 0 && !chance(0.3) ) {
                continue;
            }
            if ( $repeatforms && chance(0.25) ) {
                $repeatIns->add([ 'event_id' => $eventId, 'form_name' => null ]);
                $repeatingEvents++;
            } else {
                foreach ( sample($forms, between(1, min(3, count($forms)))) as $form ) {
                    $repeatIns->add([ 'event_id' => $eventId, 'form_name' => $form ]);
                    $repeatingInstruments++;
                }
            }
        }
        if ( $repeatingEvents > 0 ) {
            $edgeCases['repeatingEvents'][] = $pid;
        }
    }

    // ---- Records ----
    $records = match (true) {
        $purpose === 0 => between(0, 20),
        $status == 0   => (int) (rnd() ** 2 * 60),
        default        => (int) min(250000, exp(log(120) + 1.6 * gaussian())),
    };
    // Projects from before REDCap had several data tables are all in the legacy one
    $dataTable = $created > $now - 3 * 365 * 86400 ? pick($dataTables) : $legacyDataTables[0];
    $hasCount = !chance(0.12);
    if ( $hasCount ) {
        $countIns->add([ 'project_id' => $pid, 'record_count' => $records, 'time_of_count' => datetime($now - between(0, 6 * 86400)), 'record_list_status' => 'NOT_STARTED' ]);
    } else {
        // Without a cached count, the count has to come from the data table, so the records
        // must really be there (record ID values only)
        $records = min($records, 1500);
        $edgeCases['missingRecordCount'][] = $pid;
        $dataInserters[$dataTable] ??= new BulkInserter($mysqli, $dataTable, [ 'project_id', 'event_id', 'record', 'field_name', 'value' ], 2000);
        for ( $rec = 1; $rec <= $records; $rec++ ) {
            $dataInserters[$dataTable]->add([ 'project_id' => $pid, 'event_id' => $firstEventId, 'record' => (string) $rec, 'field_name' => 'record_id', 'value' => (string) $rec ]);
        }
    }

    // ---- eConsent ----
    $econsentActive = false;
    if ( chance($surveys ? 0.08 : 0.015) ) {
        for ( $c = 0, $n = between(1, 3); $c < $n; $c++ ) {
            $active = chance(0.7) ? 1 : 0;
            $econsentActive = $econsentActive || $active;
            $econsentIns->add([ 'project_id' => $pid, 'survey_id' => null, 'version' => '1.' . $c, 'active' => $active, 'type_label' => pick([ 'Adult consent', 'Parental permission', 'Assent', 'HIPAA authorization' ]) ]);
        }
        if ( !$surveys ) {
            $edgeCases['econsentWithoutSurveys'][] = $pid;
        }
    }

    // ---- Mobile app devices ----
    $mobileActive = false;
    if ( chance(0.04) ) {
        $allRevoked = chance(0.25);
        for ( $d = 0, $n = between(1, 6); $d < $n; $d++ ) {
            $revoked = $allRevoked || chance(0.2) ? 1 : 0;
            $mobileActive = $mobileActive || !$revoked;
            $deviceIns->add([ 'uuid' => strtolower(hex(16)), 'project_id' => $pid, 'nickname' => pick([ 'iPad clinic 1', 'Field tablet', 'Android #' . $d, null ]), 'revoked' => $revoked ]);
        }
    }

    // ---- Multi-language management ----
    $activeLanguages = 0;
    $mlmDisabled = false;
    if ( chance(0.06) ) {
        $langs = sample(array_keys($languages), between(1, 4));
        foreach ( $langs as $lang ) {
            $mlmIns->add([ 'project_id' => $pid, 'lang_id' => $lang, 'name' => 'display', 'value' => $languages[$lang] ]);
            // Boolean settings are stored as '1' and removed when switched off
            if ( $lang === $langs[0] || chance(0.8) ) {
                $mlmIns->add([ 'project_id' => $pid, 'lang_id' => $lang, 'name' => 'active', 'value' => '1' ]);
                $activeLanguages++;
            }
        }
        $mlmIns->add([ 'project_id' => $pid, 'lang_id' => null, 'name' => 'refLang', 'value' => $langs[0] ]);
        if ( chance(0.12) ) {
            $mlmIns->add([ 'project_id' => $pid, 'lang_id' => null, 'name' => 'disabled', 'value' => '1' ]);
            $mlmDisabled = true;
            $edgeCases['mlmDisabled'][] = $pid;
        }
    }

    // ---- External modules on the project ----
    $projectEnabled = [];   // prefix => bool (project-level setting)
    if ( chance(0.3) ) {
        for ( $m = 0, $n = weighted([ 1 => 50, 2 => 25, 3 => 13, 4 => 7, 6 => 5 ]); $m < $n; $m++ ) {
            $projectEnabled[weighted($moduleWeights)] = true;
        }
    }
    if ( !empty($defaultModules) && chance(0.05) ) {
        $projectEnabled[pick($defaultModules)] = false;
        $edgeCases['moduleOverriddenOff'][] = $pid;
    }
    foreach ( $projectEnabled as $prefix => $on ) {
        $emSettingsIns->add([ 'external_module_id' => $moduleIds[$prefix], 'project_id' => $pid, 'key' => 'enabled', 'type' => 'boolean', 'value' => $on ? 'true' : 'false' ]);
        if ( $on && chance(0.6) ) {
            $emSettingsIns->add([ 'external_module_id' => $moduleIds[$prefix], 'project_id' => $pid, 'key' => 'some-setting', 'type' => 'string', 'value' => 'value ' . between(1, 999) ]);
        }
    }
    // Modules the External Module Framework treats as enabled on this project
    $enabledModules = [];
    foreach ( $defaultModules as $prefix ) {
        $enabledModules[$prefix] = true;
    }
    foreach ( $projectEnabled as $prefix => $on ) {
        if ( $on ) {
            $enabledModules[$prefix] = true;
        } else {
            unset($enabledModules[$prefix]);
        }
    }
    $enabledModules = array_keys(array_filter($enabledModules, fn ($prefix) => $moduleDefs[$prefix]["systemEnabled"], ARRAY_FILTER_USE_KEY));
    sort($enabledModules);
    $projectLevelEnabled = array_keys(array_filter($projectEnabled, fn ($on, $prefix) => $on && $moduleDefs[$prefix]['systemEnabled'], ARRAY_FILTER_USE_BOTH));
    if ( empty($projectLevelEnabled) && !empty($enabledModules) ) {
        $edgeCases['defaultModulesOnly'][] = $pid;
    }
    if ( !empty(array_filter($projectEnabled, fn ($on, $prefix) => $on && !$moduleDefs[$prefix]['systemEnabled'], ARRAY_FILTER_USE_BOTH)) ) {
        $edgeCases['moduleDisabledSystemWide'][] = $pid;
    }

    // ---- Alerts & Notifications ----
    $activeAlerts = 0;
    if ( chance($surveys ? 0.18 : 0.08) ) {
        for ( $a = 0, $n = between(1, 15); $a < $n; $a++ ) {
            $deactivated = chance(0.2);
            $activeAlerts += $deactivated ? 0 : 1;
            $alertIns->add([ 'project_id' => $pid, 'alert_title' => pick([ 'Notify PI', 'Weekly reminder', 'Adverse event', 'Thank you', null ]),
                'alert_type' => 'EMAIL', 'email_deleted' => $deactivated ? 1 : 0 ]);
            if ( $deactivated ) {
                $edgeCases['deactivatedAlerts'][] = $pid;
            }
        }
    }

    // ---- Files: uploads, File Repository, PDF archives ----
    // A file a user deleted stays on the server until REDCap's cron removes it, normally 30 days later
    $fileCount = 0;
    $fileBytes = 0;
    if ( chance($purpose === 0 ? 0.1 : 0.45) ) {
        for ( $d = 0, $n = (int) max(1, min(400, exp(log(8) + 1.2 * gaussian()))); $d < $n; $d++ ) {
            $size = (int) max(200, min(500 * 1048576, exp(log(150000) + 1.8 * gaussian())));
            $stored = $created + (int) (rnd() * $age);
            $state = weighted([ 'kept' => 85, 'awaitingRemoval' => 5, 'removed' => 10 ]);
            $deleteDate = $state === 'kept' ? null : ($state === 'awaitingRemoval' ? $now - between(60, 29 * 86400) : min($now - 31 * 86400, $stored + between(60, 400 * 86400)));
            if ( $deleteDate !== null && $deleteDate < $stored ) {
                $stored = $deleteDate - 60;
            }
            if ( $state !== 'removed' ) {
                $fileCount++;
                $fileBytes += $size;
            }
            if ( $state !== 'kept' ) {
                $edgeCases[$state === 'removed' ? 'filesRemoved' : 'filesAwaitingRemoval'][] = $pid;
            }
            $ext = pick([ 'pdf', 'pdf', 'docx', 'xlsx', 'jpg', 'png', 'csv', 'zip' ]);
            $edocIns->add([ 'stored_name' => date('YmdHis', $stored) . '_pid' . $pid . '_' . strtolower(hex(6)) . '.' . $ext,
                'mime_type' => 'application/octet-stream', 'doc_name' => 'file_' . $d . '.' . $ext, 'doc_size' => $size,
                'file_extension' => $ext, 'project_id' => $pid, 'stored_date' => datetime($stored),
                'delete_date' => $deleteDate === null ? null : datetime($deleteDate),
                'date_deleted_server' => $state === 'removed' ? datetime($deleteDate + 30 * 86400) : null ]);
        }
    }

    // ---- Randomization ----
    // In use: switched on, and a model has allocation rows for the project's current status
    // (development table while in development, production table after)
    $randomizationMode = weighted([ 'none' => 975, 'inUse' => 15, 'wrongTable' => 3, 'noModel' => 3, 'off' => 4 ]);
    $randomizationFlag = in_array($randomizationMode, [ 'inUse', 'wrongTable', 'noModel' ], true) ? 1 : 0;
    $randomizationExpected = '0';
    if ( in_array($randomizationMode, [ 'inUse', 'wrongTable', 'off' ], true) ) {
        $rid = $nextRid++;
        $randIns->add([ 'rid' => $rid, 'project_id' => $pid, 'target_field' => 'rand_group' ]);
        $currentTable = $status > 0 ? 1 : 0;
        $tables = match ($randomizationMode) {
            'inUse'      => $currentTable === 1 ? [ 0, 1 ] : [ 0 ],
            'wrongTable' => [ 1 - $currentTable ],
            'off'        => [ 0, 1 ],
        };
        foreach ( $tables as $table ) {
            for ( $a = 0, $n = between(4, 60); $a < $n; $a++ ) {
                $allocIns->add([ 'rid' => $rid, 'project_status' => $table, 'target_field' => (string) between(1, 2) ]);
            }
        }
        $randomizationExpected = $randomizationFlag && in_array($currentTable, $tables, true) ? '1' : '0';
    }
    if ( $randomizationMode !== 'none' ) {
        $edgeCases['randomization' . ucfirst($randomizationMode)][] = $pid;
    }

    // ---- To-Do List: the request that created the project, and later requests ----
    $requestedBy = null;
    if ( chance(0.35) ) {
        $requester = chance(0.92) ? skewedUser($users) : null; // null: the requester's account was deleted since
        $todoIns->add([ 'request_from' => $requester['ui_id'] ?? null, 'todo_type' => chance(0.8) ? 'new project' : 'copy project',
            'project_id' => $pid, 'request_time' => datetime($created - between(3600, 7 * 86400)), 'status' => 'completed' ]);
        $requestedBy = $requester['username'] ?? null;
        if ( $requester === null ) {
            $edgeCases['requestedByDeletedUser'][] = $pid;
        }
        if ( chance(0.05) ) {
            $todoIns->add([ 'request_from' => skewedUser($users)['ui_id'], 'todo_type' => 'copy project', 'project_id' => $pid,
                'request_time' => datetime($created + (int) (rnd() * $age)), 'status' => 'completed' ]);
            $edgeCases['laterRequests'][] = $pid;
        }
    }
    if ( chance(0.15) ) {
        $todoIns->add([ 'request_from' => skewedUser($users)['ui_id'], 'todo_type' => pick([ 'move to prod', 'draft changes', 'delete project', 'token access' ]),
            'project_id' => $pid, 'request_time' => datetime($created + (int) (rnd() * $age)), 'status' => pick([ 'completed', 'pending' ]) ]);
        $edgeCases['otherTodoRequests'][] = $pid;
    }

    // ---- Project settings counted by the report ----
    $dataResolution = between(0, 2); // 0 = off, 1 = Field Comment Log, 2 = Data Resolution Workflow
    $doubleDataEntry = chance(0.01) ? 1 : 0;
    $datamart = chance(0.004) ? 1 : 0;
    $countProject = chance(0.97) ? 1 : 0;
    // Exports and downloads don't count as activity, so the last activity is often earlier than the last logged event
    $lastActivity = chance(0.2) ? max($created, $lastEvent - between(60, 90 * 86400)) : $lastEvent;
    if ( chance(0.01) ) {
        $lastActivity = null;
        $edgeCases['neverLogged'][] = $pid;
    }

    // ---- The project row ----
    $projectIns->add([
        'project_id' => $pid, 'project_name' => 'seed_' . $pid . '_' . strtolower(hex(3)), 'app_title' => $title,
        'status' => $status, 'creation_time' => datetime($created),
        'production_time' => $productionTime === null ? null : datetime($productionTime),
        'inactive_time' => $inactiveTime === null ? null : datetime($inactiveTime),
        'completed_time' => $completedTime === null ? null : datetime($completedTime),
        'completed_by' => $completedTime === null ? null : ($creator['username'] ?? 'site_admin'),
        'date_deleted' => $dateDeleted === null ? null : datetime($dateDeleted),
        'created_by' => $creator['ui_id'] ?? null, 'online_offline' => $online, 'project_irb_number' => $irb,
        'surveys_enabled' => $surveys, 'twilio_enabled' => $twilioEnabled, 'mosio_api_key' => $mosioKey,
        'twilio_account_sid' => $twilioSid, 'realtime_webservice_enabled' => $rtwsEnabled,
        'realtime_webservice_type' => $rtwsType, 'mycap_enabled' => $mycap, 'project_pi_firstname' => $piFirst,
        'project_pi_lastname' => $piLast, 'project_pi_email' => $piEmail, 'project_note' => $note,
        'purpose' => $purpose, 'purpose_other' => $purposeOtherValue, 'repeatforms' => $repeatforms,
        'last_logged_event' => datetime($lastEvent),
        'last_logged_event_exclude_exports' => $lastActivity === null ? null : datetime($lastActivity),
        'count_project' => $countProject, 'data_table' => $dataTable,
        'log_event_table' => pick($logEventTables),
        'auto_inc_set' => 1, 'project_language' => 'English', 'data_resolution_enabled' => $dataResolution,
        'double_data_entry' => $doubleDataEntry, 'randomization' => $randomizationFlag, 'datamart_enabled' => $datamart,
    ]);

    // ---- The report row this project should get, worked out from what was generated ----
    sort($members);
    sort($expectedDesign);
    sort($expectedUserRights);
    $manifestProjects[$pid] = [
        'project_id'          => (string) $pid,
        'project_name'        => $title,
        'project_online'      => (string) $online,
        'project_status'      => (string) $reportStatus,
        'project_created_on'  => datetime($created),
        'project_created_by'  => $creator['username'] ?? null,
        'project_irb_number'  => $irb,
        'surveys'             => (string) $surveys,
        'econsent'            => $econsentActive && $surveys ? '1' : '0',
        'project_users'       => $members,
        'project_design'      => $expectedDesign,
        'project_userrights'  => $expectedUserRights,
        'project_phostid'     => $baseUrl,
        'mosio'               => $twilioMode === 'mosio' ? '1' : '0',
        'twilio'              => $twilioMode === 'twilio' ? '1' : '0',
        'cdis'                => $rtws === 'fhir' ? '1' : '0',
        'mycap'               => (string) $mycap,
        'mobile'              => $mobileActive ? '1' : '0',
        'mlm'                 => $activeLanguages > 1 && !$mlmDisabled ? '1' : '0',
        'api'                 => $hasApiToken ? '1' : '0',
        // README: "Whether the project has any External Modules enabled"
        'em'                  => empty($enabledModules) ? '0' : '1',
        // Modules switched on in the project itself (what the report's SQL looks at)
        'em_project_level'    => empty($projectLevelEnabled) ? '0' : '1',
        'records'             => (string) $records,
        'records_cached'      => $hasCount,
        'pifname'             => $piFirst,
        'pilname'             => $piLast,
        'piemail'             => $piEmail,
        'projectnotes'        => $note,
        'purpose'             => $purpose === null ? null : (string) $purpose,
        'purpose_oth'         => $purpose === 1 ? $purposeOtherValue : null,
        'enabled_external_modules' => $enabledModules,
        'field_count'         => (string) $fieldCount,
        'instrument_count'    => (string) $instrumentCount,
        'arm_count'           => (string) $arms,
        'event_count'         => (string) count($eventIds),
        'longitudinal'        => $repeatforms && count($eventIds) > 1 ? '1' : '0',
        'repeating_instruments' => (string) $repeatingInstruments,
        'repeating_events'    => (string) $repeatingEvents,
        'dags'                => (string) count($dags),
        'alerts'              => (string) $activeAlerts,
        'file_count'          => (string) $fileCount,
        'file_bytes'          => (string) $fileBytes,
        'last_activity'       => $lastActivity === null ? null : datetime($lastActivity),
        'randomization'       => $randomizationExpected,
        'data_resolution_workflow' => $dataResolution === 2 ? '1' : '0',
        'double_data_entry'   => (string) $doubleDataEntry,
        'datamart'            => (string) $datamart,
        'external_module_count' => (string) count($projectLevelEnabled),
        'project_requested_by' => $requestedBy,
        'production_time'     => $productionTime === null ? null : datetime($productionTime),
        'completed_time'      => $completedTime === null ? null : datetime($completedTime),
        'date_deleted'        => $dateDeleted === null ? null : datetime($dateDeleted),
        'count_project'       => (string) $countProject,
    ];
    for ( $t = 0; $t <= 7; $t++ ) {
        $manifestProjects[$pid]['researchtype___' . $t] = $purpose === 2 && in_array($t, $researchTypes, true) ? '1' : null;
    }

    // Parent rows must reach the database before the rows that refer to them
    if ( $p % 500 === 499 || $p === $numProjects - 1 ) {
        foreach ( [ $projectIns, $armIns, $eventIns, $metadataIns, $repeatIns, $roleIns, $dagIns, $rightsIns, $econsentIns, $deviceIns,
                    $mlmIns, $countIns, $emSettingsIns, $alertIns, $edocIns, $randIns, $allocIns, $todoIns ] as $inserter ) {
            $inserter->flush();
        }
        foreach ( $dataInserters as $inserter ) {
            $inserter->flush();
        }
        progress(sprintf('  %d / %d projects, %d user rights rows', $p + 1, $numProjects, $totalRightsRows));
    }
}

// Files and requests that belong to no project (logos, pending requests for new projects): the
// report must not count them anywhere
for ( $i = 0; $i < 40; $i++ ) {
    $edocIns->add([ 'stored_name' => 'system_' . strtolower(hex(8)) . '.png', 'mime_type' => 'image/png', 'doc_name' => "logo_{$i}.png",
        'doc_size' => between(5000, 900000), 'file_extension' => 'png', 'project_id' => null, 'stored_date' => datetime($now - between(1, 3000) * 86400) ]);
    $todoIns->add([ 'request_from' => skewedUser($users)['ui_id'], 'todo_type' => 'new project', 'project_id' => null,
        'request_time' => datetime($now - between(60, 30 * 86400)), 'status' => 'pending' ]);
}
$edocIns->flush();
$todoIns->flush();

/** Standard normal random number (Box-Muller) */
function gaussian() : float
{
    return sqrt(-2 * log(max(1e-12, rnd()))) * cos(2 * M_PI * rnd());
}

// ---------------------------------------------------------------------------------------------
// Database Query Tool: saved queries in folders, as administrators collect them over the years
// ---------------------------------------------------------------------------------------------

progress('Saving Database Query Tool queries');
$queries = [
    'Project counts'  => [
        'Projects by status'            => 'SELECT status, COUNT(*) AS projects FROM redcap_projects GROUP BY status ORDER BY status',
        'Projects created per year'     => 'SELECT YEAR(creation_time) AS year, COUNT(*) AS projects FROM redcap_projects GROUP BY YEAR(creation_time) ORDER BY year',
        'Deleted projects'              => 'SELECT project_id, app_title, date_deleted FROM redcap_projects WHERE date_deleted IS NOT NULL ORDER BY date_deleted DESC',
        'Total number of projects'      => 'SELECT COUNT(*) AS projects FROM redcap_projects',
    ],
    'Users' => [
        'Suspended users'               => 'SELECT username, user_suspended_time FROM redcap_user_information WHERE user_suspended_time IS NOT NULL',
        'Users who never logged in'     => 'SELECT username, user_creation FROM redcap_user_information WHERE user_lastlogin IS NULL',
        'Administrators'                => 'SELECT username, user_firstname, user_lastname FROM redcap_user_information WHERE super_user = 1 ORDER BY username',
        'Users in the most projects'    => "SELECT username, COUNT(*) AS projects FROM redcap_user_rights GROUP BY username ORDER BY projects DESC LIMIT 25",
    ],
    'Billing' => [
        'Production projects with PI'   => "SELECT project_id, app_title, project_pi_firstname, project_pi_lastname FROM redcap_projects WHERE status = 1 AND date_deleted IS NULL",
        'Projects using Twilio'         => 'SELECT project_id, app_title FROM redcap_projects WHERE twilio_enabled = 1',
        'Charges & credits <FY24>'      => 'SELECT project_id, app_title FROM redcap_projects WHERE status IN (1, 2) AND date_deleted IS NULL',
    ],
    'Modules' => [
        'Module usage'                  => "SELECT m.directory_prefix, COUNT(s.project_id) AS projects FROM redcap_external_modules m LEFT JOIN redcap_external_module_settings s ON s.external_module_id = m.external_module_id AND s.`key` = 'enabled' AND s.value = 'true' GROUP BY m.directory_prefix ORDER BY projects DESC",
    ],
    'Old / unused' => [
        'Query with a header comment'   => "-- Shows the newest projects\nSELECT project_id, app_title FROM redcap_projects ORDER BY project_id DESC LIMIT 10",
        'Lowercase query'               => 'select project_id from redcap_projects where status = 2 limit 5',
        'Broken query'                  => 'SELECT nonexistent_column FROM redcap_projects',
    ],
];
$queryIds = [];
$position = 0;
foreach ( $queries as $folder => $folderQueries ) {
    $mysqli->query(sprintf("INSERT INTO redcap_custom_queries_folders (folder_id, name, position) VALUES (%d, '%s', %d)", $nextFolder, $mysqli->real_escape_string($folder), ++$position));
    foreach ( $folderQueries as $titleText => $sql ) {
        $mysqli->query(sprintf("INSERT INTO redcap_custom_queries (qid, title, query) VALUES (%d, '%s', '%s')", $nextQid, $mysqli->real_escape_string($titleText), $mysqli->real_escape_string($sql)));
        $mysqli->query(sprintf('INSERT INTO redcap_custom_queries_folders_items (folder_id, qid) VALUES (%d, %d)', $nextFolder, $nextQid));
        $queryIds[$titleText] = $nextQid++;
    }
    $nextFolder++;
}
// Queries that were never filed in a folder
foreach ( [ 'Scratch query' => 'SELECT 1 AS one', 'Copy of Projects by status' => 'SELECT status, COUNT(*) AS n FROM redcap_projects GROUP BY status' ] as $titleText => $sql ) {
    $mysqli->query(sprintf("INSERT INTO redcap_custom_queries (qid, title, query) VALUES (%d, '%s', '%s')", $nextQid, $mysqli->real_escape_string($titleText), $mysqli->real_escape_string($sql)));
    $queryIds[$titleText] = $nextQid++;
}

// ---------------------------------------------------------------------------------------------
// Done: record that the database was seeded and write the manifest
// ---------------------------------------------------------------------------------------------

// Some lists get a project once per alert or file
$edgeCases = array_map(fn ($pids) => array_values(array_unique($pids)), $edgeCases);

$tableCounts = [];
foreach ( [ 'redcap_projects', 'redcap_user_information', 'redcap_user_rights', 'redcap_user_roles', 'redcap_data_access_groups',
    'redcap_external_module_settings', 'redcap_multilanguage_config', 'redcap_econsent', 'redcap_mobile_app_devices',
    'redcap_record_counts', 'redcap_events_arms', 'redcap_events_metadata', 'redcap_metadata', 'redcap_custom_queries',
    'redcap_events_repeat', 'redcap_alerts', 'redcap_edocs_metadata', 'redcap_randomization', 'redcap_randomization_allocation',
    'redcap_todo_list' ] as $table ) {
    $tableCounts[$table] = (int) scalar("SELECT COUNT(*) FROM `{$table}`");
}

$superUsers = [];
$r = $mysqli->query('SELECT username, user_firstname, user_lastname FROM redcap_user_information WHERE super_user = 1');
while ( $row = $r->fetch_assoc() ) {
    $superUsers[$row['username']] = "{$row['user_firstname']} {$row['user_lastname']} ({$row['username']})";
}

$summary = [
    'seed'      => $seed,
    'projects'  => $numProjects,
    'users'     => $numUsers,
    'seededAt'  => datetime($now),
    'firstProjectId' => array_key_first($manifestProjects),
    'lastProjectId'  => array_key_last($manifestProjects),
];
$mysqli->query(sprintf(
    "INSERT INTO redcap_config (field_name, value) VALUES ('%s', '%s') ON DUPLICATE KEY UPDATE value = VALUES(value)",
    SEED_MARKER,
    $mysqli->real_escape_string(json_encode($summary))
));

progress('Table sizes: ' . json_encode($tableCounts));
foreach ( $edgeCases as $name => $pids ) {
    progress(sprintf('  %-28s %d projects', $name, count($pids)));
}

$json = json_encode([
    'summary'        => $summary,
    'baseUrl'        => $baseUrl,
    'projectsBefore' => $projectsBefore,
    'tableCounts'    => $tableCounts,
    'queries'        => $queryIds,
    'superUsers'     => $superUsers,
    'moduleDefs'     => $moduleDefs,
    'edgeCases'      => $edgeCases,
    'projects'       => $manifestProjects,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ( $json === false ) {
    fail('Could not encode the manifest: ' . json_last_error_msg());
}
echo $json, "\n";
progress('Done');
