<?php
namespace YaleREDCap\REDCapReportingAPI;

require_once __DIR__ . '/ReportingApiTestCase.php';

/**
 * API tokens: only a hash of each token is stored, together with its first four characters
 * for display; a request is matched to a user by checking the token against the hashes.
 */
class TokenTest extends ReportingApiTestCase
{
    public function testSetTokenStoresAHashAndATruncatedCopy()
    {
        $this->allowUsers('alice');
        $token = 'ABCDEF0123456789ABCDEF0123456789';

        $this->assertSame('ABCD...', $this->module->setToken('alice', $token));

        $hashes = $this->module->getSystemSetting('token');
        $this->assertNotSame($token, $hashes['alice']);
        $this->assertStringNotContainsString($token, json_encode($hashes));
        $this->assertTrue(password_verify($token, $hashes['alice']));
        $this->assertSame([ 'alice' => 'ABCD...' ], $this->module->getSystemSetting('truncated_token'));
    }

    public function testSetTokenRefusesUsersWhoAreNotAllowed()
    {
        $this->allowUsers('alice');
        $this->assertSame('', $this->module->setToken('mallory', 'ABCDEF0123456789ABCDEF0123456789'));
        $this->assertSame('', $this->module->setToken('', 'ABCDEF0123456789ABCDEF0123456789'));
        $this->assertNull($this->module->getSystemSetting('token'));
    }

    public function testValidateUserFindsTheTokensOwner()
    {
        $alice = $this->givenUserWithToken('alice');
        $bob   = $this->givenUserWithToken('bob');

        $this->assertSame('alice', $this->module->validateUser($alice));
        $this->assertSame('bob', $this->module->validateUser($bob));
    }

    public function testValidateUserRejectsUnknownTokens()
    {
        $token = $this->givenUserWithToken('alice');

        $this->assertFalse($this->module->validateUser(strtolower($token)));
        $this->assertFalse($this->module->validateUser(substr($token, 0, 31)));
        $this->assertFalse($this->module->validateUser('ABCD...'));
        $this->assertFalse($this->module->validateUser(''));
    }

    public function testATokenStopsWorkingWhenItsUserIsNoLongerAllowed()
    {
        $token = $this->givenUserWithToken('alice');
        $this->allowUsers('bob');
        $this->assertFalse($this->module->validateUser($token));
    }

    public function testRegeneratingATokenInvalidatesTheOldOne()
    {
        $old = $this->givenUserWithToken('alice');
        $new = $this->givenUserWithToken('alice');

        $this->assertNotSame($old, $new);
        $this->assertFalse($this->module->validateUser($old));
        $this->assertSame('alice', $this->module->validateUser($new));
    }

    public function testDeletingATokenInvalidatesIt()
    {
        $token = $this->givenUserWithToken('alice');
        $this->module->setToken('alice', '');

        $this->assertFalse($this->module->validateUser($token));
        $this->assertFalse($this->module->validateUser(''));
        $this->assertFalse($this->module->hasValidToken('alice'));
        $this->assertSame('', $this->module->getSystemSetting('truncated_token')['alice']);
    }

    public function testHasValidToken()
    {
        $this->givenUserWithToken('alice');
        $this->assertTrue($this->module->hasValidToken('alice'));
        $this->assertFalse($this->module->hasValidToken('bob'));
    }

    public function testTruncatedTokenIsShownOnlyToAllowedUsers()
    {
        $token = $this->givenUserWithToken('alice');
        $this->assertSame(substr($token, 0, 4) . '...', $this->module->getTruncatedToken('alice'));
        $this->assertSame('...', $this->module->getTruncatedToken('mallory'));
    }

    public function testGetAllowedUser()
    {
        $this->givenUserWithToken('alice');
        $user = $this->module->getAllowedUser('alice');
        $this->assertSame('alice', $user['user']);
        $this->assertTrue(password_get_info($user['token'])['algo'] !== null);
        $this->assertNull($this->module->getAllowedUser('mallory'));
        $this->assertNull($this->module->getAllowedUser(''));
    }

    /**
     * An allowed user who has not generated a token yet opens the Control Center page: the
     * page asks hasValidToken() and getTruncatedToken() about them.
     */
    public function testAnAllowedUserWithoutATokenHasNone()
    {
        $this->givenUserWithToken('alice');
        $this->allowUsers('alice', 'bob');

        $this->assertFalse($this->module->hasValidToken('bob'));
        $this->assertSame('...', $this->module->getTruncatedToken('bob'));
    }
}
