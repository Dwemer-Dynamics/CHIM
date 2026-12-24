<?php

/**
 * The caller cancelled the call before it finished; the game may still do the work.
 */
declare(strict_types=1);

namespace Chim\Managers\GameRpc;

final class GameCallCancelledException extends GameRpcException
{
}
