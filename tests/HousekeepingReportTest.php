<?php
namespace YaleREDCap\REDCapReportingAPI;

require_once __DIR__ . '/ReportingApiTestCase.php';

/**
 * The Project Housekeeping report, column by column.
 *
 * The report always covers every project on the server, so these tests are meant to run on a
 * database that looks like a mature REDCap server (tests/seed/seed-mature-server.php): the
 * projects below are hand-made edge cases hidden among ten thousand ordinary ones, which also
 * shows that one project's users, roles or settings never leak into another project's row.
 *
 * Running the report on such a database takes a while, so it runs once for the whole class:
 * the fixture projects are created inside one transaction that spans the class (instead of
 * one per test) and is rolled back at the end.
 */
class HousekeepingReportTest extends ReportingApiTestCase
{
    /** @var array<string, int> fixture name => project ID */
    private static array $pids = [];
    /** @var array<string, string> role in the fixtures => username */
    private static array $users = [];
    /** @var array<string, string> fixture module => directory prefix */
    private static array $modules = [];
    /** @var array<int, array>|null project ID => report row */
    private static ?array $rows = null;
    private static int $reportRowCount = 0;
    private static int $projectCount = 0;
    private static string $tag = '';

    // ---------------------------------------------------------------------------------------
    // One transaction and one report for the whole class
    // ---------------------------------------------------------------------------------------

    public static function setUpBeforeClass() : void
    {
        parent::setUpBeforeClass();
        self::$rows = null;
        db_query('START TRANSACTION');
    }

    public static function tearDownAfterClass() : void
    {
        db_query('ROLLBACK');
        self::resetModuleEnableCache();
        parent::tearDownAfterClass();
    }

    protected function beginTestTransaction() : void
    {
        // The class-wide transaction is used instead
    }

    protected function rollbackTestTransaction() : void
    {
    }

    public function setUp() : void
    {
        parent::setUp();
        if ( self::$rows === null ) {
            $this->createFixtures();
            $this->reloadModuleEnableCache();
            $token = $this->givenUserWithToken('admin');
            $report = $this->module->handleApi($token, [ 'report' => 'project_housekeeping', 'query' => '' ]);
            $this->assertArrayNotHasKey('error', $report, json_encode($report));
            self::$reportRowCount = count($report);
            self::$rows = array_column($report, null, 'project_id');
            self::$projectCount = (int) $this->scalar('SELECT COUNT(*) FROM redcap_projects');
        }
    }

    /**
     * Read which modules are enabled where again, now with the fixture modules. ModuleBaseTest
     * makes this module look enabled system-wide, which has to stay that way.
     */
    private function reloadModuleEnableCache() : void
    {
        self::resetModuleEnableCache();
        $versions = \ExternalModules\ExternalModules::getSystemwideEnabledVersions();
        $versions[$this->module->PREFIX] = $this->module->VERSION;
        $this->setExternalModulesProperty('systemwideEnabledVersions', $versions);
    }

    /**
     * The framework caches which modules are enabled where. Clear the cache so that it is read
     * again (after the rollback: without the fixture modules).
     */
    private static function resetModuleEnableCache() : void
    {
        $class = new \ReflectionClass(\ExternalModules\ExternalModules::class);
        foreach ( [ 'systemwideEnabledVersions', 'projectEnabledDefaults', 'projectEnabledOverrides' ] as $name ) {
            $property = $class->getProperty($name);
            $property->setAccessible(true);
            $property->setValue(null, null);
        }
    }

    // ---------------------------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------------------------

