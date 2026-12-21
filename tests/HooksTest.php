<?php
namespace YaleREDCap\REDCapReportingAPI;

require_once __DIR__ . '/ReportingApiTestCase.php';

/**
 * The module's hooks: the Configure dialog's choices, the Control Center link and the
 * Ajax actions behind the Generate/Delete token buttons.
 */
class HooksTest extends ReportingApiTestCase
{
    private function ajax(string $action, ?string $user)
    {
        return $this->module->redcap_module_ajax($action, null, null, null, null, null, null, null, null, null, null, null, $user, null);
    }

    private function configSettings() : array
    {
        $config = json_decode(file_get_contents(__DIR__ . '/../config.json'), true);
        return $this->module->redcap_module_configuration_settings(null, $config['system-settings']);
    }

    // ---- Configure dialog ----

    public function testUserChoicesAreTheAdministrators()
    {
        $this->createRedcapUser('unit_admin_zz', 'Zelda', 'Aardvark', true);
        $this->createRedcapUser('unit_regular_zz', 'Regular', 'Aardvark', false);

        $settings = array_column($this->configSettings(), null, 'key');
        $choices = array_column($settings['user']['choices'], 'name', 'value');

        $this->assertSame('Zelda Aardvark (unit_admin_zz)', $choices['unit_admin_zz']);
        $this->assertArrayNotHasKey('unit_regular_zz', $choices);
        $superUsers = (int) $this->scalar('SELECT COUNT(*) FROM redcap_user_information WHERE super_user = 1');
        $this->assertCount($superUsers, $choices);
    }

    public function testUserChoicesAreSortedByLastName()
    {
        $this->createRedcapUser('unit_admin_b', 'Bea', 'Aaaab', true);
        $this->createRedcapUser('unit_admin_a', 'Abe', 'Aaaaa', true);

        $settings = array_column($this->configSettings(), null, 'key');
        $values = array_column($settings['user']['choices'], 'value');
        $this->assertSame([ 'unit_admin_a', 'unit_admin_b' ], array_slice($values, 0, 2));
    }

    public function testQueryChoicesAreTheDatabaseQueryToolQueries()
    {
        $qid = $this->createCustomQuery('Projects by status', 'SELECT 1', 'Unit test folder');

        $settings = array_column($this->configSettings(), null, 'key');
        $choices = array_column($settings['database_query_tool_queries']['choices'], 'name', 'value');
        $this->assertSame("Projects by status (qid: {$qid})", $choices[$qid]);
        $this->assertCount((int) $this->scalar('SELECT COUNT(*) FROM redcap_custom_queries'), $choices);
    }

    public function testOtherSettingsAreLeftAlone()
    {
        $config = json_decode(file_get_contents(__DIR__ . '/../config.json'), true)['system-settings'];
        $settings = $this->configSettings();
        $this->assertSame(array_column($config, 'key'), array_column($settings, 'key'));
        $this->assertSame($config[0], $settings[0]);
    }

    // ---- Control Center link ----

    public function testTheLinkIsShownToAllowedUsersWhenTheApiIsEnabled()
    {
        $link = [ 'name' => 'REDCap Reporting API', 'url' => 'api-config.php' ];
        $this->actAs('alice');
        $this->allowUsers('alice');

        $this->assertNull($this->module->redcap_module_link_check_display(null, $link), 'API disabled');
        $this->enableApi();
        $this->assertSame($link, $this->module->redcap_module_link_check_display(null, $link));

        $this->actAs('bob');
        $this->assertNull($this->module->redcap_module_link_check_display(null, $link), 'user not allowed');
    }

    // ---- Ajax ----

    public function testGenerateTokenGivesANewTokenToAllowedUsers()
    {
        $this->allowUsers('alice');
        $result = $this->ajax('generate-token', 'alice');

        $this->assertMatchesRegularExpression('/^[0-9A-F]{32}$/', $result['token']);
        $this->assertSame(substr($result['token'], 0, 4) . '...', $result['truncated_token']);
        $this->assertSame('alice', $this->module->validateUser($result['token']));
    }

    public function testGenerateTokenIsLoggedWithoutTheToken()
    {
        $this->allowUsers('alice');
        $result = $this->ajax('generate-token', 'alice');

        $logs = $this->findLogs('set token');
        $this->assertCount(1, $logs);
        $this->assertSame('alice', $logs[0]['params']['token_holder']);
        $this->assertSame($result['truncated_token'], $logs[0]['params']['token']);
        $this->assertStringNotContainsString($result['token'], json_encode($this->findLogs()));
    }

    public function testEachTokenIsDifferent()
    {
        $this->allowUsers('alice', 'bob');
        $tokens = [];
        for ( $i = 0; $i < 5; $i++ ) {
            $tokens[] = $this->ajax('generate-token', 'alice')['token'];
            $tokens[] = $this->ajax('generate-token', 'bob')['token'];
        }
        $this->assertCount(10, array_unique($tokens));
    }

    public function testDeleteTokenRemovesTheToken()
    {
        $this->allowUsers('alice');
        $token = $this->ajax('generate-token', 'alice')['token'];
        $this->ajax('delete-token', 'alice');

        $this->assertFalse($this->module->validateUser($token));
        $this->assertFalse($this->module->hasValidToken('alice'));
        $this->assertCount(1, $this->findLogs('delete token'));
    }

    public function testUsersWhoAreNotAllowedGetNothing()
    {
        $this->allowUsers('alice');
        $this->assertNull($this->ajax('generate-token', 'mallory'));
        $this->assertNull($this->ajax('delete-token', 'mallory'));
        $this->assertNull($this->module->getSystemSetting('token'));
    }

    public function testAUserCannotDeleteSomeoneElsesToken()
    {
        $this->allowUsers('alice', 'bob');
        $aliceToken = $this->ajax('generate-token', 'alice')['token'];
        $this->ajax('delete-token', 'bob');

        $this->assertSame('alice', $this->module->validateUser($aliceToken));
    }

    public function testUnknownActionsGetNothing()
    {
        $this->allowUsers('alice');
        $this->assertNull($this->ajax('show-all-tokens', 'alice'));
    }
}
