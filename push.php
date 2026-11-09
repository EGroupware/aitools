<?php
/**
 * EGroupware AI Tools - callback for the JMAP push subscriptions of the "new mail" trigger
 *
 * Called by the JMAP server, NOT by a user: there is no session, the url is signed per prompt instead.
 *
 * @link https://www.egroupware.org
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

use EGroupware\AiTools\MailTrigger\Push;

$GLOBALS['egw_info'] = array('flags' => array(
	'disable_Template_class'  => True,
	'noheader'                => True,
	// misuse session creation callback to handle the request, in case we have no session
	'autocreate_session_callback' => 'handle_trigger_push',
	'currentapp'              => 'aitools',
));

require('../header.inc.php');

handle_trigger_push();

function handle_trigger_push()
{
	$status = Push::callback();
	if (!headers_sent())
	{
		http_response_code($status);
	}
	exit;
}
