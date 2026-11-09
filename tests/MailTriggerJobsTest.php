<?php
/**
 * Tests for the async job, validation and status of the AiTools "new mail" trigger of a prompt
 *
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

require_once realpath(__DIR__.'/../../api/tests/AppTest.php');

use EGroupware\Api;
use EGroupware\AiTools\Prompts;
use EGroupware\AiTools\TriggerState;

class MailTriggerJobsTest extends \EGroupware\Api\AppTest
{
	/** a prompt_id no real prompt will ever have */
	const PROMPT_ID = 2000000030;

	protected int $acc_id;
	protected int $user;
	protected array $prompt_ids = [];
	protected $apps_before;

	protected function setUp() : void
	{
		parent::setUp();
		$this->apps_before = $GLOBALS['egw_info']['user']['apps'];
		$GLOBALS['egw_info']['user']['apps']['aitools'] = $GLOBALS['egw_info']['user']['apps']['admin'] = ['enabled' => 1, 'status' => 1];
		$this->user = (int)$GLOBALS['egw_info']['user']['account_id'];
		$this->acc_id = Accounts::create([
			'acc_name' => 'MailTriggerJobsTest '.uniqid(), 'acc_imap_host' => 'http://stalwart.invalid:8080',
			'acc_imap_username' => 'trigger@example.org', 'acc_imap_password' => 'secret',
		]);
		Jobs::cancel(self::PROMPT_ID);
		TriggerState::deleteAll(self::PROMPT_ID);
	}

	protected function tearDown() : void
	{
		Jobs::cancel(self::PROMPT_ID);
		TriggerState::deleteAll(self::PROMPT_ID);
		$prompts = new Prompts();
		foreach($this->prompt_ids as $id)
		{
			$prompts->delete(['id' => $id]);
		}
		Api\Mail\Account::delete($this->acc_id);
		$GLOBALS['egw_info']['user']['apps'] = $this->apps_before;
		parent::tearDown();
	}

	protected function prompt(array $extra=[]) : array
	{
		return $extra + [
			'id' => self::PROMPT_ID, 'name' => 'jobs_test', 'text' => 'test', 'triggers' => ['mail'],
			'mail_acc_id' => $this->acc_id, 'mail_run_as' => $this->user,
		];
	}

	protected function job(int $prompt_id=self::PROMPT_ID) : ?array
	{
		return ($jobs = (new Api\Asyncservice())->read(Jobs::jobId($prompt_id))) ? current($jobs) : null;
	}

	public function testWanted()
	{
		$this->assertTrue(Jobs::wanted($this->prompt()));
		$this->assertTrue(Jobs::wanted($this->prompt(['triggers' => ['menu', 'mail']])));
		$this->assertFalse(Jobs::wanted($this->prompt(['disabled' => 1])));
		$this->assertFalse(Jobs::wanted($this->prompt(['triggers' => ['add']])));
		$this->assertFalse(Jobs::wanted($this->prompt(['triggers' => []])));
		$this->assertFalse(Jobs::wanted($this->prompt(['mail_acc_id' => null])));
		$this->assertFalse(Jobs::wanted($this->prompt(['mail_run_as' => ''])));
	}

	public function testSyncRegistersAJobRunningAsTheServiceUser()
	{
		$this->assertNull($this->job());

		Jobs::sync($this->prompt());

		$job = $this->job();
		$this->assertNotNull($job, 'job must be registered');
		$this->assertSame(Poller::class.'::poll', $job['method']);
		$this->assertSame(['prompt_id' => self::PROMPT_ID], $job['data']);
		$this->assertSame($this->user, (int)$job['account_id']);
		$this->assertSame(Jobs::TIMES, $job['times']);
		$this->assertGreaterThan(time()-1, (int)$job['next']);
		$this->assertLessThanOrEqual(time()+300, (int)$job['next'], 'must run within the next 5 minutes');
	}

	public function testSyncKeepsAnUnchangedJobAndItsNextRun()
	{
		Jobs::sync($this->prompt());
		$async = new Api\Asyncservice();
		$job = $this->job();
		$job['next'] = $next = time()+123;
		$async->write($job, true);

		Jobs::sync($this->prompt(['label' => 'something else changed']));

		$this->assertSame($next, (int)$this->job()['next'], 'an unchanged job must not be re-registered');
	}

	public function testSyncReplacesTheJobIfTheServiceUserChanges()
	{
		Jobs::sync($this->prompt());
		$other = $this->user+1;

		Jobs::sync($this->prompt(['mail_run_as' => $other]));

		$this->assertSame($other, (int)$this->job()['account_id']);
	}

	public function testSyncCancelsTheJobAndForgetsThePositionButKeepsTheLog()
	{
		Jobs::sync($this->prompt());
		TriggerState::set(self::PROMPT_ID, Poller::KEY_WATERMARK, ['type' => 'imap', 'last_uid' => 5]);
		TriggerState::set(self::PROMPT_ID, Poller::KEY_PENDING, [['id' => '6']]);
		TriggerState::set(self::PROMPT_ID, Poller::KEY_LOG, [['time' => time(), 'status' => 'ok']]);

		Jobs::sync($this->prompt(['disabled' => 1]));

		$this->assertNull($this->job(), 'disabling must cancel the job');
		$this->assertNull(TriggerState::get(self::PROMPT_ID, Poller::KEY_WATERMARK), 'on enabling again we must start from now, not process what arrived meanwhile');
		$this->assertNull(TriggerState::get(self::PROMPT_ID, Poller::KEY_PENDING));
		$this->assertNotNull(TriggerState::get(self::PROMPT_ID, Poller::KEY_LOG), 'the log is kept');
	}

	public function testSyncOfAPromptWithoutMailTriggerDoesNotTouchState()
	{
		TriggerState::set(self::PROMPT_ID, Poller::KEY_WATERMARK, ['type' => 'imap', 'last_uid' => 5]);

		Jobs::sync($this->prompt(['triggers' => ['add']]));

		$this->assertNull($this->job());
		$this->assertNotNull(TriggerState::get(self::PROMPT_ID, Poller::KEY_WATERMARK), 'only cancelling an existing job resets the state');
	}

	public function testSyncIgnoresPromptsWithoutId()
	{
		Jobs::sync($this->prompt(['id' => null]));
		$this->assertNull($this->job());
	}

	public function testCancel()
	{
		Jobs::sync($this->prompt());
		Jobs::cancel(self::PROMPT_ID);
		$this->assertNull($this->job());
		Jobs::cancel(self::PROMPT_ID);	// cancelling twice is no error
	}

	public function testValidate()
	{
		$this->assertSame([], Jobs::validate($this->prompt(['triggers' => ['add'], 'mail_acc_id' => null])), 'no mail trigger, nothing to check');
		$this->assertSame([], Jobs::validate($this->prompt()));

		$this->assertArrayHasKey('mail_acc_id', Jobs::validate($this->prompt(['mail_acc_id' => null])));
		$this->assertArrayHasKey('mail_acc_id', Jobs::validate($this->prompt(['mail_acc_id' => 1])), 'a normal mail account is not allowed');
		$this->assertArrayHasKey('mail_run_as', Jobs::validate($this->prompt(['mail_run_as' => null])));
		$this->assertArrayHasKey('mail_run_as', Jobs::validate($this->prompt(['mail_run_as' => 2000000000])), 'unknown user');
		$this->assertArrayHasKey('mail_run_as', Jobs::validate($this->prompt(['mail_run_as' => -1])), 'a group is no service user');

		unset($GLOBALS['egw_info']['user']['apps']['admin']);
		$this->assertArrayHasKey('triggers', Jobs::validate($this->prompt()), 'only admins may set it up');
	}

	public function testValidateRequiresAccessToTheApp()
	{
		$acl = new Api\Acl();
		foreach(Api\Accounts::getInstance()->search(['type' => 'accounts', 'num_rows' => 100, 'active' => true]) as $account_id => $account)
		{
			$id = is_array($account) ? ($account['account_id'] ?? $account_id) : $account_id;
			if ((int)$id > 0 && !array_key_exists('aitools', $acl->get_user_applications((int)$id)))
			{
				$this->assertSame('mail_run_as', array_key_first(Jobs::validate($this->prompt(['mail_run_as' => (int)$id]))));
				return;
			}
		}
		$this->markTestSkipped('All users have access to the AI Tools app');
	}

	public function testSavingAPromptRegistersUpdatesAndCancelsTheJob()
	{
		$prompts = new Prompts();
		$this->assertSame(0, $prompts->save($this->prompt(['id' => null, 'name' => 'jobs_test_'.uniqid(), 'label' => 'MailTriggerJobsTest'])));
		$id = $prompts->data['id'];
		$this->prompt_ids[] = $id;
		try {
			$this->assertNotNull($this->job($id), 'saving a prompt with mail trigger must register the job');
			$this->assertSame($this->user, (int)$this->job($id)['account_id']);

			$data = $prompts->read($id);
			$this->assertSame($this->acc_id, (int)$data['mail_acc_id'], 'settings must be stored with the prompt');
			$this->assertSame($this->user, (int)$data['mail_run_as']);

			(new Prompts())->save(['id' => $id, 'disabled' => 1] + $data);
			$this->assertNull($this->job($id), 'disabling the prompt must cancel the job');

			(new Prompts())->save(['id' => $id, 'disabled' => 0] + $data);
			$this->assertNotNull($this->job($id), 'enabling it again must register the job again');

			TriggerState::set($id, Poller::KEY_LOG, [['status' => 'ok']]);
			(new Prompts())->delete(['id' => $id]);
			$this->prompt_ids = array_diff($this->prompt_ids, [$id]);
			$this->assertNull($this->job($id), 'deleting the prompt must cancel the job');
			$this->assertNull(TriggerState::get($id, Poller::KEY_LOG), 'and delete its state');
		}
		finally {
			Jobs::cancel($id);
			TriggerState::deleteAll($id);
		}
	}

	public function testStatus()
	{
		$this->assertSame(['mail_last_run' => null, 'mail_queued' => 0, 'mail_log' => [], 'mail_push' => ''], Jobs::status(self::PROMPT_ID));

		TriggerState::set(self::PROMPT_ID, Poller::KEY_WATERMARK, ['type' => 'imap', 'last_run' => 1234567890]);
		TriggerState::set(self::PROMPT_ID, Poller::KEY_PENDING, [['id' => '1'], ['id' => '2']]);
		TriggerState::set(self::PROMPT_ID, Poller::KEY_LOG, [['status' => 'ok', 'subject' => 'old'], ['status' => 'failed', 'subject' => 'new', 'error' => 'x']]);

		$status = Jobs::status(self::PROMPT_ID);
		$this->assertSame(1234567890, $status['mail_last_run']);
		$this->assertSame(2, $status['mail_queued']);
		$this->assertSame([1, 2], array_keys($status['mail_log']), 'rows of a grid start with index 1');
		$this->assertSame(['new', 'old'], array_column($status['mail_log'], 'subject'), 'newest first');
	}
}
