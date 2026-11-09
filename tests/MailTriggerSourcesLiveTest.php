<?php
/**
 * Live tests of the mail sources of the AiTools "new mail" trigger against a real Stalwart mail server
 * (the development setup: container "stalwart-mail", its admin principal's own mailbox).
 * Skipped if that server is not reachable.
 *
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

require_once realpath(__DIR__.'/../../api/tests/AppTest.php');

use EGroupware\Api;

class MailTriggerSourcesLiveTest extends \EGroupware\Api\AppTest
{
	const HOST = 'stalwart-mail';

	protected array $acc_ids = [];
	protected ?Api\Mail\Jmap\Http $jmap = null;
	protected string $user;
	protected string $password;
	protected $apps_before;

	protected function setUp() : void
	{
		parent::setUp();
		if (!($s = @fsockopen(self::HOST, 8080, $errno, $errstr, 2)))
		{
			$this->markTestSkipped('No local Stalwart ('.self::HOST.') available');
		}
		fclose($s);
		try {
			// the admin principal of the development account #1 has a real mailbox, we can log into and deliver to
			$admin = Api\Mail\Account::read(1)->imapServer(true);
			[, $this->user] = explode('%', $admin->acc_imap_admin_username)+[1 => null];
			$this->password = (string)$admin->acc_imap_admin_password;
		}
		catch (\Throwable $e) {
			$this->markTestSkipped('Development account #1 not available: '.$e->getMessage());
		}
		if (!$this->user || !$this->password || $this->password === Api\Mail\Credentials::UNAVAILABLE)
		{
			$this->markTestSkipped('No admin credentials of development account #1');
		}
		$this->apps_before = $GLOBALS['egw_info']['user']['apps'];
		$GLOBALS['egw_info']['user']['apps']['admin'] = ['enabled' => 1, 'status' => 1];
	}

	protected function tearDown() : void
	{
		if ($this->jmap)
		{
			try {
				$ids = $this->jmap->call('Email/query', ['accountId' => $this->jmap->accountId, 'filter' => ['subject' => 'LIVETEST']])['ids'] ?? [];
				if ($ids) $this->jmap->call('Email/set', ['accountId' => $this->jmap->accountId, 'destroy' => $ids]);
				// push subscriptions of test prompts (ids from 2000000000) of an interrupted run
				$leftover = array_column(array_filter($this->jmap->getPushSubscriptions()['list'] ?? [], static fn($sub) =>
					preg_match('/^egw-aitools-.*-(\d+)$/', $sub['deviceClientId'] ?? '', $m) && (int)$m[1] >= 2000000000), 'id');
				foreach($leftover as $sub_id) $this->jmap->destroyPushSubscription($sub_id);
				$boxes = $this->jmap->call('Mailbox/get', ['accountId' => $this->jmap->accountId, 'ids' => null, 'properties' => ['name']])['list'] ?? [];
				$del = array_column(array_filter($boxes, static fn($b) => str_starts_with($b['name'], 'LIVETEST')), 'id');
				if ($del) $this->jmap->call('Mailbox/set', ['accountId' => $this->jmap->accountId, 'destroy' => $del, 'onDestroyRemoveEmails' => true]);
			}
			catch (\Throwable $e) {
				error_log(__METHOD__.'() cleanup failed: '.$e->getMessage());
			}
		}
		foreach($this->acc_ids as $acc_id)
		{
			Api\Mail\Account::delete($acc_id);
		}
		if ($this->apps_before) $GLOBALS['egw_info']['user']['apps'] = $this->apps_before;
		parent::tearDown();
	}

	/**
	 * Create a trigger account for the test mailbox
	 *
	 * @param string $type "jmap" or "imap"
	 * @return Api\Mail\Account
	 */
	protected function account(string $type) : Api\Mail\Account
	{
		$this->acc_ids[] = $acc_id = Accounts::create($type === 'jmap' ? [
			'acc_name' => 'LIVETEST jmap', 'acc_imap_type' => 'Imap\\Stalwart', 'acc_imap_host' => 'http://'.self::HOST.':8080',
			'acc_imap_username' => $this->user, 'acc_imap_password' => $this->password,
		] : [
			'acc_name' => 'LIVETEST imap', 'acc_imap_type' => 'Imap', 'acc_imap_host' => self::HOST, 'acc_imap_port' => 993,
			'acc_imap_ssl' => Api\Mail\Account::SSL_SSL, 'acc_imap_username' => $this->user, 'acc_imap_password' => $this->password,
		]);
		$account = Accounts::read($acc_id);
		// a JMAP client for preparing and cleaning up the mailbox, whatever type is tested
		if (!$this->jmap)
		{
			$this->jmap = ($type === 'jmap' ? $account : $this->account('jmap'))->imapServer()->jmapClient();
		}
		return $account;
	}

	/**
	 * Add a mail to the INBOX like a delivery would (JMAP Email/import: no SMTP rate-limit, same Email/changes and IMAP UID effect)
	 *
	 * @param string $subject
	 * @param string $body
	 * @return string message-id without angle brackets
	 */
	protected function deliver(string $subject, string $body='Hello trigger.') : string
	{
		$mid = 'livetest-'.uniqid().'@example.org';
		$raw = "From: Live Test <livetest@example.org>\r\nTo: $this->user\r\nSubject: $subject\r\nMessage-ID: <$mid>\r\n".
			"Date: ".date('r')."\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n";
		$this->jmap->emailImport($this->jmap->uploadBlob($raw), 'INBOX');

		return $mid;
	}

	/**
	 * Wait until $callback returns a non-empty result
	 */
	protected function waitFor(callable $callback, int $seconds=10) : array
	{
		for($end = time()+$seconds; time() <= $end; usleep(300000))
		{
			if (($result = $callback())) return $result;
		}
		return [];
	}

	public function testJmapDetectsNewMailInFolderAndFetchesIt()
	{
		$source = new JmapSource($this->account('jmap'), 'INBOX');
		$wm = $source->init();
		$this->assertSame('jmap', $wm['type']);
		$this->assertSame([], $source->detect($wm), 'nothing new right after init()');

		$mid = $this->deliver('LIVETEST jmap new mail', "Hello ünïcode trigger.\nSecond line");

		$refs = $this->waitFor(static function() use ($source, &$wm) { return $source->detect($wm); });
		$this->assertCount(1, $refs);
		$this->assertSame([], $source->detect($wm), 'the mail must be reported once');

		$email = $source->fetch($refs[0]);
		$this->assertSame('LIVETEST jmap new mail', $email['subject']);
		$payload = Poller::payload($email, $refs[0], 1, 'INBOX')['data'];
		$this->assertSame("Hello ünïcode trigger.\nSecond line", $payload['body']);
		$this->assertSame($mid, $payload['messageId'], 'message-id without the angle brackets');
		$this->assertSame('livetest@example.org', $payload['from'][0]['email']);
		$this->assertTrue($payload['unseen']);
	}

	public function testJmapOnlyUnseenSkipsSeenMails()
	{
		$account = $this->account('jmap');
		$source = new JmapSource($account, 'INBOX', true);
		$wm = $source->init();
		$this->deliver('LIVETEST jmap seen');
		$probe = new JmapSource($account, 'INBOX');
		$probe_wm = $wm;
		$refs = $this->waitFor(static function() use ($probe, &$probe_wm) { return $probe->detect($probe_wm); });
		$this->assertCount(1, $refs, 'precondition: mail arrived');
		$this->jmap->call('Email/set', ['accountId' => $this->jmap->accountId, 'update' => [$refs[0]['id'] => ['keywords/$seen' => true]]]);

		$this->assertSame([], $source->detect($wm), 'a mail which was delivered already seen is not new for an only-unseen trigger');
	}

	public function testJmapMovedMailIsNotNewButMailDeliveredToTheFolderIs()
	{
		$source = new JmapSource($this->account('jmap'), 'INBOX');
		$wm = $source->init();
		$this->deliver('LIVETEST jmap moved');
		$refs = $this->waitFor(static function() use ($source, &$wm) { return $source->detect($wm); });
		$this->assertCount(1, $refs);

		// create a folder and watch that, then move the mail into it
		$mailbox = $this->jmap->call('Mailbox/set', ['accountId' => $this->jmap->accountId,
			'create' => ['n' => ['name' => 'LIVETEST folder', 'parentId' => null]]])['created']['n']['id'];
		$folder_source = new JmapSource($this->account('jmap'), 'LIVETEST folder');
		$folder_wm = $folder_source->init();
		$this->jmap->call('Email/set', ['accountId' => $this->jmap->accountId,
			'update' => [$refs[0]['id'] => ['mailboxIds' => [$mailbox => true]]]]);

		$this->assertSame([], $folder_source->detect($folder_wm), 'a mail moved into the folder is not new');
		$this->assertSame([], $source->detect($wm), 'the INBOX has no new mail either');
	}

	public function testJmapUnknownStateResetsTheWatermarkInsteadOfProcessingEverything()
	{
		$source = new JmapSource($this->account('jmap'), 'INBOX');
		$wm = $source->init();
		$wm['email_state'] = 'bogus-state';

		$this->assertSame([], $source->detect($wm));
		$this->assertNotSame('bogus-state', $wm['email_state'], 'watermark must be re-initialised');
		$this->assertSame([], $source->detect($wm));
	}

	public function testJmapUnknownFolderIsReported()
	{
		$this->expectException(Api\Exception\NotFound::class);
		(new JmapSource($this->account('jmap'), 'LIVETEST does/not/exist'))->init();
	}

	public function testImapDetectsNewMailByUidAndFetchesIt()
	{
		$source = new ImapSource($this->account('imap'), 'INBOX');
		$wm = $source->init();
		$this->assertSame('imap', $wm['type']);
		$this->assertGreaterThan(0, $wm['uidvalidity']);
		$this->assertSame([], $source->detect($wm));

		$mid = $this->deliver('LIVETEST imap new mail', 'Hello imap trigger.');

		$refs = $this->waitFor(static function() use ($source, &$wm) { return $source->detect($wm); });
		$this->assertCount(1, $refs);
		$this->assertSame($wm['last_uid'], (int)$refs[0]['id']);
		$this->assertSame([], $source->detect($wm), 'the mail must be reported once');

		$email = $source->fetch($refs[0]);
		$payload = Poller::payload($email, $refs[0], 1, 'INBOX')['data'];
		$this->assertSame('LIVETEST imap new mail', $payload['subject']);
		$this->assertStringContainsString('Hello imap trigger.', $payload['body']);
		$this->assertSame('livetest@example.org', $payload['from'][0]['email']);
	}

	public function testImapChangedUidValidityResetsTheWatermark()
	{
		$source = new ImapSource($this->account('imap'), 'INBOX');
		$wm = $source->init();
		$wm['uidvalidity'] = 1;
		$wm['last_uid'] = 0;

		$this->assertSame([], $source->detect($wm), 'a folder with a new UIDVALIDITY must not be processed from the start');
		$this->assertGreaterThan(1, $wm['uidvalidity']);
	}

	public function testImapOnlyUnseenAndAlreadyReadMails()
	{
		$account = $this->account('imap');
		$all = new ImapSource($account, 'INBOX');
		$unseen = new ImapSource($account, 'INBOX', true);
		$wm_all = $wm_unseen = $all->init();
		$this->deliver('LIVETEST imap flagged');
		$refs = $this->waitFor(static function() use ($all, &$wm_all) { return $all->detect($wm_all); });
		$this->assertCount(1, $refs);

		// read it before the unseen-only source looks at it
		$this->jmap->call('Email/set', ['accountId' => $this->jmap->accountId, 'update' => [
			$this->waitFor(fn() => $this->jmap->call('Email/query', ['accountId' => $this->jmap->accountId, 'filter' => ['subject' => 'LIVETEST imap flagged']])['ids'] ?? [])[0] =>
				['keywords/$seen' => true]]]);
		$this->assertSame([], $unseen->detect($wm_unseen), 'a mail read in the meantime is not new for an only-unseen trigger');
		$this->assertSame($wm_all['last_uid'], $wm_unseen['last_uid'], 'but the watermark moves on');
	}

	public function testDialogCreatesAndTestsAJmapAccount()
	{
		$count = count(Accounts::search());
		$acc_id = Ui::createAndTest(['name' => 'LIVETEST dialog jmap', 'type' => 'jmap', 'host' => 'http://'.self::HOST.':8080',
			'username' => $this->user, 'password' => $this->password]);
		$this->acc_ids[] = $acc_id;

		$this->assertTrue(Accounts::isTriggerAccount($acc_id));
		$this->assertCount($count+1, Accounts::search());
		$this->assertInstanceOf(Api\Mail\Imap\Jmap::class, Accounts::read($acc_id)->imapServer());
	}

	public function testDialogCreatesAndTestsAnImapAccount()
	{
		$acc_id = Ui::createAndTest(['name' => 'LIVETEST dialog imap', 'type' => 'imap', 'host' => self::HOST, 'port' => 993,
			'ssl' => Api\Mail\Account::SSL_TLS, 'username' => $this->user, 'password' => $this->password]);
		$this->acc_ids[] = $acc_id;

		$this->assertTrue(Accounts::isTriggerAccount($acc_id));
		$server = Accounts::read($acc_id)->imapServer();
		$this->assertNotInstanceOf(Api\Mail\Imap\Jmap::class, $server, 'a plain IMAP account');
		$this->assertNotFalse($server->getMailboxCounters('INBOX'));
	}

	public function testDialogDeletesTheAccountAgainIfLoginFails()
	{
		$before = array_keys(Accounts::search());

		foreach(['jmap' => ['host' => 'http://'.self::HOST.':8080'], 'imap' => ['host' => self::HOST, 'port' => 993]] as $type => $extra)
		{
			try {
				Ui::createAndTest($extra + ['name' => 'LIVETEST dialog wrong password', 'type' => $type,
					'username' => $this->user, 'password' => 'definitely-wrong']);
				$this->fail("$type: a wrong password must be rejected");
			}
			catch (\Throwable $e) {
				$this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
			}
			$this->assertSame($before, array_keys(Accounts::search()), "$type: the account must be deleted again");
		}
	}

	/**
	 * Opt-in (MAILTRIGGER_LIVE_PUSH=1): the JMAP server has to reach EGroupware via https (the hostname set in setup),
	 * and Stalwart limits verifying push subscriptions to about one per minute, so repeated runs fail.
	 */
	public function testPushStateChangeMakesThePollJobDue()
	{
		if (!getenv('MAILTRIGGER_LIVE_PUSH'))
		{
			$this->markTestSkipped('Set MAILTRIGGER_LIVE_PUSH=1 to test push against the local Stalwart, which needs to reach EGroupware by https');
		}
		$account = $this->account('jmap');
		$GLOBALS['egw_info']['user']['apps']['aitools'] = ['enabled' => 1, 'status' => 1];
		$prompt = ['id' => 2000000050, 'name' => 'live push', 'text' => 'test', 'triggers' => ['mail'],
			'mail_acc_id' => (int)$account->acc_id, 'mail_run_as' => (int)$GLOBALS['egw_info']['user']['account_id']];
		$async = new Api\Asyncservice();
		$job = static fn() => ($jobs = $async->read(Jobs::jobId(2000000050))) ? current($jobs) : null;
		Jobs::cancel(2000000050);
		try {
			Jobs::sync($prompt);
			$row = $job();
			$row['next'] = time()+3600;
			$async->write($row, true);

			$jmap = (new JmapSource($account, 'INBOX'))->jmapClient();
			$state = Push::ensure($prompt, $jmap, true);
			$this->assertArrayNotHasKey('error', $state, 'subscribing failed: '.json_encode($state));
			$this->assertNotEmpty($state['id']);

			$ours = array_values(array_filter($jmap->getPushSubscriptions()['list'], static fn($s) => $s['deviceClientId'] === Push::deviceClientId(2000000050)));
			$this->assertCount(1, $ours, 'the subscription must exist at the server');
			$this->assertSame($state['id'], $ours[0]['id']);

			// the server calls push.php to verify the subscription, which answers and confirms it to the server
			$verified = $this->waitFor(static fn() => ($v = \EGroupware\AiTools\TriggerState::get(2000000050, Push::KEY)['verified'] ?? null) ? [$v] : [], 30);
			$this->assertNotEmpty($verified, 'the server did not verify the subscription, it needs to call '.Push::url(2000000050).' (and limits verifications to ~1 per minute)');

			$this->deliver('LIVETEST push');
			$due = $this->waitFor(static fn() => ($row = $job()) && (int)$row['next'] <= time() ? [$row] : [], 90);
			$this->assertNotEmpty($due, 'the server did not call '.Push::url(2000000050).', or push.php did not make the job due');

			// ensure() is idempotent: still one subscription
			Push::ensure($prompt, $jmap, true);
			$this->assertCount(1, array_filter($jmap->getPushSubscriptions()['list'], static fn($s) => $s['deviceClientId'] === Push::deviceClientId(2000000050)));
		}
		finally {
			Jobs::cancel(2000000050);	// also unsubscribes
			\EGroupware\AiTools\TriggerState::deleteAll(2000000050);
		}
		$this->assertCount(0, array_filter($jmap->getPushSubscriptions()['list'], static fn($s) => $s['deviceClientId'] === Push::deviceClientId(2000000050)),
			'cancelling the job must remove the subscription');
	}

	public function testPollerEndToEndWithJmapSource()
	{
		$account = $this->account('jmap');
		$user = (int)$GLOBALS['egw_info']['user']['account_id'];
		$GLOBALS['egw_info']['user']['apps']['aitools'] = ['enabled' => 1, 'status' => 1];
		$prompt = ['id' => 2000000020, 'name' => 'live', 'text' => 'test', 'triggers' => ['mail'],
			'mail_acc_id' => (int)$account->acc_id, 'mail_run_as' => $user];
		$processed = [];
		$poller = new Poller(null, static function(array $prompt, array $payload) use (&$processed) { $processed[] = $payload['data']['subject']; });
		\EGroupware\AiTools\TriggerState::deleteAll(2000000020);
		try {
			$this->assertTrue($poller->run($prompt)['initialised']);
			$this->deliver('LIVETEST e2e one');
			$this->deliver('LIVETEST e2e two');
			$this->waitFor(static function() use ($poller, $prompt, &$processed) {
				$poller->run($prompt);
				return count($processed) >= 2 ? $processed : [];
			});
			sort($processed);
			$this->assertSame(['LIVETEST e2e one', 'LIVETEST e2e two'], $processed);
			$poller->run($prompt);
			$this->assertCount(2, $processed, 'no mail twice');
		}
		finally {
			// the poller subscribes to push for a JMAP account
			Push::unsubscribe(2000000020);
			\EGroupware\AiTools\TriggerState::deleteAll(2000000020);
		}
	}
}
