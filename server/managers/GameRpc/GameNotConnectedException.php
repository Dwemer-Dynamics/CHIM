<?php

/**
 * The game cannot take the call: it is not connected, it disconnected while answering, or it is busy.
 */
declare(strict_types=1);

namespace Chim\Managers\GameRpc;

final class GameNotConnectedException extends GameRpcException
{
}
