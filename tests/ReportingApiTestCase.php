<?php
namespace YaleREDCap\REDCapReportingAPI;

// For now, the path to "redcap_connect.php" has to be hard coded
// (see the External Module Framework's unit testing documentation).
require_once __DIR__ . '/../../../redcap_connect.php';

/**
 * Base class of the module's unit tests.
 *
 * ModuleBaseTest gives every test a fresh module instance in $this->module and keeps module
 * settings (the allowed users, the hashed API tokens, ...) in memory instead of the database.
 * Everything else the tests create (projects, users, Database Query Tool queries, the module's
 * log entries) goes to the real database, so each test runs inside a transaction that is rolled
 * back afterwards.
 *
 * Test classes must sit directly in the module's "tests" directory: ModuleBaseTest works out
 * which module to load from the location of the test class file.
 */
abstract class ReportingApiTestCase extends \ExternalModules\ModuleBaseTest
{
    /** @var REDCapReportingAPI */
    public $module;

    private array $serverBackup = [];
    /** Highest log_id before the test, so findLogs() sees only the test's own log entries */
    private int $logIdBefore = 0;

    public function setUp() : void
    {
        parent::setUp();

        // The framework creates the module's row in redcap_external_modules the first time it is
        // needed and remembers the ID for the rest of the process. That must happen before the
        // transaction starts: otherwise the rollback removes the row while the remembered ID lives
        // on, and every later log entry points at a module that is gone.
        \ExternalModules\ExternalModules::getIdForPrefix($this->module->PREFIX);

        $this->serverBackup = $_SERVER;
        $_GET  = [];
        $_POST = [];
        $this->beginTestTransaction();
        $this->logIdBefore = (int) $this->scalar('SELECT COALESCE(MAX(log_id), 0) FROM redcap_external_modules_log');
    }

    public function tearDown() : void
    {
        $this->rollbackTestTransaction();
        \ExternalModules\ExternalModules::setUsername(null);
        \ExternalModules\ExternalModules::setSuperUser(null);
        $_SERVER = $this->serverBackup;
        $_GET    = [];
        $_POST   = [];
        parent::tearDown();
    }

    protected function beginTestTransaction() : void
    {
        db_query('START TRANSACTION');
    }

    protected function rollbackTestTransaction() : void
    {
        db_query('ROLLBACK');
    }

    // ---------------------------------------------------------------------------------------
    // Module settings (in memory, see ModuleBaseTest)
    // ---------------------------------------------------------------------------------------

    /** Turn the API on or off ("Enable REDCap Reporting API") */
    protected function enableApi(bool $enabled = true) : void
    {
        $this->module->setSystemSetting('api_enabled', $enabled);
    }

    /** The users who may use the API ("Select the user to give access to") */
    protected function allowUsers(string ...$usernames) : void
    {
        $this->module->setSystemSetting('user', $usernames);
    }

    /**
     * "Enable fetching Database Query Tool queries" and the queries that may be fetched. The
     * Configure dialog saves the selected query IDs as strings, so that is how they are stored.
     */
    protected function allowQueries(bool $enabled, array $qids = []) : void
    {
        $this->module->setSystemSetting('database_query_tool_queries_enabled', $enabled);
        $this->module->setSystemSetting('database_query_tool_queries', array_map('strval', $qids));
    }

    /**
     * Turn the API on, allow the user and give them a token, the way the Control Center page
     * does. Returns the plain token, which is what an API client sends.
     */
    protected function givenUserWithToken(string $username) : string
    {
        $this->enableApi();
        $current = $this->module->getSystemSetting('user') ?? [];
        if ( !in_array($username, $current, true) ) {
            $this->allowUsers(...array_merge($current, [ $username ]));
        }
        $result = $this->module->redcap_module_ajax('generate-token', null, null, null, null, null, null, null, null, null, null, null, $username, null);
        $this->assertIsArray($result, 'generate-token should return the new token');
        return $result['token'];
    }

