<?php

/**
 * Records the lines of a dialogue request as "dialogue" context events.
 *
 * The player's line is stored as spoken as soon as the request is accepted:
 * the player already typed or said it, so it has happened. The NPC reply is
 * stored pending just before its message is completed, with the message ID in
 * the metadata, so the game's playback confirmation can always find and close it.
 * Both keep the request's conversation_id, when it has a valid one, in the same
 * metadata. Only opted-in lines participate in explicit memory grouping.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Lib\PlayerName;
use Chim\Managers\ActionsManager\DirectorScenePerformance;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\Normalizer\DialogueEventNormalizer;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class DialogueEventRecorder
{
    // Reason stored with the player's line, which is spoken without waiting for the game.
    public const PLAYER_INPUT = 'player_input';
    private const PRESENT = 'present';

    /**
     * Uses the given manager to store the events.
     */
    public function __construct(private readonly ContextManager $contextManager)
    {
    }

    /**
     * Creates a recorder with the default ContextManager.
     */
    public static function createDefault(): self
    {
        return new self(ContextManager::createDefault());
    }

    /**
     * Records the player's line of a dialogue request as spoken and returns its event.
     *
     * @param array<string, mixed> $request The validated dialogue.request input.
     * @throws InvalidArgumentException When the request cannot form a dialogue event.
     */
    public function recordPlayerLine(
        string $playthroughId,
        array $request,
        string $requestId,
        string $speakerRid,
        ?string $listenerRid
    ): ContextEvent {
        $event = $this->contextManager->record(
            self::playerLineInput($playthroughId, $request, $requestId, $speakerRid, $listenerRid),
            self::conversationMetadata($request)
        );
        $this->contextManager->markDialogueSpoken((int) $event->getId(), SpeechConfirmation::Confirmed, self::PLAYER_INPUT);

        return $event;
    }

    /**
     * Records the NPC reply of a dialogue message about to be completed as pending and returns its event.
     *
     * @param array<string, mixed> $request The validated dialogue.request input.
     * @param array<string, mixed> $speech The speech object of the dialogue.result payload.
     * @param string|null $contextText The history text of a line presented in parts (see npcReplyInput()); null keeps speech.text.
     * @param array<string, mixed>|null $proof Server-side narration proof. When set, the pending line stores no source text.
     * @throws InvalidArgumentException When the request cannot form a dialogue event.
     */
    public function recordNpcReply(
        string $playthroughId,
        array $request,
        string $requestId,
        int $messageId,
        string $speakerRid,
        ?string $listenerRid,
        array $speech,
        ?string $contextText = null,
        bool $showInHistory = true,
        ?array $proof = null
    ): ContextEvent {
        $metadata = [ContextManager::MESSAGE_ID => $messageId, ...self::conversationMetadata($request)];
        if ($proof !== null) {
            $metadata['inline_narration_proof'] = $proof;
        } elseif ($contextText !== null && $contextText !== ($speech['text'] ?? null)) {
            // Record the spoken text separately from a marked history projection for quest evidence.
            $metadata['projected_speech'] = $speech['text'] ?? null;
            $metadata['projected_history_hash'] = hash('sha256', $contextText);
        }

        return $this->contextManager->record(
            self::npcReplyInput(
                $playthroughId,
                $request,
                $requestId,
                $speakerRid,
                $listenerRid,
                $speech,
                $contextText,
                $showInHistory,
                $proof !== null
            ),
            $metadata
        );
    }

    /**
     * Records one line of a Director scene the game reported as delivered, as spoken, and returns its event.
     *
     * The whole cast and the player witness it, so every NPC of the scene remembers it. In spectator mode
     * (player.spectator) the player is not there: the cast alone witnesses it, and a line the plan addressed to the
     * player is recorded as said aloud by its speaker. No message ID is kept: one queued plan carries every line of the scene.
     *
     * @param array<string, mixed> $plan The stored plan: playthrough_id, chain_id and cast.
     * @param array<string, mixed> $line Its spoken line.
     * @param list<array{rid: string}>|null $hearers Verified witnesses, or null for legacy cast-wide history.
     * @throws InvalidArgumentException When the line cannot form a dialogue event.
     */
    public function recordSceneLine(array $plan, array $line, string $requestId, int $gamets, int $gametm, ?array $hearers = null): ContextEvent
    {
        $delivery = is_array($line[DirectorScenePerformance::DELIVERY] ?? null) ? $line[DirectorScenePerformance::DELIVERY] : [];
        $spectating = (new ConfigManager())->get(ConfigManager::PLAYER_SPECTATOR) === true;
        $present = $hearers ?? $plan['cast'];
        $addressee = $line['listener_rid'] ?? RuntimeId::PLAYER;
        $addresseeName = PlayerName::forDisplay();
        if ($spectating) {
            $present = array_values(array_filter($present, static fn (mixed $actor): bool => ($actor['rid'] ?? null) !== RuntimeId::PLAYER));
            $addressee = $line['listener_rid'] ?? $line['speaker_rid'];
            $addresseeName = $line['listener_rid'] === null ? $line['speaker_name'] : $addresseeName;
        } else {
            $present[] = ['rid' => RuntimeId::PLAYER];
        }
        $event = $this->contextManager->record(self::npcReplyInput(
            $plan['playthrough_id'],
            [
                'gamets' => $gamets,
                'gametm' => $gametm,
                'chain_id' => $plan['chain_id'],
                'routing' => ['listener_name' => $line['speaker_name']],
                'dialogue' => ['speaker_name' => $addresseeName],
                'actors' => ['present' => $present],
            ],
            $requestId,
            $addressee,
            $line['speaker_rid'],
            [
                'text' => $line['text'],
                'listener_name' => $line['listener_rid'] === null ? null : $line['listener_name'],
                'mood' => $delivery['emotion'] ?? null,
                'emotion_intensity' => $delivery['emotion_intensity'] ?? null,
                'lang' => $delivery['lang'] ?? null,
            ]
        ), isset($plan['conversation_id']) ? self::conversationMetadata($plan) + ['scene_line' => $line['line']] : []);
        if (!$this->contextManager->markDialogueSpoken((int) $event->getId(), SpeechConfirmation::Confirmed)
            && isset($plan['conversation_id'])) {
            throw new \RuntimeException('Could not confirm the delivered scene line.');
        }

        return $event;
    }

    /**
     * Returns the event metadata that names the request's conversation, or nothing without a valid conversation_id.
     *
     * The dialogue endpoint has already validated the field; an invalid value here is left out rather than stored.
     *
     * @param array<string, mixed> $request
     * @return array{conversation_id?: string, multichat?: true}
     */
    public static function conversationMetadata(array $request): array
    {
        $conversationId = $request['conversation_id'] ?? null;

        if (!DialogueContextRequest::isConversationId($conversationId)) {
            return [];
        }

        return [ContextManager::CONVERSATION_ID => $conversationId] + (isset($request['multichat']) ? ['multichat' => true] : []);
    }

    /**
     * Builds the event of the player's line: the player speaks to the routing listener.
     *
     * @param array<string, mixed> $request
     */
    public static function playerLineInput(
        string $playthroughId,
        array $request,
        string $requestId,
        string $speakerRid,
        ?string $listenerRid
    ): ContextEventInput {
        return self::input($playthroughId, $request, $requestId, $speakerRid, $listenerRid, [
            'text' => $request['dialogue']['text'] ?? null,
            'speaker_name' => $request['dialogue']['speaker_name'] ?? null,
            'listener_name' => $request['routing']['listener_name'] ?? null,
            'input_mode' => $request['dialogue']['input_mode'] ?? null,
        ], NearbyCreatures::fromRequest($request));
    }

    /**
     * Builds the event of the NPC reply: the routing listener answers the player, or the listener of a split line.
     *
     * @param array<string, mixed> $request
     * @param array<string, mixed> $speech
     * @param string|null $contextText The text the history keeps for a line presented in inline narration parts, given
     *                                 explicitly by the caller: the line's context projection (InlineNarration::project()).
     *                                 Null, as for every other line, keeps speech.text, the source line. An explicit
     *                                 empty or whitespace-only override is rejected (it throws) rather than falling back
     *                                 to speech.text when the line is visible in history.
     * @param bool $showInHistory False keeps the stored line out of prompts. A direction-only reply with history off uses it.
     * @param bool $placeholder True stores no line text until a narration receipt proves what was delivered.
     * @throws InvalidArgumentException When the request has no listener to reply, or a visible $contextText is empty.
     */
    public static function npcReplyInput(
        string $playthroughId,
        array $request,
        string $requestId,
        string $speakerRid,
        ?string $listenerRid,
        array $speech,
        ?string $contextText = null,
        bool $showInHistory = true,
        bool $placeholder = false
    ): ContextEventInput {
        if ($listenerRid === null) {
            throw new InvalidArgumentException('The NPC reply has no speaker: the request has no routing listener.');
        }
        if ($showInHistory && !$placeholder && $contextText !== null && trim($contextText) === '') {
            throw new InvalidArgumentException('The context projection of an NPC reply cannot be empty.');
        }

        return self::input($playthroughId, $request, $requestId, $listenerRid, $speakerRid, [
            'text' => $placeholder
                ? DialogueEventNormalizer::PENDING_PLACEHOLDER
                : ($showInHistory ? ($contextText ?? $speech['text'] ?? null) : null),
            'show_in_history' => $placeholder || !$showInHistory ? false : null,
            'speaker_name' => $request['routing']['listener_name'] ?? null,
            // A reply split among several listeners names the listener of each line.
            'listener_name' => $speech['listener_name'] ?? $request['dialogue']['speaker_name'] ?? null,
            'mood' => $speech['mood'] ?? null,
            'emotion_intensity' => $speech['emotion_intensity'] ?? null,
            'lang' => $speech['lang'] ?? null,
            'gesture' => $speech['gesture'] ?? null,
            // An idle NPC's bored line and an NPC's quest comment are automatic comments too: kept out of exchange counts like one.
            'source' => match ($request['type'] ?? null) {
                'dialogue.companion_comment', 'dialogue.npc_bored', 'dialogue.event_comment', 'dialogue.quest_comment',
                'dialogue.plugin_comment' => 'companion_comment',
                'dialogue.npc_greeting' => 'npc_greeting',
                default => null,
            },
        ]);
    }

    /**
     * Builds a dialogue event at the request's game time; empty payload values are left out.
     * $nearby, the creatures and enemies around the player (NearbyCreatures), is kept as payload.nearby when not empty.
     *
     * @param array<string, mixed> $request
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $nearby
     */
    private static function input(
        string $playthroughId,
        array $request,
        string $requestId,
        string $speakerRid,
        ?string $listenerRid,
        array $payload,
        array $nearby = []
    ): ContextEventInput {
        $hidden = ($payload['show_in_history'] ?? true) === false;
        unset($payload['show_in_history']);
        $payload = array_filter($payload, static fn (mixed $value): bool => is_string($value) && trim($value) !== '');
        if ($hidden) {
            $payload['show_in_history'] = false;
        }
        if ($nearby !== []) {
            $payload['nearby'] = $nearby;
        }

        return ContextEventInput::fromArray([
            'playthrough_id' => $playthroughId,
            'event_type' => ContextEventType::Dialogue->value,
            'gamets' => $request['gamets'] ?? null,
            'gametm' => $request['gametm'] ?? null,
            'characters_present' => self::characters($request, $speakerRid, $listenerRid),
            'party' => array_map(
                static fn (string $rid): array => ['rid' => $rid],
                self::rids($request['actors']['companions'] ?? [])
            ),
            'payload' => $payload,
            'request_id' => $requestId,
            'chain_id' => $request['chain_id'] ?? null,
        ]);
    }

    /**
     * Lists the speaker, the listener, and the other present actors once each.
     *
     * @param array<string, mixed> $request
     * @return array<int, array{rid: string, role: string}>
     */
    private static function characters(array $request, string $speakerRid, ?string $listenerRid): array
    {
        $characters = [['rid' => self::canonical($speakerRid), 'role' => 'speaker']];
        if ($listenerRid !== null && self::canonical($listenerRid) !== $characters[0]['rid']) {
            $characters[] = ['rid' => self::canonical($listenerRid), 'role' => 'listener'];
        }
        $known = array_column($characters, 'rid');
        // An actor the game marks out of earshot (hears: false, from the Speech mode) stays out of the line's history.
        $hearing = array_filter(
            is_array($request['actors']['present'] ?? null) ? $request['actors']['present'] : [],
            static fn (mixed $actor): bool => !is_array($actor) || ($actor['hears'] ?? true) !== false
        );
        foreach (self::rids($hearing) as $rid) {
            if (!in_array($rid, $known, true)) {
                $characters[] = ['rid' => $rid, 'role' => self::PRESENT];
                $known[] = $rid;
            }
        }

        return $characters;
    }

    /**
     * Returns the distinct valid rids of a list of actors; entries without one are skipped.
     *
     * @return array<int, string>
     */
    private static function rids(mixed $actors): array
    {
        if (!is_array($actors)) {
            return [];
        }

        $rids = [];
        foreach ($actors as $actor) {
            $rid = is_array($actor) ? RuntimeId::tryParse($actor['rid'] ?? null)?->value : null;
            if ($rid !== null && !in_array($rid, $rids, true)) {
                $rids[] = $rid;
            }
        }

        return $rids;
    }

    /**
     * Returns the canonical form of a rid, or the value unchanged so validation reports it.
     */
    private static function canonical(string $rid): string
    {
        return RuntimeId::tryParse($rid)?->value ?? $rid;
    }
}
