<?php

/**
 * Inspect: the NPC walks to an actor it can see and looks at it, then says what it noticed.
 *
 * Offered to a game that reads dialogue.action, on a direct typed or spoken player line.
 * Two-step mode names the target on the second call. Single-step mode names it on the reply.
 * Either way the server keeps only one actor from the list the game captured for the line and
 * sends that runtime ID. The game walks the NPC there, reads what is visible (the worn gear of a
 * living actor, the whole inventory of a dead one) and posts the reading to dialogue/observe as
 * an "action_result", bound to the dialogue.action message; the NPC then comments on it.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ContextManager\NearbyCreatures;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\MessageHandler\Message\MessageStatus;

final class InspectAction
{
    /** The action name. */
    public const ACTION = 'inspect';

    /** The dialogue.action field the game reads. */
    public const RESULT_FIELD = 'inspect';

    /** The input_mode of the follow-up observation the game sends. */
    public const INPUT_MODE = 'action_result';

    /** The request field that names the dialogue.action message the observation answers. */
    public const MESSAGE_FIELD = 'action_message_id';

    /** The longest observation the game may send, in bytes. */
    public const MAX_OBSERVATION_BYTES = 4096;

    /** How long after the action the observation is still accepted, in seconds. */
    public const OBSERVATION_LIFETIME = 120;

    /** Shown in the prompt's action list only while the game reads dialogue.action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Walk to someone or a body nearby and look at what they wear or carry.',
            'description' => 'Walk up to one nearby person, creature or body and look at it closely: '
                . 'a living one shows only what it wears and wields, a dead one everything it carries. '
                . 'Use when the player asks you to check, search or look over someone, or you want to search a corpse.',
            'arguments' => [
                'target' => 'The exact name of the actor to inspect, from nearby_actors.',
            ],
        ],
    ];

    /**
     * Returns the inspect action for the prompt.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * Returns the actors the NPC may inspect on this line: the player, the managed NPCs present and
     * the other actors nearby (creatures, the dead), each as {rid, name, dead}; never the NPC itself.
     *
     * @param array<string, mixed> $input The dialogue request.
     * @return list<array{rid: string, name: string, dead: bool}>
     */
    public static function candidates(array $input, string $ownerRid): array
    {
        $candidates = [];
        $playerName = $input['dialogue']['speaker_name'] ?? null;
        if (($input['dialogue']['speaker_rid'] ?? null) === RuntimeId::PLAYER && is_string($playerName) && trim($playerName) !== '') {
            $candidates[RuntimeId::PLAYER] = ['rid' => RuntimeId::PLAYER, 'name' => trim($playerName), 'dead' => false];
        }
        foreach ($input['actors']['present'] ?? [] as $actor) {
            $rid = is_array($actor) ? RuntimeId::tryParse($actor['rid'] ?? null) : null;
            $name = is_array($actor) && is_string($actor['name'] ?? null) ? trim($actor['name']) : '';
            if ($rid !== null && $name !== '' && $rid->value !== $ownerRid) {
                $candidates[$rid->value] ??= ['rid' => $rid->value, 'name' => $name, 'dead' => false];
            }
        }
        foreach (NearbyCreatures::fromRequest($input) as $actor) {
            if ($actor['rid'] !== $ownerRid) {
                $candidates[$actor['rid']] ??= ['rid' => $actor['rid'], 'name' => $actor['name'], 'dead' => $actor['dead']];
            }
        }

        return array_values($candidates);
    }

    /**
     * Returns the candidate the second call named, by exact rid or a single
     * case-insensitive name match ("the wolf" also finds "Wolf"); null when none or several match.
     *
     * @param list<array{rid: string, name: string, dead: bool}> $candidates
     * @return array{rid: string, name: string, dead: bool}|null
     */
    public static function match(string $target, array $candidates): ?array
    {
        $target = trim($target);
        if ($target === '') {
            return null;
        }
        foreach ($candidates as $candidate) {
            if ($candidate['rid'] === strtoupper($target)) {
                return $candidate;
            }
        }
        $wanted = self::nameKey($target);
        $found = array_values(array_filter($candidates, static fn (array $candidate): bool => self::nameKey($candidate['name']) === $wanted));

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Resolves a single-step reply to one actor captured for this line.
     *
     * The reply must name that actor in action_target, by exact runtime ID or one unambiguous name.
     * A mode, item, amount or any other target field rejects the choice. Null leaves no inspection.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string, dead: bool}> $candidates
     * @return array{rid: string, name: string, dead: bool}|null
     */
    public static function singleStepTarget(array $reply, array $candidates): ?array
    {
        if (($reply['action'] ?? null) !== self::ACTION || self::hasExtraArguments($reply)) {
            return null;
        }
        $target = $reply['action_target'] ?? null;
        if (!is_string($target)) {
            return null;
        }

        return self::match($target, $candidates);
    }

    /**
     * True when a single-step reply filled a field inspect does not take.
     *
     * action_target is the only argument. An empty string and a zero amount leave a field unused.
     *
     * @param array<string, mixed> $reply
     */
    public static function hasExtraArguments(array $reply): bool
    {
        foreach (['mode', 'action_item', 'target', 'item'] as $field) {
            if (!array_key_exists($field, $reply)) {
                continue;
            }
            $value = $reply[$field];
            if (is_string($value)) {
                if (trim($value) !== '') {
                    return true;
                }
                continue;
            }
            if ($value !== null) {
                return true;
            }
        }
        if (!array_key_exists('amount', $reply)) {
            return false;
        }
        $amount = $reply['amount'];

        return $amount !== null && $amount !== '' && $amount !== 0 && $amount !== 0.0 && $amount !== '0';
    }

    /**
     * Builds the dialogue.action field for an inspection of $target.
     *
     * @param array{rid: string, name: string, dead: bool} $target
     * @return array<string, mixed>
     */
    public static function result(array $target): array
    {
        return [self::RESULT_FIELD => ['target_rid' => $target['rid'], 'target_name' => $target['name']]];
    }

    /**
     * Checks that a follow-up observation answers a dialogue.action inspect message this server sent
     * for the same session and NPC, and returns that message's inspect fields, or null.
     *
     * @param array<string, mixed> $input The observation request.
     * @return array{target_rid: string, target_name: string, chain_id: string}|null
     */
    public static function boundAction(array $input, \DateTimeImmutable $now): ?array
    {
        $messageId = $input[self::MESSAGE_FIELD] ?? null;
        if (!is_int($messageId) || $messageId < 1) {
            return null;
        }
        $message = QueuedMessage::findById($messageId);
        $payload = $message?->getPayload();
        if ($message === null || $message->getMessageType() !== DialogueActions::MESSAGE_TYPE || !is_array($payload)
            || !in_array($message->getStatus(), [MessageStatus::Completed, MessageStatus::Delivered], true)) {
            return null;
        }
        $completed = $message->getCompletedAt();
        $result = is_array($payload['result'] ?? null) ? $payload['result'] : [];
        $inspect = is_array($result[self::RESULT_FIELD] ?? null) ? $result[self::RESULT_FIELD] : null;
        if ($completed === null || $now->getTimestamp() - $completed->getTimestamp() > self::OBSERVATION_LIFETIME
            || ($result['action'] ?? null) !== self::ACTION || $inspect === null
            || ($payload['session_id'] ?? null) !== ($input['session_id'] ?? null)
            || ($result['owner_rid'] ?? null) !== ($input['routing']['listener_rid'] ?? null)
            || !is_string($inspect['target_rid'] ?? null) || !is_string($inspect['target_name'] ?? null)) {
            return null;
        }

        return ['target_rid' => $inspect['target_rid'], 'target_name' => $inspect['target_name'], 'chain_id' => (string) $payload['chain_id']];
    }

    /**
     * Lower-case name without a leading article or punctuation, for a loose match.
     */
    private static function nameKey(string $name): string
    {
        $name = mb_strtolower(trim($name), 'UTF-8');
        $name = preg_replace('/^(the|a|an)\s+/u', '', $name) ?? $name;

        return preg_replace('/[^\p{L}\p{N}]+/u', '', $name) ?? $name;
    }
}
