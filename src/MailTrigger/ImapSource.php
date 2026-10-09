<?php
/**
 * EGroupware AI Tools - new mails of a folder in a plain IMAP account (Dovecot, Cyrus, ...)
 *
 * Uses UIDVALIDITY plus the highest seen UID as watermark: a mail is new, if its UID is higher.
 * Independent of the \Seen flag, so reading a mail elsewhere first does not make us miss it.
 *
 * @link https://www.egroupware.org
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

use EGroupware\Api;
use EGroupware\Api\Mail\Jmap\Imap as JmapImap;

class ImapSource implements Source
{
	/**
	 * Max number of UIDs looked at per detect(), the rest is found on the next run
	 *
	 * Also keeps the range small: NEVER pass an open range ("N:*") to Horde_Imap_Client_Ids, it loops forever.
	 */
	const MAX_RANGE = 1000;

	protected Api\Mail\Imap $imap;

	public function __construct(Api\Mail\Account $account, protected string $folder, protected bool $only_unseen=false)
	{
		$this->imap = $account->imapServer(false, 20);
	}

	/**
	 * @inheritDoc
	 */
	public function init() : array
	{
		$counters = $this->counters();

		return [
			'type'        => 'imap',
			'folder'      => $this->folder,
			'uidvalidity' => (int)$counters['UIDVALIDITY'],
			'last_uid'    => (int)$counters['UIDNEXT']-1,
		];
	}

	/**
	 * @inheritDoc
	 */
	public function detect(array &$watermark) : array
	{
		$counters = $this->counters();
		if ((int)$counters['UIDVALIDITY'] !== (int)($watermark['uidvalidity'] ?? 0))
		{
			$watermark = $this->init();
			return [];
		}
		$last = (int)$watermark['last_uid'];
		$highest = (int)$counters['UIDNEXT']-1;
		if ($highest <= $last)
		{
			return [];
		}
		$end = min($highest, $last+self::MAX_RANGE);

		$query = new \Horde_Imap_Client_Search_Query();
		$query->ids(new \Horde_Imap_Client_Ids(($last+1).':'.$end));
		if ($this->only_unseen)
		{
			$query->flag(\Horde_Imap_Client::FLAG_SEEN, false);
		}
		$uids = $this->imap->search($this->folder, $query, ['results' => [\Horde_Imap_Client::SEARCH_RESULTS_MATCH]])['match']->ids;
		sort($uids, SORT_NUMERIC);

		$watermark['last_uid'] = $end;

		return array_map(static fn($uid) => ['id' => (string)$uid], $uids);
	}

	/**
	 * @inheritDoc
	 */
	public function fetch(array $ref) : array
	{
		$uid = (string)$ref['id'];
		$query = new \Horde_Imap_Client_Fetch_Query();
		$query->envelope();
		$query->headers('addresses', ['From', 'To', 'Cc', 'Bcc', 'Reply-To'], ['cache' => true, 'peek' => true]);
		$query->flags();
		$query->size();
		$query->structure();
		$query->imapDate();
		$query->bodyText(['length' => 800, 'peek' => true]);

		$results = $this->imap->fetch($this->folder, $query, ['ids' => new \Horde_Imap_Client_Ids([(int)$uid])]);
		if (!($data = $results[(int)$uid] ?? null))
		{
			throw new Api\Exception\NotFound("Mail #$uid not found in folder '$this->folder'!");
		}
		return JmapImap::emailFromFetch($this->imap, $this->folder, $uid, $data, true, true);
	}

	/**
	 * @return array counters with uppercase keys incl. UIDNEXT and UIDVALIDITY
	 * @throws Api\Exception
	 */
	protected function counters() : array
	{
		if (!($counters = $this->imap->getMailboxCounters($this->folder)) || !isset($counters['UIDNEXT'], $counters['UIDVALIDITY']))
		{
			throw new Api\Exception("Could not get status of folder '$this->folder'!");
		}
		return $counters;
	}
}
