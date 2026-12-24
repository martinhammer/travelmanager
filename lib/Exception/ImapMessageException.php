<?php

declare(strict_types=1);

namespace OCA\TravelManager\Exception;

/**
 * One message could not be read although the mailbox itself still answers. It
 * costs that message; a plain {@see ImapException} costs the whole read.
 */
class ImapMessageException extends ImapException {
}
