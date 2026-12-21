<?php
namespace YaleREDCap\REDCapReportingAPI;

require_once __DIR__ . '/ReportingApiTestCase.php';

/**
 * handleApi(): which requests are refused, with which error code, and what is logged.
 * (The HTTP side, api.php, is covered by the end-to-end tests.)
 */
class ApiRequestTest extends ReportingApiTestCase
{
    private function request(string $token, string $report = '', string $query = '') : array
    {
        // api.php always passes both parameters, empty when they were not given
        return $this->module->handleApi($token, [ 'report' => $report, 'query' => $query ]);
    }

    public function testEverythingIsRefusedWhileTheApiIsDisabled()
    {
        $token = $this->givenUserWithToken('alice');
        $this->enableApi(false);

        $this->assertSame([ 'error' => 'API is disabled', 'errorCode' => 503 ], $this->request($token, 'project_housekeeping'));
        $this->assertSame([ 'error' => 'API is disabled', 'errorCode' => 503 ], $this->request('not-a-token', 'project_housekeeping'));
    }

    public function testAnInvalidTokenIsRefused()
    {
        $this->givenUserWithToken('alice');

        $this->assertSame([ 'error' => 'Invalid token', 'errorCode' => 403 ], $this->request('0123456789ABCDEF0123456789ABCDEF', 'project_housekeeping'));
        $this->assertSame([ 'error' => 'Invalid token', 'errorCode' => 403 ], $this->request('', 'project_housekeeping'));
    }

    public function testATokenOfAUserWhoLostAccessIsRefused()
    {
        $token = $this->givenUserWithToken('alice');
        $this->allowUsers('bob');

        $this->assertSame([ 'error' => 'Invalid token', 'errorCode' => 403 ], $this->request($token, 'project_housekeeping'));
    }

    public function testAReportAndAQueryAtOnceAreRefused()
    {
        $token = $this->givenUserWithToken('alice');
        $this->allowQueries(true, [ 1 ]);

        $this->assertSame([ 'error' => 'Cannot specify both report and query', 'errorCode' => 400 ], $this->request($token, 'project_housekeeping', '1'));
    }

    public function testARequestForNothingIsRefused()
    {
        $token = $this->givenUserWithToken('alice');

        $this->assertSame([ 'error' => 'Invalid request', 'errorCode' => 400 ], $this->request($token));
        $this->assertSame([ 'error' => 'Invalid request', 'errorCode' => 400 ], $this->request($token, '   ', '  '));
    }

    public function testAnUnknownReportIsRefused()
    {
        $token = $this->givenUserWithToken('alice');

        $this->assertSame([ 'error' => 'Invalid report name', 'errorCode' => 400 ], $this->request($token, 'all_the_data'));
        $this->assertSame([ 'error' => 'Invalid report name', 'errorCode' => 400 ], $this->request($token, 'PROJECT_HOUSEKEEPING'));
    }

    public function testQueriesAreRefusedWhileDatabaseQueryToolQueriesAreDisabled()
    {
        $token = $this->givenUserWithToken('alice');
        $qid = $this->createCustomQuery('One', 'SELECT 1 AS one');
        $this->allowQueries(false, [ $qid ]);

        $this->assertSame([ 'error' => 'Database query tool queries are not allowed', 'errorCode' => 403 ], $this->request($token, '', (string) $qid));
    }

    public function testAQueryThatWasNotSelectedIsRefused()
    {
        $token = $this->givenUserWithToken('alice');
        $allowed = $this->createCustomQuery('Allowed', 'SELECT 1 AS one');
        $other   = $this->createCustomQuery('Not allowed', 'SELECT username FROM redcap_user_information');
        $this->allowQueries(true, [ $allowed ]);

        $this->assertSame([ 'error' => 'Query is not allowed', 'errorCode' => 403 ], $this->request($token, '', (string) $other));
        $this->assertSame([ 'error' => 'Query is not allowed', 'errorCode' => 403 ], $this->request($token, '', $allowed . ' OR 1=1'));
    }

    public function testAnAllowedQueryReturnsItsRowsAndItsSql()
    {
        $token = $this->givenUserWithToken('alice');
        $sql = "SELECT 'a' AS letter, 1 AS n UNION ALL SELECT 'b', 2";
        $qid = $this->createCustomQuery('Letters', $sql);
        $this->allowQueries(true, [ $qid ]);

        $this->assertSame(
            [ 'data' => [ [ 'letter' => 'a', 'n' => '1' ], [ 'letter' => 'b', 'n' => '2' ] ], 'query' => $sql ],
            $this->request($token, '', (string) $qid)
        );
    }

    public function testTheQueryParameterMayHaveSurroundingSpaces()
    {
        $token = $this->givenUserWithToken('alice');
        $qid = $this->createCustomQuery('One', 'SELECT 1 AS one');
        $this->allowQueries(true, [ $qid ]);

        $this->assertSame([ [ 'one' => '1' ] ], $this->request($token, '', " {$qid} ")['data']);
    }

    public function testErrorsAreLoggedWithTheRequest()
    {
        $this->givenUserWithToken('alice');
        $this->request('0123456789ABCDEF0123456789ABCDEF', 'project_housekeeping');

        $logs = $this->findLogs('Reporting API error');
        $this->assertCount(1, $logs);
        $this->assertSame('Invalid token', $logs[0]['params']['error']);
        $this->assertSame([ 'report' => 'project_housekeeping', 'query' => '' ], json_decode($logs[0]['params']['request'], true));
    }

    public function testSuccessfulRequestsAreLoggedWithTheUser()
    {
        $token = $this->givenUserWithToken('alice');
        $qid = $this->createCustomQuery('One', 'SELECT 1 AS one');
        $this->allowQueries(true, [ $qid ]);
        $this->request($token, '', (string) $qid);

        $logs = $this->findLogs('Reporting API success');
        $this->assertCount(1, $logs);
        $this->assertSame('alice', $logs[0]['params']['user']);
        $this->assertSame((string) $qid, json_decode($logs[0]['params']['request'], true)['query']);
    }

    public function testTheTokenIsNotWrittenToTheLog()
    {
        $token = $this->givenUserWithToken('alice');
        $this->request($token, 'nonexistent_report');

        foreach ( $this->findLogs() as $log ) {
            $this->assertStringNotContainsString($token, json_encode($log));
        }
    }
}
