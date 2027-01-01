<?php

declare(strict_types=1);

namespace OCA\TravelManager\Exception;

/**
 * An update cannot be applied, rejected, reopened or undone as things stand. The
 * message is a sentence for the user and is shown as it is.
 */
class UpdateRefusedException extends \RuntimeException {
}
