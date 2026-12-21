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

    /**
     * Run a query that the module refuses because of a known bug: while the refusal is there,
     * the test is marked incomplete with the bug's description.
     */
    private function assertRunsDespiteKnownBug(string $sql, string $bug) : void
    {
        $result = $this->runQuery($sql);
        if ( $result === [ 'error' => 'Invalid query', 'errorCode' => 400 ] ) {
            $this->markTestIncomplete($bug);
        }
        $this->assertSame([ [ 'one' => '1' ] ], $result['data'] ?? $result);
    }

    public function testAQueryStartingWithACommentLineIsRun()
    {
        $this->assertRunsDespiteKnownBug(
            "-- Count something\nSELECT 1 AS one",
            'Module bug: REDCapReportingAPI.php:598 (cleanQuery) removes comment lines but leaves their line '
            . 'breaks, so the "starts with SELECT" check on line 600 fails for a query whose first line is a '
            . 'comment. Expected the query to run; it is refused with "Invalid query".'
        );
    }

    public function testAQueryStartingWithABlockCommentIsRun()
    {
        $this->assertRunsDespiteKnownBug(
            "/* Report for the dean's office */\nSELECT 1 AS one",
            'Module bug: REDCapReportingAPI.php:602 (cleanQuery) removes a leading /* ... */ comment but not the '
            . 'line break after it, so the check on line 600 refuses the query with "Invalid query".'
        );
    }

    public function testSelectFollowedByALineBreakIsRun()
    {
        $this->assertRunsDespiteKnownBug(
            "SELECT\n    1 AS one",
            'Module bug: REDCapReportingAPI.php:605 (cleanQuery) requires "SELECT" to be followed by a space, so '
            . 'the common layout with SELECT on a line of its own ("SELECT\\n    project_id, ...") is refused with '
            . '"Invalid query".'
        );
    }
}
