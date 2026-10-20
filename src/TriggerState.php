<?php
/**
 * EGroupware AI Tools - per-prompt key/value state of triggers
 *
 * Triggers which are not driven by a single request (eg. the "new mail" trigger, which polls a
 * mailbox from an async job) need to remember things between runs: a watermark, which mails were
 * already processed, ...  This generic store keeps JSON values by (prompt_id, state_key); keys are
 * namespaced by the trigger, eg. "mail:watermark" or "mail:<message-id>".
 *
 * @link https://www.egroupware.org
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools;

use EGroupware\Api;

class TriggerState
{
	const APP = 'aitools';
	const TABLE = 'egw_ai_trigger_state';

	/**
	 * Max length of a state_key (column size)
	 */
	const MAX_KEY_LENGTH = 256;

	/**
	 * Read a state value
	 *
	 * @param int $prompt_id
	 * @param string $key
	 * @param mixed $default returned if there is no such state
	 * @return mixed decoded JSON value
	 */
	public static function get(int $prompt_id, string $key, $default=null)
	{
		$row = self::db()->select(self::TABLE, 'state_value', self::where($prompt_id, $key),
			__LINE__, __FILE__, false, '', self::APP)->fetch();

		return $row ? json_decode($row['state_value'], true) : $default;
	}

	/**
	 * Store a state value, replacing an existing one
	 *
	 * @param int $prompt_id
	 * @param string $key
	 * @param mixed $value anything JSON-encodable
	 */
	public static function set(int $prompt_id, string $key, $value) : void
	{
		self::db()->insert(self::TABLE, [
			'state_value' => json_encode($value, JSON_THROW_ON_ERROR),
		], self::where($prompt_id, $key), __LINE__, __FILE__, self::APP);
	}

	/**
	 * Store a state value only if there is none yet - atomic, so it can be used as a claim/lock
	 *
	 * @param int $prompt_id
	 * @param string $key
	 * @param mixed $value anything JSON-encodable
	 * @return bool true: we stored it (and "own" the key), false: it existed already
	 */
	public static function claim(int $prompt_id, string $key, $value) : bool
	{
		try {
			self::db()->insert(self::TABLE, self::where($prompt_id, $key) + [
				'state_value' => json_encode($value, JSON_THROW_ON_ERROR),
			], false, __LINE__, __FILE__, self::APP);
		}
		// Api\Db reports a duplicate key as InvalidSql (MariaDB errno 1062), not as NotUnique
		catch (Api\Db\Exception\NotUnique | Api\Db\Exception\InvalidSql $e) {
			// anything else than "already there" is a real error
			if (!self::db()->select(self::TABLE, 'state_id', self::where($prompt_id, $key),
				__LINE__, __FILE__, false, '', self::APP)->fetch())
			{
				throw $e;
			}
			return false;
		}
		return true;
	}

	/**
	 * Delete a state value
	 *
	 * @param int $prompt_id
	 * @param string $key
	 */
	public static function delete(int $prompt_id, string $key) : void
	{
		self::db()->delete(self::TABLE, self::where($prompt_id, $key), __LINE__, __FILE__, self::APP);
	}

	/**
	 * Delete all state of a prompt, eg. when the prompt gets deleted
	 *
	 * @param int $prompt_id
	 * @return int number of deleted states
	 */
	public static function deleteAll(int $prompt_id) : int
	{
		self::db()->delete(self::TABLE, ['prompt_id' => $prompt_id], __LINE__, __FILE__, self::APP);

		return self::db()->affected_rows();
	}

	/**
	 * Read all states of a prompt, whose key starts with the given prefix
	 *
	 * @param int $prompt_id
	 * @param string $prefix eg. "mail:"
	 * @return array[] key => ['value' => decoded JSON, 'modified' => unix timestamp]
	 */
	public static function search(int $prompt_id, string $prefix='') : array
	{
		$db = self::db();
		$states = [];
		foreach($db->select(self::TABLE, 'state_key,state_value,'.$db->unix_timestamp('state_modified').' AS modified',
			['prompt_id' => $prompt_id] + self::prefixWhere($prefix), __LINE__, __FILE__, false,
			'ORDER BY state_id', self::APP) as $row)
		{
			$states[$row['state_key']] = [
				'value'    => json_decode($row['state_value'], true),
				'modified' => (int)$row['modified'],
			];
		}
		return $states;
	}

	/**
	 * Delete states with a key starting with the given prefix, which were not modified since $before
	 *
	 * @param int $prompt_id
	 * @param string $prefix eg. "mail:" - must not be empty, to never delete eg. a watermark by accident
	 * @param int $before unix timestamp
	 * @return int number of deleted states
	 */
	public static function purge(int $prompt_id, string $prefix, int $before) : int
	{
		if ($prefix === '')
		{
			throw new Api\Exception\WrongParameter('Purging needs a key-prefix!');
		}
		$db = self::db();
		// array_merge(), as the numeric keys of the raw conditions must not overwrite each other
		$db->delete(self::TABLE, array_merge(['prompt_id' => $prompt_id], self::prefixWhere($prefix), [
			Api\Db\SqlFragment::raw($db->unix_timestamp('state_modified').' < '.(int)$before),
		]), __LINE__, __FILE__, self::APP);

		return $db->affected_rows();
	}

	/**
	 * Where clause for a single state
	 *
	 * @param int $prompt_id
	 * @param string $key
	 * @return array
	 * @throws Api\Exception\WrongParameter if the key does not fit the column
	 */
	protected static function where(int $prompt_id, string $key) : array
	{
		if ($key === '' || strlen($key) > self::MAX_KEY_LENGTH)
		{
			throw new Api\Exception\WrongParameter('State key must be 1-'.self::MAX_KEY_LENGTH.' characters long!');
		}
		return ['prompt_id' => $prompt_id, 'state_key' => $key];
	}

	/**
	 * Where clause (as array to be merged) for keys starting with a prefix
	 *
	 * @param string $prefix
	 * @return array
	 */
	protected static function prefixWhere(string $prefix) : array
	{
		return $prefix === '' ? [] : [Api\Db\SqlFragment::raw('state_key LIKE '.self::db()->quote(addcslashes($prefix, '%_\\').'%'))];
	}

	/**
	 * @return Api\Db
	 */
	protected static function db() : Api\Db
	{
		return $GLOBALS['egw']->db;
	}
}