    // ---------------------------------------------------------------------------------------
    // Database fixtures (rolled back with the test's transaction)
    // ---------------------------------------------------------------------------------------

    /** Make the code under test see a logged-in REDCap user */
    protected function actAs(string $username, bool $superUser = true) : void
    {
        \ExternalModules\ExternalModules::setUsername($username);
        \ExternalModules\ExternalModules::setSuperUser($superUser);
    }

    /** Create a REDCap user (a redcap_user_information row) and return its ui_id */
    protected function createRedcapUser(string $username, string $firstName = 'Unit', string $lastName = 'Tester', bool $superUser = false) : int
    {
        $this->query(
            'INSERT INTO redcap_user_information (username, user_email, user_firstname, user_lastname, super_user) VALUES (?, ?, ?, ?, ?)',
            [ $username, $username . '@example.org', $firstName, $lastName, $superUser ? 1 : 0 ]
        );
        return (int) $this->scalar('SELECT ui_id FROM redcap_user_information WHERE username = ?', [ $username ]);
    }

    /**
     * Save a query in the Database Query Tool, optionally in a folder (created when missing).
     * Returns the query's qid.
     */
    protected function createCustomQuery(string $title, string $sql, ?string $folder = null) : int
    {
        $this->query('INSERT INTO redcap_custom_queries (title, query) VALUES (?, ?)', [ $title, $sql ]);
        $qid = (int) db_insert_id();
        if ( $folder !== null ) {
            $folderId = $this->scalar('SELECT folder_id FROM redcap_custom_queries_folders WHERE name = ?', [ $folder ]);
            if ( $folderId === null ) {
                $position = (int) $this->scalar('SELECT COALESCE(MAX(position), 0) + 1 FROM redcap_custom_queries_folders');
                $this->query('INSERT INTO redcap_custom_queries_folders (name, position) VALUES (?, ?)', [ $folder, $position ]);
                $folderId = db_insert_id();
            }
            $this->query('INSERT INTO redcap_custom_queries_folders_items (folder_id, qid) VALUES (?, ?)', [ $folderId, $qid ]);
        }
        return $qid;
    }

    /**
     * The module's log entries written during this test, oldest first, with their parameters.
     *
     * @return array<int, array{log_id: int, message: string, params: array<string, string>}>
     */
    protected function findLogs(?string $message = null) : array
    {
        $moduleId = \ExternalModules\ExternalModules::getIdForPrefix($this->module->PREFIX);
        $sql = 'SELECT l.log_id, l.message, p.name, p.value
                FROM redcap_external_modules_log l
                LEFT JOIN redcap_external_modules_log_parameters p ON p.log_id = l.log_id
                WHERE l.external_module_id = ? AND l.log_id > ?';
        $params = [ $moduleId, $this->logIdBefore ];
        if ( $message !== null ) {
            $sql .= ' AND l.message = ?';
            $params[] = $message;
        }
        $result = $this->query($sql . ' ORDER BY l.log_id', $params);
        $logs = [];
        while ( $row = $result->fetch_assoc() ) {
            $id = (int) $row['log_id'];
            $logs[$id] ??= [ 'log_id' => $id, 'message' => $row['message'], 'params' => [] ];
            if ( $row['name'] !== null ) {
                $logs[$id]['params'][$row['name']] = $row['value'];
            }
        }
        return array_values($logs);
    }

    // ---------------------------------------------------------------------------------------
    // Small helpers
    // ---------------------------------------------------------------------------------------

    protected function query(string $sql, array $params = [])
    {
        return \ExternalModules\ExternalModules::query($sql, $params);
    }

    protected function scalar(string $sql, array $params = [])
    {
        $row = $this->query($sql, $params)->fetch_row();
        return $row === null ? null : $row[0];
    }

    /** Call a private method of the module */
    protected function callPrivate(string $method, ...$args)
    {
        $reflection = new \ReflectionMethod($this->module, $method);
        $reflection->setAccessible(true);
        return $reflection->invoke($this->module, ...$args);
    }
}
