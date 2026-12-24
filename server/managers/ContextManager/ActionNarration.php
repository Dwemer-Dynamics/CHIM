<?php

/**
 * Words the fight and magic actions whose detail the game sends as fields rather than as a sentence.
 *
 * A kill may carry the weapon or spell of the blow, a kill move (finisher) and
 * a dragon or far stronger foe; a spell cast may name its target; a
 * reanimation names the one raised and its end; a return from the dead names
 * the NPC that came back. An action without such fields,
 * or whose actor is not known, is left to the game's own description.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

final class ActionNarration
{
    public const KILLED = 'killed';
    public const REANIMATE = 'reanimate';
    public const REANIMATED = 'reanimated';
    public const REANIMATION_END = 'reanimation_end';
    public const RESURRECTED = 'resurrected';

    // How a victim the party found formidable is described, by the game's foe field.
    public const FOES = ['dragon' => 'a dragon', 'stronger' => 'a far stronger foe'];

    // Names taken from the payload are cut to this many characters.
    private const MAX_NAME = 80;

    /**
     * Returns the sentence of one action, or null to keep the game's description.
     *
     * @param array<string, mixed> $payload
     * @param string|null $actorName The name of the character with the actor role, when it is known.
     * @param string|null $targetName The name of the character with the target role, when it is known.
     */
    public static function line(array $payload, ?string $actorName, ?string $targetName): ?string
    {
        if ($actorName === null || $actorName === '') {
            return null;
        }
        $target = $targetName !== null && $targetName !== '' ? $targetName : self::name($payload, 'target_name');
        $spell = self::name($payload, 'spell');

        return match ($payload['action'] ?? null) {
            self::KILLED => $target === null ? null : self::killLine($payload, $actorName, $target),
            SpellCastPolicy::CAST_SPELL_ACTION => $target === null || $spell === null ? null : "{$actorName} casts {$spell} on {$target}.",
            self::REANIMATE => $target === null ? null
                : "{$actorName} raises {$target} from the dead" . ($spell === null ? '' : " with {$spell}") . '.',
            self::REANIMATED => "{$actorName} is raised from the dead" . ($spell === null ? '' : " by {$spell}") . '.',
            self::REANIMATION_END => "The magic that raised {$actorName} ends.",
            self::RESURRECTED => "{$actorName} has returned from the dead.",
            default => null,
        };
    }

    /**
     * Writes a kill with its foe, weapon or spell and kill move, such as
     * "Lydia killed Ancient Dragon, a dragon, with Steel Sword in a finishing move."; null when the game sent none.
     *
     * @param array<string, mixed> $payload
     */
    private static function killLine(array $payload, string $actor, string $target): ?string
    {
        $foe = is_string($payload['foe'] ?? null) ? (self::FOES[$payload['foe']] ?? null) : null;
        $weapon = self::name($payload, 'weapon');
        $spell = self::name($payload, 'spell');
        $means = match (true) {
            $weapon !== null => " with {$weapon}",
            $spell !== null => " with the spell {$spell}",
            ($payload['unarmed'] ?? null) === true => ' with bare hands',
            default => '',
        };
        $finisher = ($payload['finisher'] ?? null) === true ? ' in a finishing move' : '';
        if ($foe === null && $means === '' && $finisher === '') {
            return null;
        }
        $named = $foe === null ? $target : "{$target}, {$foe}" . ($means . $finisher === '' ? '' : ',');

        return "{$actor} killed {$named}{$means}{$finisher}.";
    }

    /**
     * Returns a payload field as one line of bounded text, or null when it is missing, empty or not text.
     *
     * @param array<string, mixed> $payload
     */
    private static function name(array $payload, string $field): ?string
    {
        if (!is_string($payload[$field] ?? null)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $payload[$field]));

        return $value === '' ? null : mb_substr($value, 0, self::MAX_NAME);
    }
}
