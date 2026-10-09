<?php
/**
 * Tests for the poller of the AiTools "new mail" trigger, with a fake mail source and prompt processor
 *
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

require_once realpath(__DIR__.'/../../api/tests/AppTest.php');

use EGroupware\Api;
use EGroupware\AiTools\TriggerState;

/**
 * Scriptable mail source
 */
class FakeSource implements Source
{
	/** @var array[] lists of mail-ids returned by consecutive detect() calls */
	public array $batches = [];
	public array $emails = [];
	/** @var int[] mail-id => number of fetch() calls which fail */
	public array $fetch_failures = [];
	public ?\Throwable $detect_exception = null;
	public int $detect_calls = 0;
	public array $fetched = [];

	public function init() : array
	{
		return ['type' => 'fake', 'n' => 0];
	}

	public function detect(array &$watermark) : array
	{
		++$this->detect_calls;
		if ($this->detect_exception) throw $this->detect_exception;
		$watermark['n'] = ($watermark['n'] ?? 0)+1;
		return array_map(static fn($id) => ['id' => (string)$id], array_shift($this->batches) ?? []);
	}

	public function fetch(array $ref) : array
	{
		$this->fetched[] = $ref['id'];
		if (($this->fetch_failures[$ref['id']] ?? 0) > 0)
		{
			--$this->fetch_failures[$ref['id']];
			throw new \Exception("fetch of $ref[id] failed");
		}
		return $this->emails[$ref['id']] ?? ['subject' => 'Mail '.$ref['id'], 'preview' => 'Body '.$ref['id']];
	}
}

class MailTriggerPollerTest extends \EGroupware\Api\AppTest
{
	/** a prompt_id no real prompt will ever have */
	const PROMPT_ID = 2000000010;

	protected FakeSource $source;
	/** @var array[] payloads the fake processor got */
	protected array $processed = [];
	protected ?\Throwable $processor_exception_for = null;
	protected array $failing_subjects = [];
	protected int $acc_id;
	protected $apps_before;
	protected $admin_before;

	protected function setUp() : void
	{
		parent::setUp();
		$this->apps_before = $GLOBALS['egw_info']['user']['apps'];
		$GLOBALS['egw_info']['user']['apps']['aitools'] = $GLOBALS['egw_info']['user']['apps']['admin'] = ['enabled' => 1, 'status' => 1];
		$this->acc_id = Accounts::create([
			'acc_name' => 'MailTriggerPollerTest '.uniqid(), 'acc_imap_host' => 'http://stalwart.invalid:8080',
			'acc_imap_username' => 'trigger@example.org', 'acc_imap_password' => 'secret',
		]);
		TriggerState::deleteAll(self::PROMPT_ID);
		$this->source = new FakeSource();
		$this->processed = [];
		$this->failing_subjects = [];
	}

	protected function tearDown() : void
	{
		TriggerState::deleteAll(self::PROMPT_ID);
		Api\Mail\Account::delete($this->acc_id);
		$GLOBALS['egw_info']['user']['apps'] = $this->apps_before;
		parent::tearDown();
	}

	protected function prompt(array $extra=[]) : array
	{
		return $extra + [
			'id' => self::PROMPT_ID, 'name' => 'poller_test', 'text' => 'test', 'triggers' => ['mail'],
			'mail_acc_id' => $this->acc_id, 'mail_run_as' => (int)$GLOBALS['egw_info']['user']['account_id'],
		];
	}

	protected function poller() : Poller
	{
		return new Poller(fn() => $this->source, function(array $prompt, array $payload) {
			$this->processed[] = $payload;
			if (in_array($payload['data']['subject'], $this->failing_subjects, true))
			{
				throw new \Exception('LLM failed for '.$payload['data']['subject']);
			}
			return ['content' => 'ok'];
		});
	}

	/** run once to initialise the watermark */
	protected function initialised(Poller $poller) : void
	{
		$summary = $poller->run($this->prompt());
		$this->assertTrue($summary['initialised'], 'first run must only initialise');
		$this->assertSame([], $this->processed, 'first run must not process anything');
	}

	protected function subjects() : array
	{
		return array_map(static fn($p) => $p['data']['subject'], $this->processed);
	}

