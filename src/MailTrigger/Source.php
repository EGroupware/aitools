<?php
/**
 * EGroupware AI Tools - where a mail trigger finds new mails: real JMAP or plain IMAP
 *
 * @link https://www.egroupware.org
 * @package aitools
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\AiTools\MailTrigger;

interface Source
{
	/**
	 * Watermark describing the current state of the folder, so only mails arriving after it are "new"
	 *
	 * @return array JSON-encodable, must contain key "type"
	 */
	public function init() : array;

	/**
	 * Find mails which arrived since the watermark
	 *
	 * Updates $watermark to cover (exactly) the returned mails. If the watermark can not be used any
	 * more (eg. IMAP UIDVALIDITY changed), it is re-initialised and nothing is returned - the
	 * existing content of the folder is never processed. Connection or server errors throw and
	 * leave the watermark untouched.
	 *
	 * @param array& $watermark
	 * @return array[] references, oldest first, each with at least key "id" (to be passed to fetch())
	 */
	public function detect(array &$watermark) : array;

	/**
	 * Fetch a mail
	 *
	 * @param array $ref reference returned by detect()
	 * @return array JMAP Email object incl. "bodyValues" and "textBody"/"htmlBody"
	 * @throws \Exception if the mail can not be fetched (any more)
	 */
	public function fetch(array $ref) : array;
}