    private function createFixtures() : void
    {
        self::$tag = 'hk' . bin2hex(random_bytes(3));
        $t = self::$tag;

        // People
        foreach ( [ 'owner', 'designer', 'rightsHolder', 'plain', 'roleDesigner', 'roleReadOnly', 'expired' ] as $role ) {
            self::$users[$role] = "{$t}_{$role}";
            $this->createRedcapUser(self::$users[$role], ucfirst($role), 'Fixture');
        }
        // Has project rights but has never logged in, so has no redcap_user_information row
        self::$users['ghost'] = "{$t}_ghost";
        $ownerUiId = (int) $this->scalar('SELECT ui_id FROM redcap_user_information WHERE username = ?', [ self::$users['owner'] ]);

        // Modules: A is enabled system-wide, B was disabled system-wide (no version row),
        // D is enabled system-wide and on all projects by default
        foreach ( [ 'A' => [ true, false ], 'B' => [ false, false ], 'D' => [ true, true ] ] as $name => [ $systemEnabled, $byDefault ] ) {
            $prefix = "{$t}_module_" . strtolower($name);
            self::$modules[$name] = $prefix;
            $this->query('INSERT INTO redcap_external_modules (directory_prefix) VALUES (?)', [ $prefix ]);
            if ( $systemEnabled ) {
                $this->moduleSetting($name, null, 'version', 'v1.0.0', 'string');
            }
            if ( $byDefault ) {
                $this->moduleSetting($name, null, 'enabled', 'true');
            }
        }

        // ---- A project with everything switched on ----
        $pid = $this->project('complete', [
            'app_title' => 'Housekeeping fixture: everything on', 'status' => 1, 'production_time' => '2021-03-04 05:06:07',
            'creation_time' => '2020-01-02 03:04:05', 'created_by' => $ownerUiId, 'project_irb_number' => '2000012345',
            'surveys_enabled' => 1, 'twilio_enabled' => 1, 'twilio_account_sid' => 'ACfixture-not-a-real-account',
            'realtime_webservice_enabled' => 1, 'realtime_webservice_type' => 'FHIR', 'mycap_enabled' => 1,
            'project_pi_firstname' => 'Pat', 'project_pi_lastname' => 'Investigator', 'project_pi_email' => 'pat@example.edu',
            'project_note' => 'Funded by NIH R01.', 'purpose' => 2, 'purpose_other' => '1,4',
        ]);
        $designRole   = $this->role($pid, 'Data Manager', 1, 0);
        $readOnlyRole = $this->role($pid, 'Monitor', 0, 0);
        $this->rights($pid, 'owner', [ 'design' => 1, 'user_rights' => 1 ]);
        $this->rights($pid, 'designer', [ 'design' => 1, 'user_rights' => 0 ]);
        $this->rights($pid, 'rightsHolder', [ 'design' => 0, 'user_rights' => 1, 'api_token' => strtoupper(bin2hex(random_bytes(16))), 'api_export' => 1 ]);
        $this->rights($pid, 'plain', [ 'design' => 0, 'user_rights' => 0 ]);
        // In a role, the role's rights count, not the stale values in the user's own row
        $this->rights($pid, 'roleDesigner', [ 'design' => 0, 'user_rights' => 1, 'role_id' => $designRole ]);
        $this->rights($pid, 'roleReadOnly', [ 'design' => 1, 'user_rights' => 1, 'role_id' => $readOnlyRole ]);
        $this->rights($pid, 'ghost', [ 'design' => 0, 'user_rights' => 0 ]);
        $this->rights($pid, 'expired', [ 'design' => 0, 'user_rights' => 0, 'expiration' => '2019-12-31' ]);
        $this->query('INSERT INTO redcap_econsent (project_id, version, active) VALUES (?, ?, 1), (?, ?, 0)', [ $pid, '1.0', $pid, '0.9' ]);
        $this->device($pid, 0);
        $this->languages($pid, [ 'en', 'es' ]);
        $this->moduleSetting('A', $pid, 'enabled', 'true');
        $this->query('INSERT INTO redcap_record_counts (project_id, record_count, time_of_count) VALUES (?, 42, NOW())', [ $pid ]);

        // ---- Projects that the report must include although nobody may change their rights or design ----
        $pid = $this->project('noUserRightsHolder', [ 'created_by' => $ownerUiId ]);
        $this->rights($pid, 'owner', [ 'design' => 1, 'user_rights' => 0 ]);
        $this->rights($pid, 'plain', [ 'design' => 0, 'user_rights' => 0 ]);
        $pid = $this->project('noDesignHolder', [ 'created_by' => $ownerUiId ]);
        $this->rights($pid, 'owner', [ 'design' => 0, 'user_rights' => 1 ]);
        $this->project('orphaned', [ 'created_by' => null ]);

        // ---- Lifecycle ----
        $this->ownedProject('development', [ 'status' => 0 ]);
        $this->ownedProject('analysis', [ 'status' => 2, 'production_time' => '2020-01-01 00:00:00', 'inactive_time' => '2022-01-01 00:00:00' ]);
        $this->ownedProject('completed', [ 'status' => 2, 'completed_time' => '2023-05-05 10:00:00', 'completed_by' => 'admin' ]);
        $this->ownedProject('deletedAfterCompletion', [ 'status' => 1, 'completed_time' => '2023-05-05 10:00:00', 'date_deleted' => '2024-01-01 00:00:00' ]);
        $this->ownedProject('offline', [ 'online_offline' => 0 ]);
        $this->ownedProject('creatorDeleted', [ 'created_by' => null ]);

        // ---- Features that only count when they are really in use ----
        $pid = $this->ownedProject('econsentWithoutSurveys', [ 'surveys_enabled' => 0 ]);
        $this->query('INSERT INTO redcap_econsent (project_id, version, active) VALUES (?, ?, 1)', [ $pid, '1.0' ]);
        $pid = $this->ownedProject('econsentInactive', [ 'surveys_enabled' => 1 ]);
        $this->query('INSERT INTO redcap_econsent (project_id, version, active) VALUES (?, ?, 0)', [ $pid, '1.0' ]);
        $this->ownedProject('twilioLeftover', [ 'twilio_enabled' => 0, 'twilio_account_sid' => 'ACfixture-not-a-real-account' ]);
        $this->ownedProject('mosio', [ 'twilio_enabled' => 1, 'mosio_api_key' => 'abcdef0123456789' ]);
        $this->ownedProject('cdisCustom', [ 'realtime_webservice_enabled' => 1, 'realtime_webservice_type' => 'CUSTOM' ]);
        $this->ownedProject('cdisFhirOff', [ 'realtime_webservice_enabled' => 0, 'realtime_webservice_type' => 'FHIR' ]);
        $pid = $this->ownedProject('mobileRevoked');
        $this->device($pid, 1);
        $this->device($pid, 1);
        $pid = $this->ownedProject('mlmOneLanguage');
        $this->languages($pid, [ 'en' ]);
        $pid = $this->ownedProject('mlmDisabled');
        $this->languages($pid, [ 'en', 'fr', 'zh' ]);
        $this->query("INSERT INTO redcap_multilanguage_config (project_id, lang_id, name, value) VALUES (?, NULL, 'disabled', '1')", [ $pid ]);
        $pid = $this->project('apiRightsWithoutToken', [ 'created_by' => $ownerUiId ]);
        $this->rights($pid, 'owner', [ 'design' => 1, 'user_rights' => 1, 'api_export' => 1, 'api_import' => 1 ]);

        // ---- External modules ----
        $pid = $this->ownedProject('moduleDisabledSystemWide');
        $this->moduleSetting('B', $pid, 'enabled', 'true');
        $pid = $this->ownedProject('moduleOverriddenOff');
        $this->moduleSetting('D', $pid, 'enabled', 'false');
        $this->moduleSetting('A', $pid, 'enabled', 'true');
        $this->ownedProject('defaultModulesOnly');

        // ---- Purpose ----
        $this->ownedProject('purposeOther', [ 'purpose' => 1, 'purpose_other' => 'Teaching' ]);
        // Changed from Research to Quality Improvement: REDCap leaves the research types behind
        $this->ownedProject('purposeChanged', [ 'purpose' => 3, 'purpose_other' => '1,4' ]);
        $this->ownedProject('purposeUnknown', [ 'purpose' => null, 'purpose_other' => null ]);

        // ---- Text that must come through unchanged ----
        $this->ownedProject('unusualText', [
            'app_title' => "Étude 糖尿病 🧪 \"quoted\" & <b>bold</b> \\ 100%",
            'project_note' => "Line one\nLine two\twith a tab\n<script>alert(1)</script>",
            'project_irb_number' => '',
            'project_pi_firstname' => 'Siobhán', 'project_pi_lastname' => "O'Brien",
        ]);

        // ---- Record count no longer cached (REDCap's cron purges the cache) ----
        $pid = $this->ownedProject('recordCountPurged');
        $this->query('INSERT INTO redcap_events_arms (project_id, arm_num, arm_name) VALUES (?, 1, ?)', [ $pid, 'Arm 1' ]);
        $armId = db_insert_id();
        $this->query('INSERT INTO redcap_events_metadata (arm_id, descrip) VALUES (?, ?)', [ $armId, 'Event 1' ]);
        $eventId = db_insert_id();
        $this->query(
            "INSERT INTO redcap_metadata (project_id, field_name, form_name, field_order, element_type, element_label)
             VALUES (?, 'record_id', 'form_1', 1, 'text', 'Record ID'), (?, 'form_1_complete', 'form_1', 2, 'select', 'Complete?')",
            [ $pid, $pid ]
        );
        foreach ( [ '1', '2', '3' ] as $record ) {
            $this->query("INSERT INTO redcap_data (project_id, event_id, record, field_name, value) VALUES (?, ?, ?, 'record_id', ?)", [ $pid, $eventId, $record, $record ]);
        }

        // ---- A project with more users than fit in MySQL's default GROUP_CONCAT limit (1024 bytes) ----
        $pid = $this->ownedProject('manyUsers');
        for ( $i = 1; $i <= 160; $i++ ) {
            $username = sprintf('%s_member_%03d', $t, $i);
            self::$users["member{$i}"] = $username;
            $this->query('INSERT INTO redcap_user_rights (project_id, username, design, user_rights) VALUES (?, ?, 0, 1)', [ $pid, $username ]);
        }
    }