	public function testFirstRunOnlyInitialises()
	{
		$this->source->batches = [[1, 2, 3]];	// would be "new" - but must not even be asked for
		$poller = $this->poller();
		$this->initialised($poller);

		$this->assertSame(0, $this->source->detect_calls);
		$wm = TriggerState::get(self::PROMPT_ID, Poller::KEY_WATERMARK);
		$this->assertSame('fake', $wm['type']);
		$this->assertSame($this->acc_id, $wm['acc_id']);
		$this->assertSame('INBOX', $wm['folder']);
	}

	public function testEveryNewMailIsProcessedExactlyOnce()
	{
		$poller = $this->poller();
		$this->initialised($poller);

		$this->source->batches = [[11, 12], [], [13]];
		$summary = $poller->run($this->prompt());
		$this->assertSame(2, $summary['detected']);
		$this->assertSame(2, $summary['processed']);
		$this->assertSame(['Mail 11', 'Mail 12'], $this->subjects(), 'oldest first');

		$poller->run($this->prompt());	// nothing new
		$this->assertSame(['Mail 11', 'Mail 12'], $this->subjects(), 'already processed mails must not be processed again');

		$poller->run($this->prompt());
		$this->assertSame(['Mail 11', 'Mail 12', 'Mail 13'], $this->subjects());
		$this->assertSame([], TriggerState::get(self::PROMPT_ID, Poller::KEY_PENDING));
	}

	public function testPayloadAndPromptGetPassedToProcessor()
	{
		$poller = $this->poller();
		$this->initialised($poller);
		$this->source->batches = [[5]];
		$this->source->emails[5] = ['subject' => 'Invoice', 'from' => [['name' => 'Bob', 'email' => 'bob@example.org']], 'preview' => 'Hi'];

		$poller->run($this->prompt(['mail_folder' => '']));

		$this->assertSame('mail', $this->processed[0]['app']);
		$this->assertSame('add', $this->processed[0]['type']);
		$this->assertSame('5', $this->processed[0]['data']['id']);
		$this->assertSame($this->acc_id, $this->processed[0]['data']['acc_id']);
		$this->assertSame([['name' => 'Bob', 'email' => 'bob@example.org']], $this->processed[0]['data']['from']);
	}

	public function testBudgetLimitsMailsPerRunAndKeepsTheRestQueued()
	{
		$poller = $this->poller();
		$this->initialised($poller);
		$this->source->batches = [[1, 2, 3, 4, 5]];

		$summary = $poller->run($this->prompt());
		$this->assertSame(Poller::MAX_MAILS, $summary['processed']);
		$this->assertSame(['Mail 1', 'Mail 2', 'Mail 3'], $this->subjects());
		$this->assertCount(2, TriggerState::get(self::PROMPT_ID, Poller::KEY_PENDING));

		$poller->run($this->prompt());
		$this->assertSame(['Mail 1', 'Mail 2', 'Mail 3', 'Mail 4', 'Mail 5'], $this->subjects());
	}

	public function testFailingPromptIsNotRetriedButLogged()
	{
		$poller = $this->poller();
		$this->initialised($poller);
		$this->source->batches = [[1, 2, 3]];
		$this->failing_subjects = ['Mail 2'];

		$poller->run($this->prompt());
		$poller->run($this->prompt());
		$poller->run($this->prompt());

		$this->assertSame(['Mail 1', 'Mail 2', 'Mail 3'], $this->subjects(), 'Mail 2 must be run once only, Mail 3 must still be processed');
		$log = TriggerState::get(self::PROMPT_ID, Poller::KEY_LOG);
		$this->assertSame(['ok', 'failed', 'ok'], array_column($log, 'status'));
		$this->assertSame('Mail 2', $log[1]['subject']);
		$this->assertStringContainsString('LLM failed for Mail 2', $log[1]['error']);
		$this->assertSame([], TriggerState::get(self::PROMPT_ID, Poller::KEY_PENDING));
	}

