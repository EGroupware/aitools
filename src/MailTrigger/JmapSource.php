<?php
/**
 * EGroupware AI Tools - new mails of a folder in a real JMAP account (eg. Stalwart)
 *
 * Uses Email/changes with the account-wide Email state as watermark: a mail is new, if it was
 * created in the folder. Mails moved into the folder later are NOT new (JMAP reports them as updated,
 * indistinguishable from eg. a flag change), but mails delivered there directly (eg. by a Sieve
 * "fileinto" rule) are.
 *
 * @link https://www.egroupware.org
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

use EGroupware\Api;

class JmapSource implements Source
{
	/**
	 * Max number of Email/changes requests per detect(), each returning up to MAX_CHANGES ids
	 */
	const MAX_ROUNDS = 10;
	const MAX_CHANGES = 200;
	/**
	 * Max bytes of the body-values we ask the server for
	 */
	const MAX_BODY_BYTES = 40000;

	protected Api\Mail\Jmap\Http $jmap;
	protected ?string $mailbox_id = null;

	public function __construct(Api\Mail\Account $account, protected string $folder, protected bool $only_unseen=false)
	{
		$this->jmap = $account->imapServer(false, 20)->jmapClient();
	}

	/**
	 * The JMAP client of the account, eg. to manage the push subscription
	 *
	 * @return Api\Mail\Jmap\Http
	 */
	public function jmapClient() : Api\Mail\Jmap\Http
	{
		return $this->jmap;
	}

	/**
	 * @inheritDoc
	 */
	public function init() : array
	{
		return [
			'type'        => 'jmap',
			'folder'      => $this->folder,
			'mailbox_id'  => $this->mailboxId(),
			'email_state' => $this->emailState(),
		];
	}

	/**
	 * @inheritDoc
	 */
	public function detect(array &$watermark) : array
	{
		$mailbox_id = $this->mailboxId();
		if (($watermark['mailbox_id'] ?? null) !== $mailbox_id)
		{
			$watermark = $this->init();
			return [];
		}
		$since = $watermark['email_state'];
		$created = [];
		for($round = 0; $round < self::MAX_ROUNDS; ++$round)
		{
			try {
				$changes = $this->jmap->call('Email/changes', [
					'accountId'  => $this->jmap->accountId,
					'sinceState' => $since,
					'maxChanges' => self::MAX_CHANGES,
				]);
				if (!isset($changes['newState']))
				{
					// the server can not calculate the changes since that state, or does not even understand it
					// (a state we stored is the only thing we send, so that is not our mistake): start over
					if (!in_array($changes['type'] ?? null, ['cannotCalculateChanges', 'invalidArguments'], true))
					{
						throw new Api\Exception('Email/changes failed: '.json_encode($changes));
					}
					$changes = null;
				}
			}
			// a server may reject a state it does not know with a plain HTTP 400 instead of the JMAP error
			catch (Api\Exception\Http $e) {
				if ($e->getCode() != 400) throw $e;
				$changes = null;
			}
			if ($changes === null)
			{
				$watermark = $this->init();
				return [];
			}
			$created = array_merge($created, $changes['created'] ?? []);
			$since = $changes['newState'];
			if (empty($changes['hasMoreChanges'])) break;
		}
		$refs = [];
		foreach(array_chunk($created, 50) as $ids)
		{
			$emails = $this->jmap->call('Email/get', [
				'accountId'  => $this->jmap->accountId,
				'ids'        => $ids,
				'properties' => ['id', 'mailboxIds', 'keywords', 'receivedAt'],
			])['list'] ?? [];
			foreach($emails as $email)
			{
				if (!empty($email['mailboxIds'][$mailbox_id]) && (!$this->only_unseen || empty($email['keywords']['$seen'])))
				{
					$refs[] = ['id' => $email['id'], 'receivedAt' => $email['receivedAt'] ?? ''];
				}
			}
		}
		// oldest first
		usort($refs, static fn($a, $b) => strcmp($a['receivedAt'], $b['receivedAt']));

		$watermark['email_state'] = $since;

		return array_map(static fn($ref) => ['id' => $ref['id']], $refs);
	}

	/**
	 * @inheritDoc
	 */
	public function fetch(array $ref) : array
	{
		return $this->jmap->call('Email/get', [
			'accountId'           => $this->jmap->accountId,
			'ids'                 => [$ref['id']],
			'properties'          => ['id', 'mailboxIds', 'keywords', 'receivedAt', 'sentAt', 'messageId', 'subject',
				'from', 'to', 'cc', 'hasAttachment', 'preview', 'textBody', 'htmlBody', 'bodyValues'],
			'fetchTextBodyValues' => true,
			'fetchHTMLBodyValues' => true,
			'maxBodyValueBytes'   => self::MAX_BODY_BYTES,
		])['list'][0] ?? throw new Api\Exception\NotFound("Email '$ref[id]' not found!");
	}

	/**
	 * Current state of all Emails of the account
	 *
	 * @return string
	 */
	protected function emailState() : string
	{
		return $this->jmap->call('Email/get', ['accountId' => $this->jmap->accountId, 'ids' => []])['state'] ??
			throw new Api\Exception('Could not query Email state!');
	}

	/**
	 * Id of the watched folder, "INBOX" is the mailbox with role inbox, other folders are matched by their full path
	 *
	 * @return string
	 * @throws Api\Exception\NotFound
	 */
	protected function mailboxId() : string
	{
		if (!isset($this->mailbox_id))
		{
			$boxes = [];
			foreach($this->jmap->call('Mailbox/get', ['accountId' => $this->jmap->accountId,
				'ids' => null, 'properties' => ['name', 'parentId', 'role']])['list'] ?? [] as $box)
			{
				$boxes[$box['id']] = $box;
			}
			foreach($boxes as $id => $box)
			{
				if (strtoupper($this->folder) === 'INBOX' ? ($box['role'] ?? null) === 'inbox' : self::path($boxes, $id) === $this->folder)
				{
					return $this->mailbox_id = $id;
				}
			}
			throw new Api\Exception\NotFound("Folder '$this->folder' not found!");
		}
		return $this->mailbox_id;
	}

	/**
	 * Full path of a mailbox, eg. "Projects/2026"
	 *
	 * @param array $boxes id => mailbox
	 * @param string $id
	 * @return string
	 */
	protected static function path(array $boxes, string $id) : string
	{
		$path = [];
		for($n = 0; $id && isset($boxes[$id]) && $n < 20; ++$n, $id = $boxes[$id]['parentId'] ?? null)
		{
			array_unshift($path, $boxes[$id]['name']);
		}
		return implode('/', $path);
	}
}