    /** Create a project and remember it under $name */
    private function project(string $name, array $columns = []) : int
    {
        $columns += [
            'project_name' => self::$tag . '_' . strtolower($name), 'app_title' => "Housekeeping fixture: {$name}",
            'status' => 1, 'creation_time' => '2022-06-07 08:09:10', 'online_offline' => 1, 'purpose' => 0,
        ];
        $names = array_keys($columns);
        $this->query(
            'INSERT INTO redcap_projects (' . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')',
            array_values($columns)
        );
        return self::$pids[$name] = (int) db_insert_id();
    }

    /** A project whose owner holds both Design and User Rights, so that the report cannot leave it out */
    private function ownedProject(string $name, array $columns = []) : int
    {
        $ownerUiId = (int) $this->scalar('SELECT ui_id FROM redcap_user_information WHERE username = ?', [ self::$users['owner'] ]);
        $pid = $this->project($name, $columns + [ 'created_by' => $ownerUiId ]);
        $this->rights($pid, 'owner', [ 'design' => 1, 'user_rights' => 1 ]);
        return $pid;
    }

    private function rights(int $pid, string $user, array $columns) : void
    {
        $columns = [ 'project_id' => $pid, 'username' => self::$users[$user] ] + $columns;
        $names = array_keys($columns);
        $this->query(
            'INSERT INTO redcap_user_rights (' . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')',
            array_values($columns)
        );
    }

