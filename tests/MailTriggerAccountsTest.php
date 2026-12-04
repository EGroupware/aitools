<?php
/**
 * Tests for the mail accounts of the AiTools "new mail" trigger: a trigger runs without an interactive
 * user (async job), so its mail account must be hidden from all users and its credentials must be
 * readable without a session.
 *
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

require_once realpath(__DIR__.'/../../api/tests/AppTest.php');

use EGroupware\Api;
use EGroupware\Api\Mail\Account;
use EGroupware\Api\Mail\Credentials;

class MailTriggerAccountsTest extends \EGroupware\Api\AppTest
{
	/** @var int[] acc_ids to delete in tearDown() */
	protected array $acc_ids = [];
	/** @var mixed admin app right of the test user before the test */
	protected $admin_before;
	/** @var string|null stored owner id before the test, restored in tearDown(), if a test changed it */
	protected ?string $owner_before = null;
	protected bool $restore_owner = false;

	protected function setUp() : void
	{
		parent::setUp();
		$this->admin_before = $GLOBALS['egw_info']['user']['apps']['admin'] ?? null;
		$GLOBALS['egw_info']['user']['apps']['admin'] = ['enabled' => 1, 'status' => 1];
	}

	protected function tearDown() : void
	{
		foreach($this->acc_ids as $acc_id)
		{
			Account::delete($acc_id);
		}
		if ($this->admin_before === null)
		{
			unset($GLOBALS['egw_info']['user']['apps']['admin']);
		}
		else
		{
			$GLOBALS['egw_info']['user']['apps']['admin'] = $this->admin_before;
		}
		unset($GLOBALS['egw_info']['flags']['async-service']);
		if ($this->restore_owner)
		{
			Api\Config::save_value(Accounts::CONFIG_OWNER, $this->owner_before, 'aitools');
		}
		parent::tearDown();
	}

	protected function create(array $data=[]) : int
	{
		$this->acc_ids[] = $acc_id = Accounts::create($data + [
			'acc_name'          => 'MailTriggerAccountsTest '.uniqid(),
			'acc_imap_type'     => 'Imap\\Stalwart',
			'acc_imap_host'     => 'http://stalwart.invalid:8080',
			'acc_imap_username' => 'trigger@example.org',
			'acc_imap_password' => 'secret-pw-'.uniqid(),
		]);
		return $acc_id;
	}

	public function testOwnerIdIsStableAndNotARealAccount()
	{
		$id = Accounts::ownerId();
		$this->assertGreaterThan(0, $id);
		$this->assertSame($id, Accounts::ownerId(), 'owner id must be stable between calls');
		$this->assertSame(0, Api\Accounts::getInstance()->exists($id), 'owner id must not belong to a real user or group');
	}

	/**
	 * Change the stored owner id for one test, tearDown() restores the previous value
	 *
	 * @param int|null $id null to remove it, as on an install which never used a mail trigger
	 */
	protected function setStoredOwnerId(?int $id) : void
	{
		if (!$this->restore_owner)
		{
			$stored = Api\Config::read('aitools')[Accounts::CONFIG_OWNER] ?? null;
			$this->owner_before = isset($stored) ? (string)$stored : null;
			$this->restore_owner = true;
		}
		Api\Config::save_value(Accounts::CONFIG_OWNER, $id, 'aitools');
	}

	/**
	 * Without a stored id (eg. a fresh install, whose users and groups use ids 1..N without any gap),
	 * the reserved id is used and stored, independent of the existing account_ids
	 */
	public function testOwnerIdWithoutStoredIdUsesReservedId()
	{
		$this->setStoredOwnerId(null);

		$this->assertSame(Accounts::RESERVED_OWNER_ID, Accounts::ownerId());
		$this->assertEquals(Accounts::RESERVED_OWNER_ID, Api\Config::read('aitools')[Accounts::CONFIG_OWNER] ?? null,
			'reserved owner id must be stored, so it stays stable');
		$this->assertSame(0, Api\Accounts::getInstance()->exists(Accounts::RESERVED_OWNER_ID));
		$this->assertGreaterThan((int)$GLOBALS['egw']->db->select('egw_accounts', 'MAX(account_id)', false, __LINE__, __FILE__)->fetchColumn(),
			Accounts::RESERVED_OWNER_ID, 'reserved owner id must not (yet) be handed out by autoincrement');

		// trigger accounts work with it
		$acc_id = $this->create();
		$this->assertTrue(Accounts::isTriggerAccount($acc_id));
		$this->assertArrayHasKey($acc_id, Accounts::search());
	}

	/**
	 * Installs which already stored an owner id (picked below the highest account_id by earlier versions)
	 * keep using it, as their trigger accounts and credentials are stored for it
	 */
	public function testStoredOwnerIdIsKept()
	{
		$max = (int)$GLOBALS['egw']->db->select('egw_accounts', 'MAX(account_id)', false, __LINE__, __FILE__)->fetchColumn();
		for ($free = $max+1000; Api\Accounts::getInstance()->exists($free); ++$free) ;
		$this->setStoredOwnerId($free);

		$this->assertSame($free, Accounts::ownerId());
	}

	public function testStoredOwnerIdOfARealAccountThrows()
	{
		$this->setStoredOwnerId((int)$GLOBALS['egw_info']['user']['account_id']);

		$this->expectException(Api\Exception\AssertionFailed::class);
		Accounts::ownerId();
	}

	public function testCreateStoresSystemEncryptedCredentialsReadableWithoutSession()
	{
		$password = 'secret-pw-'.uniqid();
		$acc_id = $this->create(['acc_imap_password' => $password]);

		$this->assertTrue(Accounts::isTriggerAccount($acc_id));
		$valid = [];
		foreach($GLOBALS['egw']->db->select(Account::VALID_TABLE, 'account_id', ['acc_id' => $acc_id], __LINE__, __FILE__, false, '', 'api') as $row)
		{
			$valid[] = (int)$row['account_id'];
		}
		$this->assertSame([Accounts::ownerId()], $valid, 'account must be valid for the owner only');

		$cred = $GLOBALS['egw']->db->select(Credentials::TABLE, '*', ['acc_id' => $acc_id], __LINE__, __FILE__, false, '', 'api')->fetch();
		$this->assertEquals(Accounts::ownerId(), $cred['account_id']);
		$this->assertContains((int)$cred['cred_pw_enc'], [Credentials::SYSTEM_AES, Credentials::SYSTEM],
			'password must be encrypted with the system key, NOT the session password of the creating user');

		// as in an async job: no user-password encrypted credentials usable
		$GLOBALS['egw_info']['flags']['async-service'] = 'test';
		$account = Accounts::read($acc_id);
		$this->assertSame('trigger@example.org', $account->acc_imap_username);
		$this->assertSame($password, $account->acc_imap_password);
	}

	public function testHiddenFromNormalUsers()
	{
		$acc_id = $this->create();

		$this->assertArrayNotHasKey($acc_id, (array)Account::search(true, true), "trigger account must not be listed for the current user");
		try {
			Account::read($acc_id);
			$this->fail('Account::read() without explicit account_id must not find a trigger account');
		}
		catch (Api\Exception\NotFound $e) {
			$this->assertTrue(true);
		}
	}

	public function testSearchListsOnlyTriggerAccounts()
	{
		$name = 'MailTriggerAccountsTest search '.uniqid();
		$acc_id = $this->create(['acc_name' => $name]);

		$this->assertSame($name, Accounts::search()[$acc_id] ?? null);
		foreach(array_keys(Accounts::search()) as $id)
		{
			$this->assertTrue(Accounts::isTriggerAccount($id));
		}
	}

	public function testAccountOfARealUserIsNoTriggerAccount()
	{
		$user = (int)$GLOBALS['egw_info']['user']['account_id'];
		$this->acc_ids[] = $acc_id = Account::write([
			'acc_id' => 0, 'acc_name' => 'MailTriggerAccountsTest personal', 'acc_imap_type' => 'EGroupware\\Api\\Mail\\Imap',
			'acc_imap_host' => 'imap.invalid', 'acc_imap_username' => 'u', 'acc_imap_password' => 'p',
			'account_id' => [$user], 'ident_email' => 'u@example.org', 'ident_realname' => 'U', 'ident_name' => 'U',
		])['acc_id'];

		$this->assertFalse(Accounts::isTriggerAccount($acc_id), 'a personal account must never be usable as trigger account');
		$this->expectException(Api\Exception\NotFound::class);
		Accounts::read($acc_id);
	}

	public function testAccountValidForTriggerOwnerAndAnotherUserIsNoTriggerAccount()
	{
		$acc_id = $this->create();
		$GLOBALS['egw']->db->insert(Account::VALID_TABLE, ['acc_id' => $acc_id, 'account_id' => (int)$GLOBALS['egw_info']['user']['account_id']], false,
			__LINE__, __FILE__, 'api');

		$this->assertFalse(Accounts::isTriggerAccount($acc_id), 'an account also valid for a real user must not be accepted');
	}

	public function testJmapAccountNeedsAbsoluteUrl()
	{
		$this->expectException(Api\Exception\WrongParameter::class);
		$this->create(['acc_imap_host' => 'mail']);
	}

	public function testRequiredParametersAndType()
	{
		try {
			Accounts::create(['acc_name' => 'x']);
			$this->fail('missing parameters must be rejected');
		}
		catch (Api\Exception\WrongParameter $e) {
			$this->assertStringContainsString('acc_imap_host', $e->getMessage());
		}
		$this->expectException(Api\Exception\WrongParameter::class);
		$this->create(['acc_imap_type' => 'EGroupware\\Api\\Vfs']);
	}

	public function testCreateAndDeleteNeedAdmin()
	{
		$acc_id = $this->create();
		unset($GLOBALS['egw_info']['user']['apps']['admin']);

		foreach([
			'create' => fn() => Accounts::create(['acc_name' => 'n', 'acc_imap_host' => 'http://x', 'acc_imap_username' => 'u', 'acc_imap_password' => 'p']),
			'delete' => fn() => Accounts::delete($acc_id),
		] as $what => $callback)
		{
			try {
				$callback();
				$this->fail("$what without admin rights must be rejected");
			}
			catch (Api\Exception\NoPermission $e) {
				$this->assertTrue(true);
			}
		}
		$this->assertTrue(Accounts::isTriggerAccount($acc_id), 'rejected delete must not delete anything');
	}

	public function testDeleteRemovesAccountAndCredentials()
	{
		$acc_id = $this->create();
		Accounts::delete($acc_id);
		$this->acc_ids = array_diff($this->acc_ids, [$acc_id]);

		$this->assertFalse(Accounts::isTriggerAccount($acc_id));
		$this->assertFalse($GLOBALS['egw']->db->select(Credentials::TABLE, 'cred_id', ['acc_id' => $acc_id], __LINE__, __FILE__, false, '', 'api')->fetch(),
			'credentials must be deleted with the account');
	}
}
