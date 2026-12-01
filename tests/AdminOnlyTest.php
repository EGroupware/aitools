<?php
/**
 * EGroupware AI Tools: the prompt administration is for admins only
 *
 * @link https://www.egroupware.org
 * @package aitools
 */
namespace EGroupware\AiTools;

use EGroupware\Api;

require_once realpath(__DIR__ . '/../../api/tests/AppTest.php');

/**
 * The prompts apply to every user, and aitools' run rights are all a menuaction or json.php call
 * needs: Admin has to refuse anyone but an admin itself - its list, edit dialog and actions.
 */
class AdminOnlyTest extends \EGroupware\Api\AppTest
{
	public function testNonAdminIsRefused()
	{
		$had_admin = $GLOBALS['egw_info']['user']['apps']['admin'] ?? null;
		unset($GLOBALS['egw_info']['user']['apps']['admin']);
		try
		{
			$this->expectException(Api\Exception\NoPermission\Admin::class);
			new Admin();
		}
		finally
		{
			if ($had_admin !== null) $GLOBALS['egw_info']['user']['apps']['admin'] = $had_admin;
		}
	}

	public function testAdminIsAllowed()
	{
		$had_admin = $GLOBALS['egw_info']['user']['apps']['admin'] ?? null;
		$GLOBALS['egw_info']['user']['apps']['admin'] = true;
		try
		{
			$this->assertInstanceOf(Admin::class, new Admin());
		}
		finally
		{
			if ($had_admin === null) unset($GLOBALS['egw_info']['user']['apps']['admin']);
			else $GLOBALS['egw_info']['user']['apps']['admin'] = $had_admin;
		}
	}
}
