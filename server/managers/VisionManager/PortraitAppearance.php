<?php

/**
 * Fills an empty NPC appearance from the portrait the game just rendered of that NPC (the automatic headshot).
 *
 * vision.portrait_appearance.mode chooses which NPCs: off, created (characters made in the Character Creator and
 * placed in the game) or all (the default: every registered NPC except objects and locked profiles; created
 * characters always count). Only a portrait the server has just stored is described, with the NPC's own vision
 * connector, and only while the appearance is empty, so a portrait refresh never describes an NPC that already has
 * one. The text is written only while the appearance is still empty, checked under the NPC row lock, so an
 * appearance an author saved meanwhile is never replaced. At most vision.portrait_appearance.calls_per_hour
 * provider calls run per real hour; an NPC passed over keeps its empty appearance until its portrait is refreshed.
 */
declare(strict_types=1);

namespace Chim\Managers\VisionManager;

use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\IttConnector;
use Chim\Core\Entities\System\Npc;
use Chim\Drivers\Stt\OpenMicRateLimit;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\ConfigManager\ConfigManager;
use Doctrine\DBAL\Connection;

final class PortraitAppearance
{
    public const MODE_OFF = 'off';
    public const MODE_CREATED = 'created';
    public const MODE_ALL = 'all';

    // What describe() did, for the log line.
    public const DESCRIBED = 'described';
    public const KEPT = 'kept';
    public const DISABLED = 'disabled';
    public const NO_CONNECTOR = 'no_connector';
    public const HOURLY_CAP = 'hourly_cap';
    public const EMPTY_ANSWER = 'empty_answer';

    private const WINDOW_SECONDS = 3600;

    // Who may get an appearance: an NPC whose appearance is empty and that is a created character or, in mode all,
    // any NPC that is neither an object (its look comes from the object profile) nor locked. The second parameter
    // is 1 in mode all.
    private const ELIGIBLE_SQL = "FROM core_npc n LEFT JOIN core_character_creation c ON c.character_id = n.character_id
        WHERE n.character_id = ? AND btrim(COALESCE(n.appearance, ''), E' \\t\\n\\r') = ''
        AND (c.creation_key IS NOT NULL
            OR (? = 1 AND COALESCE(n.lock_profile, 0) = 0 AND n.metadata->>'kind' IS DISTINCT FROM 'object'))";

    /**
     * True when NPC $characterId would get its appearance described from a new portrait now.
     *
     * A cheap read before the plugin is answered and before any provider call; describe() checks the switch and
     * the appearance again.
     */
    public static function wanted(Connection $db, int $characterId): bool
    {
        $mode = self::mode();

        return $mode !== self::MODE_OFF
            && $db->fetchOne('SELECT 1 ' . self::ELIGIBLE_SQL, [$characterId, $mode === self::MODE_ALL ? 1 : 0]) !== false;
    }

    /**
     * Describes NPC $characterId from its new portrait $jpeg and writes the text while its appearance is still empty.
     *
     * Call it after the plugin has its answer: the provider call can take seconds. Every call that reaches the
     * provider counts against the hourly cap, a failing one too. The provider's exceptions reach the caller, which
     * logs them. Returns one of the outcome constants.
     */
    public static function describe(Connection $db, EntityEditor $editor, int $characterId, string $name, string $jpeg): string
    {
        $mode = self::mode();
        if ($mode === self::MODE_OFF) {
            return self::DISABLED;
        }
        $connectorId = NpcVision::connectorFor(Npc::findByCharacterId($characterId)?->getProfileId())['connector_id'];
        $connector = $connectorId === null ? null : IttConnector::findById($connectorId);
        if ($connector === null) {
            return self::NO_CONNECTOR;
        }
        $limit = (int) (new ConfigManager())->get(ConfigManager::VISION_PORTRAIT_APPEARANCE_CALLS_PER_HOUR);
        $hourlyLimit = new OpenMicRateLimit(__DIR__ . '/../../cache/vision-portrait-appearance.json', self::WINDOW_SECONDS);
        if (!$hourlyLimit->admit($limit)) {
            return self::HOURLY_CAP;
        }
        $text = NpcVision::describeAppearance($connector, $name, $jpeg);
        if ($text === '') {
            return self::EMPTY_ANSWER;
        }

        // Checked again under the NPC row lock in the same transaction as the write, so an appearance an author
        // saved during the provider call is kept. The editor keeps the profile revision, as for the gallery.
        $written = $db->transactional(static function () use ($db, $editor, $characterId, $mode, $text): bool {
            $eligible = $db->fetchOne('SELECT 1 ' . self::ELIGIBLE_SQL . ' FOR UPDATE OF n', [$characterId, $mode === self::MODE_ALL ? 1 : 0]);
            if ($eligible === false) {
                return false;
            }
            $editor->update('npc', [(string) $characterId], ['appearance' => $text]);

            return true;
        });

        return $written ? self::DESCRIBED : self::KEPT;
    }

    /**
     * Reads vision.portrait_appearance.mode; an unknown stored value counts as off.
     */
    private static function mode(): string
    {
        $mode = (new ConfigManager())->get(ConfigManager::VISION_PORTRAIT_APPEARANCE_MODE);

        return in_array($mode, [self::MODE_CREATED, self::MODE_ALL], true) ? $mode : self::MODE_OFF;
    }
}