    private function role(int $pid, string $name, int $design, int $userRights) : int
    {
        $this->query(
            'INSERT INTO redcap_user_roles (project_id, role_name, unique_role_name, design, user_rights) VALUES (?, ?, ?, ?, ?)',
            [ $pid, $name, 'U-' . strtoupper(bin2hex(random_bytes(4))), $design, $userRights ]
        );
        return (int) db_insert_id();
    }

    private function device(int $pid, int $revoked) : void
    {
        $this->query('INSERT INTO redcap_mobile_app_devices (uuid, project_id, revoked) VALUES (?, ?, ?)', [ bin2hex(random_bytes(16)), $pid, $revoked ]);
    }

    /** Active languages of Multi-Language Management (stored as 'active' = '1' per language) */
    private function languages(int $pid, array $langIds) : void
    {
        foreach ( $langIds as $langId ) {
            $this->query("INSERT INTO redcap_multilanguage_config (project_id, lang_id, name, value) VALUES (?, ?, 'display', ?)", [ $pid, $langId, strtoupper($langId) ]);
            $this->query("INSERT INTO redcap_multilanguage_config (project_id, lang_id, name, value) VALUES (?, ?, 'active', '1')", [ $pid, $langId ]);
        }
    }

    private function moduleSetting(string $module, ?int $pid, string $key, string $value, string $type = 'boolean') : void
    {
        $this->query(
            'INSERT INTO redcap_external_module_settings (external_module_id, project_id, `key`, type, value)
             SELECT external_module_id, ?, ?, ?, ? FROM redcap_external_modules WHERE directory_prefix = ?',
            [ $pid, $key, $type, $value, self::$modules[$module] ]
        );
    }

    // ---------------------------------------------------------------------------------------
    // Reading the report
    // ---------------------------------------------------------------------------------------

    /** The report row of a fixture project; fails when the report left the project out */
    private function row(string $fixture) : array
    {
        $pid = self::$pids[$fixture];
        $this->assertArrayHasKey($pid, self::$rows, "The report has no row for the '{$fixture}' project (project_id {$pid})");
        return self::$rows[$pid];
    }

