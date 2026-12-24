<?php

/**
 * The caller's total deadline passed before the call finished; the game may still do the work.
 */
declare(strict_types=1);

namespace Chim\Managers\GameRpc;

final class GameDeadlineExceededException extends GameRpcException
{
}
