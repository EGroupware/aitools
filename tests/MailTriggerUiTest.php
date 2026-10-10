<?php
/**
 * Tests for the dialog creating the mail account of a "new mail" trigger (no mail server needed)
 *
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

require_once realpath(__DIR__.'/../../api/tests/AppTest.php');

use EGroupware\Api;

class MailTriggerUiTest extends \EGroupware\Api\AppTest
{
	protected $apps_before;

	protected function setUp() : void
	{
		parent::setUp();
		$this->apps_before = $GLOBALS['egw_info']['user']['apps'];
		$GLOBALS['egw_info']['user']['apps']['admin'] = ['enabled' => 1, 'status' => 1];
	}

	protected function tearDown() : void
	{
		$GLOBALS['egw_info']['user']['apps'] = $this->apps_before;
		parent::tearDown();
	}

	public function testUnknownTypeIsRejectedWithoutCreatingAnything()
	{
		$before = Accounts::search();
		try {
			Ui::createAndTest(['name' => 'x', 'type' => 'pop3', 'host' => 'h', 'username' => 'u', 'password' => 'p']);
			$this->fail('an unknown type must be rejected');
		}
		catch (Api\Exception\WrongParameter $e) {
			$this->assertSame($before, Accounts::search());
		}
	}

	public function testMissingValuesAreRejectedWithoutCreatingAnything()
	{
		$before = Accounts::search();
		$this->expectException(Api\Exception\WrongParameter::class);
		try {
			Ui::createAndTest(['name' => 'x', 'type' => 'imap', 'host' => '', 'username' => 'u', 'password' => 'p']);
		}
		finally {
			$this->assertSame($before, Accounts::search());
		}
	}

	public function testJmapNeedsAnAbsoluteUrlAndFailedConnectionDeletesTheAccount()
	{
		$before = Accounts::search();
		foreach(['mail', 'http://stalwart.invalid:8080'] as $host)
		{
			try {
				Ui::createAndTest(['name' => 'UiTest', 'type' => 'jmap', 'host' => $host, 'username' => 'u', 'password' => 'p']);
				$this->fail("JMAP host '$host' must fail");
			}
			catch (\PHPUnit\Framework\AssertionFailedError $e) {
				throw $e;
			}
			catch (\Throwable $e) {
				$this->assertSame($before, Accounts::search(), "no account may be left behind for host '$host'");
			}
		}
	}

	public function testDialogNeedsAdminRights()
	{
		unset($GLOBALS['egw_info']['user']['apps']['admin']);
		$this->expectException(Api\Exception\NoPermission::class);
		(new Ui())->account();
	}
}
