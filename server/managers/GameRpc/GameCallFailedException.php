<?php

/**
 * The game answered the call with an error, such as actor_not_found or not_in_game.
 */
declare(strict_types=1);

namespace Chim\Managers\GameRpc;

final class GameCallFailedException extends GameRpcException
{
    /**
     * Keeps the error code the game sent next to its readable message.
     */
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message === '' ? "The game answered {$errorCode}." : "The game answered {$errorCode}: {$message}");
    }
}
