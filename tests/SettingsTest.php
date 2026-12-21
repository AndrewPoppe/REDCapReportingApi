<?php
namespace YaleREDCap\REDCapReportingAPI;

require_once __DIR__ . '/ReportingApiTestCase.php';

/**
 * The system settings that decide who may use the API and what they may fetch.
 */
class SettingsTest extends ReportingApiTestCase
{
    public function testApiIsOffUntilEnabled()
    {
        $this->assertFalse($this->module->isApiEnabled());
        $this->enableApi();
        $this->assertTrue($this->module->isApiEnabled());
        $this->enableApi(false);
        $this->assertFalse($this->module->isApiEnabled());
    }

    public function testOnlyListedUsersAreAllowed()
    {
        $this->allowUsers('alice', 'bob');
        $this->assertTrue($this->module->isUserAllowed('alice'));
        $this->assertTrue($this->module->isUserAllowed('bob'));
        $this->assertFalse($this->module->isUserAllowed('carol'));
        $this->assertFalse($this->module->isUserAllowed(''));
    }

    public function testUsernamesMustMatchExactly()
    {
        $this->allowUsers('alice');
        $this->assertFalse($this->module->isUserAllowed('Alice'));
        $this->assertFalse($this->module->isUserAllowed('alice '));
        $this->assertFalse($this->module->isUserAllowed('ali'));
    }

    public function testDatabaseQueryToolQueriesAreOffUntilEnabled()
    {
        $this->assertFalse($this->module->areDatabaseQueryToolQueriesAllowed());
        $this->allowQueries(true);
        $this->assertTrue($this->module->areDatabaseQueryToolQueriesAllowed());
    }

    public function testOnlySelectedQueriesAreAllowed()
    {
        $this->allowQueries(true, [ 3, 17 ]);
        $this->assertTrue($this->module->isQueryAllowed('3'));
        $this->assertTrue($this->module->isQueryAllowed('17'));
        $this->assertFalse($this->module->isQueryAllowed('4'));
        $this->assertFalse($this->module->isQueryAllowed('1'));
        $this->assertFalse($this->module->isQueryAllowed('3 OR 1=1'));
    }

    public function testNoQueriesAreAllowedWhenNoneAreSelected()
    {
        $this->allowQueries(true);
        $this->assertFalse($this->module->isQueryAllowed('1'));
    }

    public function testAllCustomQueriesComeWithTheirFolders()
    {
        $filed   = $this->createCustomQuery('Projects by status', 'SELECT status, COUNT(*) FROM redcap_projects GROUP BY status', 'Unit test folder');
        $unfiled = $this->createCustomQuery('Loose query', 'SELECT 1');

        $queries = array_column($this->module->getAllCustomQueries(), null, 'value');
        $this->assertArrayHasKey($filed, $queries);
        $this->assertArrayHasKey($unfiled, $queries);
        $this->assertSame('Projects by status', $queries[$filed]['title']);
        $this->assertSame("Projects by status (qid: {$filed})", $queries[$filed]['name']);
        $this->assertSame('Unit test folder', $queries[$filed]['folder']);
        $this->assertSame('', $queries[$unfiled]['folder']);
    }

    public function testAllowedQueriesAreTheSelectedOnes()
    {
        $one   = $this->createCustomQuery('One', 'SELECT 1');
        $two   = $this->createCustomQuery('Two', 'SELECT 2');
        $three = $this->createCustomQuery('Three', 'SELECT 3');
        $this->allowQueries(true, [ $one, $three ]);

        $allowed = array_column($this->module->getAllowedQueries(), 'title', 'value');
        $this->assertSame([ 'One', 'Three' ], array_values(array_intersect_key($allowed, array_flip([ $one, $two, $three ]))));
    }

    /**
     * The titles become choices of the Configure dialog, so they come back HTML-escaped
     * (how the Control Center page shows them is checked by the end-to-end tests).
     */
    public function testQueryTitlesAreEscapedForHtml()
    {
        $qid = $this->createCustomQuery('Billing & chargebacks <FY24> "draft"', 'SELECT 1');
        $queries = array_column($this->module->getAllCustomQueries(), null, 'value');
        $this->assertSame('Billing &amp; chargebacks &lt;FY24&gt; &quot;draft&quot;', $queries[$qid]['title']);
        $this->assertStringNotContainsString('<FY24>', $queries[$qid]['name']);
    }
}
