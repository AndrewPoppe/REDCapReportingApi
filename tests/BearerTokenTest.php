<?php
namespace YaleREDCap\REDCapReportingAPI;

require_once __DIR__ . '/ReportingApiTestCase.php';

/**
 * Reading the token from the request's "Authorization: Bearer ..." header.
 */
class BearerTokenTest extends ReportingApiTestCase
{
    public function setUp() : void
    {
        parent::setUp();
        unset($_SERVER['Authorization'], $_SERVER['HTTP_AUTHORIZATION']);
    }

    public function testTheTokenIsTakenFromTheAuthorizationHeader()
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer 0123456789ABCDEF0123456789ABCDEF';
        $this->assertSame('0123456789ABCDEF0123456789ABCDEF', $this->module->getBearerToken());
    }

    public function testExtraSpacesAreAllowed()
    {
        $_SERVER['HTTP_AUTHORIZATION'] = "  Bearer    0123456789ABCDEF0123456789ABCDEF  ";
        $this->assertSame('0123456789ABCDEF0123456789ABCDEF', $this->module->getBearerToken());
    }

    public function testTheSchemeNameIsCaseInsensitive()
    {
        foreach ( [ 'bearer', 'BEARER', 'bEaReR' ] as $scheme ) {
            $_SERVER['HTTP_AUTHORIZATION'] = "{$scheme} 0123456789ABCDEF0123456789ABCDEF";
            $this->assertSame('0123456789ABCDEF0123456789ABCDEF', $this->module->getBearerToken(), $scheme);
        }
    }

    public function testOtherAuthorizationSchemesGiveNoToken()
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('admin:password');
        $this->assertNull($this->module->getBearerToken());
    }

    public function testNoHeaderGivesNoToken()
    {
        $this->assertNull($this->module->getBearerToken());
    }

    public function testTheTokenIsNotWrittenToTheLog()
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer 0123456789ABCDEF0123456789ABCDEF';
        $this->module->getBearerToken();

        $logged = str_contains(json_encode($this->findLogs()), '0123456789ABCDEF0123456789ABCDEF');
        $this->assertFalse($logged);
    }
}
