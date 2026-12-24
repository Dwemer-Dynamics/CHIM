<?php

/**
 * Reports a queue or configuration problem in the message handler.
 */
declare(strict_types=1);

namespace Chim\Managers\MessageHandler\Message;

use RuntimeException;

class MessageException extends RuntimeException
{
}
