<?php
/**
 * EGroupware AI Tools - runs a prompt once for each new mail of a mail-trigger account and folder
 *
 * Called periodically from an async job running as the prompt's service user. A run
 * 1. takes a per-prompt lock (TriggerState),
 * 2. detects new mails since the watermark and appends them to a durable queue - detection is
 *    complete once the watermark and queue were saved, so no mail is lost between runs,
 * 3. processes the queue oldest first within a budget (the async service runs one job at a time),
 *    removing a mail from the queue BEFORE the prompt runs: the prompt runs at most once per mail,
 *    as a retry could repeat side effects of its tool calls (eg. create a second ticket). Failures
 *    are recorded in the log for the UI instead. Only fetching the mail is retried.
 *
 * State of a prompt (see TriggerState):
 * - mail:watermark Source's watermark plus acc_id, last_run
 * - mail:pending   queue of [id, attempts]
 * - mail:lock      held while a run is active, stale after LOCK_STALE seconds
 * - mail:log       the last LOG_ENTRIES results: time, status ("ok", "failed", "error"), id, subject, error
 *
 * @link https://www.egroupware.org
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

use EGroupware\Api;
use EGroupware\AiTools\Bo;
use EGroupware\AiTools\Prompts;
use EGroupware\AiTools\TriggerState;

class Poller
{
	const KEY_WATERMARK = 'mail:watermark';
	const KEY_PENDING = 'mail:pending';
	const KEY_LOCK = 'mail:lock';
	const KEY_LOG = 'mail:log';

	/**
	 * Max number of mails whose prompt is run per run
	 */
	const MAX_MAILS = 3;
	/**
	 * No further mail is started after this many seconds
	 */
	const MAX_SECONDS = 90;
	/**
	 * Fetching a mail is tried this often, before it is dropped
	 */
	const MAX_FETCH_ATTEMPTS = 3;
	/**
	 * A lock older than this is considered stale (crashed run)
	 */
	const LOCK_STALE = 600;
	/**
	 * Queue length, older mails are dropped if more arrive than we can process
	 */
	const MAX_PENDING = 500;
	const LOG_ENTRIES = 20;
	/**
	 * Max characters of the mail body given to the prompt
	 */
	const MAX_BODY = 20000;

	/**
	 * @var callable function(array $prompt) : Source
	 */
	protected $source_factory;
	/**
	 * @var callable function(array $prompt, array $payload) : mixed
	 */
	protected $processor;

	/**
	 * @param ?callable $source_factory default: JMAP or IMAP source of the prompt's trigger account
	 * @param ?callable $processor default: run the prompt via Bo::process_predefined_prompt()
	 */
	public function __construct(?callable $source_factory=null, ?callable $processor=null)
	{
		$this->source_factory = $source_factory ?? [self::class, 'createSource'];
		$this->processor = $processor ?? static function(array $prompt, array $payload)
		{
			return (new Bo())->process_predefined_prompt($prompt, json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
		};
	}

	/**
	 * Async job entry point
	 *
	 * @param array $data values for key "prompt_id"
	 */
	public static function poll(array $data) : void
	{
		try {
			$prompt = (new Prompts())->read((int)($data['prompt_id'] ?? 0));
			if (!$prompt)
			{
				// prompt deleted: nothing to do, the async job is removed together with it
				return;
			}
			(new self())->run($prompt);
		}
		catch (\Throwable $e) {
			_egw_log_exception($e);
		}
	}

	/**
	 * Default source: real JMAP or plain IMAP, depending on the type of the trigger account
	 *
	 * @param array $prompt
	 * @return Source
	 */
	public static function createSource(array $prompt) : Source
	{
		$account = Accounts::read((int)$prompt['mail_acc_id']);
		$folder = (string)($prompt['mail_folder'] ?? '') !== '' ? $prompt['mail_folder'] : 'INBOX';
		$class = $account->imapServer() instanceof Api\Mail\Imap\Jmap ? JmapSource::class : ImapSource::class;

		return new $class($account, $folder, !empty($prompt['mail_unseen']));
	}

	/**
	 * Check a prompt is allowed to run as a mail trigger in the current (async) context
	 *
	 * @param array $prompt
	 * @return string|null reason why not, or null if ok
	 */
	public static function notRunnable(array $prompt) : ?string
	{
		if (!empty($prompt['disabled']))
		{
			return 'prompt is disabled';
		}
		if (!in_array('mail', (array)($prompt['triggers'] ?? []), true))
		{
			return 'prompt has no mail trigger';
		}
		if (empty($prompt['mail_acc_id']) || !Accounts::isTriggerAccount((int)$prompt['mail_acc_id']))
		{
			return 'prompt has no (valid) mail-trigger account';
		}
		if (empty($prompt['mail_run_as']) || (int)$prompt['mail_run_as'] !== (int)($GLOBALS['egw_info']['user']['account_id'] ?? 0))
		{
			return 'not running as the service user of the prompt';
		}
		if (empty($GLOBALS['egw_info']['user']['apps']['aitools']))
		{
			return 'service user has no access to the AI Tools app';
		}
		if (!empty($prompt['account_id']) && !array_intersect(
			array_merge(Api\Accounts::getInstance()->memberships($GLOBALS['egw_info']['user']['account_id'], true), [$GLOBALS['egw_info']['user']['account_id']]),
			(array)$prompt['account_id']))
		{
			return 'service user is not allowed to use the prompt';
		}
		return null;
	}

	/**
	 * Run the trigger of a prompt once: detect new mails and process the queue within the budget
	 *
	 * @param array $prompt
	 * @return array summary with keys "skipped" (reason), "initialised", "detected", "processed" and "error"
	 */
	public function run(array $prompt) : array
	{
		$id = (int)$prompt['id'];
		$summary = ['skipped' => null, 'initialised' => false, 'detected' => 0, 'processed' => 0, 'error' => null];

		if (($reason = static::notRunnable($prompt)))
		{
			error_log(__METHOD__."() prompt #$id not run: $reason");
			return ['skipped' => $reason] + $summary;
		}
		if (!self::lock($id))
		{
			return ['skipped' => 'locked'] + $summary;
		}
		$source = null;
		try {
			$source = ($this->source_factory)($prompt);
			$watermark = TriggerState::get($id, self::KEY_WATERMARK);

			// first run, or the watched account/folder changed: start from now, never process existing mails
			if (!is_array($watermark) || ($watermark['acc_id'] ?? null) !== (int)$prompt['mail_acc_id'] ||
				($watermark['folder'] ?? null) !== self::folder($prompt))
			{
				TriggerState::set($id, self::KEY_WATERMARK, $this->watermark($source->init(), $prompt));
				TriggerState::set($id, self::KEY_PENDING, []);
				$summary['initialised'] = true;
				return $summary;
			}
			$pending = (array)TriggerState::get($id, self::KEY_PENDING, []);
			$new = $source->detect($watermark);
			foreach($new as $ref)
			{
				$pending[] = $ref + ['attempts' => 0];
			}
			if (count($pending) > self::MAX_PENDING)
			{
				$this->log($id, 'error', null, null, 'Queue overflow: dropped '.(count($pending)-self::MAX_PENDING).' oldest mails');
				$pending = array_slice($pending, -self::MAX_PENDING);
			}
			// detection is durable from here on
			$watermark['last_run'] = time();
			TriggerState::set($id, self::KEY_WATERMARK, $this->watermark($watermark, $prompt));
			TriggerState::set($id, self::KEY_PENDING, $pending);
			$summary['detected'] = count($new);

			$start = time();
			while($pending && $summary['processed'] < self::MAX_MAILS && time()-$start < self::MAX_SECONDS)
			{
				$ref = $pending[0];
				try {
					$email = $source->fetch($ref);
				}
				catch (\Throwable $e) {
					if (++$pending[0]['attempts'] < self::MAX_FETCH_ATTEMPTS)
					{
						TriggerState::set($id, self::KEY_PENDING, $pending);
						$this->log($id, 'error', $ref['id'], null, 'Fetching mail failed (attempt '.$pending[0]['attempts'].'): '.$e->getMessage());
						break;	// keep the order, try again on the next run
					}
					array_shift($pending);
					TriggerState::set($id, self::KEY_PENDING, $pending);
					$this->log($id, 'failed', $ref['id'], null, 'Fetching mail failed, giving up: '.$e->getMessage());
					continue;
				}
				// at most once: remove from the queue BEFORE running the prompt
				array_shift($pending);
				TriggerState::set($id, self::KEY_PENDING, $pending);
				++$summary['processed'];

				$payload = self::payload($email, $ref, (int)$prompt['mail_acc_id'], self::folder($prompt));
				try {
					($this->processor)($prompt, $payload);
					$this->log($id, 'ok', $ref['id'], $payload['data']['subject']);
				}
				catch (\Throwable $e) {
					_egw_log_exception($e);
					$this->log($id, 'failed', $ref['id'], $payload['data']['subject'], $e->getMessage());
				}
			}
		}
		catch (\Throwable $e) {
			_egw_log_exception($e);
			$this->log($id, 'error', null, null, $e->getMessage());
			$summary['error'] = $e->getMessage();
		}
		finally {
			TriggerState::delete($id, self::KEY_LOCK);
		}
		// a JMAP account additionally gets pushed about new mails, polling continues as fallback; never throws
		if ($source instanceof JmapSource && !$summary['initialised'])
		{
			Push::ensure($prompt, $source->jmapClient());
		}
		return $summary;
	}

	/**
	 * Folder watched by a prompt
	 *
	 * @param array $prompt
	 * @return string
	 */
	protected static function folder(array $prompt) : string
	{
		return (string)($prompt['mail_folder'] ?? '') !== '' ? $prompt['mail_folder'] : 'INBOX';
	}

	/**
	 * Add what identifies the watched account and folder to a source's watermark
	 *
	 * @param array $watermark
	 * @param array $prompt
	 * @return array
	 */
	protected function watermark(array $watermark, array $prompt) : array
	{
		return ['acc_id' => (int)$prompt['mail_acc_id'], 'folder' => self::folder($prompt), 'last_run' => time()] + $watermark;
	}

	/**
	 * Take the per-prompt lock, a stale one (crashed run) is taken over
	 *
	 * @param int $prompt_id
	 * @return bool true: we hold the lock now
	 */
	protected static function lock(int $prompt_id) : bool
	{
		$lock = ['pid' => getmypid(), 'since' => time()];
		if (TriggerState::claim($prompt_id, self::KEY_LOCK, $lock))
		{
			return true;
		}
		if (($state = TriggerState::search($prompt_id, self::KEY_LOCK)[self::KEY_LOCK] ?? null) &&
			$state['modified'] < time()-self::LOCK_STALE)
		{
			TriggerState::delete($prompt_id, self::KEY_LOCK);
			return TriggerState::claim($prompt_id, self::KEY_LOCK, $lock);
		}
		return false;
	}

	/**
	 * Append an entry to the log shown in the UI, only the last LOG_ENTRIES are kept
	 *
	 * @param int $prompt_id
	 * @param string $status "ok", "failed" or "error"
	 * @param ?string $mail_id
	 * @param ?string $subject
	 * @param ?string $error
	 */
	protected function log(int $prompt_id, string $status, ?string $mail_id, ?string $subject, ?string $error=null) : void
	{
		$log = (array)TriggerState::get($prompt_id, self::KEY_LOG, []);
		$log[] = array_filter([
			'time'    => time(),
			'status'  => $status,
			'id'      => $mail_id,
			'subject' => $subject !== null ? mb_substr($subject, 0, 200) : null,
			'error'   => $error !== null ? mb_substr($error, 0, 500) : null,
		], static fn($value) => $value !== null);
		TriggerState::set($prompt_id, self::KEY_LOG, array_slice($log, -self::LOG_ENTRIES));
	}

	/**
	 * Build the content given to the prompt, same structure as for the other triggers: app, type, data
	 *
	 * @param array $email JMAP Email object
	 * @param array $ref
	 * @param int $acc_id
	 * @param string $folder
	 * @return array
	 */
	public static function payload(array $email, array $ref, int $acc_id, string $folder) : array
	{
		$addresses = static fn($list) => array_values(array_map(
			static fn($address) => array_filter(['name' => $address['name'] ?? null, 'email' => $address['email'] ?? null]),
			(array)$list));

		$text = '';
		foreach((array)($email['textBody'] ?? []) as $part)
		{
			$value = (string)($email['bodyValues'][$part['partId'] ?? '']['value'] ?? '');
			$text .= ($part['type'] ?? 'text/plain') === 'text/html' ? self::htmlToText($value) : $value;
		}
		if ($text === '' && !empty($email['preview']))
		{
			$text = $email['preview'];
		}
		return [
			'app'  => 'mail',
			'type' => 'add',
			'data' => array_filter([
				'acc_id'        => $acc_id,
				'folder'        => $folder,
				'id'            => (string)$ref['id'],
				'messageId'     => is_array($email['messageId'] ?? null) ? ($email['messageId'][0] ?? null) : ($email['messageId'] ?? null),
				'subject'       => (string)($email['subject'] ?? ''),
				'from'          => $addresses($email['from'] ?? []),
				'to'            => $addresses($email['to'] ?? []),
				'cc'            => $addresses($email['cc'] ?? []),
				'receivedAt'    => $email['receivedAt'] ?? null,
				'sentAt'        => $email['sentAt'] ?? null,
				'hasAttachment' => !empty($email['hasAttachment']),
				'unseen'        => empty($email['keywords']['$seen']),
				'body'          => mb_substr(trim($text), 0, self::MAX_BODY),
			], static fn($value) => $value !== null && $value !== []),
		];
	}

	/**
	 * Very simple html to text conversion for mails without a plain-text part
	 *
	 * @param string $html
	 * @return string
	 */
	protected static function htmlToText(string $html) : string
	{
		$html = preg_replace(['#<(style|script)\b.*?</\1>#is', '#<br\s*/?>|</(p|div|tr|li|h[1-6])>#i'], ['', "\n"], $html);

		return trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($html), ENT_QUOTES|ENT_HTML5, 'UTF-8')));
	}
}
