<?php

/**
 * Chooses the voice filter an NPC's reply is rendered with from the state the game read for that NPC.
 *
 * The DLL may read the answering NPC's state when it sends a line:
 * listener_voice_state on an ordinary direct dialogue.request and
 * responder_voice_state on each dialogue.rechat. Both name their owner_rid and
 * the session_id, chain_id, gamets and gametm of the request that carries
 * them, an optional form (normal, werewolf or vampire_lord) and the
 * in_combat, sneaking and resting flags. The state never repeats the
 * playthrough_id, so the server binds it to the request's captured
 * playthrough itself. A validated state that belongs to the NPC actually
 * answering this request replaces the saved filter for this reply only, as
 * HerikaServer 47eaae9 resolveActorTtsFilterPreset() does: a beast form
 * first, then resting keeps the saved filter, then combat, then sneaking,
 * else the saved filter. Filter selection does not read
 * npc.voice.automatic_actor_effects. A missing, malformed, unknown or
 * mismatched state (an older game, another request, playthrough or actor)
 * keeps the saved filter. The state is never stored, never written to the NPC and
 * never used for any other request.
 *
 * With the global setting context.include.transformation_state on (the
 * default, as HerikaServer's TRANSFORMATION_DETECTION), the same validated
 * state also tells the NPC answering this request that it is a werewolf or
 * vampire lord right now. That setting is read on its own; a failed read is
 * logged separately and leaves the form out. A normal or missing form adds
 * nothing, and earlier transformations are never read.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\ReferenceField;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class ActorVoiceState
{
    // The state of the NPC the player speaks to, on an ordinary direct dialogue.request.
    public const LISTENER_FIELD = 'listener_voice_state';
    // The state of the NPC answering one dialogue.rechat follow-up.
    public const RESPONDER_FIELD = 'responder_voice_state';
    // The global switch for the current form in the prompt, declared on by default in ConfigManager.
    public const FORM_SETTING = ConfigManager::CONTEXT_INCLUDE_TRANSFORMATION_STATE;

    // The largest state accepted, in bytes of compact JSON.
    private const MAX_JSON_BYTES = 512;
    // The fields a state repeats from the request that carries it; only these are compared with the state.
    private const TURN_FIELDS = ['session_id', 'chain_id', 'gamets', 'gametm'];
    // The beast forms and the filter each one is spoken with; normal has none.
    private const FORM_FILTERS = ['normal' => null, 'werewolf' => 'werewolf', 'vampire_lord' => 'vampire_lord'];
    // The fixed prompt line for each beast form; normal has none.
    private const FORM_PROMPTS = [
        'werewolf' => 'You are currently transformed into a werewolf.',
        'vampire_lord' => 'You are currently transformed into a vampire lord.',
    ];

    /**
     * Returns what a listener_voice_state must match on this direct player line, or null when the line cannot carry one.
     *
     * Only a direct standard or voice line from the player to one NPC qualifies,
     * as for the other private snapshots of that NPC. The same binding taken
     * again after the request filters must be identical, so a plugin can
     * neither move the state to another NPC, turn or playthrough nor keep it on
     * a changed line. A malformed line, such as one a plugin rewrote, has
     * no binding, so its state is dropped and the saved filter stays.
     *
     * @param array<string, mixed> $input The request as received.
     * @return array<string, mixed>|null
     */
    public static function listenerBinding(array $input): ?array
    {
        $dialogue = $input['dialogue'] ?? null;
        $routing = $input['routing'] ?? null;
        if (!is_array($dialogue) || !is_array($routing) || ($routing['target_mode'] ?? null) !== 'direct'
            || !in_array($dialogue['input_mode'] ?? null, ['standard', 'voice'], true)) {
            return null;
        }
        try {
            $speaker = RuntimeId::tryParse(ReferenceField::readRid(
                $dialogue, 'speaker', 'speaker_rid', ActorReferenceResolver::REFERENCE_TYPE
            ))?->value;
            $owner = RuntimeId::tryParse(ReferenceField::readRid(
                $routing, 'listener', 'listener_rid', ActorReferenceResolver::REFERENCE_TYPE
            ))?->value;
        } catch (InvalidArgumentException) {
            return null;
        }
        if ($speaker !== RuntimeId::PLAYER || $owner === null) {
            return null;
        }

        return self::binding($owner, $input);
    }

    /**
     * Returns what a responder_voice_state must match on one accepted Rechat follow-up.
     *
     * The follow-up must still name the playthrough captured from its wire
     * body before the server built it; otherwise it has no binding.
     *
     * @param string $responderRid The responder the server approved for this follow-up.
     * @param array<string, mixed> $input The follow-up with its checked session, chain and game times.
     * @param string $capturedPlaythroughId The canonical playthrough_id read from the follow-up's wire body.
     * @return array<string, mixed>|null
     */
    public static function responderBinding(string $responderRid, array $input, string $capturedPlaythroughId): ?array
    {
        $binding = self::binding($responderRid, $input);

        return $binding !== null && $binding['playthrough_id'] === $capturedPlaythroughId ? $binding : null;
    }

    /**
     * Returns the canonical state when it is well formed and matches the binding, or null otherwise.
     *
     * It never throws: a state that cannot be used only leaves the saved filter in place.
     *
     * @param mixed $value The state as decoded from the request (associative arrays).
     * @param array<string, mixed>|null $binding From listenerBinding() or responderBinding().
     * @return array{owner_rid: string, form: ?string, in_combat: bool, sneaking: bool, resting: bool}|null
     */
    public static function validate(mixed $value, ?array $binding): ?array
    {
        if ($binding === null || !is_array($value) || array_is_list($value)) {
            return null;
        }
        try {
            if (strlen(json_encode($value, JSON_THROW_ON_ERROR)) > self::MAX_JSON_BYTES) {
                return null;
            }
        } catch (JsonException) {
            return null;
        }
        $form = $value['form'] ?? null;
        if (($form !== null && (!is_string($form) || !array_key_exists($form, self::FORM_FILTERS)))
            || !is_bool($value['in_combat'] ?? null) || !is_bool($value['sneaking'] ?? null) || !is_bool($value['resting'] ?? null)) {
            return null;
        }
        // Both sides are compared exactly as sent: a state read for another turn or time is stale here.
        if (RuntimeId::tryParse($value['owner_rid'] ?? null)?->value !== $binding['owner_rid']) {
            return null;
        }
        foreach (self::TURN_FIELDS as $field) {
            if (!array_key_exists($field, $value) || $value[$field] !== $binding[$field]) {
                return null;
            }
        }

        return [
            'owner_rid' => $binding['owner_rid'],
            'form' => $form,
            'in_combat' => $value['in_combat'],
            'sneaking' => $value['sneaking'],
            'resting' => $value['resting'],
        ];
    }

    /**
     * Returns the filter to render this reply with: the state's effect when it applies, else the saved filter.
     *
     * A validated fresh state of the NPC that actually speaks this reply always
     * follows beast form, then resting (the saved filter), then combat, then
     * sneaking, else the saved filter. An absent state, or one that belongs to
     * another NPC, keeps the saved filter, including when that filter is dry.
     * A saved dragon filter is always kept: a dragon keeps its voice in a fight.
     * The caller passes the same result to every line.
     *
     * @param array{owner_rid: string, form: ?string, in_combat: bool, sneaking: bool, resting: bool}|null $state
     * @param string|null $speakerRid The NPC that actually speaks this reply.
     * @param string $saved The NPC's saved filter, already normalized.
     */
    public static function filterFor(?array $state, ?string $speakerRid, string $saved): string
    {
        if ($state === null || $speakerRid === null || $state['owner_rid'] !== $speakerRid || $saved === 'dragon') {
            return $saved;
        }

        return self::effect($state) ?? $saved;
    }

    /**
     * Returns the private prompt block saying the answering NPC is a werewolf or vampire lord now, or null.
     *
     * Only a state of the NPC that actually answers this reply counts, and only
     * a beast form; the setting is read only then. Nothing in the block comes
     * from the game but the choice between the two fixed lines.
     *
     * @param array{owner_rid: string, form: ?string, in_combat: bool, sneaking: bool, resting: bool}|null $state
     * @param string|null $replyRid The resolved NPC that answers this reply.
     * @param bool $compact Whether the prompt is written in the compact Markdown form.
     */
    public static function formContext(?array $state, ?string $replyRid, bool $compact, string $requestId): ?string
    {
        $form = $state['form'] ?? null;
        if ($state === null || $replyRid === null || $state['owner_rid'] !== $replyRid
            || !is_string($form) || !isset(self::FORM_PROMPTS[$form])
            || !self::enabled(self::FORM_SETTING, $requestId, 'transformation state unavailable', 'leaving the current form out')) {
            return null;
        }

        return PromptManager::formatSection('current_form', "<current_form>\n" . self::FORM_PROMPTS[$form] . "\n</current_form>", $compact);
    }

    /**
     * Returns the fixed filter the state calls for, or null when the saved one stays.
     *
     * The order is HerikaServer's: a beast form wins, a resting actor (asleep,
     * unconscious or dead) keeps its own voice, then combat, then sneaking.
     *
     * @param array{form: ?string, in_combat: bool, sneaking: bool, resting: bool} $state
     */
    public static function effect(array $state): ?string
    {
        $effect = match (true) {
            $state['form'] !== null && self::FORM_FILTERS[$state['form']] !== null => self::FORM_FILTERS[$state['form']],
            $state['resting'] => null,
            $state['in_combat'] => 'combat',
            $state['sneaking'] => 'sneaking',
            default => null,
        };

        // Only a selectable catalogue filter is ever returned.
        return $effect !== null && VoiceFilterCatalog::isKnown($effect) ? $effect : null;
    }

    /**
     * Builds what ties a state to its request: the owner, the request's canonical playthrough, and the
     * session, chain and game times the state must repeat.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null Null for the player, an empty reference or a missing or malformed
     *     playthrough_id, none of which answers with an NPC voice.
     */
    private static function binding(string $owner, array $input): ?array
    {
        $playthrough = is_string($input['playthrough_id'] ?? null) ? strtolower(trim($input['playthrough_id'])) : '';
        if ($owner === RuntimeId::PLAYER || $owner === '00000000'
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthrough) !== 1) {
            return null;
        }
        // The playthrough is bound but never compared with the state, which does not carry it.
        $binding = ['owner_rid' => $owner, 'playthrough_id' => $playthrough];
        foreach (self::TURN_FIELDS as $field) {
            $binding[$field] = $input[$field] ?? null;
        }

        return $binding;
    }

    /**
     * Tells whether a global setting is on; a failed read counts as off and is logged.
     */
    private static function enabled(string $key, string $requestId, string $problem, string $outcome): bool
    {
        try {
            return (new ConfigManager())->get($key) === true;
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActorVoiceState', "Request {$requestId}: {$problem} ("
                . $exception::class . "), {$outcome}.");

            return false;
        }
    }
}
