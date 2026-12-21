<?php
namespace YaleREDCap\REDCapReportingAPI;

require_once __DIR__ . '/ReportingApiTestCase.php';

class SmokeTest extends ReportingApiTestCase
{
    /** Query created by testQueryFixtureIsRolledBack */
    private static int $rolledBackQid = 0;

    public function testModuleLoads()
    {
        $this->assertInstanceOf(REDCapReportingAPI::class, $this->module);
        $this->assertSame('redcap_reporting_api', $this->module->PREFIX);
    }

    public function testSettingsStartEmpty()
    {
        $this->assertFalse($this->module->isApiEnabled());
        $this->assertFalse($this->module->areDatabaseQueryToolQueriesAllowed());
        $this->assertFalse($this->module->isUserAllowed('admin'));
    }

    public function testQueryFixtureIsRolledBack()
    {
        self::$rolledBackQid = $this->createCustomQuery('Rollback check', 'SELECT 1', 'Rollback folder');
        $this->assertSame('Rollback check', $this->scalar('SELECT title FROM redcap_custom_queries WHERE qid = ?', [ self::$rolledBackQid ]));
    }

    /** @depends testQueryFixtureIsRolledBack */
    public function testPreviousQueryIsGone()
    {
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM redcap_custom_queries WHERE qid = ?', [ self::$rolledBackQid ]));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM redcap_custom_queries_folders WHERE name = 'Rollback folder'"));
    }

    public function testLogEntriesAreFound()
    {
        $this->module->log('unit test log entry', [ 'answer' => '42' ]);
        $logs = $this->findLogs('unit test log entry');
        $this->assertCount(1, $logs);
        $this->assertSame('42', $logs[0]['params']['answer']);
    }
}