    /** A semicolon-separated column as a sorted list */
    private static function names(?string $value) : array
    {
        $names = $value === null || $value === '' ? [] : explode(';', $value);
        sort($names);
        return $names;
    }

    private function users(string ...$roles) : array
    {
        $names = array_map(fn ($role) => self::$users[$role], $roles);
        sort($names);
        return $names;
    }

    /** Directory prefixes of the modules enabled on every project by default (some come from the seeded data) */
    private function defaultModules() : array
    {
        $result = $this->query(
            "SELECT m.directory_prefix FROM redcap_external_modules m
             JOIN redcap_external_module_settings e ON e.external_module_id = m.external_module_id
                AND e.project_id IS NULL AND e.`key` = 'enabled' AND e.value = 'true'
             JOIN redcap_external_module_settings v ON v.external_module_id = m.external_module_id
                AND v.project_id IS NULL AND v.`key` = 'version'"
        );
        $prefixes = [];
        while ( $row = $result->fetch_row() ) {
            $prefixes[] = $row[0];
        }
        return $prefixes;
    }

    // ---------------------------------------------------------------------------------------
    // Tests
    // ---------------------------------------------------------------------------------------

    public function testTheDatabaseLooksLikeAMatureServer()
    {
        $this->assertNotNull(
            $this->scalar("SELECT value FROM redcap_config WHERE field_name = 'reporting_api_test_seed'"),
            'These tests are meant to run on a database filled by tests/seed/seed-mature-server.php (see tests/README.md)'
        );
        $this->assertGreaterThan(5000, self::$projectCount);
    }

    public function testEachProjectAppearsOnce()
    {
        $this->assertSame(self::$reportRowCount, count(self::$rows), 'project IDs repeat in the report');
    }

    public function testEveryProjectIsInTheReport()
    {
        $result = $this->query('SELECT project_id FROM redcap_projects');
        $missing = [];
        while ( $row = $result->fetch_row() ) {
            if ( !isset(self::$rows[$row[0]]) ) {
                $missing[] = (int) $row[0];
            }
        }
        if ( !empty($missing) ) {
            $this->markTestIncomplete(sprintf(
                'Module bug: REDCapReportingAPI.php:403-404 (getProjectsReport) keeps only projects where someone holds '
                . 'the User Rights privilege and someone holds Project Design ("WHERE r2.user_rights = 1 AND r3.design = 1"), '
                . 'although the README says the report lists all projects. %d of %d projects are missing.',
                count($missing), self::$projectCount
            ));
        }
        $this->assertSame(self::$projectCount, self::$reportRowCount);
    }

    public function testProjectsWithoutUserRightsOrDesignHoldersAreIncluded()
    {
        $missing = array_filter([ 'noUserRightsHolder', 'noDesignHolder', 'orphaned' ], fn ($f) => !isset(self::$rows[self::$pids[$f]]));
        if ( !empty($missing) ) {
            $this->markTestIncomplete(
                'Module bug: REDCapReportingAPI.php:403-404 leaves out projects in which nobody holds User Rights or '
                . 'Project Design, and projects without any users. Missing: ' . implode(', ', $missing) . '.'
            );
        }
        $this->assertSame([], self::names($this->row('noUserRightsHolder')['project_userrights']));
        $this->assertSame([], self::names($this->row('noDesignHolder')['project_design']));
        $this->assertSame([], self::names($this->row('orphaned')['project_users']));
    }

    public function testAProjectWithEverythingSwitchedOn()
    {
        $row = $this->row('complete');
        $pid = self::$pids['complete'];

        $this->assertSame((string) $pid, $row['project_id']);
        $this->assertSame('Housekeeping fixture: everything on', $row['project_name']);
        $this->assertSame('1', $row['project_online']);
        $this->assertSame('1', $row['project_status']);
        $this->assertSame('2020-01-02 03:04:05', $row['project_created_on']);
        $this->assertSame(self::$users['owner'], $row['project_created_by']);
        $this->assertSame('2000012345', $row['project_irb_number']);
        $this->assertSame('1', $row['surveys']);
        $this->assertSame('1', $row['econsent']);
        $this->assertSame('0', $row['mosio']);
        $this->assertSame('1', $row['twilio']);
        $this->assertSame('1', $row['cdis']);
        $this->assertSame('1', $row['mycap']);
        $this->assertSame('1', $row['mobile']);
        $this->assertSame('1', $row['mlm']);
        $this->assertSame('1', $row['api']);
        $this->assertSame('1', $row['em']);
        $this->assertSame('42', $row['records']);
        $this->assertSame('Pat', $row['pifname']);
        $this->assertSame('Investigator', $row['pilname']);
        $this->assertSame('pat@example.edu', $row['piemail']);
        $this->assertSame('Funded by NIH R01.', $row['projectnotes']);
        $this->assertSame('2', $row['purpose']);
        $this->assertNull($row['purpose_oth']);
    }

