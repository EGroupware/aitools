<?php
/**
 * EGroupware AI Tools - async job and settings of the "new mail" trigger of a prompt
 *
 * A prompt with the trigger "mail" gets an async job, which runs Poller::poll() as the prompt's service
 * user every 5 minutes (the frequency our async jobs are run with). The job is registered, replaced
 * or cancelled whenever the prompt is saved or deleted.
 *
 * @link https://www.egroupware.org
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

use EGroupware\Api;
use EGroupware\AiTools\TriggerState;

class Jobs
{
	/**
	 * How often the mailbox is polled: "every 5 minutes", see Api\Asyncservice::next_run()
	 */
	const TIMES = ['min' => '*/5'];

	/**
	 * Id of the async job of a prompt
	 *
	 * @param int $prompt_id
	 * @return string
	 */
	public static function jobId(int $prompt_id) : string
	{
		return 'aitools-mail-'.$prompt_id;
	}

	/**
	 * Does a prompt need a polling job
	 *
	 * @param array $prompt
	 * @return bool
	 */
	public static function wanted(array $prompt) : bool
	{
		return empty($prompt['disabled']) && in_array('mail', (array)($prompt['triggers'] ?? []), true) &&
			!empty($prompt['mail_acc_id']) && !empty($prompt['mail_run_as']);
	}

	/**
	 * Register, replace or cancel the async job of a prompt according to its settings
	 *
	 * Cancelling also forgets the position in the mailbox, so a prompt which gets enabled again later
	 * starts from "now" and does not process the mails which arrived meanwhile.
	 *
	 * @param array $prompt incl. key "id"
	 */
	public static function sync(array $prompt) : void
	{
		if (empty($prompt['id']))
		{
			return;
		}
		$id = self::jobId((int)$prompt['id']);
		$async = new Api\Asyncservice();
		$existing = ($jobs = $async->read($id)) ? current($jobs) : null;

		if (!self::wanted($prompt))
		{
			if ($existing)
			{
				$async->cancel_timer($id);
				Push::unsubscribe((int)$prompt['id']);
				TriggerState::delete((int)$prompt['id'], Poller::KEY_WATERMARK);
				TriggerState::delete((int)$prompt['id'], Poller::KEY_PENDING);
			}
			return;
		}
		// unchanged: keep it, to not shift its next run
		if ($existing && (int)$existing['account_id'] === (int)$prompt['mail_run_as'] && $existing['times'] == self::TIMES)
		{
			return;
		}
		if ($existing)
		{
			$async->cancel_timer($id);
		}
		$async->set_timer(self::TIMES, $id, Poller::class.'::poll', ['prompt_id' => (int)$prompt['id']], (int)$prompt['mail_run_as']);
	}

	/**
	 * Cancel the async job of a prompt, eg. because it gets deleted
	 *
	 * @param int $prompt_id
	 */
	public static function cancel(int $prompt_id) : void
	{
		(new Api\Asyncservice())->cancel_timer(self::jobId($prompt_id));
		Push::unsubscribe($prompt_id);
	}

	/**
	 * Check the mail-trigger settings of a prompt before it is saved
	 *
	 * @param array $prompt
	 * @return string[] field-name => error message, empty if all ok or the prompt has no mail trigger
	 */
	public static function validate(array $prompt) : array
	{
		$errors = [];
		if (!in_array('mail', (array)($prompt['triggers'] ?? []), true))
		{
			return $errors;
		}
		if (empty($GLOBALS['egw_info']['user']['apps']['admin']))
		{
			// the trigger reads a mailbox and acts with the rights of another user
			$errors['triggers'] = lang('Only administrators can set up the "New mail" trigger.');
		}
		if (empty($prompt['mail_acc_id']) || !Accounts::isTriggerAccount((int)$prompt['mail_acc_id']))
		{
			$errors['mail_acc_id'] = lang('Please select a mail account for the trigger.');
		}
		if (empty($prompt['mail_run_as']) || Api\Accounts::getInstance()->exists((int)$prompt['mail_run_as']) !== 1)
		{
			$errors['mail_run_as'] = lang('Please select the user the trigger runs as.');
		}
		elseif (!array_key_exists('aitools', (new Api\Acl((int)$prompt['mail_run_as']))->get_user_applications((int)$prompt['mail_run_as'])))
		{
			$errors['mail_run_as'] = lang('This user has no access to the AI Tools app.');
		}
		return $errors;
	}

	/**
	 * State of the trigger of a prompt for display: last run and the log
	 *
	 * @param int $prompt_id
	 * @return array with keys "mail_last_run" (timestamp or null), "mail_queued" (number of mails waiting),
	 *  "mail_push" (state of the JMAP push, empty if none) and "mail_log" (rows of time, status, id, subject, error;
	 *  newest first, row-index starting with 1)
	 */
	public static function status(int $prompt_id) : array
	{
		$watermark = TriggerState::get($prompt_id, Poller::KEY_WATERMARK);
		$log = array_reverse((array)TriggerState::get($prompt_id, Poller::KEY_LOG, []));

		return [
			'mail_last_run' => $watermark['last_run'] ?? null,
			'mail_queued'   => count((array)TriggerState::get($prompt_id, Poller::KEY_PENDING, [])),
			'mail_log'      => $log ? array_combine(range(1, count($log)), $log) : [],
			'mail_push'     => self::pushStatus((array)TriggerState::get($prompt_id, Push::KEY, [])),
		];
	}

	/**
	 * Push state for display
	 *
	 * @param array $push state of Push
	 * @return string "" (no push), "active until <date>" or the error
	 */
	protected static function pushStatus(array $push) : string
	{
		if (!empty($push['error']))
		{
			return lang('Not available, only polling: %1', $push['error']);
		}
		if (empty($push['expires']))
		{
			return '';
		}
		return !empty($push['verified']) ? lang('Active until %1', Api\DateTime::to($push['expires'], '')) :
			lang('Waiting for the mail server to verify the subscription');
	}
}
