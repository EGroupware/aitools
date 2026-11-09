<?php
/**
 * EGroupware AI Tools - JMAP push for the "new mail" trigger
 *
 * Polling every 5 minutes (Jobs) is always active. For accounts on a real JMAP server (eg. Stalwart) we
 * additionally subscribe to Email changes, so new mails are processed within about a minute:
 * - the poll job creates the subscription as the service user and renews it before it expires,
 * - the JMAP server calls aitools/push.php, which is signed (HMAC) per prompt, needs no session and does
 *   nothing but answer the verification and tell the async service to run the poll job now.
 * Everything else, incl. finding the new mails, is done by the poll job, so a lost, duplicated or forged
 * callback can at worst cause an additional poll. If push can not be set up, polling continues unchanged.
 *
 * State "mail:push" of the prompt: acc_id, id (of the subscription), created, verified (the server confirmed it can call us),
 * expires, url_hash, checked, error.
 *
 * This is separate from the push subscriptions of the mail app, which refresh the browser of an interactive user.
 *
 * @link https://www.egroupware.org
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

use EGroupware\Api;
use EGroupware\AiTools\TriggerState;

class Push
{
	const KEY = 'mail:push';
	/**
	 * Key (for prompt_id 0, ie. not for a prompt) of the secret signing the callback urls
	 */
	const KEY_SECRET = 'push:secret';
	/**
	 * Lifetime we ask for, the server may grant less
	 */
	const LIFETIME = '+2 days';
	/**
	 * Subscription is renewed if it expires within this time
	 */
	const RENEW_BEFORE = '+1 day';
	/**
	 * How often ensure() looks at the subscription, a failed attempt is repeated after the same time
	 */
	const CHECK_INTERVAL = 3600;
	/**
	 * A subscription, which the server did not verify within this time (it limits and drops verifications), is created again
	 */
	const VERIFY_TIMEOUT = 600;
	/**
	 * What we want to be notified about
	 */
	const TYPES = ['Email'];

	/**
	 * Signature protecting the callback url of a prompt
	 *
	 * @param int $prompt_id
	 * @return string
	 */
	public static function signature(int $prompt_id) : string
	{
		return hash_hmac('sha256', 'mail-push:'.$prompt_id, self::secret());
	}

	/**
	 * Secret for the signatures, created on first use
	 *
	 * Created with an atomic insert (TriggerState::claim()), NOT via Api\Config: its per-process cache and
	 * read-modify-write let two processes (eg. a test and the web server) create different secrets.
	 *
	 * @return string
	 */
	protected static function secret() : string
	{
		if (!is_string($secret = TriggerState::get(0, self::KEY_SECRET)) || $secret === '')
		{
			TriggerState::claim(0, self::KEY_SECRET, bin2hex(random_bytes(32)));
			$secret = TriggerState::get(0, self::KEY_SECRET);
		}
		return $secret;
	}

	/**
	 * Absolute https url the JMAP server calls, built from the hostname configured in setup, as there is no web request in an async job
	 *
	 * @param int $prompt_id
	 * @return string
	 */
	public static function url(int $prompt_id) : string
	{
		// JMAP servers (eg. Stalwart) only accept https urls, and an async job has no request telling us the used schema
		return preg_replace('#^http://#', 'https://', Api\Framework::getUrl(Api\Framework::link('/aitools/push.php', [
			'prompt_id' => $prompt_id,
			'sig'       => self::signature($prompt_id),
		]), true));
	}

	/**
	 * Id the subscription is registered with at the JMAP server, to find it again
	 *
	 * @param int $prompt_id
	 * @return string
	 */
	public static function deviceClientId(int $prompt_id) : string
	{
		return 'egw-aitools-'.($GLOBALS['egw_info']['server']['install_id'] ?? '').'-'.$prompt_id;
	}

	/**
	 * Create the subscription, or renew it before it expires - never throws, a problem is recorded in the state for the UI
	 *
	 * @param array $prompt
	 * @param Api\Mail\Jmap\Http $jmap
	 * @param bool $force true: do not wait CHECK_INTERVAL since the last check
	 * @return array the state
	 */
	public static function ensure(array $prompt, Api\Mail\Jmap\Http $jmap, bool $force=false) : array
	{
		$id = (int)$prompt['id'];
		$state = (array)TriggerState::get($id, self::KEY, []);
		// checked recently: a healthy subscription is left alone, after a failure we wait before trying again
		// (an unverified one is looked at on every poll, until the server verified it or VERIFY_TIMEOUT passed)
		$unverified = !empty($state['id']) && empty($state['verified']) && empty($state['error']);
		if (!$force && ($state['checked'] ?? 0) > time()-self::CHECK_INTERVAL && ($state['acc_id'] ?? null) === (int)$prompt['mail_acc_id'] &&
			(!empty($state['error']) || ($state['expires'] ?? 0) > strtotime(self::RENEW_BEFORE)) &&
			(!$unverified || ($state['created'] ?? 0) > time()-self::VERIFY_TIMEOUT))
		{
			return $state;
		}
		try {
			$url = self::url($id);
			$client_id = self::deviceClientId($id);
			$subscription = current(array_filter($jmap->getPushSubscriptions()['list'] ?? [],
				static fn(array $s) => ($s['deviceClientId'] ?? null) === $client_id)) ?: null;
			$expires = new Api\DateTime(self::LIFETIME, new \DateTimeZone('UTC'));

			// url changed (eg. host name), the subscription is not for our account any more, or the server never verified it: start over
			// (the server never returns the url of a subscription, so we remember a hash of it)
			if ($subscription && (($state['url_hash'] ?? sha1($url)) !== sha1($url) || ($state['acc_id'] ?? (int)$prompt['mail_acc_id']) !== (int)$prompt['mail_acc_id'] ||
				$unverified && ($state['created'] ?? 0) <= time()-self::VERIFY_TIMEOUT))
			{
				$jmap->destroyPushSubscription($subscription['id']);
				$subscription = null;
				$state = ['acc_id' => (int)$prompt['mail_acc_id']];
			}
			if (!$subscription)
			{
				// the server calls us to verify the subscription before createPushSubscription() returns: the callback
				// needs to find a state, and checks the subscription-id with the server, not with the state
				TriggerState::set($id, self::KEY, ['acc_id' => (int)$prompt['mail_acc_id'], 'creating' => time()]);
				$created = $jmap->createPushSubscription($client_id, $url, self::TYPES, $expires);
				$subscription = ['id' => $created['id'], 'expires' => $created['expires'] ?? $expires->format(Api\Mail\Jmap\Http::DATETIME_UTC_FORMAT)];
				// the callback may have been quicker than us and already stored that the server verified it
				$verified = TriggerState::get($id, self::KEY)['verified'] ?? null;
				$state = ['created' => time()] + ($verified ? ['verified' => $verified] : []);
			}
			elseif ((new Api\DateTime($subscription['expires']))->getTimestamp() < strtotime(self::RENEW_BEFORE))
			{
				$updated = $jmap->updatePushSubscription($subscription['id'], ['expires' => $expires->format(Api\Mail\Jmap\Http::DATETIME_UTC_FORMAT)]);
				$subscription['expires'] = $updated['updated'][$subscription['id']]['expires'] ?? $expires->format(Api\Mail\Jmap\Http::DATETIME_UTC_FORMAT);
			}
			$state = [
				'acc_id'  => (int)$prompt['mail_acc_id'],
				'id'      => $subscription['id'],
				'expires' => (new Api\DateTime($subscription['expires']))->getTimestamp(),
				'url_hash' => sha1($url),
				'checked' => time(),
			] + array_intersect_key($state, ['created' => 1, 'verified' => 1]);
		}
		catch (\Throwable $e) {
			// push is only an optimisation, keep polling
			$state = ['acc_id' => (int)$prompt['mail_acc_id'], 'checked' => time(), 'error' => $e->getMessage()] + $state;
		}
		TriggerState::set($id, self::KEY, $state);

		return $state;
	}

	/**
	 * Remove the subscription at the JMAP server, so it stops calling us - best effort, never throws
	 *
	 * @param int $prompt_id
	 */
	public static function unsubscribe(int $prompt_id) : void
	{
		try {
			if (($state = TriggerState::get($prompt_id, self::KEY)) && !empty($state['id']) && !empty($state['acc_id']))
			{
				Accounts::read((int)$state['acc_id'])->imapServer(false, 5)->jmapClient()->destroyPushSubscription($state['id']);
			}
		}
		catch (\Throwable $e) {
			error_log(__METHOD__."($prompt_id) failed: ".$e->getMessage());
		}
		TriggerState::delete($prompt_id, self::KEY);
	}

	/**
	 * Let the async service run the poll job of a prompt with the next check, instead of waiting for its schedule
	 *
	 * @param int $prompt_id
	 * @return bool false: no such job
	 */
	public static function runNow(int $prompt_id) : bool
	{
		$async = new Api\Asyncservice();
		if (!($jobs = $async->read(Jobs::jobId($prompt_id))) || !($job = current($jobs)))
		{
			return false;
		}
		if ((int)$job['next'] > time())
		{
			$job['next'] = time();
			$async->write($job, true);
		}
		return true;
	}

	/**
	 * Handle a call of the JMAP server: aitools/push.php
	 *
	 * @param ?array $get default $_GET
	 * @param ?string $body default the request body
	 * @param ?callable $jmap_client function(int $acc_id) : Api\Mail\Jmap\Http, default the client of the trigger account
	 * @return int HTTP status code
	 */
	public static function callback(?array $get=null, ?string $body=null, ?callable $jmap_client=null) : int
	{
		$get ??= $_GET;
		$prompt_id = (int)($get['prompt_id'] ?? 0);
		if (!$prompt_id || !is_string($get['sig'] ?? null) || !hash_equals(self::signature($prompt_id), $get['sig']))
		{
			return 403;
		}
		try {
			$data = json_decode($body ?? file_get_contents('php://input'), true, 10, JSON_THROW_ON_ERROR);
		}
		catch (\JsonException $e) {
			unset($e);
			return 400;
		}
		if (!is_array($data))
		{
			return 400;
		}
		if (!($state = TriggerState::get($prompt_id, self::KEY)))
		{
			// not (or no longer) subscribed: we do not want to be called
			return 410;
		}
		switch($data['@type'] ?? null)
		{
			case 'PushVerification':
				if (!is_string($data['pushSubscriptionId'] ?? null) || !is_string($data['verificationCode'] ?? null))
				{
					return 400;
				}
				// answer the server first, it waits for us before accepting the verification code
				return self::afterResponse(202, static function() use ($prompt_id, $state, $data, $jmap_client)
				{
					$jmap = $jmap_client ? $jmap_client((int)$state['acc_id']) : Accounts::read((int)$state['acc_id'])->imapServer(false, 15)->jmapClient();
					// only verify what is ours: the subscription with that id must have our deviceClientId, which the
					// state does not know yet if the server verifies before the creation returned
					if (!array_filter($jmap->getPushSubscriptions()['list'] ?? [], static fn(array $s) => ($s['id'] ?? null) === $data['pushSubscriptionId'] &&
						($s['deviceClientId'] ?? null) === self::deviceClientId($prompt_id)))
					{
						return;
					}
					$jmap->updatePushSubscription($data['pushSubscriptionId'], ['verificationCode' => $data['verificationCode']]);
					TriggerState::set($prompt_id, self::KEY, ['verified' => time()] + (array)TriggerState::get($prompt_id, self::KEY, []));
				});

			case 'StateChange':
				// no job (any more): prompt got disabled or deleted, tell the server to stop
				return self::runNow($prompt_id) ? 204 : 410;
		}
		return 400;
	}

	/**
	 * Send the status to the caller, then run $callback
	 *
	 * @param int $status
	 * @param callable $callback
	 * @return int $status
	 */
	protected static function afterResponse(int $status, callable $callback) : int
	{
		if (PHP_SAPI !== 'cli')
		{
			http_response_code($status);
			if (function_exists('fastcgi_finish_request'))
			{
				fastcgi_finish_request();
			}
		}
		try {
			$callback();
		}
		catch (\Throwable $e) {
			_egw_log_exception($e);
		}
		return $status;
	}
}