	public function testFetchIsRetriedThenGivenUpWithoutBlockingTheRest()
	{
		$poller = $this->poller();
		$this->initialised($poller);
		$this->source->batches = [[1, 2]];
		$this->source->fetch_failures = [1 => 99];

		for($run = 1; $run < Poller::MAX_FETCH_ATTEMPTS; ++$run)
		{
			$poller->run($this->prompt());
			$this->assertSame([], $this->processed, "run $run: failed fetch keeps order, nothing processed");
			$this->assertSame($run, TriggerState::get(self::PROMPT_ID, Poller::KEY_PENDING)[0]['attempts']);
		}
		$poller->run($this->prompt());	// last attempt: give up on mail 1, go on with mail 2
		$this->assertSame(['Mail 2'], $this->subjects());
		$statuses = array_column(TriggerState::get(self::PROMPT_ID, Poller::KEY_LOG), 'status');
		$this->assertSame(['error', 'error', 'failed', 'ok'], $statuses);
	}

	public function testDetectionErrorIsLoggedAndKeepsStateAndReleasesLock()
	{
		$poller = $this->poller();
		$this->initialised($poller);
		$wm = TriggerState::get(self::PROMPT_ID, Poller::KEY_WATERMARK);

		$this->source->detect_exception = new \Exception('server down');
		$summary = $poller->run($this->prompt());

		$this->assertSame('server down', $summary['error']);
		$this->assertSame($wm, TriggerState::get(self::PROMPT_ID, Poller::KEY_WATERMARK), 'watermark must not change on error');
		$this->assertNull(TriggerState::get(self::PROMPT_ID, Poller::KEY_LOCK), 'lock must be released');
		$this->assertSame('error', TriggerState::get(self::PROMPT_ID, Poller::KEY_LOG)[0]['status']);

		// and works again afterwards
		$this->source->detect_exception = null;
		$this->source->batches = [[7]];
		$poller->run($this->prompt());
		$this->assertSame(['Mail 7'], $this->subjects());
	}

	public function testLockedPromptIsSkippedAndStaleLockTakenOver()
	{
		$poller = $this->poller();
		$this->initialised($poller);
		$this->source->batches = [[1]];

		$this->assertTrue(TriggerState::claim(self::PROMPT_ID, Poller::KEY_LOCK, ['pid' => 1]));
		$summary = $poller->run($this->prompt());
		$this->assertSame('locked', $summary['skipped']);
		$this->assertSame(0, $this->source->detect_calls);
		$this->assertNotNull(TriggerState::get(self::PROMPT_ID, Poller::KEY_LOCK), 'a foreign lock must stay');

		// make the lock stale
		$GLOBALS['egw']->db->query('UPDATE '.TriggerState::TABLE.' SET state_modified='.$GLOBALS['egw']->db->from_unixtime(time()-Poller::LOCK_STALE-60).
			' WHERE prompt_id='.self::PROMPT_ID." AND state_key='".Poller::KEY_LOCK."'", __LINE__, __FILE__);
		$summary = $poller->run($this->prompt());
		$this->assertNull($summary['skipped']);
		$this->assertSame(['Mail 1'], $this->subjects());
		$this->assertNull(TriggerState::get(self::PROMPT_ID, Poller::KEY_LOCK));
	}

	public function testChangingAccountOrFolderStartsFromNowAgain()
	{
		$poller = $this->poller();
		$this->initialised($poller);
		$this->source->batches = [[1, 2, 3, 4, 5]];
		$poller->run($this->prompt());	// 3 processed, 2 queued
		$this->processed = [];

		$summary = $poller->run($this->prompt(['mail_folder' => 'Projects']));

		$this->assertTrue($summary['initialised']);
		$this->assertSame([], TriggerState::get(self::PROMPT_ID, Poller::KEY_PENDING), 'queue of the old folder must be dropped');
		$this->assertSame('Projects', TriggerState::get(self::PROMPT_ID, Poller::KEY_WATERMARK)['folder']);
		$this->assertSame([], $this->processed);
	}