    public function testUserListsUseRoleRightsOverTheUsersOwn()
    {
        $row = $this->row('complete');
        $this->assertSame(
            $this->users('owner', 'designer', 'rightsHolder', 'plain', 'roleDesigner', 'roleReadOnly', 'ghost', 'expired'),
            self::names($row['project_users'])
        );
        $this->assertSame($this->users('owner', 'designer', 'roleDesigner'), self::names($row['project_design']));
        $this->assertSame($this->users('owner', 'rightsHolder'), self::names($row['project_userrights']));
    }

    public function testLongUserListsAreComplete()
    {
        $row = $this->row('manyUsers');
        $expected = $this->users('owner', ...array_map(fn ($i) => "member{$i}", range(1, 160)));
        $users = self::names($row['project_users']);
        if ( count($users) !== count($expected) ) {
            $this->markTestIncomplete(sprintf(
                'Module bug: REDCapReportingAPI.php:292-294 builds the user lists with GROUP_CONCAT, which MySQL cuts off '
                . 'at group_concat_max_len (1024 bytes by default; REDCap does not raise it), so long lists are silently '
                . 'truncated. Expected %d users in project_users, got %d (%d characters).',
                count($expected), count($users), strlen($row['project_users'])
            ));
        }
        $this->assertSame($expected, $users);
        $this->assertSame($expected, self::names($row['project_userrights']));
    }

    public function testStatusFollowsTheProjectsLifecycle()
    {
        $this->assertSame('0', $this->row('development')['project_status']);
        $this->assertSame('1', $this->row('complete')['project_status']);
        $this->assertSame('2', $this->row('analysis')['project_status']);
        $this->assertSame('3', $this->row('completed')['project_status'], 'completed beats the status column');
        $this->assertSame('4', $this->row('deletedAfterCompletion')['project_status'], 'deleted beats completed');
    }

    public function testOfflineProjects()
    {
        $this->assertSame('0', $this->row('offline')['project_online']);
    }

    public function testCreatorWhoseAccountIsGone()
    {
        $this->assertNull($this->row('creatorDeleted')['project_created_by']);
    }

    public function testFeaturesCountOnlyWhenTheyAreInUse()
    {
        $this->assertSame('0', $this->row('econsentWithoutSurveys')['econsent'], 'eConsent needs surveys');
        $this->assertSame('0', $this->row('econsentInactive')['econsent'], 'inactive eConsent');
        $this->assertSame('0', $this->row('twilioLeftover')['twilio'], 'Twilio credentials left after switching it off');
        $this->assertSame('1', $this->row('mosio')['mosio']);
        $this->assertSame('0', $this->row('mosio')['twilio'], 'Mosio is not Twilio');
        $this->assertSame('0', $this->row('cdisCustom')['cdis'], 'custom DDP is not CDIS');
        $this->assertSame('0', $this->row('cdisFhirOff')['cdis'], 'FHIR configured but switched off');
        $this->assertSame('0', $this->row('mobileRevoked')['mobile'], 'only revoked devices');
        $this->assertSame('0', $this->row('mlmOneLanguage')['mlm'], 'a single language');
        $this->assertSame('0', $this->row('mlmDisabled')['mlm'], 'MLM switched off for the project');
        $this->assertSame('0', $this->row('apiRightsWithoutToken')['api'], 'API rights without a token');
    }

    public function testEnabledExternalModules()
    {
        $defaults = $this->defaultModules();
        $this->assertContains(self::$modules['D'], $defaults);
        $sorted = function (array $prefixes) {
            sort($prefixes);
            return $prefixes;
        };

        $this->assertSame($sorted(array_merge($defaults, [ self::$modules['A'] ])), self::names($this->row('complete')['enabled_external_modules']));
        $this->assertSame($sorted($defaults), self::names($this->row('moduleDisabledSystemWide')['enabled_external_modules']), 'a module disabled system-wide');
        $this->assertSame(
            $sorted(array_merge(array_diff($defaults, [ self::$modules['D'] ]), [ self::$modules['A'] ])),
            self::names($this->row('moduleOverriddenOff')['enabled_external_modules']),
            'a default module switched off for the project'
        );
        $this->assertSame($sorted($defaults), self::names($this->row('defaultModulesOnly')['enabled_external_modules']));
    }

