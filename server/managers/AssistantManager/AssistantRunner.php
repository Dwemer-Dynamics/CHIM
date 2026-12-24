<?php

/**
 * Starts and cancels distro assistant turns for the web and game routes.
 *
 * accept() checks the rate limits and the one-open-turn rule and stores the user's line and a queued turn; the
 * routes then hand it to AssistantRelay, which the DwemerDistro Launcher's assistant answers.
 */
declare(strict_types=1);

namespace Chim\Managers\AssistantManager;

use Chim\Core\Entities\System\AssistantStore;
use DomainException;
use InvalidArgumentException;

final class AssistantRunner
{
    public const LIMITS = ['web' => 20, 'game' => 10];
    private const WINDOW_SECONDS = 600;

    /**
     * Validates and stores a user's line as a queued turn; returns the turn id.
     *
     * @throws InvalidArgumentException For empty or oversized text.
     * @throws DomainException With reason busy or rate_limited.
     */
    public static function accept(string $conversationId, string $surface, string $text, string $source, ?string $operationId = null, ?string $sessionId = null): string
    {
        $text = self::cleanText($text);
        if (AssistantStore::recentTurns($surface, self::WINDOW_SECONDS) >= self::LIMITS[$surface]) {
            throw new DomainException('rate_limited');
        }
        if (AssistantStore::hasOpenTurn($conversationId)) {
            throw new DomainException('busy');
        }
        $turnId = AssistantStore::startTurn($conversationId, $source, $operationId, $sessionId);
        AssistantStore::addMessage($conversationId, $turnId, 'user', $text, $source === 'ptt' ? ['source' => 'ptt'] : null);
        AssistantStore::touch($conversationId, mb_substr($text, 0, 60, 'UTF-8'));

        return $turnId;
    }

    /**
     * Cancels a queued or running turn; returns whether it was open.
     */
    public static function cancel(string $turnId): bool
    {
        if (!AssistantStore::moveTurn($turnId, ['queued', 'running'], 'cancelled')) {
            return false;
        }
        // It also stops the turn's Core request (a short loopback call).
        AssistantRelay::cancelCore(AssistantStore::turn($turnId));

        return true;
    }

    /**
     * Checks and normalizes the user's text.
     */
    public static function cleanText(mixed $text): string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Text must be UTF-8.');
        }
        $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $text) ?? '');
        if ($text === '' || mb_strlen($text, 'UTF-8') > AssistantService::MAX_MESSAGE_CHARS) {
            throw new InvalidArgumentException('Text must be 1 to ' . AssistantService::MAX_MESSAGE_CHARS . ' characters.');
        }

        return $text;
    }
}
