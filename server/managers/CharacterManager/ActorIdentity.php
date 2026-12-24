<?php

/**
 * Says what sex and race an actor is, in a few words, from what the game registered for it (core_npc_actor).
 *
 * The game registers each actor with its sex and its race's editor ID, such as NordRace or KhajiitRaceVampire.
 * A race editor ID that cannot be turned into plain words is left out rather than shown as a code.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\Entities\System\NpcActor;
use Chim\Lib\GameProfile;
use Chim\Lib\SoftFailure;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Throwable;

final class ActorIdentity
{
    // Actors looked up for one prompt, however long the list is.
    private const MAX_LOOKUPS = 16;
    // Races whose editor ID does not read as the race's name.
    private const SPECIAL_RACES = [
        'WerewolfBeastRace' => 'werewolf',
        'DLC1VampireBeastRace' => 'Vampire Lord',
        'ElderRace' => 'elderly',
        'ElderRaceVampire' => 'elderly vampire',
        'DefaultRace' => '',
    ];

    /**
     * Words a sex and a race editor ID, such as "female Dark Elf", "male Nord child" or "female"; '' when neither is known.
     */
    public static function describe(?string $race, ?string $gender): string
    {
        $gender = in_array(strtolower(trim((string) $gender)), ['male', 'female'], true) ? strtolower(trim((string) $gender)) : '';

        return trim($gender . ' ' . self::raceWords(trim((string) $race)));
    }

    /**
     * Words the identity of an NPC from its registered actors, when they agree; '' otherwise.
     */
    public static function forCharacter(int $characterId): string
    {
        $found = [];
        foreach (NpcActor::findByCharacterId($characterId) as $actor) {
            $words = self::describe($actor->getRace(), $actor->getGender());
            if ($words !== '') {
                $found[$words] = true;
            }
        }

        // Actors of one profile that disagree cannot say what the NPC is now.
        return count($found) === 1 ? (string) array_key_first($found) : '';
    }

    /**
     * Words the identity of each listed actor that is registered, keyed by the rid as given.
     *
     * Call it while the actor links of the running game apply. Identity is optional: a failed lookup leaves
     * the actor without one.
     *
     * @param list<string> $rids
     * @return array<string, string>
     */
    public static function forRids(array $rids, ?RuntimeReferenceResolver $resolver = null): array
    {
        $words = [];
        try {
            $resolver ??= RuntimeReferenceResolver::createDefault();
            foreach (array_slice(array_values(array_unique($rids)), 0, self::MAX_LOOKUPS) as $rid) {
                $actor = $resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid);
                if (!$actor->isResolved()) {
                    continue;
                }
                $text = self::describe($actor->details['race'] ?? null, $actor->details['gender'] ?? null);
                if ($text !== '') {
                    $words[$rid] = $text;
                }
            }
        } catch (Throwable $exception) {
            SoftFailure::log('CharacterManager', 'Reading the sex and race of nearby actors', $exception);
        }

        return $words;
    }

    /**
     * Tells whether a race editor ID is a child race by the game's profile (Skyrim: "NordRaceChild"); null when no
     * race is known.
     */
    public static function isChildRace(?string $race): ?bool
    {
        return GameProfile::current()->isChildRace($race);
    }

    /**
     * Turns a race editor ID into words, or '' when it does not read as a race.
     */
    private static function raceWords(string $race): string
    {
        if (array_key_exists($race, self::SPECIAL_RACES)) {
            return self::SPECIAL_RACES[$race];
        }
        $child = self::isChildRace($race) === true;
        $vampire = str_contains($race, 'Vampire');
        // Official add-on prefixes and the Race, Child and Vampire markers are not part of the name.
        $name = preg_replace(['/^DLC\d+_?/', '/Race|Child|Vampire/'], '', $race) ?? '';
        $name = trim(preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $name) ?? '');
        if ($name === '' || preg_match('/\A[A-Za-z][A-Za-z ]{1,38}\z/', $name) !== 1) {
            return '';
        }

        return $name . ($child ? ' child' : '') . ($vampire ? ' vampire' : '');
    }
}
