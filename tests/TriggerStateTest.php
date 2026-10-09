<?php
/**
 * Tests for the generic per-prompt key/value state of triggers (TriggerState)
 *
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools;

require_once realpath(__DIR__.'/../../api/tests/AppTest.php');

use EGroupware\Api;

class TriggerStateTest extends \EGroupware\Api\AppTest
{
	/** a prompt_id no real prompt will ever have */
	const PROMPT = 2000000001;
	const OTHER_PROMPT = 2000000002;

	protected function setUp() : void
	{
		parent::setUp();
		TriggerState::deleteAll(self::PROMPT);
		TriggerState::deleteAll(self::OTHER_PROMPT);
	}

	protected function tearDown() : void
	{
		TriggerState::deleteAll(self::PROMPT);
		TriggerState::deleteAll(self::OTHER_PROMPT);
		parent::tearDown();
	}

	public function testSetGetAndDefault()
	{
		$this->assertNull(TriggerState::get(self::PROMPT, 'mail:watermark'));
		$this->assertSame('x', TriggerState::get(self::PROMPT, 'mail:watermark', 'x'));

		TriggerState::set(self::PROMPT, 'mail:watermark', ['uidvalidity' => 17, 'last_uid' => 42, 'name' => 'Ünïcode "quoted"']);
		$this->assertSame(['uidvalidity' => 17, 'last_uid' => 42, 'name' => 'Ünïcode "quoted"'], TriggerState::get(self::PROMPT, 'mail:watermark'));
	}

	public function testSetReplacesAndKeepsOneRow()
	{
		TriggerState::set(self::PROMPT, 'k', ['n' => 1]);
		TriggerState::set(self::PROMPT, 'k', ['n' => 2]);

		$this->assertSame(['n' => 2], TriggerState::get(self::PROMPT, 'k'));
		$this->assertCount(1, TriggerState::search(self::PROMPT));
	}

	public function testStateIsPerPrompt()
	{
		TriggerState::set(self::PROMPT, 'k', 'one');
		TriggerState::set(self::OTHER_PROMPT, 'k', 'two');

		$this->assertSame('one', TriggerState::get(self::PROMPT, 'k'));
		$this->assertSame('two', TriggerState::get(self::OTHER_PROMPT, 'k'));
	}

	public function testClaimIsOnlyPossibleOnce()
	{
		$this->assertTrue(TriggerState::claim(self::PROMPT, 'mail:<id@x>', ['status' => 'running']));
		$this->assertFalse(TriggerState::claim(self::PROMPT, 'mail:<id@x>', ['status' => 'running']), 'second claim must fail');
		$this->assertSame(['status' => 'running'], TriggerState::get(self::PROMPT, 'mail:<id@x>'), 'failed claim must not change the value');
		$this->assertTrue(TriggerState::claim(self::OTHER_PROMPT, 'mail:<id@x>', ['status' => 'running']), 'same key of another prompt is independent');
	}

	public function testDelete()
	{
		TriggerState::set(self::PROMPT, 'a', 1);
		TriggerState::set(self::PROMPT, 'b', 2);
		TriggerState::delete(self::PROMPT, 'a');

		$this->assertNull(TriggerState::get(self::PROMPT, 'a'));
		$this->assertSame(2, TriggerState::get(self::PROMPT, 'b'));
		$this->assertTrue(TriggerState::claim(self::PROMPT, 'a', 1), 'a deleted key can be claimed again');
	}

	public function testDeleteAllOnlyAffectsThePrompt()
	{
		TriggerState::set(self::PROMPT, 'a', 1);
		TriggerState::set(self::PROMPT, 'b', 2);
		TriggerState::set(self::OTHER_PROMPT, 'a', 3);

		$this->assertSame(2, TriggerState::deleteAll(self::PROMPT));
		$this->assertSame([], TriggerState::search(self::PROMPT));
		$this->assertSame(3, TriggerState::get(self::OTHER_PROMPT, 'a'));
	}

	public function testSearchByPrefixTreatsWildcardsLiterally()
	{
		TriggerState::set(self::PROMPT, 'mail:watermark', 'w');
		TriggerState::set(self::PROMPT, 'mail:<1@x>', 'm1');
		TriggerState::set(self::PROMPT, 'mailXother', 'no');
		TriggerState::set(self::PROMPT, 'other:<1@x>', 'no');

		$this->assertSame(['mail:watermark', 'mail:<1@x>'], array_keys(TriggerState::search(self::PROMPT, 'mail:')));
		$this->assertSame(['mail:watermark'], array_keys(TriggerState::search(self::PROMPT, 'mail:w')));
		// "_" and "%" in the prefix are NOT wildcards
		$this->assertSame([], TriggerState::search(self::PROMPT, 'mail_'));
		$this->assertSame([], TriggerState::search(self::PROMPT, '%'));
		$this->assertCount(4, TriggerState::search(self::PROMPT), 'no prefix returns everything of the prompt');

		$found = TriggerState::search(self::PROMPT, 'mail:<1')['mail:<1@x>'];
		$this->assertSame('m1', $found['value']);
		$this->assertEqualsWithDelta(time(), $found['modified'], 120, 'modified must be a current unix timestamp');
	}

	public function testPurgeOnlyRemovesOldStatesWithPrefix()
	{
		TriggerState::set(self::PROMPT, 'mail:watermark', 'keep');
		TriggerState::set(self::PROMPT, 'mail:<old@x>', 'old');
		// age one state
		$GLOBALS['egw']->db->query('UPDATE '.TriggerState::TABLE.' SET state_modified='.$GLOBALS['egw']->db->from_unixtime(time()-10*86400).
			' WHERE prompt_id='.self::PROMPT." AND state_key='mail:<old@x>'", __LINE__, __FILE__);
		TriggerState::set(self::PROMPT, 'other:<old@x>', 'other-prefix');

		$this->assertSame(0, TriggerState::purge(self::PROMPT, 'mail:', time()-30*86400), 'nothing is that old');
		$this->assertSame(1, TriggerState::purge(self::PROMPT, 'mail:', time()-5*86400));
		$this->assertSame(['mail:watermark', 'other:<old@x>'], array_keys(TriggerState::search(self::PROMPT)));
	}

	public function testPurgeRequiresPrefix()
	{
		$this->expectException(Api\Exception\WrongParameter::class);
		TriggerState::purge(self::PROMPT, '', time());
	}

	public function testKeyLengthIsChecked()
	{
		TriggerState::set(self::PROMPT, str_repeat('k', TriggerState::MAX_KEY_LENGTH), 1);
		$this->assertSame(1, TriggerState::get(self::PROMPT, str_repeat('k', TriggerState::MAX_KEY_LENGTH)));

		$this->expectException(Api\Exception\WrongParameter::class);
		TriggerState::set(self::PROMPT, str_repeat('k', TriggerState::MAX_KEY_LENGTH+1), 1);
	}

	public function testDeletingAPromptDeletesItsState()
	{
		$prompts = new Prompts();
		$this->assertSame(0, $prompts->save(['name' => 'trigger_state_test_'.uniqid(), 'label' => 'TriggerStateTest', 'text' => 'test']));
		$id = $prompts->data['id'];
		TriggerState::set($id, 'mail:watermark', ['last_uid' => 1]);

		$prompts->delete(['id' => $id]);

		$this->assertNull(TriggerState::get($id, 'mail:watermark'), 'state of a deleted prompt must be removed');
	}
}
