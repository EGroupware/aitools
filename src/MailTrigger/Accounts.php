<?php
/**
 * EGroupware AI Tools - mail accounts used by the "new mail" prompt trigger
 *
 * A mail trigger runs without any interactive user (async job, push callback), so it can not use
 * a normal user's mail account: its password is usually encrypted with the user's session password.
 *
 * Trigger accounts are normal mail accounts (egw_ea_accounts), but
 * - they are valid for a single, never existing "owner" account_id only, so no user ever sees them
 *   in his mail account list (Account::read($acc_id) throws NotFound for everybody), and
 * - their credentials are therefore stored for that owner too, which can never be the current
 *   session user, so Api\Mail\Credentials always encrypts them with the system key (SYSTEM_AES)
 *   and they are readable in an async job without session.
 *
 * @link https://www.egroupware.org
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

use EGroupware\Api;
use EGroupware\Api\Mail\Account;

class Accounts
{
	/**
	 * Config-name (app aitools) the owner account_id is stored under
	 */
	const CONFIG_OWNER = 'mail_trigger_owner_id';

	/**
	 * account_id reserved for the owner of trigger accounts on installs which did not yet store one
	 *
	 * The highest value the 4-byte signed account_id columns (egw_accounts, egw_ea_valid, egw_ea_credentials)
	 * can hold: SQL autoincrement and the LDAP/AD id allocation count upwards from low numbers, so a real
	 * user or group only gets it once the whole id range is used up. Unlike a free id below the highest
	 * used one, it does not depend on gaps in the existing ids, which a fresh install does not have, and it
	 * is never the id of a deleted account, which restoring or re-importing accounts could bring back.
	 */
	const RESERVED_OWNER_ID = 0x7FFFFFFF;

	/**
	 * The never existing account_id, for which trigger accounts are valid
	 *
	 * An id already stored in the app config is used unchanged, as existing trigger accounts and their
	 * credentials are stored for it. Otherwise RESERVED_OWNER_ID is stored and used.
	 *
	 * @return int
	 * @throws Api\Exception\AssertionFailed if the id belongs to a real account (the trigger accounts
	 *  would then be visible to that user)
	 */
	public static function ownerId() : int
	{
		$id = (int)(Api\Config::read('aitools')[self::CONFIG_OWNER] ?? 0);
		if (($store = $id <= 0))
		{
			$id = self::RESERVED_OWNER_ID;
		}
		if (self::accountExists($id))
		{
			throw new Api\Exception\AssertionFailed("The account_id $id reserved for mail-trigger accounts belongs to a real account!");
		}
		if ($store)
		{
			Api\Config::save_value(self::CONFIG_OWNER, $id, 'aitools');
		}
		return $id;
	}

	/**
	 * Check if a user or group with the given account_id exists
	 *
	 * @param int $account_id
	 * @return bool
	 */
	protected static function accountExists(int $account_id) : bool
	{
		return (bool)Api\Accounts::getInstance()->exists($account_id);
	}

	/**
	 * Is the given mail account a trigger account, ie. valid for the owner account_id and nobody else
	 *
	 * Deliberately NOT true for accounts which are (also) valid for real users or everybody (0),
	 * as the service user running a trigger must not get access to the mailboxes of others.
	 *
	 * @param int $acc_id
	 * @return bool
	 */
	public static function isTriggerAccount(int $acc_id) : bool
	{
		if ($acc_id <= 0)
		{
			return false;
		}
		$valid = [];
		foreach($GLOBALS['egw']->db->select(Account::VALID_TABLE, 'account_id', ['acc_id' => $acc_id],
			__LINE__, __FILE__, false, '', Account::APP) as $row)
		{
			$valid[] = (int)$row['account_id'];
		}
		return $valid === [self::ownerId()];
	}

	/**
	 * Read a trigger account including its credentials
	 *
	 * Works without session (async job) as credentials are encrypted with the system key.
	 *
	 * @param int $acc_id
	 * @return Account
	 * @throws Api\Exception\NotFound if $acc_id is not a trigger account
	 */
	public static function read(int $acc_id) : Account
	{
		if (!self::isTriggerAccount($acc_id))
		{
			throw new Api\Exception\NotFound("Mail account #$acc_id is not a mail-trigger account!");
		}
		return Account::read($acc_id, self::ownerId());
	}

	/**
	 * Search trigger accounts, eg. for a selectbox
	 *
	 * @return string[] acc_id => name
	 */
	public static function search() : array
	{
		$ids = [];
		foreach($GLOBALS['egw']->db->select(Account::VALID_TABLE, 'acc_id', ['account_id' => self::ownerId()],
			__LINE__, __FILE__, false, '', Account::APP) as $row)
		{
			$ids[] = (int)$row['acc_id'];
		}
		$accounts = [];
		foreach($GLOBALS['egw']->db->select(Account::TABLE, 'acc_id,acc_name', ['acc_id' => $ids ?: false],
			__LINE__, __FILE__, false, 'ORDER BY acc_name', Account::APP) as $row)
		{
			if (self::isTriggerAccount((int)$row['acc_id']))
			{
				$accounts[(int)$row['acc_id']] = $row['acc_name'];
			}
		}
		return $accounts;
	}

	/**
	 * Create a trigger account
	 *
	 * Only for admins, as the account gives the (service user running the) trigger access to a mailbox.
	 *
	 * @param array $data values for keys "acc_name", "acc_imap_host", "acc_imap_username", "acc_imap_password"
	 *  and optional "acc_imap_type" (default Imap\Stalwart, a real JMAP account), "acc_imap_port", "acc_imap_ssl"
	 * @return int acc_id
	 * @throws Api\Exception\NoPermission
	 * @throws Api\Exception\WrongParameter
	 */
	public static function create(array $data) : int
	{
		if (empty($GLOBALS['egw_info']['user']['apps']['admin']))
		{
			throw new Api\Exception\NoPermission();
		}
		foreach(['acc_name', 'acc_imap_host', 'acc_imap_username', 'acc_imap_password'] as $name)
		{
			if (!isset($data[$name]) || $data[$name] === '')
			{
				throw new Api\Exception\WrongParameter("Missing required parameter '$name'!");
			}
		}
		$data['acc_imap_type'] ??= Api\Mail\Imap\Stalwart::class;
		if (!str_starts_with($data['acc_imap_type'], 'EGroupware\\'))
		{
			$data['acc_imap_type'] = 'EGroupware\\Api\\Mail\\'.$data['acc_imap_type'];
		}
		if (!class_exists($data['acc_imap_type']) || !is_a($data['acc_imap_type'], Api\Mail\Imap::class, true))
		{
			throw new Api\Exception\WrongParameter("Invalid acc_imap_type '$data[acc_imap_type]'!");
		}
		// a JMAP host 'mail' (or any bare host-name) is resolved from the current web request, which is not available in async jobs
		if (is_a($data['acc_imap_type'], Api\Mail\Imap\Jmap::class, true) && !preg_match('#^https?://#', $data['acc_imap_host']))
		{
			throw new Api\Exception\WrongParameter("A JMAP mail-trigger account needs an absolute http(s):// URL as host!");
		}
		$data = array_merge($data, [
			'acc_id'            => 0,
			'account_id'        => [self::ownerId()],
			'acc_imap_logintype' => '',	// never construct the login-name from the user
			'acc_smtp_username' => null,	// triggers only read, so only IMAP/JMAP credentials are stored
			'acc_smtp_password' => null,
			'ident_email'       => $data['ident_email'] ?? (str_contains($data['acc_imap_username'], '@') ?
				$data['acc_imap_username'] : $data['acc_imap_username'].'@localhost'),
			'ident_realname'    => $data['ident_realname'] ?? $data['acc_name'],
			'ident_name'        => $data['ident_name'] ?? $data['acc_name'],
		]);
		return (int)Account::write($data)['acc_id'];
	}

	/**
	 * Delete a trigger account including its credentials
	 *
	 * @param int $acc_id
	 * @throws Api\Exception\NoPermission
	 * @throws Api\Exception\NotFound if $acc_id is not a trigger account
	 */
	public static function delete(int $acc_id) : void
	{
		if (empty($GLOBALS['egw_info']['user']['apps']['admin']))
		{
			throw new Api\Exception\NoPermission();
		}
		if (!self::isTriggerAccount($acc_id))
		{
			throw new Api\Exception\NotFound("Mail account #$acc_id is not a mail-trigger account!");
		}
		Account::delete($acc_id);
	}
}