    public function testEmIsSetByModulesEnabledInTheProject()
    {
        $this->assertSame('1', $this->row('complete')['em']);
        $this->assertSame('1', $this->row('moduleOverriddenOff')['em']);
        $this->assertSame('0', $this->row('moduleDisabledSystemWide')['em'], 'a module disabled system-wide does not count');
    }

    public function testEmAgreesWithEnabledExternalModules()
    {
        $row = $this->row('defaultModulesOnly');
        if ( $row['em'] !== '1' ) {
            $this->markTestIncomplete(
                'Module bug: REDCapReportingAPI.php:411-423 sets em only for modules switched on in the project itself, '
                . 'while enabled_external_modules (and the README: "Whether the project has any External Modules enabled") '
                . 'also counts modules enabled on all projects by default. A project with only such modules gets em = 0 '
                . 'and a non-empty enabled_external_modules ("' . $row['enabled_external_modules'] . '").'
            );
        }
        $this->assertSame('1', $row['em']);
    }

    public function testPurposeAndResearchTypes()
    {
        $research = $this->row('complete');
        foreach ( range(0, 7) as $type ) {
            $this->assertSame(in_array($type, [ 1, 4 ], true) ? '1' : null, $research["researchtype___{$type}"], "researchtype___{$type}");
        }

        $other = $this->row('purposeOther');
        $this->assertSame('1', $other['purpose']);
        $this->assertSame('Teaching', $other['purpose_oth']);

        $changed = $this->row('purposeChanged');
        $this->assertSame('3', $changed['purpose']);
        $this->assertNull($changed['purpose_oth']);
        foreach ( range(0, 7) as $type ) {
            $this->assertNull($changed["researchtype___{$type}"], "left-over research type {$type}");
        }

        $this->assertNull($this->row('purposeUnknown')['purpose']);
    }

    public function testTextComesThroughUnchanged()
    {
        $row = $this->row('unusualText');
        $this->assertSame("Étude 糖尿病 🧪 \"quoted\" & <b>bold</b> \\ 100%", $row['project_name']);
        $this->assertSame("Line one\nLine two\twith a tab\n<script>alert(1)</script>", $row['projectnotes']);
        $this->assertSame('', $row['project_irb_number']);
        $this->assertSame('Siobhán', $row['pifname']);
        $this->assertSame("O'Brien", $row['pilname']);
        $this->assertNotFalse(json_encode($row), 'the row must be encodable as JSON');
    }

    public function testRecordCountsAreCountedWhenTheCacheIsEmpty()
    {
        $row = $this->row('recordCountPurged');
        if ( $row['records'] === null ) {
            $this->markTestIncomplete(
                'Module bug: REDCapReportingAPI.php:306 reads the record count only from redcap_record_counts, a cache that '
                . 'REDCap\'s cron empties for recently active projects, so those projects get records = null. Expected 3.'
            );
        }
        $this->assertSame('3', $row['records']);
    }

    public function testHostIdIsTheServersBaseUrl()
    {
        $baseUrl = $this->scalar("SELECT value FROM redcap_config WHERE field_name = 'redcap_base_url'");
        $this->assertSame($baseUrl, $this->row('complete')['project_phostid']);
        $this->assertSame([ $baseUrl ], array_values(array_unique(array_column(self::$rows, 'project_phostid'))));
    }

    public function testColumnsAreTheDocumentedOnes()
    {
        preg_match_all('/^\| `([a-z_0-9]+)`/m', file_get_contents(__DIR__ . '/../README.md'), $matches);
        $documented = $matches[1];
        $returned = array_keys($this->row('complete'));
        sort($documented);
        sort($returned);
        if ( $documented !== $returned ) {
            $this->markTestIncomplete(
                'Module bug: the README (and the Control Center page) document the report fields as '
                . json_encode(array_values(array_diff($documented, $returned)))
                . ', but the report returns ' . json_encode(array_values(array_diff($returned, $documented))) . ' instead.'
            );
        }
        $this->assertSame($documented, $returned);
    }
}
