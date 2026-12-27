<?php

/**
 * Actions the user pinned to scene moods: offered on a Rechat continuation whenever the stored scene mood is one of
 * the action's scene_moods, even when the responder's profile keeps Rechat speech-only or a rule hides it in Rechat.
 *
 * The mood is the one SceneClassifier stored after an earlier reply (ContextEvent::latestSceneGenre): it holds only
 * while the player stays in that place and until scene.mood.expiry_minutes have passed, and only while the scene
 * classifier switch is on. No stored mood, an expired one, "none" or a failed read pins nothing. A pin never adds an
 * action the game cannot carry out on that continuation: Toast and Go To Sleep still need the game's own Rechat
 * flags, Perform Song still needs bard.autonomous and a bard, and every other rule and cooldown still applies. Only
 * the actions in BUILTINS, RechatActions::FLAGS and plugin content actions can be pinned, because a Rechat can run them.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Lib\SoftFailure;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\SceneClassifier;
use InvalidArgumentException;
use Throwable;

final class SceneMoodActions
{
    /** The policy field holding the moods, as SceneClassifier::genres() IDs. */
    public const FIELD = 'scene_moods';

    /** Built-ins a Rechat continuation can carry out through their own path. RechatActions::FLAGS adds the others. */
    public const BUILTINS = [ToastAction::ACTION, CompanionOrders::SLEEP_ACTION, PerformSongAction::ACTION];

    /**
     * The mood each action was offered for on this request, so publication rechecks the same pin.
     *
     * @var array<string, string>
     */
    private static array $offered = [];

    /**
     * Returns whether an action accepts the scene_moods field: every plugin content action, BUILTINS and RechatActions.
     */
    public static function accepts(string $id, bool $content): bool
    {
        return $content || in_array($id, self::BUILTINS, true) || isset(RechatActions::FLAGS[$id]);
    }

    /**
     * Checks a submitted mood list and returns it in SceneClassifier::genres() order, or null when it is empty.
     *
     * @return list<string>|null
     * @throws InvalidArgumentException When it is not a list of known moods.
     */
    public static function normalize(mixed $value): ?array
    {
        $genres = SceneClassifier::genres();
        if (!is_array($value) || !array_is_list($value) || array_diff($value, $genres) !== []) {
            throw new InvalidArgumentException(self::FIELD . ' must be a list of: ' . implode(', ', $genres) . '.');
        }
        $list = array_values(array_intersect($genres, $value));

        return $list === [] ? null : $list;
    }

    /**
     * Returns whether a validated policy pins its action to this mood.
     *
     * @param array<string, mixed> $policy
     */
    public static function pins(array $policy, ?string $mood): bool
    {
        return $mood !== null && in_array($mood, is_array($policy[self::FIELD] ?? null) ? $policy[self::FIELD] : [], true);
    }

    /**
     * Returns the stored scene mood that still holds for this place and game time, or null.
     *
     * Null while the scene classifier is off, when no mood was stored here, when it expired, and when the read fails.
     */
    public static function currentMood(string $playthroughId, ?int $locationId, int $gamets, ?ConfigManager $config = null): ?string
    {
        try {
            $config ??= new ConfigManager();
            if ($config->get(ConfigManager::SCENE_CLASSIFIER_ENABLED) !== true) {
                return null;
            }
            $latest = ContextEvent::latestSceneGenre($playthroughId, $gamets - SceneClassifier::expiryGamets($config));

            return SceneClassifier::storedGenre($latest, $locationId, $gamets, $config);
        } catch (Throwable $exception) {
            SoftFailure::log('SceneMoodActions', 'Reading the stored scene mood', $exception);

            return null;
        }
    }

    /**
     * Returns the actions whose saved policy pins them to this mood, and remembers them for publication.
     *
     * @return list<string>
     */
    public static function pinned(?string $mood): array
    {
        self::$offered = [];
        if ($mood === null) {
            return [];
        }
        $names = [];
        foreach (ActionEligibility::stored()['policies'] as $id => $policy) {
            if (self::pins($policy, $mood)) {
                $names[] = (string) $id;
                self::$offered[(string) $id] = $mood;
            }
        }

        return $names;
    }

    /**
     * True when this request offered the action for a mood and its saved policy still pins it to that mood.
     *
     * Publication calls it next to the profile's Rechat permission, so a pin removed in between cancels the action.
     */
    public static function stillPinned(string $id): bool
    {
        $mood = self::$offered[$id] ?? null;
        if ($mood === null) {
            return false;
        }

        return self::pins(ActionEligibility::stored()['policies'][$id] ?? [], $mood);
    }

    /** Forgets the moods remembered by pinned(); tests call it between cases. */
    public static function forget(): void
    {
        self::$offered = [];
    }
}
