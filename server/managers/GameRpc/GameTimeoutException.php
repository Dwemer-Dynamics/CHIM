<?php

/**
 * The game did not answer the call within its time limit.
 */
declare(strict_types=1);

namespace Chim\Managers\GameRpc;

final class GameTimeoutException extends GameRpcException
{
}