	public function testNotRunnablePrompts()
	{
		$poller = $this->poller();
		$user = (int)$GLOBALS['egw_info']['user']['account_id'];
		$other_account = Api\Mail\Account::write([
			'acc_id' => 0, 'acc_name' => 'MailTriggerPollerTest personal', 'acc_imap_type' => 'EGroupware\\Api\\Mail\\Imap',
			'acc_imap_host' => 'imap.invalid', 'acc_imap_username' => 'u', 'acc_imap_password' => 'p',
			'account_id' => [$user], 'ident_email' => 'u@example.org', 'ident_realname' => 'U', 'ident_name' => 'U',
		])['acc_id'];
		try {
			foreach([
				'disabled'      => [['disabled' => 1], 'disabled'],
				'no trigger'    => [['triggers' => ['add']], 'no mail trigger'],
				'no account'    => [['mail_acc_id' => null], 'valid'],
				'user account'  => [['mail_acc_id' => $other_account], 'valid'],
				'other run-as'  => [['mail_run_as' => $user+1], 'service user'],
				'acl'           => [['account_id' => [$user+1]], 'not allowed'],
			] as $what => [$extra, $reason])
			{
				$summary = $poller->run($this->prompt($extra));
				$this->assertStringContainsString($reason, (string)$summary['skipped'], $what);
			}
			unset($GLOBALS['egw_info']['user']['apps']['aitools']);
			$this->assertStringContainsString('no access', $poller->run($this->prompt())['skipped']);

			$this->assertNull(TriggerState::get(self::PROMPT_ID, Poller::KEY_WATERMARK), 'a not runnable prompt must not create any state');
			$this->assertSame(0, $this->source->detect_calls);
		}
		finally {
			Api\Mail\Account::delete($other_account);
		}
	}

	public function testLogKeepsOnlyTheLastEntries()
	{
		$poller = $this->poller();
		$this->initialised($poller);
		$this->source->batches = [range(1, Poller::LOG_ENTRIES+5)];
		for($i = 0; $i < 10; ++$i) $poller->run($this->prompt());

		$log = TriggerState::get(self::PROMPT_ID, Poller::KEY_LOG);
		$this->assertCount(Poller::LOG_ENTRIES, $log);
		$this->assertSame('Mail '.(Poller::LOG_ENTRIES+5), end($log)['subject']);
	}

	public function testQueueOverflowDropsTheOldestMails()
	{
		$poller = $this->poller();
		$this->initialised($poller);
		$this->source->batches = [range(1, Poller::MAX_PENDING+10)];
		$poller->run($this->prompt());

		$this->assertSame(['Mail 11', 'Mail 12', 'Mail 13'], $this->subjects(), 'the 10 oldest were dropped');
		$this->assertCount(Poller::MAX_PENDING-Poller::MAX_MAILS, TriggerState::get(self::PROMPT_ID, Poller::KEY_PENDING));
		$this->assertStringContainsString('overflow', TriggerState::get(self::PROMPT_ID, Poller::KEY_LOG)[0]['error']);
	}

	public function testPayloadFromTextHtmlAndPreview()
	{
		$ref = ['id' => 'x1'];
		$payload = Poller::payload([
			'subject' => 'S', 'messageId' => ['<a@b>'], 'keywords' => ['$seen' => true], 'hasAttachment' => true,
			'from' => [['name' => 'A', 'email' => 'a@example.org']], 'to' => [['email' => 't@example.org']],
			'textBody' => [['partId' => '1', 'type' => 'text/plain'], ['partId' => '2', 'type' => 'text/plain']],
			'bodyValues' => ['1' => ['value' => "Hello\n"], '2' => ['value' => 'World']],
		], $ref, 7, 'INBOX')['data'];
		$this->assertSame('<a@b>', $payload['messageId']);
		$this->assertSame("Hello\nWorld", $payload['body']);
		$this->assertFalse($payload['unseen']);
		$this->assertTrue($payload['hasAttachment']);
		$this->assertSame([['email' => 't@example.org']], $payload['to']);
		$this->assertArrayNotHasKey('cc', $payload, 'empty values are left out');

		$html = Poller::payload(['textBody' => [['partId' => '1', 'type' => 'text/html']], 'bodyValues' => ['1' => ['value' =>
			'<style>p{}</style><p>Hi &amp; bye</p><p>Line<br>two</p>']]], $ref, 7, 'INBOX')['data'];
		$this->assertSame("Hi & bye\nLine\ntwo", $html['body']);

		$preview = Poller::payload(['subject' => 'S', 'preview' => 'Just a preview'], $ref, 7, 'INBOX')['data'];
		$this->assertSame('Just a preview', $preview['body']);
		$this->assertTrue($preview['unseen']);

		$long = Poller::payload(['textBody' => [['partId' => '1']], 'bodyValues' => ['1' => ['value' => str_repeat('ä', Poller::MAX_BODY+50)]]], $ref, 7, 'INBOX')['data'];
		$this->assertSame(Poller::MAX_BODY, mb_strlen($long['body']));
	}
}
