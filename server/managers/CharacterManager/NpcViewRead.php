<?php

/** Projects saved NPC information for the passive in-game view. */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Profile;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use DomainException;
use InvalidArgumentException;

final class NpcViewRead
{
    /**
     * Reads the actor and its settings in the same snapshot as the active load.
     * Only the named fields below cross the wire. Connector configuration and dialogue stay server-side.
     */
    public static function read(mixed $playthrough, mixed $session, mixed $rid, mixed $characterId): ?array
    {
        $uuid = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
        $target = RuntimeId::tryParse($rid);
        if (!is_string($playthrough) || !is_string($session) || !preg_match($uuid, $playthrough)
            || !preg_match($uuid, $session) || $target === null || in_array($target->value, [RuntimeId::PLAYER, '00000000'], true)
            || !is_int($characterId) || $characterId < 1 || $characterId > 2147483647) {
            throw new InvalidArgumentException('Invalid NPC information request.');
        }

        $db = Database::getEntityManager()->getConnection();
        return $db->transactional(static function () use ($db, $playthrough, $session, $target, $characterId): ?array {
            $db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            if ($db->fetchOne('SELECT 1 FROM core_playthrough WHERE active AND playthrough_id = ? AND companion_comment_session = ?',
                [$playthrough, $session]) === false) {
                throw new DomainException('The loaded game is no longer active.');
            }

            $actor = RuntimeReferenceResolver::createDefault()->resolve(ActorReferenceResolver::REFERENCE_TYPE, $target->value);
            if ($actor->stableId !== $characterId || !Npc::findActivation($characterId)['active']) {
                return null;
            }
            $npc = Npc::findByCharacterId($characterId);
            if ($npc === null) {
                return null;
            }

            $profileId = $npc->getProfileId();
            $profile = $profileId === null ? null : Profile::findById($profileId);
            $profileLabel = $profile === null ? null : $db->fetchOne('SELECT label FROM core_profiles WHERE id = ?', [$profile->getId()]);
            $mode = NpcDialogueModel::storedMode();
            $config = new ConfigManager();
            $rotates = $mode === NpcDialogueModel::ROTATE;
            $roles = $rotates && $config->isOn(ConfigManager::DIALOGUE_CONNECTOR_ROTATE, $characterId)
                ? NpcDialogueModel::eligibleRotationRoles($characterId) : [];
            $routeMode = $rotates ? ($roles[0] ?? NpcDialogueModel::STANDARD) : $mode;
            $choice = NpcDialogueModel::forProfile($profileId, $routeMode);
            $connector = count($roles) > 1 || $choice['connector_id'] === null
                ? null : LlmConnector::findById($choice['connector_id']);
            $settings = [];
            foreach ([
                'Middle-term Memory' => ConfigManager::MIDDLE_TERM_ENABLED,
                'Oghma Knowledge' => ConfigManager::OGHMA_ENABLED,
                'Reply Language' => ConfigManager::DIALOGUE_REPLY_LANGUAGE,
            ] as $label => $key) {
                $value = $config->getForCharacter($key, $characterId);
                $settings[$label] = is_bool($value) ? ($value ? 'On' : 'Off') : (string) $value;
            }

            $texts = $npc->getProfileTexts();
            $bio = [];
            foreach (['Description' => 'short_description', 'Background' => 'bio', 'Personality' => 'personality',
                'Occupation' => 'occupation', 'Appearance' => 'appearance', 'Speech Style' => 'speech_style',
                'Goals' => 'goals'] as $label => $key) {
                if (is_string($texts[$key] ?? null) && trim($texts[$key]) !== '') {
                    $bio[$label] = mb_substr($texts[$key], 0, 1200);
                }
            }

            return [
                'name' => mb_substr($npc->getCanonicalName(), 0, 128),
                'identity' => self::labels([
                    'Gender' => $actor->details['gender'] ?? null,
                    'Race' => $actor->details['race'] ?? null,
                    'RefID' => $target->value,
                    'Voice ID' => $npc->getVoiceId(),
                    'Oghma Tags' => $texts['oghma_tags'],
                ]),
                'profile' => self::labels(['Profile' => $profileLabel]),
                'models' => self::labels([
                    'Conversation Mode' => ucfirst($mode),
                    'Effective Mode' => count($roles) > 1 ? 'Per exchange' : ucfirst($choice['effective_mode']),
                    'Dialogue Model' => count($roles) > 1 ? 'Configured chat models' : $connector?->getModel(),
                ]),
                'settings' => self::labels($settings),
                'bio' => $bio !== [] ? $bio : ['Biography' => 'Unavailable'],
            ];
        });
    }

    /** Bounds the named short readbacks and gives missing values one consistent label. */
    private static function labels(array $values): array
    {
        return array_map(static fn ($value): string =>
            is_string($value) && trim($value) !== '' ? mb_substr($value, 0, 240) : 'Unavailable', $values);
    }
}
