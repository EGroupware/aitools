<?php
/**
 * EGroupware AI Tools - dialog to create the mail account of a "new mail" trigger
 *
 * @link https://www.egroupware.org
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

use EGroupware\Api;
use EGroupware\Api\Mail\Account;

class Ui
{
	const APP = 'aitools';

	/**
	 * Mail-account types we offer: key of the form => class of the account's IMAP server
	 */
	const TYPES = [
		'jmap' => 'Imap\\Stalwart',
		'imap' => 'Imap',
	];

	public function __construct()
	{
		Api\Translation::add_app(self::APP);
	}

	/**
	 * Dialog to create a mail account for triggers
	 *
	 * The account is created, then the connection is tested: if that fails, the account is deleted again.
	 * On success the opener (the prompt dialog) gets the new account via app.aitools.mailAccountCreated().
	 *
	 * @param ?array $content
	 */
	public function account(?array $content=null) : void
	{
		if (empty($GLOBALS['egw_info']['user']['apps']['admin']))
		{
			throw new Api\Exception\NoPermission();
		}
		if (!is_array($content))
		{
			$content = ['type' => 'jmap', 'port' => 993, 'ssl' => Account::SSL_TLS];
		}
		elseif (key($content['button'] ?? []) === 'create')
		{
			unset($content['button']);
			try {
				$acc_id = self::createAndTest($content);
				Api\Json\Response::get()->call('app.'.self::APP.'.mailAccountCreated', $acc_id, $content['name']);
				Api\Framework::window_close();	// does NOT return
			}
			catch (\Throwable $e) {
				Api\Framework::message(lang('Connection failed: %1', $e->getMessage()), 'error');
			}
		}
		$sel_options = [
			'type' => [
				'jmap' => 'JMAP (eg. Stalwart)',
				'imap' => 'IMAP',
			],
			'ssl' => [
				Account::SSL_TLS      => 'TLS',
				Account::SSL_STARTTLS => 'STARTTLS',
				Account::SSL_NONE     => 'None',
			],
		];
		$tmpl = new Api\Etemplate(self::APP.'.mailaccount');
		$tmpl->exec(self::APP.'.'.self::class.'.account', $content, $sel_options, [], $content, 2);
	}

	/**
	 * Create a trigger account from the values of the dialog and test the connection, delete it again if that fails
	 *
	 * @param array $content values for keys "name", "type", "host", "port", "ssl", "username" and "password"
	 * @return int acc_id
	 * @throws \Throwable if creating or connecting failed
	 */
	public static function createAndTest(array $content) : int
	{
		$type = self::TYPES[$content['type'] ?? ''] ?? throw new Api\Exception\WrongParameter('Invalid type!');

		$acc_id = Accounts::create(array_filter([
			'acc_name'          => trim((string)($content['name'] ?? '')),
			'acc_imap_type'     => $type,
			'acc_imap_host'     => trim((string)($content['host'] ?? '')),
			'acc_imap_port'     => $content['type'] === 'imap' ? (int)($content['port'] ?? 0) ?: null : null,
			'acc_imap_ssl'      => $content['type'] === 'imap' ? (int)($content['ssl'] ?? Account::SSL_TLS) : null,
			'acc_imap_username' => trim((string)($content['username'] ?? '')),
			'acc_imap_password' => (string)($content['password'] ?? ''),
		], static fn($value) => $value !== null));

		try {
			self::testConnection($acc_id);
		}
		catch (\Throwable $e) {
			Accounts::delete($acc_id);
			throw $e;
		}
		return $acc_id;
	}

	/**
	 * Test the connection and login of a trigger account
	 *
	 * @param int $acc_id
	 * @throws \Throwable if connecting or logging in failed
	 */
	public static function testConnection(int $acc_id) : void
	{
		$server = Accounts::read($acc_id)->imapServer(false, 15);
		if ($server instanceof Api\Mail\Imap\Jmap)
		{
			$server->jmapClient();	// bootstraps the JMAP session, which needs a successful login
		}
		elseif (!$server->getMailboxCounters('INBOX'))
		{
			throw new Api\Exception(lang('Could not open the INBOX'));
		}
	}
}
