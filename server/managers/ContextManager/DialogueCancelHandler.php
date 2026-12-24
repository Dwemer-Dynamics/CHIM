<?php

/**
 * Cancels the player's dialogue that the DLL has not received yet (dialogue.cancel).
 *
 * It works like the cancellation a new player line causes in
 * /dialogue/request: the queue messages that are still pending or completed
 * but not delivered are cancelled, the pending NPC reply events of those
 * messages are cancelled with the given reason, and the dialogue requests
 * still in progress are marked cancelled. Delivered messages and lines
 * already spoken are never touched.
 *
 * Without request_id or chain_id every undelivered message of the player's
 * scopes ('player' from /dialogue/request and 'user_input' from /user/input)
 * is cancelled. request_id limits it to one request, chain_id to the requests
 * of one conversation chain, and both together to that request if it belongs
 * to the chain.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\MessageHandler\MessageHandler;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class DialogueCancelHandler
{
    public const TYPE = 'dialogue.cancel';
    public const CANCELLED = 'dialogue.cancelled';
    public const DEFAULT_REASON = 'player_cancel';

    // The scopes of the player's own dialogue work.
    public const SCOPES = ['player', 'user_input'];

    private const LOG_CLASSIFIER = 'DialogueCancel';
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    private const REASON_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';
    private const MAX_ID_LENGTH = 128;

    /**
     * Uses the given queue, a function cancelling the reply events of messages, and one returning the active playthrough ID.
     *
     * Tests pass fakes for the two functions, because the reply events live in PostgreSQL.
     *
     * @param Closure(array<int, int>, string, array<string, mixed>): int $cancelReplies
     * @param Closure(): ?string $activePlaythroughId
     */
    public function __construct(
        private readonly MessageHandler $messages,
        private readonly Closure $cancelReplies,
        private readonly Closure $activePlaythroughId,
    ) {
    }

    /**
     * Creates a handler with the default queue, ContextManager, and stored active playthrough.
     */
    public static function createDefault(): self
    {
        return new self(
            MessageHandler::createDefault(),
            ContextManager::createDefault()->cancelDialogueForMessages(...),
            Playthrough::findActiveId(...)
        );
    }

    /**
     * Validates one decoded request, cancels what it names, and returns the answer to send.
     *
     * A request for another playthrough is refused with 409 and cancels nothing.
     * Finding nothing to cancel is not an error: the answer then lists no messages.
     *
     * @throws InvalidArgumentException When the request is malformed.
     */
    public function handle(mixed $input): DialogueCancelResult
    {
        $cancel = self::validate($input);

        if (($this->activePlaythroughId)() !== $cancel['playthrough_id']) {
            return new DialogueCancelResult(409, [
                'error' => 'The playthrough is not the active one; send save/loaded or save/created first.',
                'reason' => 'inactive_playthrough',
            ]);
        }

        $requestIds = self::selectedRequestIds($cancel['request_id'], $cancel['chain_id']);
        if (isset($cancel['conversation_id'])) {
            $eligible = DialogueRequest::cancellableRequests($cancel['playthrough_id'], $cancel['session_id'], $cancel['conversation_id']);
            $requestIds = $requestIds === null ? $eligible : array_values(array_intersect($requestIds, $eligible));
        } elseif ($requestIds !== null) {
            $requestIds = array_values(array_filter($requestIds, static function (string $id): bool {
                $payload = DialogueRequest::findByRequestId($id)?->getRequestPayload() ?? [];

                return !isset($payload['multichat'], $payload['conversation_id']);
            }));
        }
        $scopes = isset($cancel['conversation_id'])
            ? ['player:' . $cancel['conversation_id'], 'cast:' . $cancel['conversation_id']]
            : self::SCOPES;
        $messageIds = $this->messages->cancelInScopes($scopes, $requestIds);
        $this->markRequestsCancelled($requestIds);
        $repliesCancelled = $this->cancelReplies($messageIds, $cancel);

        return new DialogueCancelResult(200, [
            'type' => self::CANCELLED,
            'cancelled' => count($messageIds),
            'message_ids' => $messageIds,
            'replies_cancelled' => $repliesCancelled,
        ]);
    }

    /**
     * Checks the request fields and returns them typed.
     *
     * @return array{playthrough_id: string, conversation_id?: string, session_id?: string, request_id: string|null, chain_id: string|null,
     *     gamets: int, gametm: int, reason: string}
     * @throws InvalidArgumentException
     */
    public static function validate(mixed $input): array
    {
        if (!is_array($input) || array_is_list($input)) {
            throw new InvalidArgumentException('The request body must be a JSON object.');
        }
        if (($input['type'] ?? null) !== self::TYPE) {
            throw new InvalidArgumentException('The request type must be dialogue.cancel.');
        }

        $playthroughId = is_string($input['playthrough_id'] ?? null) ? strtolower(trim($input['playthrough_id'])) : '';
        if (preg_match(self::UUID_PATTERN, $playthroughId) !== 1) {
            throw new InvalidArgumentException('The playthrough_id field must be a UUID.');
        }
        $reason = $input['reason'] ?? self::DEFAULT_REASON;
        if (!is_string($reason) || preg_match(self::REASON_PATTERN, $reason) !== 1) {
            throw new InvalidArgumentException(
                'The reason field must start with a lowercase letter and use at most 64 lowercase letters, digits, or _.'
            );
        }

        $scope = [];
        if (array_key_exists('conversation_id', $input)) {
            foreach (['conversation_id', 'session_id'] as $field) {
                if (!is_string($input[$field] ?? null) || !DialogueContextRequest::isConversationId($input[$field])) {
                    throw new InvalidArgumentException("Scoped cancellation requires a valid {$field}.");
                }
                $scope[$field] = $input[$field];
            }
        }

        return $scope + [
            'playthrough_id' => $playthroughId,
            'request_id' => self::optionalId($input['request_id'] ?? null, 'request_id'),
            'chain_id' => self::optionalId($input['chain_id'] ?? null, 'chain_id'),
            'gamets' => self::gameTime($input['gamets'] ?? null, 'gamets'),
            'gametm' => self::gameTime($input['gametm'] ?? null, 'gametm'),
            'reason' => $reason,
        ];
    }

    /**
     * Returns the requests to cancel: null for all of them, or the IDs named by request_id and chain_id.
     *
     * @return array<int, string>|null
     */
    private static function selectedRequestIds(?string $requestId, ?string $chainId): ?array
    {
        if ($chainId === null) {
            return $requestId === null ? null : [$requestId];
        }

        $chainRequestIds = DialogueRequest::findRequestIdsByChain($chainId);
        if ($requestId === null) {
            return $chainRequestIds;
        }

        return in_array($requestId, $chainRequestIds, true) ? [$requestId] : [];
    }

    /**
     * Marks the selected dialogue requests that are still in progress as cancelled.
     *
     * Requests that already have their reply keep the completed status, as
     * they do when a newer line cancels their undelivered message.
     *
     * @param array<int, string>|null $requestIds Null marks every request still in progress.
     */
    private function markRequestsCancelled(?array $requestIds): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($requestIds === null) {
            DialogueRequest::cancelPending($now, legacyOnly: true);

            return;
        }
        foreach ($requestIds as $requestId) {
            DialogueRequest::markCancelled($requestId, $now);
        }
    }

    /**
     * Cancels the pending NPC reply events of the cancelled messages and returns how many changed.
     *
     * The messages are already cancelled, so the DLL can no longer receive
     * those replies; a failure here is only logged, as in /dialogue/request.
     *
     * @param array<int, int> $messageIds
     * @param array{gamets: int, gametm: int, reason: string} $cancel
     */
    private function cancelReplies(array $messageIds, array $cancel): int
    {
        if ($messageIds === []) {
            return 0;
        }
        try {
            return ($this->cancelReplies)(
                $messageIds,
                $cancel['reason'],
                ['cancel_gamets' => $cancel['gamets'], 'cancel_gametm' => $cancel['gametm']]
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, self::LOG_CLASSIFIER, 'NPC reply events not cancelled: ' . $exception->getMessage());

            return 0;
        }
    }

    /**
     * Returns an optional identifier of at most MAX_ID_LENGTH characters.
     */
    private static function optionalId(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > self::MAX_ID_LENGTH) {
            throw new InvalidArgumentException("The {$field} field must be a non-empty string of at most 128 characters.");
        }

        return trim($value);
    }

    /**
     * Returns a non-negative integer game time.
     */
    private static function gameTime(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException("The {$field} field must be a non-negative integer.");
        }

        return $value;
    }
}
