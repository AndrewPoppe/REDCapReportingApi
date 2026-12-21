<?php
namespace YaleREDCap\REDCapReportingAPI;

require_once __DIR__ . '/ReportingApiTestCase.php';

/**
 * Running Database Query Tool queries: only SELECT statements are run, and comment lines
 * at the top of a query are skipped.
 */
class CustomQueryTest extends ReportingApiTestCase
{
    private string $token;

    public function setUp() : void
    {
        parent::setUp();
        $this->token = $this->givenUserWithToken('alice');
    }

    private function runQuery(string $sql) : array
    {
        $qid = $this->createCustomQuery('Unit test query', $sql);
        $this->allowQueries(true, [ $qid ]);
        return $this->module->handleApi($this->token, [ 'report' => '', 'query' => (string) $qid ]);
    }

    public function testLowercaseSelectIsRun()
    {
        $this->assertSame([ [ 'one' => '1' ] ], $this->runQuery('select 1 as one')['data']);
    }

    public function testLeadingSpacesAreIgnored()
    {
        $this->assertSame([ [ 'one' => '1' ] ], $this->runQuery("   \n  SELECT 1 AS one")['data']);
    }

    public function testStatementsOtherThanSelectAreRefused()
    {
        foreach ( [
            "UPDATE redcap_config SET value = 'x' WHERE field_name = 'nonexistent'",
            "DELETE FROM redcap_custom_queries WHERE qid = 0",
            'SHOW TABLES',
            'DROP TABLE nonexistent_table',
            "INSERT INTO redcap_custom_queries (title, query) VALUES ('x', 'y')",
        ] as $sql ) {
            $this->assertSame([ 'error' => 'Invalid query', 'errorCode' => 400 ], $this->runQuery($sql), $sql);
        }
    }

    public function testRefusedStatementsAreLogged()
    {
        $this->runQuery('SHOW TABLES');
        $this->assertCount(1, $this->findLogs('cleanQuery error'));
    }

    public function testAnEmptyQueryIsRefused()
    {
        $this->assertSame([ 'error' => 'Invalid query number', 'errorCode' => 400 ], $this->runQuery(''));
    }

    public function testAQueryThatNoLongerExistsIsRefused()
    {
        $this->allowQueries(true, [ 999999999 ]);
        $this->assertSame(
            [ 'error' => 'Invalid query number', 'errorCode' => 400 ],
            $this->module->handleApi($this->token, [ 'report' => '', 'query' => '999999999' ])
        );
    }

    public function testAQueryThatFailsReturnsTheDatabaseError()
    {
        // REDCap prints the database error as well; keep it out of the test output
        $result = null;
        $this->captureOutput(function () use (&$result) {
            $result = $this->runQuery('SELECT nonexistent_column FROM redcap_projects');
        });
        $this->assertSame(500, $result['errorCode']);
        $this->assertStringContainsString('nonexistent_column', $result['error']);
    }

    public function testACommentLineInTheMiddleIsKept()
    {
        $this->assertSame([ [ 'one' => '1' ] ], $this->runQuery("SELECT 1 AS one\n-- a comment\n")['data']);
    }
}
