<?php
/**
 * Tests for the JMAP push of the AiTools "new mail" trigger: signed callback and subscription handling (JMAP server mocked)
 *
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

require_once realpath(__DIR__.'/../../api/tests/AppTest.php');

use EGroupware\Api;
use EGroupware\AiTools\TriggerState;
use PHPUnit\Framework\MockObject\MockObject;

class MailTriggerPushTest extends \EGroupware\Api\AppTest
{
	/** a prompt_id no real prompt will ever have */
	const PROMPT_ID = 2000000040;

	protected int $acc_id;
	protected int $user;
	protected $apps_before;

	protected function setUp() : void
	{
		parent::setUp();
		$this->apps_before = $GLOBALS['egw_info']['user']['apps'];
		$GLOBALS['egw_info']['user']['apps']['aitools'] = $GLOBALS['egw_info']['user']['apps']['admin'] = ['enabled' => 1, 'status' => 1];
		$this->user = (int)$GLOBALS['egw_info']['user']['account_id'];
		$this->acc_id = Accounts::create([
			'acc_name' => 'MailTriggerPushTest '.uniqid(), 'acc_imap_host' => 'http://stalwart.invalid:8080',
			'acc_imap_username' => 'trigger@example.org', 'acc_imap_password' => 'secret',
		]);
		Jobs::cancel(self::PROMPT_ID);
		TriggerState::deleteAll(self::PROMPT_ID);
	}

	protected function tearDown() : void
	{
		(new Api\Asyncservice())->cancel_timer(Jobs::jobId(self::PROMPT_ID));
		TriggerState::deleteAll(self::PROMPT_ID);
		Api\Mail\Account::delete($this->acc_id);
		$GLOBALS['egw_info']['user']['apps'] = $this->apps_before;
		parent::tearDown();
	}

	protected function prompt() : array
	{
		return ['id' => self::PROMPT_ID, 'name' => 'push_test', 'text' => 'test', 'triggers' => ['mail'],
			'mail_acc_id' => $this->acc_id, 'mail_run_as' => $this->user];
	}

	/**
	 * @return Api\Mail\Jmap\Http|MockObject
	 */
	protected function jmap() : MockObject
	{
		return $this->createMock(Api\Mail\Jmap\Http::class);
	}

	/** expires as JMAP returns it */
	protected function utc(string $when) : string
	{
		return (new Api\DateTime($when, new \DateTimeZone('UTC')))->format(Api\Mail\Jmap\Http::DATETIME_UTC_FORMAT);
	}

	protected function job() : ?array
	{
		return ($jobs = (new Api\Asyncservice())->read(Jobs::jobId(self::PROMPT_ID))) ? current($jobs) : null;
	}

	protected function push(array $get, $body, ?callable $jmap_client=null) : int
	{
		return Push::callback($get, is_string($body) ? $body : json_encode($body), $jmap_client);
	}

	protected function signed() : array
	{
		return ['prompt_id' => self::PROMPT_ID, 'sig' => Push::signature(self::PROMPT_ID)];
	}

	// --- signature and url ---------------------------------------------------------------------------------------

	public function testSignatureIsStablePerPromptAndSecretIsPersistent()
	{
		$sig = Push::signature(self::PROMPT_ID);
		$this->assertSame($sig, Push::signature(self::PROMPT_ID));
		$this->assertNotSame($sig, Push::signature(self::PROMPT_ID+1));
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $sig);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', TriggerState::get(0, Push::KEY_SECRET), 'secret must be stored, shared by all processes');
	}

	public function testUrlIsAbsoluteAndSigned()
	{
		$url = Push::url(self::PROMPT_ID);

		$this->assertMatchesRegularExpression('#^https://[^/]+/.*aitools/push\.php\?#', $url, 'JMAP servers only accept https');
		parse_str(parse_url($url, PHP_URL_QUERY), $query);
		$this->assertSame((string)self::PROMPT_ID, $query['prompt_id']);
		$this->assertSame(Push::signature(self::PROMPT_ID), $query['sig']);
	}

	// --- callback ------------------------------------------------------------------------------------------------

	public function testCallbackRejectsMissingOrWrongSignature()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id]);
		$body = ['@type' => 'StateChange', 'changed' => []];

		$this->assertSame(403, $this->push([], $body));
		$this->assertSame(403, $this->push(['prompt_id' => self::PROMPT_ID], $body));
		$this->assertSame(403, $this->push(['prompt_id' => self::PROMPT_ID, 'sig' => 'wrong'], $body));
		$this->assertSame(403, $this->push(['prompt_id' => self::PROMPT_ID+1, 'sig' => Push::signature(self::PROMPT_ID)], $body),
			'a signature is only valid for its own prompt');
		$this->assertSame(403, $this->push(['prompt_id' => self::PROMPT_ID, 'sig' => ['array']], $body));
	}

	public function testCallbackRejectsBrokenBodyAndUnknownType()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id]);

		$this->assertSame(400, $this->push($this->signed(), 'not json'));
		$this->assertSame(400, $this->push($this->signed(), '"a string"'));
		$this->assertSame(400, $this->push($this->signed(), ['@type' => 'Unknown']));
		$this->assertSame(400, $this->push($this->signed(), []));
	}

	public function testCallbackForNotSubscribedPromptIsGone()
	{
		$this->assertSame(410, $this->push($this->signed(), ['@type' => 'StateChange', 'changed' => []]));
	}

	public function testStateChangeRunsThePollJobNowAndNothingElse()
	{
		Jobs::sync($this->prompt());
		$job = $this->job();
		$job['next'] = time()+3600;
		(new Api\Asyncservice())->write($job, true);
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id]);

		$this->assertSame(204, $this->push($this->signed(), ['@type' => 'StateChange', 'changed' => ['c' => ['Email' => 'x']]]));

		$job = $this->job();
		$this->assertLessThanOrEqual(time(), (int)$job['next'], 'poll job must be due now');
		$this->assertSame($this->user, (int)$job['account_id'], 'the job must still run as the service user');
		$this->assertSame(Poller::class.'::poll', $job['method']);
		$this->assertNull(TriggerState::get(self::PROMPT_ID, Poller::KEY_WATERMARK), 'the callback must not touch the mail state');
	}

	public function testStateChangeDoesNotDelayAJobWhichIsAlreadyDue()
	{
		Jobs::sync($this->prompt());
		$job = $this->job();
		$job['next'] = $due = time()-100;
		(new Api\Asyncservice())->write($job, true);
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id]);

		$this->assertSame(204, $this->push($this->signed(), ['@type' => 'StateChange', 'changed' => []]));
		$this->assertSame($due, (int)$this->job()['next']);
	}

	public function testStateChangeWithoutJobTellsTheServerToStop()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id]);

		$this->assertSame(410, $this->push($this->signed(), ['@type' => 'StateChange', 'changed' => []]));
	}

	public function testVerificationOfAMalformedMessageIsRejected()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id]);

		$this->assertSame(400, $this->push($this->signed(), ['@type' => 'PushVerification', 'pushSubscriptionId' => 'S1']));
		$this->assertSame(400, $this->push($this->signed(), ['@type' => 'PushVerification', 'verificationCode' => 'abc']));
	}

	public function testVerificationOfOurSubscriptionIsAnsweredAndRecorded()
	{
		// the server verifies before createPushSubscription() returned, so the state knows no subscription-id yet
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['acc_id' => $this->acc_id, 'creating' => time()]);
		$jmap = $this->jmap();
		$jmap->method('getPushSubscriptions')->willReturn(['list' => [
			['id' => 'S1', 'deviceClientId' => Push::deviceClientId(self::PROMPT_ID)],
		]]);
		$jmap->expects($this->once())->method('updatePushSubscription')->with('S1', ['verificationCode' => 'abc'])->willReturn(['updated' => ['S1' => null]]);

		$this->assertSame(202, $this->push($this->signed(), ['@type' => 'PushVerification', 'pushSubscriptionId' => 'S1', 'verificationCode' => 'abc'],
			function(int $acc_id) use ($jmap) { $this->assertSame($this->acc_id, $acc_id); return $jmap; }));

		$this->assertEqualsWithDelta(time(), TriggerState::get(self::PROMPT_ID, Push::KEY)['verified'], 5);
		$this->assertSame($this->acc_id, TriggerState::get(self::PROMPT_ID, Push::KEY)['acc_id'], 'verifying must keep the rest of the state');
	}

	public function testVerificationOfAForeignSubscriptionIsNotAnswered()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id]);
		$jmap = $this->jmap();
		$jmap->method('getPushSubscriptions')->willReturn(['list' => [
			['id' => 'OTHER', 'deviceClientId' => 'some-other-client'],
			['id' => 'S1', 'deviceClientId' => Push::deviceClientId(self::PROMPT_ID+1)],
		]]);
		$jmap->expects($this->never())->method('updatePushSubscription');

		$this->push($this->signed(), ['@type' => 'PushVerification', 'pushSubscriptionId' => 'OTHER', 'verificationCode' => 'abc'], static fn() => $jmap);
		$this->push($this->signed(), ['@type' => 'PushVerification', 'pushSubscriptionId' => 'S1', 'verificationCode' => 'abc'], static fn() => $jmap);

		$this->assertArrayNotHasKey('verified', TriggerState::get(self::PROMPT_ID, Push::KEY));
	}

	public function testFailedVerificationIsNotRecorded()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id]);
		$jmap = $this->createStub(Api\Mail\Jmap\Http::class);
		$jmap->method('getPushSubscriptions')->willThrowException(new \Exception('server down'));

		$this->assertSame(202, $this->push($this->signed(), ['@type' => 'PushVerification', 'pushSubscriptionId' => 'S1', 'verificationCode' => 'abc'], static fn() => $jmap),
			'the server was answered anyway');
		$this->assertArrayNotHasKey('verified', TriggerState::get(self::PROMPT_ID, Push::KEY));
	}

	// --- subscription --------------------------------------------------------------------------------------------

	public function testEnsureCreatesTheSubscriptionOnce()
	{
		$expires = $this->utc('+2 days');
		$jmap = $this->jmap();
		$jmap->method('getPushSubscriptions')->willReturn(['list' => []]);
		$jmap->expects($this->once())->method('createPushSubscription')->with(
			Push::deviceClientId(self::PROMPT_ID), Push::url(self::PROMPT_ID), Push::TYPES, $this->isInstanceOf(\DateTime::class)
		)->willReturn(['id' => 'S1', 'expires' => $expires]);

		$state = Push::ensure($this->prompt(), $jmap);

		$this->assertSame('S1', $state['id']);
		$this->assertSame($this->acc_id, $state['acc_id']);
		$this->assertArrayNotHasKey('error', $state);
		$this->assertEqualsWithDelta(strtotime('+2 days'), $state['expires'], 5);
		$this->assertSame(sha1(Push::url(self::PROMPT_ID)), $state['url_hash']);
		$this->assertEqualsWithDelta(time(), $state['created'], 5);
		$this->assertArrayNotHasKey('verified', $state, 'only the server calling us verifies it');
		$this->assertSame($state, TriggerState::get(self::PROMPT_ID, Push::KEY), 'state must be stored');

		// the next poll, shortly after, must not ask the server again
		$jmap2 = $this->jmap();
		$jmap2->expects($this->never())->method($this->anything());
		$this->assertSame($state, Push::ensure($this->prompt(), $jmap2));
	}

	public function testEnsureRenewsASubscriptionWhichExpiresSoon()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id, 'checked' => time()-Push::CHECK_INTERVAL-10, 'expires' => time()+3600, 'verified' => time()-100]);
		$new = $this->utc('+2 days');
		$jmap = $this->jmap();
		$jmap->method('getPushSubscriptions')->willReturn(['list' => [[
			'id' => 'S1', 'deviceClientId' => Push::deviceClientId(self::PROMPT_ID), 'expires' => $this->utc('+1 hour'),
		]]]);
		$jmap->expects($this->once())->method('updatePushSubscription')->with('S1', $this->callback(static fn($values) => is_string($values['expires'] ?? null) && count($values) === 1))
			->willReturn(['updated' => ['S1' => ['expires' => $new]]]);
		$jmap->expects($this->never())->method('createPushSubscription');

		$state = Push::ensure($this->prompt(), $jmap);

		$this->assertArrayNotHasKey('error', $state, 'ensure() swallows errors, so look for it here');
		$this->assertEqualsWithDelta(strtotime('+2 days'), $state['expires'], 5);
		$this->assertSame('S1', $state['id']);
	}

	public function testEnsureKeepsAHealthySubscription()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id, 'checked' => time()-Push::CHECK_INTERVAL-10, 'expires' => time()+86400*2, 'verified' => time()-100]);
		$jmap = $this->jmap();
		$jmap->method('getPushSubscriptions')->willReturn(['list' => [[
			'id' => 'S1', 'deviceClientId' => Push::deviceClientId(self::PROMPT_ID), 'expires' => $this->utc('+2 days'),
		]]]);
		$jmap->expects($this->never())->method('updatePushSubscription');
		$jmap->expects($this->never())->method('createPushSubscription');

		$state = Push::ensure($this->prompt(), $jmap);

		$this->assertSame('S1', $state['id']);
		$this->assertGreaterThan(time()-5, $state['checked']);
	}

	public function testEnsureReplacesASubscriptionWithAnOutdatedUrl()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'OLD', 'acc_id' => $this->acc_id, 'checked' => time()-Push::CHECK_INTERVAL-10,
			'expires' => time()+86400*2, 'verified' => time()-100, 'url_hash' => sha1('https://old.example.org/aitools/push.php')]);
		$jmap = $this->jmap();
		$jmap->method('getPushSubscriptions')->willReturn(['list' => [[
			// like a real server: no url in the list
			'id' => 'OLD', 'deviceClientId' => Push::deviceClientId(self::PROMPT_ID), 'expires' => $this->utc('+2 days'),
		]]]);
		$jmap->expects($this->once())->method('destroyPushSubscription')->with('OLD');
		$jmap->expects($this->once())->method('createPushSubscription')->willReturn(['id' => 'NEW', 'expires' => $this->utc('+2 days')]);

		$this->assertSame('NEW', Push::ensure($this->prompt(), $jmap)['id']);
	}

	public function testEnsureLeavesARecentUnverifiedSubscriptionAlone()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id, 'created' => time()-60, 'checked' => time()-60, 'expires' => time()+86400*2]);
		$jmap = $this->jmap();
		$jmap->expects($this->never())->method($this->anything());

		$state = Push::ensure($this->prompt(), $jmap);

		$this->assertSame('S1', $state['id']);
		$this->assertArrayNotHasKey('verified', $state);
	}

	public function testEnsureCreatesASubscriptionAgainWhichTheServerNeverVerified()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'OLD', 'acc_id' => $this->acc_id, 'created' => time()-Push::VERIFY_TIMEOUT-60,
			'checked' => time()-60, 'expires' => time()+86400*2, 'url_hash' => sha1(Push::url(self::PROMPT_ID))]);
		$jmap = $this->jmap();
		$jmap->method('getPushSubscriptions')->willReturn(['list' => [[
			'id' => 'OLD', 'deviceClientId' => Push::deviceClientId(self::PROMPT_ID), 'expires' => $this->utc('+2 days'),
		]]]);
		$jmap->expects($this->once())->method('destroyPushSubscription')->with('OLD');
		$jmap->expects($this->once())->method('createPushSubscription')->willReturn(['id' => 'NEW', 'expires' => $this->utc('+2 days')]);

		$state = Push::ensure($this->prompt(), $jmap);

		$this->assertSame('NEW', $state['id']);
		$this->assertEqualsWithDelta(time(), $state['created'], 5);
		$this->assertArrayNotHasKey('verified', $state);
	}

	public function testEnsureNeverThrowsAndRecordsTheErrorForTheUi()
	{
		$jmap = $this->createStub(Api\Mail\Jmap\Http::class);	// a stub: nothing to verify on it
		$jmap->method('getPushSubscriptions')->willThrowException(new \Exception('push not supported'));

		$state = Push::ensure($this->prompt(), $jmap);

		$this->assertSame('push not supported', $state['error']);
		$this->assertSame($this->acc_id, $state['acc_id']);
		$this->assertStringContainsString('push not supported', Jobs::status(self::PROMPT_ID)['mail_push']);

		// and it is not tried again on every poll, but after the interval
		$jmap2 = $this->jmap();
		$jmap2->expects($this->never())->method($this->anything());
		$this->assertSame($state['error'], Push::ensure($this->prompt(), $jmap2)['error'] ?? null, 'recent failure: no new attempt');
	}

	public function testEnsureTriesAgainAfterAFailureOnceTheIntervalPassed()
	{
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['acc_id' => $this->acc_id, 'checked' => time()-Push::CHECK_INTERVAL-10, 'error' => 'old problem']);
		$jmap = $this->jmap();
		$jmap->method('getPushSubscriptions')->willReturn(['list' => []]);
		$jmap->expects($this->once())->method('createPushSubscription')->willReturn(['id' => 'S2', 'expires' => $this->utc('+2 days')]);

		$state = Push::ensure($this->prompt(), $jmap);

		$this->assertSame('S2', $state['id']);
		$this->assertArrayNotHasKey('error', $state, 'a successful retry clears the error');
	}

	public function testUnsubscribeNeverThrowsAndForgetsTheState()
	{
		// account is not reachable: best effort only
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id, 'expires' => time()+3600]);
		Push::unsubscribe(self::PROMPT_ID);
		$this->assertNull(TriggerState::get(self::PROMPT_ID, Push::KEY));

		Push::unsubscribe(self::PROMPT_ID);	// nothing subscribed: no error
		$this->assertNull(TriggerState::get(self::PROMPT_ID, Push::KEY));
	}

	public function testCancellingTheJobUnsubscribesFromPush()
	{
		Jobs::sync($this->prompt());
		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id, 'expires' => time()+3600]);

		Jobs::sync($this->prompt() + ['disabled' => 1]);

		$this->assertNull(TriggerState::get(self::PROMPT_ID, Push::KEY), 'push state must be forgotten with the job');
	}

	public function testStatusDistinguishesVerifiedUnverifiedAndFailed()
	{
		$this->assertSame('', Jobs::status(self::PROMPT_ID)['mail_push']);

		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id, 'expires' => time()+3600]);
		$unverified = Jobs::status(self::PROMPT_ID)['mail_push'];
		$this->assertNotSame('', $unverified);

		TriggerState::set(self::PROMPT_ID, Push::KEY, ['id' => 'S1', 'acc_id' => $this->acc_id, 'expires' => time()+3600, 'verified' => time()]);
		$active = Jobs::status(self::PROMPT_ID)['mail_push'];
		$this->assertNotSame($unverified, $active, 'a verified subscription must be shown different from an unverified one');
		$this->assertStringNotContainsString('Not available', $active);

		TriggerState::set(self::PROMPT_ID, Push::KEY, ['acc_id' => $this->acc_id, 'error' => 'no https']);
		$this->assertStringContainsString('no https', Jobs::status(self::PROMPT_ID)['mail_push']);
	}
}
