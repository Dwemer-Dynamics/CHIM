<?php

/**
 * Holds one validated game event before its references are resolved and it is stored.
 *
 * Only the common fields are checked here. What each core event type needs in
 * its payload is checked by that type's normalizer. An event of a type an
 * plugin declared is checked here against the declared fields, because
 * such a type has no normalizer.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ContextManager\Normalizer\QuestJournalEventNormalizer;
use Chim\Managers\ContextManager\Normalizer\QuestObjectiveEventNormalizer;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\LocationObservation;
use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;

final class ContextEventInput
{
    // The request type of the context/event endpoint.
    public const GAME_REQUEST_TYPE = 'context.event';
    // The bounds of a context/event request body: its size in bytes and its JSON nesting.
    public const MAX_REQUEST_BYTES = 65536;
    public const MAX_REQUEST_DEPTH = 16;
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    private const ROLE_PATTERN = '/^[a-z][a-z_]{0,31}$/';
    private const MAX_ID_LENGTH = 128;
    // Game hours after which an idle action of the player or an NPC leaves prompts, unless the event sent its own
    // lifetime. Like any short-lived event it is also left out of memories, diaries and biographies.
    private const IDLE_ACTION_HOURS = [
        'draw_weapon' => 1, 'sheathe_weapon' => 1, 'use_furniture' => 1, 'leave_furniture' => 1,
        'consume_item' => 6, 'harvest' => 6,
    ];
    // Game hours a background bark (an ambient line that is not part of a scene) stays in prompts.
    private const BARK_HOURS = 6;
    // The ambient topic kinds that are barks; scene lines, and lines from a game that sends no kind, never expire.
    private const BARK_KINDS = ['hello', 'combat', 'detection', 'misc'];

    /**
     * Keeps already validated values; use fromArray() to create one.
     *
     * A character is given either by rid, still to be resolved, or by an
     * already known character_id, as the dialogue endpoint has.
     *
     * @param array<int, array{rid: string|null, character_id: int|null, role: string}> $characters
     * @param array<int, array{rid: string|null, character_id: int|null}> $party
     * @param array<string, mixed> $payload The event as the game described it, stored unchanged except that
     *     the observed fields of a location event are in their canonical form.
     * @param string $typeName The event type as it is stored: a core type's value, or a plugin type's full name.
     * @param ContextEventType|null $eventType The core type; null for a type a plugin declared.
     * @param EventTypeDefinition|null $pluginType The declaration of a plugin's type; null for a core type.
     * @param float|null $lifetimeHours Game hours after which this event is no longer offered to prompts, when it said so.
     */
    private function __construct(
        public readonly string $playthroughId,
        public readonly string $typeName,
        public readonly ?ContextEventType $eventType,
        public readonly ?EventTypeDefinition $pluginType,
        public readonly ?float $lifetimeHours,
        public readonly int $gamets,
        public readonly int $gametm,
        public readonly array $characters,
        public readonly array $party,
        public readonly ?int $locationId,
        public readonly array $payload,
        public readonly ?string $requestId,
        public readonly ?string $chainId,
    ) {
    }

    /**
     * Validates one event.
     *
     * Required: playthrough_id, event_type, gamets, gametm. Optional:
     * characters_present (list of {rid or character_id, role}), party (list of
     * {rid or character_id}), location_id, payload, request_id, chain_id, and
     * lifetime_hours (game hours after which the event is no longer offered to
     * prompts). An utterance_id from an older client is accepted and ignored.
     *
     * An event_type of the form plugin.<plugin id>.<name> is a type an
     * enabled plugin declared: its payload must fit the declared fields
     * and its characters must have the declared roles.
     *
     * @param array<string, mixed> $input
     * @param EventTypeRegistry|null $registry Where plugin types are looked up; the server's own when left out.
     * @throws InvalidArgumentException When a field is missing or invalid, or the event type is not allowed.
     */
    public static function fromArray(array $input, ?EventTypeRegistry $registry = null): self
    {
        $playthroughId = is_string($input['playthrough_id'] ?? null) ? strtolower(trim($input['playthrough_id'])) : '';
        if (preg_match(self::UUID_PATTERN, $playthroughId) !== 1) {
            throw new InvalidArgumentException('The playthrough_id field must be a UUID.');
        }

        $typeName = is_string($input['event_type'] ?? null) ? $input['event_type'] : '';
        $eventType = ContextEventType::tryFrom($typeName);
        $pluginType = $eventType === null ? self::pluginType($typeName, $registry) : null;
        if ($eventType === null && $pluginType === null) {
            throw new InvalidArgumentException('The event_type field must be one of: '
                . implode(', ', array_map(static fn (ContextEventType $type): string => $type->value, ContextEventType::cases())) . '.');
        }

        $locationId = $input['location_id'] ?? null;
        if ($locationId !== null && (!is_int($locationId) || $locationId < 1)) {
            throw new InvalidArgumentException('The location_id field must be a positive integer.');
        }

        $payload = $input['payload'] ?? [];
        if (!is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            throw new InvalidArgumentException('The payload field must be an object.');
        }
        // A location event's observed fields are checked here, so a bad one is refused before anything is stored.
        if ($eventType === ContextEventType::Location) {
            $payload = array_replace($payload, LocationObservation::canonical($payload, 'payload'));
        }
        // The quest events keep only their listed fields, so any other one is refused here, before anything is stored.
        if ($eventType === ContextEventType::QuestObjectiveDisplayed) {
            $payload = QuestObjectiveEventNormalizer::canonicalPayload($payload);
        } elseif ($eventType === ContextEventType::QuestJournal) {
            $payload = QuestJournalEventNormalizer::canonicalPayload($payload);
        }
        // The common fields are read in the order they always were, so a bad event is refused for the same reason as before.
        $gamets = self::gameTime($input, 'gamets');
        $gametm = self::gameTime($input, 'gametm');
        $characters = self::references($input['characters_present'] ?? [], 'characters_present', true);
        if ($pluginType !== null) {
            $pluginType->checkPayload($payload);
            foreach ($pluginType->roles as $role) {
                if (!in_array($role, array_column($characters, 'role'), true)) {
                    throw new InvalidArgumentException("A {$typeName} event needs a character with the role {$role}.");
                }
            }
        }

        return new self(
            $playthroughId,
            $typeName,
            $eventType,
            $pluginType,
            self::lifetimeHours($input),
            $gamets,
            $gametm,
            $characters,
            self::references($input['party'] ?? [], 'party', false),
            $locationId,
            $payload,
            self::optionalId($input, 'request_id'),
            self::optionalId($input, 'chain_id'),
        );
    }

    /**
     * Validates an event sent by the DLL to the context/event endpoint.
     *
     * Besides the common checks, the DLL may only send events that the game
     * itself produces: "dialogue" lines are recorded by the server from
     * dialogue requests, and location_id belongs to the server's
     * LocationManager, so neither is accepted from the game. A quest objective
     * or journal is refused here too: QuestObjectiveIngress checks it as the
     * game sent it, before any plugin filter could change it.
     *
     * @param EventTypeRegistry|null $registry Where plugin types are looked up; the server's own when left out.
     * @throws InvalidArgumentException When the request is not a valid game event.
     */
    public static function fromGameRequest(mixed $input, ?EventTypeRegistry $registry = null): self
    {
        if (!is_array($input) || ($input['type'] ?? null) !== self::GAME_REQUEST_TYPE) {
            throw new InvalidArgumentException('The request type must be ' . self::GAME_REQUEST_TYPE . '.');
        }
        if (($input['event_type'] ?? null) === ContextEventType::Dialogue->value) {
            throw new InvalidArgumentException('dialogue events are recorded by the server; send ambient_dialogue for game-authored lines.');
        }
        if (($input['event_type'] ?? null) === ContextEventType::BookRead->value) {
            throw new InvalidArgumentException('book.read events are recorded by the server; send the book to books/read.');
        }
        if (array_key_exists('location_id', $input)) {
            throw new InvalidArgumentException('location_id is set by the server; send the location in the payload.');
        }
        // Its load and retry checks live in QuestObjectiveIngress; an event a plugin changed into one never gets past here.
        $quest = ContextEventType::tryFrom(is_string($input['event_type'] ?? null) ? $input['event_type'] : '');
        if (in_array($quest, ContextEventType::QUEST_EVENTS, true)) {
            throw new InvalidArgumentException("{$quest->value} events are accepted only as the game sent them.");
        }
        if (($input['event_type'] ?? null) === ContextEventType::EditorEvent->value) {
            throw new InvalidArgumentException('editor.event events are recorded by the NPC history editor.');
        }

        return self::fromArray($input, $registry);
    }

    /**
     * Returns the same event with the given people taking part in it, for a recorder that decides the audience itself.
     *
     * @param array<int, array{rid: string|null, character_id: int|null, role: string}> $characters
     */
    public function withCharacters(array $characters): self
    {
        return new self(
            $this->playthroughId,
            $this->typeName,
            $this->eventType,
            $this->pluginType,
            $this->lifetimeHours,
            $this->gamets,
            $this->gametm,
            $characters,
            $this->party,
            $this->locationId,
            $this->payload,
            $this->requestId,
            $this->chainId,
        );
    }

    /**
     * Returns the game time from which the event is no longer offered to prompts, or null when it never expires.
     *
     * The event's own lifetime wins over the one its plugin type declares. Of the core types only idle actions
     * (IDLE_ACTION_HOURS) and background barks (BARK_HOURS) have one, so an ordinary event never expires.
     */
    public function expiresGamets(): ?int
    {
        $hours = $this->lifetimeHours ?? $this->pluginType?->lifetimeHours ?? $this->coreLifetimeHours();

        return $hours === null ? null : $this->gamets + max(1, (int) round($hours * WorldManager::GAMETS_PER_HOUR));
    }

    /**
     * Returns the lifetime a core event gets without one of its own: idle actions and ambient barks.
     */
    private function coreLifetimeHours(): ?int
    {
        $action = $this->payload['action'] ?? null;
        if (($this->eventType === ContextEventType::PlayerAction || $this->eventType === ContextEventType::NpcAction)
            && is_string($action) && isset(self::IDLE_ACTION_HOURS[$action])) {
            return self::IDLE_ACTION_HOURS[$action];
        }
        if ($this->eventType === ContextEventType::AmbientDialogue && in_array($this->payload['topic_kind'] ?? null, self::BARK_KINDS, true)) {
            return self::BARK_HOURS;
        }

        return null;
    }

    /**
     * Tells whether a character with this role takes part in the event.
     */
    public function hasRole(string $role): bool
    {
        foreach ($this->characters as $character) {
            if ($character['role'] === $role) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the declaration of a plugin's event type, or null when the name is not of that form.
     *
     * The registry is only asked for names of the form plugin.<id>.<name>, so
     * core events never load it.
     *
     * @throws InvalidArgumentException When the name has that form but no enabled plugin declares the type.
     */
    private static function pluginType(string $typeName, ?EventTypeRegistry $registry): ?EventTypeDefinition
    {
        if (!EventTypeRegistry::isPluginTypeName($typeName)) {
            return null;
        }
        $definition = ($registry ?? EventTypeRegistry::createDefault())->find($typeName);
        if ($definition === null) {
            throw new InvalidArgumentException("The event type {$typeName} is not declared by an enabled plugin.");
        }

        return $definition;
    }

    /**
     * Returns the event's own lifetime in game hours, or null when it sent none.
     *
     * @param array<string, mixed> $input
     * @throws InvalidArgumentException When the lifetime is not a number above 0 and within the longest lifetime.
     */
    private static function lifetimeHours(array $input): ?float
    {
        $hours = $input['lifetime_hours'] ?? null;
        if ($hours === null) {
            return null;
        }
        if ((!is_int($hours) && !is_float($hours)) || !is_finite((float) $hours) || $hours <= 0 || $hours > EventTypeDefinition::MAX_LIFETIME_HOURS) {
            throw new InvalidArgumentException('The lifetime_hours field must be a number above 0 and at most ' . EventTypeDefinition::MAX_LIFETIME_HOURS . '.');
        }

        return (float) $hours;
    }

    /**
     * Returns a required non-negative game time; server time never replaces it.
     *
     * @param array<string, mixed> $input
     */
    private static function gameTime(array $input, string $field): int
    {
        $value = $input[$field] ?? null;
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException("The {$field} field must be a non-negative integer.");
        }

        return $value;
    }

    /**
     * Validates a list of characters, each given by rid or by character_id.
     *
     * The rid is normalized to eight uppercase hex digits, so the same actor is
     * always stored the same way.
     *
     * @return array<int, array{rid: string|null, character_id: int|null, role?: string}>
     */
    private static function references(mixed $entries, string $field, bool $withRole): array
    {
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new InvalidArgumentException("The {$field} field must be a list.");
        }

        $references = [];
        foreach ($entries as $index => $entry) {
            $characterId = is_array($entry) ? ($entry['character_id'] ?? null) : null;
            $rid = is_array($entry) && $characterId === null ? RuntimeId::tryParse($entry['rid'] ?? null) : null;
            if ((!is_int($characterId) || $characterId < 1) && $rid === null) {
                throw new InvalidArgumentException("{$field}[{$index}] needs a hexadecimal rid or a positive character_id.");
            }

            $reference = ['rid' => $rid?->value, 'character_id' => $rid === null ? $characterId : null];
            if ($withRole) {
                $role = $entry['role'] ?? null;
                if (!is_string($role) || preg_match(self::ROLE_PATTERN, $role) !== 1) {
                    throw new InvalidArgumentException("{$field}[{$index}].role must be a lowercase word, such as speaker.");
                }
                $reference['role'] = $role;
            }
            $references[] = $reference;
        }

        return $references;
    }

    /**
     * Returns an optional identifier such as request_id, or null when it is absent or empty.
     *
     * @param array<string, mixed> $input
     */
    private static function optionalId(array $input, string $field): ?string
    {
        $value = $input[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || strlen(trim($value)) > self::MAX_ID_LENGTH) {
            throw new InvalidArgumentException("The {$field} field must be text of up to " . self::MAX_ID_LENGTH . ' characters.');
        }

        return trim($value) === '' ? null : trim($value);
    }
}
