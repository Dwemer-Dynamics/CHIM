<?php

/**
 * Decides whether a spell cast the game reports is left unrecorded, from the two global spell settings.
 *
 * The game reports a cast as an npc.action or player.action whose action is
 * cast_spell and whose spell field holds the spell's name. With
 * context.record.npc_spell_casts off, an NPC's cast is not stored; the
 * player's always is, as in the original CHIM. A spell named in
 * context.record.ignored_spells is not stored for anyone. The whole name is
 * compared, ignoring case, so a listed name never matches an actor, a target
 * or any other event. Events already stored are never touched.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ConfigManager\ConfigManager;

final class SpellCastPolicy
{
    // The action the game reports for a spell cast.
    public const CAST_SPELL_ACTION = 'cast_spell';

    /**
     * Keeps the settings as they apply now.
     *
     * @param list<string> $ignoredSpells Lower-case whole spell names.
     */
    private function __construct(
        private readonly bool $recordNpcCasts,
        private readonly array $ignoredSpells,
    ) {
    }

    /**
     * Tells whether this event is a core npc.action or player.action spell cast.
     *
     * Needs no settings, so a caller can check it before reading them.
     */
    public static function isSpellCast(ContextEventInput $input): bool
    {
        return ($input->eventType === ContextEventType::NpcAction || $input->eventType === ContextEventType::PlayerAction)
            && ($input->payload['action'] ?? null) === self::CAST_SPELL_ACTION;
    }

    /**
     * Reads the global settings once for one event.
     *
     * The switch stays on unless it is stored as false. The list is checked
     * again like a new value, so a malformed stored list ignores nothing
     * rather than part of it.
     */
    public static function fromSettings(ConfigManager $config): self
    {
        $key = ConfigManager::CONTEXT_RECORD_IGNORED_SPELLS;
        $names = $config->appliedOverride($key, [ConfigManager::OVERRIDES_FIELD => [$key => $config->get($key)]]);

        return self::of(
            $config->get(ConfigManager::CONTEXT_RECORD_NPC_SPELL_CASTS) !== false,
            is_array($names) ? $names : []
        );
    }

    /**
     * Builds a policy from values already validated, such as in tests.
     *
     * @param list<string> $ignoredSpells Whole spell names, in any case.
     */
    public static function of(bool $recordNpcCasts, array $ignoredSpells): self
    {
        return new self($recordNpcCasts, array_map(static fn (string $name): string => mb_strtolower(trim($name), 'UTF-8'), $ignoredSpells));
    }

    /**
     * Tells whether this event is a spell cast the settings leave unrecorded.
     *
     * Only the core npc.action and player.action types with the cast_spell
     * action are looked at; every other event, plugin types included, is
     * always recorded.
     */
    public function ignores(ContextEventInput $input): bool
    {
        if (!self::isSpellCast($input)) {
            return false;
        }
        if ($input->eventType === ContextEventType::NpcAction && !$this->recordNpcCasts) {
            return true;
        }
        $spell = $input->payload['spell'] ?? null;

        return is_string($spell) && in_array(mb_strtolower(trim($spell), 'UTF-8'), $this->ignoredSpells, true);
    }
}
