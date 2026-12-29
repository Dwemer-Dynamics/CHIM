<?php

/**
 * Reads, creates, changes and deletes records of any entity listed in EntityCatalog.
 *
 * The editor works from the Doctrine mapping, so it needs no code per entity:
 * fields, types, keys and whether a value may be empty all come from the
 * mapped class. Records are exchanged as plain arrays keyed by database column
 * name, with dates as ISO 8601 text, so they translate directly to JSON.
 *
 * This is a generic data editor. It writes columns as given and does not run
 * the domain rules of the system entity classes. It does not write
 * core_npc_history (the game-save copy). An ordinary NPC edit that changes
 * allowlisted biography, profile text or goals also stores the previous
 * values in core_npc_profile_revision, in the same transaction.
 * The one exception is Oghma additions (oghma-custom): their create, update
 * and delete go through OghmaCustom, which decides the server-set columns,
 * validates text and tags and never touches the supplied articles.
 * Likewise the player background of a playthrough is read and replaced only
 * through Playthrough, with its revision check, although playthroughs
 * themselves stay read-only.
 * Retired columns
 * (EntityCatalog "retired") are treated as if they did not exist, and an
 * NPC's goals are checked by NpcProfileValues::validateGoals() before they
 * are written. Background Life goals are the optional text column
 * background_life_goals, checked by NpcProfileValues::validateBackgroundLifeGoals().
 * The same name inside metadata or extended_data is omitted on read and
 * dropped on write, so a stale copy cannot replace the column or be replaced
 * by it. An NPC's Custom text is the virtual field "custom": it is
 * stored in core_npc_custom (NpcDAO), not core_npc, read with the record and
 * written in the record's transaction; leaving it out keeps it, null or blank
 * text clears it. It cannot be searched, filtered or ordered on. An NPC's
 * individual memory bank is the virtual boolean "individual_memory_enabled":
 * true stores 1 at extended_data.individual_memory_enabled and false removes
 * that key. Leaving it out keeps the stored key, including when an older editor
 * posts raw extended_data. Absent means off. It is never taken from a profile
 * or a global setting, and it cannot be searched, filtered or ordered on. An NPC card
 * list (npc_order=cards) also includes portrait_race, a nullable stored actor
 * race for default artwork, and actor_gender, the stored actor gender when every
 * linked actor agrees. Both are read once for the page and are absent from
 * ordinary lists and single-record reads. An NPC's
 * voice filter is set by an NPC write with voicefilter (or, in a PATCH, its
 * older name voice_filter_preset), a VoiceFilterCatalog ID stored only in the
 * core_npc.voicefilter column; metadata.tts_filter_preset is an inert
 * legacy key (see npcVoiceFilter()). An STT connector's metadata.timeout_seconds
 * is omitted on read and dropped on write; every other metadata key is kept.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use BackedEnum;
use Chim\Core\DbManager\Dao\ApiBadgeDAO;
use Chim\Core\DbManager\Dao\ConnectorReferences;
use Chim\Core\Entities\System\MusicConnector;
use Chim\Managers\Bard\MusicProvider;
use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Dao\NpcProfileRevisionDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Database;
use Chim\Lib\SameOriginRequest;
use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Chim\Core\Entities\System\ApiBadge;
use Chim\Core\Entities\System\ApiKeyAdmin;
use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\NpcDataKeys;
use Chim\Core\Entities\System\NpcProfileRevision;
use Chim\Core\Entities\System\NpcProfileValues;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Core\Entities\System\OghmaCustom;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\Profile;
use Chim\Core\Entities\System\SaveLabel;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcSentiment;
use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Managers\SentimentManager\SentimentClassifier;
use Chim\Managers\SentimentManager\SentimentManager;
use Chim\Managers\SentimentManager\SentimentParameters;
use Chim\Managers\SentimentManager\SentimentRecalculation;
use Chim\Managers\SentimentManager\SentimentReport;
use Chim\Managers\SentimentManager\SentimentEvaluator;
use Chim\Core\DbManager\Dao\NpcSentimentRecalculationDAO;
use Chim\Workers\Sentiments\SentimentWorker;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Drivers\DecisionModelCatalog;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Drivers\Stt\STTWrapper;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\ContextManager\EventMonitor;
use Chim\Managers\NpcRegistration\NpcRegistrar;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Managers\WorldManager\WorldManager;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use DomainException;
use Exception;
use InvalidArgumentException;
use LogicException;
use OutOfBoundsException;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class EntityEditor
{
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 500;

    // The entity whose writes run its own rules in OghmaCustom instead of the generic column writes.
    private const OGHMA_CUSTOM = 'oghma-custom';
    private const NPC_ACTOR = 'npc-actor';
    private const NPC_PROFILE_RULE = 'npc-profile-rule';
    private const PROFILE = 'profile';
    private const CHAT_MODE = 'chat-mode';
    private const CHAT_MODE_LIMIT = 8;
    /** A profile's dialogue backup connector, used only while its metadata sets LLM_FALLBACK_ENABLED. */
    private const FALLBACK = 'llm_fallback_id';
    // The NPC column that assigns a profile; never the NPC defaults profile.
    private const NPC_PROFILE_ID = 'profile_id';
    private const NPC = 'npc';
    // NPC list filter npc_own[]: the donor's "Middle-term memory" and "Auto Greeting" filters, each the setting an NPC
    // turns on for itself in metadata.settings.
    private const NPC_OWN_SETTINGS = [
        'middle_term' => ConfigManager::MIDDLE_TERM_ENABLED,
        'auto_greeting' => ConfigManager::AUTO_GREETING_ENABLED,
    ];
    // NPC list bulk tools (the donor's Bulk switch profile, Bulk unlock and Bulk delete unlocked): the operations, the
    // largest set one preview may hold (as for biography bulk actions), and the NPC bulk delete always keeps.
    private const NPC_BULK_OPERATIONS = ['switch_profile', 'unlock', 'delete_unlocked'];
    private const NPC_BULK_MAX = 2000;
    private const NPC_BULK_KEPT_NAME = 'The Narrator';
    private const MEMORY = 'memory';
    private const API_BADGE = 'api-badge';
    private const CONNECTORS = ['llm-connector', 'tts-connector', 'itt-connector', 'stt-connector'];
    // Connector columns that decide which key a connector sends and where; changing one rechecks a linked badge.
    private const KEY_POLICY_COLUMNS = ['api_badge_id', 'driver', 'url', 'model'];
    // The NPC column whose value NpcProfileValues checks before it is written.
    private const NPC_GOALS = 'goals';
    // Background Life goals, a text column. The same key in metadata or extended_data is not stored.
    private const NPC_BACKGROUND_LIFE_GOALS = NpcProfileValues::BACKGROUND_LIFE_GOALS;
    // The NPC JSON column, which only takes an object or null.
    private const NPC_METADATA = 'metadata';
    // The virtual NPC field kept in core_npc_custom, described like a nullable text column.
    private const NPC_CUSTOM = 'custom';
    private const NPC_CUSTOM_FIELD = [
        'name' => self::NPC_CUSTOM,
        'type' => 'string',
        'db_type' => 'text',
        'nullable' => true,
        'key' => false,
        'generated' => false,
        'required_on_create' => false,
        'writable_on_create' => true,
        'writable_on_update' => true,
        'write_only' => false,
        'max_length' => NpcProfileValues::MAX_CUSTOM_LENGTH,
    ];
    // The virtual NPC boolean stored as 1 at extended_data.individual_memory_enabled, or absent when off.
    private const INDIVIDUAL_MEMORY = NpcDataKeys::EXTENDED_INDIVIDUAL_MEMORY_ENABLED;
    private const INDIVIDUAL_MEMORY_FIELD = [
        'name' => self::INDIVIDUAL_MEMORY,
        'type' => 'boolean',
        'db_type' => 'boolean',
        'nullable' => false,
        'key' => false,
        'generated' => false,
        'required_on_create' => false,
        'writable_on_create' => true,
        'writable_on_update' => true,
        'write_only' => false,
        'default' => false,
    ];
    // The NPC column that holds the voice filter (see checkVoiceFilter()).
    public const VOICE_FILTER_FIELD = 'voicefilter';
    // Older name of voicefilter in an NPC PATCH, kept for clients of the first voice filter API.
    public const VOICE_FILTER_ALIAS = 'voice_filter_preset';

    // The path segment after a record key that addresses its player background, and the longest background in characters.
    public const BACKGROUND_PATH = 'background';
    public const BACKGROUND_MAX_LENGTH = PlaythroughDAO::BACKGROUND_MAX_LENGTH;
    // The longest NPC defaults profile prompt in characters, as NPC Custom text; named profiles keep the column's own rule.
    public const NPC_DEFAULTS_PROMPT_MAX_LENGTH = NpcProfileValues::MAX_CUSTOM_LENGTH;
    // The longest player speech style in characters; it is changed with the background, under the same revision.
    public const SPEECH_STYLE_MAX_LENGTH = 1400;
    // The longest player appearance in characters; it is changed with the background, under the same revision.
    public const APPEARANCE_MAX_LENGTH = 1400;
    // The keys every background change holds, and the optional ones it may add: its speech style, audience and appearance.
    private const BACKGROUND_FIELDS = ['background', 'expected_revision'];
    private const BACKGROUND_OPTIONAL_FIELDS = ['speech_style', 'bio_known_by_all', 'appearance'];
    // The background value telling whether eligible NPCs may know the background; false (private) until chosen.
    public const BACKGROUND_AUDIENCE_FIELD = 'bio_known_by_all';

    // The path segment after a playthrough key that addresses an NPC's sentiments toward the player: /{key}/sentiments/{source}/....
    public const SENTIMENTS_PATH = 'sentiments';
    // The path segment after an NPC key that lists and restores previous profile edits: /npc/{id}/profile-revisions.
    public const PROFILE_REVISIONS_PATH = 'profile-revisions';
    // X-Chim-Request value of a profile restore from a page of this server.
    public const PROFILE_RESTORE_MARKER = NpcProfileRevision::RESTORE_MARKER;
    // The last segment of the sentiments (trial) of one source NPC toward the player. Read-only.
    public const PLAYER_SENTIMENTS_PATH = 'player';
    // The last segment of the recalculation of those sentiments: GET estimates, POST queues, DELETE cancels.
    public const SENTIMENTS_RECALCULATION_PATH = 'player-recalculation';
    // X-Chim-Request value for queueing or cancelling a recalculation from a page of this server.
    public const SENTIMENTS_RECALCULATION_MARKER = 'sentiments-recalculation';
    // The last segment of the detailed sentiment report (HTML): GET from the cache only, POST also asks the model.
    public const SENTIMENTS_REPORT_PATH = 'player-report';
    // X-Chim-Request value for a report that asks the model.
    public const SENTIMENTS_REPORT_MARKER = 'sentiments-report';
    // Model requests one report may make at most, so the page answers within minutes.
    public const REPORT_MAX_REQUESTS = 60;
    // A character ID in a path: digits without sign or leading zero, at most core_npc's INTEGER maximum.
    private const CHARACTER_ID_PATTERN = '/\A[1-9][0-9]{0,9}\z/';
    private const CHARACTER_ID_MAX = '2147483647';

    // Fields the editor fills in itself: set when a record is created, and refreshed when it changes.
    private const CREATED_FIELDS = ['createdAt'];
    private const UPDATED_FIELDS = ['updatedAt'];

    private const INTEGER_TYPES = ['integer', 'smallint', 'bigint'];
    private const DATE_TYPES = ['date_immutable', 'date'];
    private const DATETIME_TYPES = [
        'datetime_immutable',
        'datetime',
        'datetimetz_immutable',
        'datetimetz',
        PreciseDateTimeType::NAME,
    ];

    /**
     * Keeps the EntityManager that every operation works with.
     */
    /** The NPC defaults profile's ID once read (false before), for the assignment guard and readSettings(). */
    private int|false|null $npcDefaultsId = false;

    // True while an NPC profile write already holds its transaction, so the same write does not start another.
    private bool $holdingNpcProfileLock = false;

    // True when the caller already holds this NPC's write lock, so the profile write does not lock the row again.
    private bool $npcProfileRowLocked = false;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Creates an editor on the shared database set up by Database::boot().
     */
    public static function createDefault(): self
    {
        return new self(Database::getEntityManager());
    }

    /**
     * Describes every exposed entity, in the same form as describe().
     *
     * @return list<array<string, mixed>>
     */
    public function describeAll(): array
    {
        return array_map(fn (string $name): array => $this->describe($name), EntityCatalog::names());
    }

    /**
     * Describes one entity: its operations, key, fields and a JSON Schema of its records.
     *
     * This is what a UI or a tool reads to know which values it may send.
     *
     * @return array<string, mixed>
     */
    public function describe(string $name): array
    {
        $settings = EntityCatalog::get($name);
        $metadata = $this->metadataFor($name);

        $fields = [];
        foreach ($metadata->getFieldNames() as $field) {
            if (!$this->isRetired($name, $metadata->getColumnName($field))) {
                $fields[] = $this->describeField($name, $metadata, $field);
            }
        }
        if ($name === self::NPC) {
            $fields[] = self::NPC_CUSTOM_FIELD;
            $fields[] = self::INDIVIDUAL_MEMORY_FIELD;
        }
        if ($name === 'context-event') {
            $fields[] = [
                'name' => '_display', 'type' => 'json', 'db_type' => 'json', 'nullable' => false,
                'key' => false, 'generated' => true, 'required_on_create' => false,
                'writable_on_create' => false, 'writable_on_update' => false, 'write_only' => false,
            ];
        }

        return [
            'name' => $name,
            'label' => $settings['label'],
            'description' => $settings['description'],
            'operations' => $settings['writable']
                ? ['list', 'read', 'create', 'update', 'delete']
                : ['list', 'read'],
            'key' => array_map(
                static fn (string $field): string => $metadata->getColumnName($field),
                $metadata->getIdentifierFieldNames()
            ),
            'fields' => $fields,
            'json_schema' => $this->buildJsonSchema($name, $fields),
        ] + (($settings['player_background'] ?? false) ? ['background' => [
            'path' => self::BACKGROUND_PATH,
            'max_length' => self::BACKGROUND_MAX_LENGTH,
            'speech_style_max_length' => self::SPEECH_STYLE_MAX_LENGTH,
            'appearance_max_length' => self::APPEARANCE_MAX_LENGTH,
            'audience_field' => self::BACKGROUND_AUDIENCE_FIELD,
            'columns' => [
                'player_background', 'player_speech_style', 'player_bio_known_by_all', 'player_appearance',
                'background_revision', 'background_updated_at',
            ],
        ]] : []) + (($settings['sentiments'] ?? false) ? ['sentiments' => [
            'path' => self::SENTIMENTS_PATH,
            'player_sentiments' => [
                'path' => self::PLAYER_SENTIMENTS_PATH,
                'method' => 'GET',
                'statuses' => ['learned', 'none'],
                'writes' => false,
            ],
            'sentiments_report' => [
                'path' => self::SENTIMENTS_REPORT_PATH,
                'methods' => ['GET', 'POST'],
                'body' => ['confirm'],
                'marker' => self::SENTIMENTS_REPORT_MARKER,
                'max_requests' => self::REPORT_MAX_REQUESTS,
            ],
            'sentiments_recalculation' => [
                'path' => self::SENTIMENTS_RECALCULATION_PATH,
                'methods' => ['GET', 'POST', 'DELETE'],
                'body' => ['confirm'],
                'marker' => self::SENTIMENTS_RECALCULATION_MARKER,
            ],
        ]] : []) + ($name === self::NPC ? ['voice_filter' => [
            'field' => self::VOICE_FILTER_FIELD,
            'alias' => self::VOICE_FILTER_ALIAS,
            'default' => VoiceFilterCatalog::NONE,
            'options' => VoiceFilterCatalog::options(),
        ]] : []);
    }

    /**
     * Tells whether records of this entity keep a player background at /{entity}/{key}/background.
     */
    public function hasPlayerBackground(string $name): bool
    {
        return EntityCatalog::get($name)['player_background'] ?? false;
    }

    /**
     * Returns the player background of exactly the record with this key, never that of another one.
     *
     * The key must be the canonical lowercase UUID; it is not trimmed or
     * lowercased. The text comes from Playthrough as stored, not from the
     * generic record, so it is never an older copy. The speech style, the
     * audience (bio_known_by_all) and the appearance come from the same read.
     *
     * @param list<string> $key
     * @return array{playthrough_id: string, background: string, revision: int, updated_at: ?string, speech_style: string, bio_known_by_all: bool, appearance: string}
     */
    public function readPlayerBackground(string $name, array $key): array
    {
        $playthroughId = $this->backgroundKeyOf($name, $key);
        $background = $this->runBackground(static fn (): ?array => Playthrough::readBackground($playthroughId, true, true, true));

        return $background ?? throw EditError::notFound("No '{$name}' record has the key {$playthroughId}.");
    }

    /**
     * Replaces the player background when expected_revision is still its revision.
     *
     * The body holds exactly background and expected_revision, optionally
     * with speech_style (text, never null), bio_known_by_all (true or
     * false, never null) and appearance (text, never null, at most
     * APPEARANCE_MAX_LENGTH characters). Each is optional on its own, so an
     * older client that sends none of them, or only some, keeps the others
     * as stored. A value left out keeps what is stored and is absent
     * from the item, as before; a given one is written with the background in
     * the same revision-checked write and is present in the item. Texts are
     * stored as given: not trimmed and their line breaks not changed. The same
     * values at the current revision are accepted with changed false; a change
     * to any one, the audience alone included, moves the shared revision on.
     * Another revision, even with the same text, is a 409 starting with
     * stale_revision; the client reads the background again to see the current
     * text. An unknown record is a 404 and nothing is created.
     *
     * @param list<string> $key
     * @param array<string, mixed> $values
     * @return array{item: array{playthrough_id: string, background: string, revision: int, updated_at: ?string, speech_style?: string, bio_known_by_all?: bool, appearance?: string}, changed: bool}
     */
    public function updatePlayerBackground(string $name, array $key, array $values): array
    {
        $playthroughId = $this->backgroundKeyOf($name, $key);
        $optional = array_diff_key($values, array_flip(self::BACKGROUND_FIELDS));
        if (array_diff(self::BACKGROUND_FIELDS, array_keys($values)) !== []
            || array_diff(array_keys($optional), self::BACKGROUND_OPTIONAL_FIELDS) !== []) {
            throw EditError::invalid('A player background is changed with a JSON object holding exactly "background" and '
                . '"expected_revision", optionally with "speech_style", "bio_known_by_all" and "appearance".');
        }
        $result = $this->runBackground(static fn (): array => $optional === []
            ? Playthrough::updateBackground(
                $playthroughId,
                $values['background'],
                $values['expected_revision']
            )
            : Playthrough::updateBackgroundWith(
                $playthroughId,
                $values['background'],
                $values['expected_revision'],
                $optional
            ));

        if ($result['outcome'] === Playthrough::ACCEPTED) {
            return ['item' => $result['background'], 'changed' => $result['changed']];
        }

        return match ($result['reason']) {
            'not_found' => throw EditError::notFound("No '{$name}' record has the key {$playthroughId}."),
            'stale_revision' => throw EditError::conflict('stale_revision: the player background is no longer at revision '
                . $values['expected_revision'] . '; its current revision is ' . $result['background']['revision'] . '.'),
            'revision_exhausted' => throw EditError::conflict('revision_exhausted: the player background cannot be changed any more.'),
            default => throw new RuntimeException('Unexpected player background refusal: ' . $result['reason']),
        };
    }

    /**
     * Tells whether records of this entity keep NPC sentiments toward the player at /{entity}/{key}/sentiments/{source}/....
     */
    public function hasSentiments(string $name): bool
    {
        return EntityCatalog::get($name)['sentiments'] ?? false;
    }

    /**
     * Reads the sentiments (trial) of one source NPC toward the player. It writes nothing.
     *
     * The key is the playthrough, the sentiments segment, the source character and player; query
     * parameters are refused. The answer says whether the feature is on for the NPC (enabled), and with status
     * learned the 17-dimension vector and the labels at the playthrough's newest game time, the evaluation count,
     * the game time of the last snapshot and up to 12 earlier vectors (history, newest first). Label evidence text
     * is never returned. Status none means no snapshot yet. toward_npcs lists the NPC's feelings toward other NPCs
     * (seeded from its bio, whatever the status). A missing source NPC is 404 not_found.
     *
     * @param list<string> $key
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function readPlayerSentiments(string $name, array $key, array $query): array
    {
        if (!$this->hasSentiments($name)) {
            throw EditError::notFound("Entity '{$name}' has no sentiments.");
        }
        if (count($key) !== 4 || $key[1] !== self::SENTIMENTS_PATH || $key[3] !== self::PLAYER_SENTIMENTS_PATH) {
            throw EditError::invalid('The player sentiments are addressed as /' . $name . '/{playthrough_id}/'
                . self::SENTIMENTS_PATH . '/{source_character_id}/' . self::PLAYER_SENTIMENTS_PATH . '.');
        }
        $sourceText = $key[2];
        $tooLarge = strlen($sourceText) === strlen(self::CHARACTER_ID_MAX) && strcmp($sourceText, self::CHARACTER_ID_MAX) > 0;
        if (preg_match(self::CHARACTER_ID_PATTERN, $sourceText) !== 1 || $tooLarge) {
            throw EditError::invalid('The source character ID must be a positive integer of at most ' . self::CHARACTER_ID_MAX . '.');
        }
        if ($query !== []) {
            throw EditError::invalid('The player sentiments do not accept query parameters.');
        }
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $key[0]) !== 1) {
            throw EditError::invalid('The playthrough ID must be a lowercase UUID.');
        }
        [$playthroughId, $source] = [$key[0], (int) $sourceText];
        if (Npc::findByCharacterId($source) === null) {
            throw EditError::notFound('not_found: the source NPC does not exist.');
        }
        $config = new ConfigManager();
        $parameters = SentimentParameters::forCharacter($config, $source);
        $answer = [
            'playthrough_id' => $playthroughId,
            'source_character_id' => $source,
            'enabled' => SentimentManager::enabledFor($config, $source),
            'settings' => $parameters->summary(),
            'recalculation' => SentimentRecalculation::status($playthroughId, $source),
            'status' => 'none',
            'vector' => null,
            'labels' => [],
            'evaluations' => 0,
            'updated_gamets' => null,
            'history' => [],
            'fade' => null,
            'toward_npcs' => self::seededTowardNpcs($playthroughId, $source),
        ];
        $current = SentimentManager::currentTowardPlayer($playthroughId, $source, (int) (ContextEventDAO::findLatestGamets($playthroughId) ?? 0), $parameters);
        if ($current === null) {
            return $answer;
        }
        $history = [];
        foreach (NpcSentiment::historyTowardPlayer($playthroughId, $source, 13) as $snapshot) {
            $history[] = ['gamets' => $snapshot['cursor_gamets'], 'evaluations' => $snapshot['evaluations'], 'vector' => $snapshot['vector']];
        }

        return [
            'status' => 'learned',
            'vector' => $current['vector'],
            'labels' => array_map(static fn (array $label): array => array_intersect_key($label, array_flip(['type', 'category', 'source', 'strength', 'descriptor', 'displayName'])), $current['labels']),
            'evaluations' => $current['evaluations'],
            'updated_gamets' => $current['updated_gamets'],
            'history' => array_slice($history, 1, 12),
            'fade' => self::sentimentFadeAnswer($current['fade']),
        ] + $answer;
    }

    /**
     * The NPC -> NPC part of the player sentiments answer: each other NPC's newest row (so far only seeded from the
     * bio, SentimentSeeds), with the target, its relation, the vector and the labels without evidence text.
     *
     * @return list<array<string, mixed>>
     */
    private static function seededTowardNpcs(string $playthroughId, int $source): array
    {
        return array_map(static fn (array $row): array => [
            'target_character_id' => $row['target_character_id'],
            'target_name' => $row['target_name'],
            'relation' => is_string($row['state']['seed']['relation'] ?? null) ? $row['state']['seed']['relation'] : null,
            'seeded' => is_array($row['state']['seed'] ?? null),
            'evaluations' => $row['evaluations'],
            // In the classifier's order, as the player vector: jsonb keeps its own key order.
            'vector' => array_map(static fn (string $dimension): int => (int) ($row['vector'][$dimension] ?? 0), array_combine(SentimentClassifier::DIMENSIONS, SentimentClassifier::DIMENSIONS)),
            'labels' => array_map(static fn (array $label): array => array_intersect_key($label, array_flip(['type', 'category', 'source', 'strength', 'descriptor', 'displayName'])), $row['labels']),
        ], NpcSentiment::latestTowardNpcs($playthroughId, $source));
    }

    /**
     * The fade part of the player sentiments answer (.../sentiments/{source}/player): the feelings at the last
     * interaction and now, with the game time between them and the share of the Fade Time it used.
     *
     * @param array<string, mixed>|null $fade SentimentReport::fade()
     * @return array<string, mixed>|null
     */
    private static function sentimentFadeAnswer(?array $fade): ?array
    {
        if ($fade === null) {
            return null;
        }
        $point = static fn (array $at): array => ['gamets' => $at['gamets'], 'vector' => $at['vector'],
            'labels' => array_map(static fn (array $label): array => array_intersect_key($label, array_flip(['type', 'category', 'source', 'strength', 'descriptor', 'displayName'])), $at['labels'])];

        return ['last' => $point($fade['last']), 'now' => $point($fade['now']), 'elapsed_gamets' => $fade['elapsed_gamets'],
            'elapsed' => $fade['elapsed'], 'faded_percent' => $fade['faded_percent'], 'fade_days' => $fade['fade_days']];
    }

    /**
     * Refuses a cross-site report that would ask the model; GET (cache only) needs no marker.
     *
     * @param array<string, mixed> $server
     */
    public static function sentimentsReportRefusal(array $server, string $method): ?string
    {
        if ($method === 'GET') {
            return null;
        }

        return SameOriginRequest::check($server, self::SENTIMENTS_REPORT_MARKER) ? null : 'invalid_origin';
    }

    /**
     * Refuses a cross-site change of a sentiment recalculation; GET needs no marker.
     *
     * @param array<string, mixed> $server
     */
    public static function sentimentsRecalculationRefusal(array $server, string $method): ?string
    {
        if ($method === 'GET') {
            return null;
        }

        return SameOriginRequest::check($server, self::SENTIMENTS_RECALCULATION_MARKER) ? null : 'invalid_origin';
    }

    /**
     * Estimates (GET), queues (POST {"confirm": true}) or cancels (DELETE) the recalculation of the sentiments
     * of one NPC toward the player. GET asks no model; the estimate counts the items the replay would evaluate,
     * an upper bound of its model requests (cached answers are free). POST replaces a pending job.
     *
     * @param list<string> $key
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function sentimentsRecalculation(string $name, array $key, string $method, array $values): array
    {
        [$playthroughId, $source] = $this->sentimentPairKey($name, $key, self::SENTIMENTS_RECALCULATION_PATH);
        if ($method === 'POST') {
            if ($values !== ['confirm' => true]) {
                throw EditError::invalid('Queue a recalculation with exactly {"confirm": true}.');
            }
            if (!SentimentManager::enabledFor(new ConfigManager(), $source)) {
                throw EditError::invalid('Sentiments is off for this NPC.');
            }

            return ['queued' => true, 'recalculation' => SentimentRecalculation::queue($playthroughId, $source)];
        }
        if ($method === 'DELETE') {
            return ['cancelled' => NpcSentimentRecalculationDAO::cancel($playthroughId, $source), 'recalculation' => null];
        }
        $estimate = SentimentRecalculation::estimate($playthroughId, $source);
        $budget = SentimentWorker::remainingBudget(new ConfigManager());

        return [
            'estimated_evaluations' => $estimate['evaluations'],
            'complete' => $estimate['complete'],
            'start_gamets' => $estimate['start_gamets'],
            'hourly_budget_left' => $budget,
            'recalculation' => SentimentRecalculation::status($playthroughId, $source),
        ];
    }

    /**
     * Builds the detailed sentiment report of one NPC toward the player as an HTML page.
     *
     * GET replays the pair's history from where it starts with the NPC's current settings, answering only from the
     * reply cache: it asks no model, and stops at the first answer the cache lacks ('uncached' counts what follows).
     * POST {"confirm": true} asks the decision model for the missing answers too, within the hourly request budget
     * and at most REPORT_MAX_REQUESTS requests; it stores nothing but the request log and the cache.
     *
     * @param list<string> $key
     * @param array<string, mixed> $values
     * @return array{html: string, uncached: int, complete: bool, requests: int}
     */
    public function sentimentsReport(string $name, array $key, string $method, array $values): array
    {
        [$playthroughId, $source] = $this->sentimentPairKey($name, $key, self::SENTIMENTS_REPORT_PATH);
        $ask = $method === 'POST';
        if ($ask && $values !== ['confirm' => true]) {
            throw EditError::invalid('Ask the model for a report with exactly {"confirm": true}.');
        }
        $config = new ConfigManager();
        $connectorId = SentimentWorker::connectorId($config);
        if ($connectorId === null) {
            throw EditError::conflict('no_decision_connector: set Sentiments Model or the Decisions connector.');
        }
        try {
            $driver = LLMWrapper::forDecisionConnectorId($connectorId);
        } catch (DriverConfigurationException) {
            throw EditError::conflict('decision_connector_unusable: the Sentiments Model connector cannot be used; check its API key.');
        }
        $evaluator = new SentimentEvaluator($driver, true, true, !$ask);
        $budget = $ask ? SentimentWorker::remainingBudget($config) : null;
        $limit = $ask ? min(self::REPORT_MAX_REQUESTS, $budget ?? self::REPORT_MAX_REQUESTS) : null;
        $entry = SentimentReport::replay($playthroughId, $source, $evaluator, SentimentParameters::forCharacter($config, $source),
            SentimentRecalculation::startState($playthroughId, $source), null, $limit, null, null, ContextEventDAO::findLatestGamets($playthroughId));
        $notes = ["Save {$playthroughId}. Model: {$driver->getModel()}. Replayed from where the history of these sentiments starts, with the current settings: "
            . 'with unchanged settings it ends where the learned feelings are.'];
        $notes[] = $ask
            ? sprintf('Model requests made for this report: %d; answers read from the cache: %d.', $evaluator->requests, $evaluator->cacheHits)
            : sprintf('Built from the cache only (%d answers); no model was asked.', $evaluator->cacheHits);

        return [
            'html' => SentimentReport::html([$entry], $entry['player'], $notes),
            'uncached' => $entry['stopped'] === null ? 0 : $entry['remaining'],
            'complete' => $entry['remaining_complete'],
            'requests' => $evaluator->requests,
        ];
    }

    /**
     * Checks the key of a sentiment pair route of the player and returns the playthrough and the source NPC.
     *
     * @param list<string> $key
     * @return array{0: string, 1: int}
     */
    private function sentimentPairKey(string $name, array $key, string $path): array
    {
        if (!$this->hasSentiments($name)) {
            throw EditError::notFound("Entity '{$name}' has no sentiments.");
        }
        if (count($key) !== 4 || $key[1] !== self::SENTIMENTS_PATH || $key[3] !== $path) {
            throw EditError::invalid('This route is addressed as /' . $name . '/{playthrough_id}/'
                . self::SENTIMENTS_PATH . '/{source_character_id}/' . $path . '.');
        }
        $sourceText = $key[2];
        $tooLarge = strlen($sourceText) === strlen(self::CHARACTER_ID_MAX) && strcmp($sourceText, self::CHARACTER_ID_MAX) > 0;
        if (preg_match(self::CHARACTER_ID_PATTERN, $sourceText) !== 1 || $tooLarge) {
            throw EditError::invalid('The source character ID must be a positive integer of at most ' . self::CHARACTER_ID_MAX . '.');
        }
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $key[0]) !== 1) {
            throw EditError::invalid('The playthrough ID must be a lowercase UUID.');
        }
        [$playthroughId, $source] = [$key[0], (int) $sourceText];
        if (Npc::findByCharacterId($source) === null) {
            throw EditError::notFound('not_found: the source NPC does not exist.');
        }
        if (!NpcSentimentRecalculationDAO::playthroughExists($playthroughId)) {
            throw EditError::notFound('not_found: the playthrough does not exist.');
        }

        return [$playthroughId, $source];
    }

    /**
     * Returns why a profile restore is refused before any database work, or null when the page may send it.
     *
     * A restore must come from a page of this server with X-Chim-Request npc-profile-restore.
     * Listing versions is a read and is not checked here.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     */
    public static function profileRestoreRefusal(array $server): ?string
    {
        return SameOriginRequest::check($server, self::PROFILE_RESTORE_MARKER) ? null : 'invalid_origin';
    }

    /**
     * Lists the retained previous profiles of one NPC and the witness of the profile as it is now.
     *
     * The current profile is the NPC record. It is not one of the versions.
     * revision is 0 when no previous profile is stored, otherwise the newest stored revision id.
     * profile_hash is the lowercase SHA-256 of the canonical allowlisted values on that row.
     * The NPC row is read-locked for the hash, the witness and the version list together.
     * At most the retention cap is returned, so the list has no page parameters.
     *
     * @return array{
     *     character_id: int,
     *     revision: int,
     *     profile_hash: string,
     *     current_profile: array<string, mixed>,
     *     retention: int,
     *     count: int,
     *     versions: list<array{revision_id: int, created_at: string, profile: array<string, mixed>}>
     * }
     */
    public function listNpcProfileRevisions(int $characterId): array
    {
        $metadata = $this->metadataFor(self::NPC);
        $connection = $this->entityManager->getConnection();
        $opened = !$connection->isTransactionActive();
        if ($opened) {
            $connection->beginTransaction();
        }
        try {
            $record = $this->findRecord(self::NPC, $metadata, [(string) $characterId]);
            // Share lock on PostgreSQL; SQLite has no share hint and still re-reads the row here.
            $this->entityManager->refresh($record, LockMode::PESSIMISTIC_READ);
            $current = $this->toArray(self::NPC, $metadata, $record);
            $revision = NpcProfileRevisionDAO::witness($connection, $characterId);
            $versions = NpcProfileRevisionDAO::listPrevious($connection, $characterId);
            if ($opened) {
                $connection->commit();
            }
        } catch (Throwable $exception) {
            if ($opened && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return [
            'character_id' => $characterId,
            'revision' => $revision,
            'profile_hash' => NpcProfileRevision::hash($current),
            'current_profile' => NpcProfileRevision::select($current),
            'retention' => NpcProfileRevision::RETENTION,
            'count' => count($versions),
            'versions' => $versions,
        ];
    }

    /**
     * Restores one previous profile when the NPC, the lock, the witness and the profile hash still match.
     *
     * The previous current profile is recorded in the same transaction, and only
     * the allowlisted fields are written. A different witness or a different
     * profile hash, including a change that stored no new version, writes nothing.
     * The comparison uses the write lock this method already holds.
     *
     * @return array{changed: bool, revision: int, item: array<string, mixed>}
     */
    public function restoreNpcProfile(int $characterId, int $revisionId, int $expectedRevision, string $expectedProfileHash): array
    {
        if ($revisionId < 1 || $revisionId > 2147483647 || $expectedRevision < 0 || $expectedRevision > 2147483647) {
            throw EditError::invalid('revision_id and expected_revision must be revision numbers.');
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $expectedProfileHash) !== 1) {
            throw EditError::invalid('expected_profile_hash must be the profile_hash from the list.');
        }
        $metadata = $this->writableMetadataFor(self::NPC);
        $connection = $this->entityManager->getConnection();

        return $connection->transactional(function () use ($metadata, $connection, $characterId, $revisionId, $expectedRevision, $expectedProfileHash): array {
            $record = $this->findRecord(self::NPC, $metadata, [(string) $characterId]);
            $this->entityManager->refresh($record, LockMode::PESSIMISTIC_WRITE);
            if ((int) $metadata->getFieldValue($record, 'lockProfile') !== 0) {
                throw EditError::conflict('Cannot restore: NPC is locked');
            }
            $current = $this->toArray(self::NPC, $metadata, $record);
            $witness = NpcProfileRevisionDAO::witness($connection, $characterId);
            if ($expectedRevision !== $witness || !hash_equals(NpcProfileRevision::hash($current), $expectedProfileHash)) {
                throw EditError::conflict('The profile changed or its revision was omitted. Reload the profile before restoring.');
            }
            $profile = NpcProfileRevisionDAO::previousProfile($connection, $characterId, $revisionId);
            if ($profile === null) {
                throw EditError::notFound('That profile version does not belong to this NPC.');
            }
            try {
                $profile = NpcProfileRevision::checkedProfile($profile);
            } catch (InvalidArgumentException $exception) {
                throw EditError::conflict($exception->getMessage());
            }
            // The row is already write-locked in this transaction. changeRecord must not lock or transact again.
            $this->npcProfileRowLocked = true;
            try {
                $item = $this->changeRecord(self::NPC, $metadata, $record, $profile);
            } finally {
                $this->npcProfileRowLocked = false;
            }

            return [
                'changed' => NpcProfileRevisionDAO::witness($connection, $characterId) !== $witness,
                'revision' => NpcProfileRevisionDAO::witness($connection, $characterId),
                'item' => $item,
            ];
        });
    }

    /**
     * Returns a page of records, optionally filtered, searched and ordered.
     *
     * Query options:
     * - limit, offset: the page, at most MAX_LIMIT records.
     * - order: a column name, with a leading '-' for descending order.
     * - q: text that any text column must contain, ignoring case.
     * - filter: column => value pairs that must match exactly.
     * - NPC lists only: search=name limits q to the NPC name; npc_own[]=middle_term|auto_greeting keeps NPCs whose own
     *   setting turns it on; npc_unbound=1 keeps NPCs with no registered game actor.
     *
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public function list(string $name, array $query): array
    {
        $metadata = $this->metadataFor($name);
        $limit = $this->readPageNumber($query, 'limit', self::DEFAULT_LIMIT);
        $offset = $this->readPageNumber($query, 'offset', 0);
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw EditError::invalid('limit must be from 1 to ' . self::MAX_LIMIT . '.');
        }
        $npcCardOrder = array_key_exists('npc_order', $query);
        if ($npcCardOrder && ($name !== self::NPC || $query['npc_order'] !== 'cards' || array_key_exists('order', $query))) {
            throw EditError::invalid('npc_order=cards is for NPC lists only and cannot be combined with order.');
        }
        $eventLogOrder = array_key_exists('event_order', $query);
        if ($eventLogOrder && ($name !== 'context-event' || $query['event_order'] !== 'log' || array_key_exists('order', $query))) {
            throw EditError::invalid('event_order=log is for context-event lists only and cannot be combined with order.');
        }

        $builder = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from($metadata->getName(), 'e');
        if ($name === self::PROFILE) {
            // The NPC defaults profile is not an ordinary, assignable profile; it is found through npc_defaults_profile_id.
            $builder->andWhere('e.settingsRole IS NULL');
        }

        $filters = $query['filter'] ?? [];
        if (!is_array($filters)) {
            throw EditError::invalid('filter must be given as filter[column]=value.');
        }
        $parameterIndex = 0;
        foreach ($filters as $column => $text) {
            $field = $this->readableField($name, $metadata, (string) $column);
            $type = $metadata->getFieldMapping($field)->type;
            if ($type === 'json') {
                throw EditError::invalid("Column '{$column}' holds JSON and cannot be filtered.");
            }
            if (!is_string($text)) {
                throw EditError::invalid("The filter on '{$column}' must be a single value.");
            }
            $parameter = 'filter' . $parameterIndex++;
            $builder->andWhere("e.{$field} = :{$parameter}")
                ->setParameter($parameter, $this->convertQueryText($metadata, $field, $text));
        }

        // Event Log display only. Apply before both the count and the page query.
        if (array_key_exists('hide_type', $query)) {
            $hidden = $query['hide_type'];
            if ($name !== 'context-event' || !is_array($hidden) || !array_is_list($hidden) || $hidden === []) {
                throw EditError::invalid('hide_type[] requires a list of context-event types.');
            }
            foreach ($hidden as $typeName) {
                if (!is_string($typeName) || trim($typeName) === '') {
                    throw EditError::invalid('Each hidden event type must be a non-empty string.');
                }
            }
            $builder->andWhere('e.eventType NOT IN (:hiddenTypes)')
                ->setParameter('hiddenTypes', $hidden);
        }

        // The donor's NPC alphabet strip is a name prefix, not a search across every text field.
        if (array_key_exists('letter', $query)) {
            $letter = $query['letter'];
            if ($name !== self::NPC || !is_string($letter) || preg_match('/\A[A-Z]?\z/', $letter) !== 1) {
                throw EditError::invalid('letter accepts one uppercase A–Z initial, or blank for All, on NPC lists only.');
            }
            if ($letter !== '') {
                $builder->andWhere('LOWER(e.canonicalName) LIKE :npc_initial')
                    ->setParameter('npc_initial', strtolower($letter) . '%');
            }
        }

        // The donor's "Middle-term memory" and "Auto Greeting" filters: the NPC's own setting turns it on. Inherited
        // values never count. Overrides are read as ConfigManager reads them, so matching IDs are found in PHP first.
        if (array_key_exists('npc_own', $query)) {
            $own = $query['npc_own'];
            if ($name !== self::NPC || !is_array($own) || $own === [] || !array_is_list($own)) {
                throw EditError::invalid('npc_own[] is for NPC lists only and names middle_term or auto_greeting.');
            }
            $keys = [];
            // Each value is checked before array_unique(), which would warn on a nested array.
            foreach ($own as $choice) {
                if (!is_string($choice) || !array_key_exists($choice, self::NPC_OWN_SETTINGS)) {
                    throw EditError::invalid('npc_own[] accepts only middle_term and auto_greeting.');
                }
            }
            foreach (array_unique($own) as $choice) {
                $keys[] = self::NPC_OWN_SETTINGS[$choice];
            }
            $ids = $this->npcIdsWithOwnSettingsOn($keys);
            if ($ids === []) {
                $builder->andWhere('1 = 0');
            } else {
                $builder->andWhere('e.characterId IN (:npc_own_ids)')->setParameter('npc_own_ids', $ids);
            }
        }

        // The donor's "Created NPCs" filter, in this server's terms: NPCs with no registered game actor, which were
        // created or imported in the editor rather than registered by the game.
        if (array_key_exists('npc_unbound', $query)) {
            if ($name !== self::NPC || $query['npc_unbound'] !== '1') {
                throw EditError::invalid('npc_unbound=1 is for NPC lists only.');
            }
            $actorClass = $this->metadataFor('npc-actor')->getName();
            $builder->andWhere('e.characterId NOT IN (SELECT npc_actor.characterId FROM ' . $actorClass . ' npc_actor)');
        }

        // NPC lists only: search=name looks for q in the NPC name alone instead of every text column.
        $nameOnly = false;
        if (array_key_exists('search', $query)) {
            if ($name !== self::NPC || $query['search'] !== 'name') {
                throw EditError::invalid('search=name is for NPC lists only.');
            }
            $nameOnly = true;
        }

        $search = $query['q'] ?? '';
        if (is_string($search) && $search !== '') {
            $conditions = [];
            $fields = $nameOnly ? ['canonicalName'] : $this->searchableFields($name, $metadata);
            foreach ($fields as $field) {
                $conditions[] = "LOWER(e.{$field}) LIKE :search";
            }
            if ($conditions === []) {
                throw EditError::invalid("Entity '{$name}' has no text columns to search.");
            }
            $builder->andWhere('(' . implode(' OR ', $conditions) . ')')
                ->setParameter('search', '%' . addcslashes(mb_strtolower($search), '%_\\') . '%');
        }

        $total = (int) (clone $builder)
            ->select('COUNT(e)')
            ->getQuery()
            ->getSingleScalarResult();

        if ($npcCardOrder) {
            // Preserve the donor's display priorities without treating a name as narrator identity.
            $builder->addSelect('CASE WHEN e.canonicalName = :npc_narrator_name THEN 0 ELSE 1 END AS HIDDEN npc_narrator_rank')
                ->addSelect('COALESCE(e.npcFavorite, 0) AS HIDDEN npc_favorite_rank')
                ->addSelect('COALESCE(e.gameTsLastUpdated, 0) AS HIDDEN npc_updated_rank')
                ->addSelect('LOWER(e.canonicalName) AS HIDDEN npc_name_rank')
                ->setParameter('npc_narrator_name', 'The Narrator')
                ->addOrderBy('npc_narrator_rank', 'ASC')
                ->addOrderBy('npc_favorite_rank', 'DESC')
                ->addOrderBy('npc_updated_rank', 'DESC')
                ->addOrderBy('npc_name_rank', 'ASC')
                ->addOrderBy('e.characterId', 'ASC');
        } elseif ($eventLogOrder) {
            // Keep equal-game-time events newest first using their native clocks and final unique ID.
            $builder->addOrderBy('e.gamets', 'DESC')
                ->addOrderBy('e.gametm', 'DESC')
                ->addOrderBy('e.recordedAt', 'DESC')
                ->addOrderBy('e.id', 'DESC');
        } else {
            foreach ($this->readOrder($name, $metadata, $query['order'] ?? null) as $field => $direction) {
                $builder->addOrderBy("e.{$field}", $direction);
            }
        }
        $records = $builder->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();
        $items = $this->withCustom($name, array_map(fn (object $record): array => $this->toArray($name, $metadata, $record), $records));
        if ($npcCardOrder) {
            $items = $this->withCardPortraitRaces($items);
        }

        return [
            'items' => $items,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * Returns the IDs of NPCs whose own metadata turns every given boolean setting on (ConfigManager::ownOverrideIsOn).
     * Only rows whose metadata mentions "settings" are read and decoded; overrides live nowhere else.
     *
     * @param list<string> $keys
     * @return list<int>
     */
    private function npcIdsWithOwnSettingsOn(array $keys): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT character_id, metadata FROM core_npc WHERE metadata IS NOT NULL AND CAST(metadata AS TEXT) LIKE '%settings%'"
        );
        $ids = [];
        foreach ($rows as $row) {
            $metadata = is_string($row['metadata']) ? json_decode($row['metadata'], true) : $row['metadata'];
            if (!is_array($metadata)) {
                continue;
            }
            foreach ($keys as $key) {
                if (!ConfigManager::ownOverrideIsOn($metadata, $key)) {
                    continue 2;
                }
            }
            $ids[] = (int) $row['character_id'];
        }

        return $ids;
    }

    /**
     * Returns one record by its key, given as one text value per key column.
     *
     * @param list<string> $key
     * @return array<string, mixed>
     */
    public function read(string $name, array $key): array
    {
        $metadata = $this->metadataFor($name);

        return $this->withCustom($name, [$this->toArray($name, $metadata, $this->findRecord($name, $metadata, $key))])[0];
    }

    /**
     * Previews an import or creates one unbound NPC using ordinary manual-create defaults.
     */
    public function importCatalogNpc(array $body, bool $preview, ?array $catalog = null): array {
        $plan = NpcCatalogImport::plan($body, $catalog);
        $name = $plan['values']['canonical_name'];
        $connection = $this->entityManager->getConnection();

        $checkName = static function (Connection $connection) use ($name): void {
            // Names can be shared by game actors, but an import must never create an ambiguous name.
            if ($connection->fetchOne(
                'SELECT 1 FROM core_npc WHERE LOWER(TRIM(canonical_name)) = LOWER(:name) LIMIT 1',
                ['name' => $name]
            ) !== false) {
                throw EditError::conflict('An NPC already has this name. Choose a different name.');
            }
        };
        if ($preview) {
            $checkName($connection);

            return [
                'canonical_name' => $name,
                'fields' => array_values(array_diff(array_keys($plan['values']), ['canonical_name'])),
                'warnings' => $plan['warnings'],
                'unbound' => true,
            ];
        }

        // Serialize the name check with other core_npc writers, without making names globally unique.
        $id = $connection->transactional(function (Connection $connection) use ($checkName, $plan, $catalog): int {
            $connection->executeStatement("SET LOCAL lock_timeout = '2s'");
            $connection->executeStatement('LOCK TABLE core_npc IN SHARE ROW EXCLUSIVE MODE');
            $checkName($connection);

            $id = $this->create(self::NPC, $plan['values'])['character_id'];
            if ($plan['creation'] !== null) {
                CharacterCreation::save($connection, (int) $id, ['recipe' => $plan['creation'], 'revision' => 0], $catalog);
            }
            return $id;
        });

        return ['character_id' => $id, 'canonical_name' => $name, 'unbound' => true];
    }

    /**
     * Stores a new record and returns it as stored, with any generated key.
     *
     * Columns left out keep their default. A column that cannot be empty and
     * has no default must be given.
     *
     * @param array<string, mixed> $values Column name => value.
     * @return array<string, mixed>
     */
    public function create(string $name, array $values): array
    {
        $metadata = $this->writableMetadataFor($name);
        if ($name === self::OGHMA_CUSTOM) {
            $topic = $this->writeOghmaCustom(
                $metadata,
                static fn (DateTimeImmutable $now): string => OghmaCustom::create($values, $now)->getTopic()
            );

            return $this->read($name, [$topic]);
        }
        if ($name === self::NPC) {
            $values = $this->npcVoiceFilter($values, false);
        }
        $record = $metadata->newInstance();
        $custom = $this->takeCustom($name, $values);
        $individualMemory = $this->takeIndividualMemory($name, $values);

        foreach ($values as $column => $value) {
            $field = $this->writableField($name, $metadata, (string) $column);
            if ($this->isFilledAutomatically($field) || $this->isServerSet($name, $column)) {
                throw EditError::invalid("Column '{$column}' is set by the server and cannot be given.");
            }
            $metadata->setFieldValue($record, $field, $this->checkValue($name, (string) $column, $this->convertInput($metadata, $field, $value), null));
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        foreach (array_merge(self::CREATED_FIELDS, self::UPDATED_FIELDS) as $field) {
            if ($metadata->hasField($field)) {
                $metadata->setFieldValue($record, $field, $now);
            }
        }

        foreach ($metadata->getFieldNames() as $field) {
            $property = new ReflectionProperty($metadata->getName(), $field);
            $isGenerated = $metadata->isIdentifier($field) && $metadata->usesIdGenerator();
            if ($isGenerated || $property->isInitialized($record)) {
                continue;
            }
            // A column that may be empty and was not given starts empty; any other column must be given.
            if (!($metadata->getFieldMapping($field)->nullable ?? false)) {
                throw EditError::invalid("Column '{$metadata->getColumnName($field)}' is required.");
            }
            $metadata->setFieldValue($record, $field, null);
        }
        if ($individualMemory !== null) {
            // A new row has no id yet, so the choice is applied to the document just checked, in this same insert.
            $this->applyIndividualMemory($metadata, $record, $individualMemory['enabled'], true);
        }

        if ($name === 'music-connector') {
            // Each service has one preset, seeded by migration; there is nothing to add.
            throw EditError::conflict('Music connectors are fixed presets, one per service. Change a preset instead.');
        }
        $change = fn () => $this->entityManager->persist($record);
        // A new profile's backup connector is checked; there is no earlier value to compare.
        $slots = $name === self::PROFILE ? array_intersect_key($values, array_flip([self::FALLBACK])) : [];
        if ($name === self::CHAT_MODE
            && (int) $this->entityManager->getConnection()->fetchOne('SELECT count(*) FROM core_chat_mode') >= self::CHAT_MODE_LIMIT) {
            throw EditError::conflict('There can be at most ' . self::CHAT_MODE_LIMIT . ' chat modes. Delete one first.');
        }
        if ($name === self::NPC_PROFILE_RULE) {
            $rule = $this->toArray($name, $metadata, $record);
            NpcProfileRuleValues::checkMatchers($rule);
            $this->entityManager->getConnection()->transactional(function (Connection $connection) use ($rule, $change): void {
                NpcProfileRuleValues::checkCreateCapacity($connection);
                NpcProfileRuleValues::checkTarget($connection, $rule['profile_id']);
                $this->store($change);
            });
        } elseif ($slots !== []) {
            $this->entityManager->getConnection()->transactional(function () use ($slots, $metadata, $record, $change): void {
                foreach (array_keys($slots) as $column) {
                    $id = $metadata->getFieldValue($record, $this->knownField($metadata, $column));
                    if ($id !== null) {
                        $this->validateDialogueConnector($id);
                    }
                }
                $this->store($change);
            });
        } elseif ($name === self::NPC_ACTOR) {
            $this->storeActorLink((string) ($values['plugin'] ?? ''), (string) ($values['refid'] ?? ''), $values['character_id'] ?? null, $change, $record);
        } elseif (in_array($name, self::CONNECTORS, true)) {
            $badgeId = $metadata->getFieldValue($record, 'apiBadgeId');
            $catalog = ApiKeyAdmin::catalogForConnectorWrite([$badgeId]);
            $this->guardedConnectorWrite(function (Connection $connection) use ($name, $metadata, $record, $change, $badgeId, $catalog): void {
                $sources = ApiKeyAdmin::lockConnectorBadges($connection, [$badgeId]);
                $this->store($change);
                ApiKeyAdmin::checkConnectorWrite($connection, substr($name, 0, 3), (int) $metadata->getFieldValue($record, 'id'), $sources, $catalog);
            });
        } else {
            $this->store($change, $custom === null ? null : static function (Connection $connection) use ($metadata, $record, $custom): void {
                NpcDAO::writeCustom($connection, (int) $metadata->getFieldValue($record, 'characterId'), $custom['value']);
            });
        }

        return $this->withCustom($name, [$this->toArray($name, $metadata, $record)])[0];
    }

    /**
     * Changes the given columns of a record and returns it as stored.
     *
     * Columns left out keep their value. Key and server-set columns may be sent
     * back unchanged, so a client can send a whole record it has read, but they
     * cannot be changed. An NPC also takes voice_filter_preset (see npcVoiceFilter()).
     * A saved NPC tells the plugins that declared npc.saved which of the sent columns changed. An
     * object NPC whose private or talk_while_carried metadata changed tells the game at once.
     *
     * @param list<string> $key
     * @param array<string, mixed> $values Column name => new value.
     * @return array<string, mixed>
     */
    public function update(string $name, array $key, array $values): array
    {
        $hooked = $name === self::NPC && CoreEvents::listening(Hooks::NPC_SAVED);
        $objectSettings = $name === self::NPC && array_key_exists('metadata', $values);
        if (!$hooked && !$objectSettings) {
            return $this->changeColumns($name, $key, $values);
        }
        $before = $this->read($name, $key);
        $after = $this->changeColumns($name, $key, $values);
        if ($hooked) {
            CoreEvents::npcSaved($before, $after, array_keys($values));
        }
        $settings = $objectSettings ? NpcDAO::objectSettingsOf($after['metadata'] ?? null) : null;
        if ($settings !== null && $settings !== NpcDAO::objectSettingsOf($before['metadata'] ?? null)) {
            NpcRegistrar::pushObjectSettings((int) $after['character_id'], $settings);
        }

        return $after;
    }

    /**
     * Does update()'s write.
     *
     * @param list<string> $key
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function changeColumns(string $name, array $key, array $values): array
    {
        $metadata = $this->writableMetadataFor($name);
        if ($name === self::OGHMA_CUSTOM) {
            $topic = $this->oghmaTopicOf($metadata, $key);
            $this->writeOghmaCustom(
                $metadata,
                static fn (DateTimeImmutable $now): string => OghmaCustom::update($topic, $values, $now)->getTopic()
            );

            return $this->read($name, [$topic]);
        }
        if ($name === self::NPC) {
            $values = $this->npcVoiceFilter($values, true);
        }
        if ($name === self::PROFILE) {
            // Its role is immutable, so this check cannot go stale before the write.
            $record = $this->findRecord($name, $metadata, $key);
            if ($metadata->getFieldValue($record, 'settingsRole') !== null && self::isNpcDefaultsPromptPatch($values)) {
                return $this->updateNpcDefaultsPrompt($key, $values['prompt'], $values['expected_prompt']);
            }
            $this->refuseNpcDefaults($metadata, $record, 'changed here');
        }
        if ($name === 'music-connector') {
            return $this->entityManager->getConnection()->transactional(function () use ($name, $metadata, $key, $values): array {
                $record = $this->findRecord($name, $metadata, $key);
                $this->entityManager->refresh($record, LockMode::PESSIMISTIC_WRITE);
                $current = $this->toArray($name, $metadata, $record);
                // A preset keeps its service.
                if (array_key_exists('driver', $values) && $values['driver'] !== $current['driver']) {
                    throw EditError::invalid('A music preset keeps its service.');
                }
                MusicConnector::validate($values + $current);
                return $this->changeRecord($name, $metadata, $record, $values);
            });
        }
        // A badge change is serialized on its row, so its revision rises exactly once per change.
        if ($name === self::API_BADGE) {
            return $this->entityManager->getConnection()->transactional(function () use ($name, $metadata, $key, $values): array {
                $record = $this->findRecord($name, $metadata, $key);
                $this->entityManager->refresh($record, LockMode::PESSIMISTIC_WRITE);

                return $this->changeRecord($name, $metadata, $record, $values);
            });
        }
        if (in_array($name, self::CONNECTORS, true) && array_intersect_key($values, array_flip(self::KEY_POLICY_COLUMNS)) !== []) {
            $record = $this->findRecord($name, $metadata, $key);
            $stored = $metadata->getFieldValue($record, 'apiBadgeId');
            $proposed = array_key_exists('api_badge_id', $values) && ($values['api_badge_id'] === null || is_int($values['api_badge_id']))
                ? $values['api_badge_id'] : $stored;
            // Only the destination needs the catalog: moving off a linked badge works while Core is unavailable,
            // and checkConnectorWrite() still refuses if the destination is linked by then.
            $catalog = ApiKeyAdmin::catalogForConnectorWrite([$proposed]);

            return $this->guardedConnectorWrite(function (Connection $connection) use ($name, $metadata, $record, $values, $stored, $proposed, $catalog): array {
                // Badges before the connector row, the same order a connector create takes them.
                $sources = ApiKeyAdmin::lockConnectorBadges($connection, [$stored, $proposed]);
                $this->entityManager->refresh($record, LockMode::PESSIMISTIC_WRITE);
                $item = $this->changeRecord($name, $metadata, $record, $values);
                ApiKeyAdmin::checkConnectorWrite($connection, substr($name, 0, 3), (int) $item['id'], $sources, $catalog);

                return $item;
            });
        }

        $writesMetadata = in_array($name, ['npc', 'profile'], true) && array_key_exists('metadata', $values);
        // The dialogue backup connector, or only its expected value, is compared and written under the row lock.
        $writesFallback = $name === self::PROFILE
            && (array_key_exists(self::FALLBACK, $values) || array_key_exists('expected_' . self::FALLBACK, $values));
        if ($writesMetadata || $writesFallback) {
            $expectedMetadata = $values['expected_metadata'] ?? $values['metadata_revision'] ?? null;
            unset($values['expected_metadata'], $values['metadata_revision']);
            // Only a profile consumes it; elsewhere it stays and is refused as an unknown column.
            $hasExpectedFallback = $writesFallback && array_key_exists('expected_' . self::FALLBACK, $values);
            $expectedFallback = $hasExpectedFallback ? $values['expected_' . self::FALLBACK] : null;
            if ($writesFallback) {
                unset($values['expected_' . self::FALLBACK]);
            }
            if ($hasExpectedFallback && $expectedFallback !== null && !is_int($expectedFallback)) {
                throw EditError::invalid("'expected_" . self::FALLBACK . "' must be a connector ID or null: the value as last read.");
            }

            $edit = function (?array $stored, object $record, ClassMetadata $mapping) use (
                $name, $values, $expectedMetadata, $writesMetadata,
                $writesFallback, $hasExpectedFallback, $expectedFallback
            ): array {
                if ($writesFallback) {
                    $field = $this->knownField($mapping, self::FALLBACK);
                    $current = $mapping->getFieldValue($record, $field);
                    $proposed = array_key_exists(self::FALLBACK, $values) ? $this->convertInput($mapping, $field, $values[self::FALLBACK]) : $current;
                    // A real change needs the value it replaces; an unchanged one is only compared when given.
                    if ($hasExpectedFallback ? $expectedFallback !== $current : $proposed !== $current) {
                        throw EditError::conflict('The fallback connector changed or its previous value was omitted. Reload the profile before saving.');
                    }
                    // Clearing, or keeping an existing selection while the switch changes, is not checked again.
                    if ($proposed !== $current && $proposed !== null) {
                        $this->validateDialogueConnector($proposed);
                    }
                }
                if ($writesMetadata) {
                    $proposed = $values['metadata'];
                    $currentMetadata = $stored;
                    // A legacy key is not part of the revision the client read, and saving it must not change the column.
                    if ($name === self::NPC) {
                        $proposed = NpcProfileValues::withoutBackgroundLifeGoals($proposed);
                        $currentMetadata = NpcProfileValues::withoutBackgroundLifeGoals($stored);
                        $values['metadata'] = $proposed;
                    }
                    if ($proposed !== null && !is_array($proposed)) {
                        throw EditError::invalid("Column 'metadata' must be an object or null.");
                    }
                    if ($proposed !== $currentMetadata && $expectedMetadata !== self::metadataRevision($currentMetadata)) {
                        throw EditError::conflict('Metadata changed or its revision was omitted. Reload the record before saving.');
                    }
                }

                return $this->changeRecord($name, $mapping, $record, $values);
            };
            return $this->editMetadata($name, $key, $edit);
        }

        return $this->changeRecord($name, $metadata, $this->findRecord($name, $metadata, $key), $values);
    }

    /** Protects a new profile reference from deletion while checking its configuration. */
    private function validateDialogueConnector(int $id): void
    {
        if (!ConnectorReferences::lock($this->entityManager->getConnection(), 'llm', $id)) {
            throw EditError::invalid('The selected dialogue connector does not exist.');
        }
        try {
            // A linked badge is checked from global key metadata; no secret is resolved.
            ApiBadge::validating(static fn (): LLMWrapper => LLMWrapper::forDialogue($id));
        } catch (DriverConfigurationException) {
            throw EditError::invalid('Choose a configured dialogue connector with a supported driver.');
        }
    }

    /**
     * Runs a connector write and its API key check in one transaction; a refusal leaves nothing written or cached.
     *
     * @template T
     * @param callable(Connection): T $write
     * @return T
     */
    private function guardedConnectorWrite(callable $write): mixed
    {
        try {
            return $this->entityManager->getConnection()->transactional($write);
        } catch (Throwable $exception) {
            // A rolled-back row must not stay in the entity manager for a later flush.
            $this->entityManager->clear();
            throw $exception;
        }
    }

    /** Serializes editor setting writes against the current NPC or profile row. */
    private function editMetadata(string $name, array $key, callable $edit): array
    {
        $mapping = $this->writableMetadataFor($name);
        $connection = $this->entityManager->getConnection();

        return $connection->transactional(function () use ($name, $key, $mapping, $edit): array {
            $record = $this->findRecord($name, $mapping, $key);
            $this->entityManager->refresh($record, LockMode::PESSIMISTIC_WRITE);
            if ($name === self::NPC) {
                $this->npcProfileRowLocked = true;
            }
            try {
                return $edit($mapping->getFieldValue($record, 'metadata'), $record, $mapping);
            } finally {
                $this->npcProfileRowLocked = false;
            }
        });
    }

    /** Applies one override only when the stored key still matches what the editor opened. */
    public function updateSetting(string $name, array $key, string $setting, array $input): array
    {
        $setting = ConfigManager::normalizeKey($setting);
        $present = $input['present'] ?? null;
        $expected = $input['expected'] ?? null;
        if (!is_bool($present) || !is_string($expected)
            || ($present && !array_key_exists('value', $input))) {
            throw EditError::invalid('Supply the new override and the previous revision.');
        }
        if ($present && $name === self::PROFILE && ConfigManager::isNamedProfileConsent($setting)) {
            // Its role is immutable, so this check cannot go stale before the write; removing a stray value stays allowed.
            $mapping = $this->writableMetadataFor($name);
            if ($mapping->getFieldValue($this->findRecord($name, $mapping, $key), 'settingsRole') !== null) {
                throw EditError::invalid('Only a named profile can turn this setting on; NPC Defaults cannot hold it.');
            }
        }
        $manager = new ConfigManager();
        $editable = array_filter($manager->definitions(), static fn (array $definition): bool =>
            $definition['key'] === $setting && in_array($name, $definition['scopes'], true)
        );
        if ($editable === []) {
            throw EditError::invalid('This setting cannot be overridden here.');
        }

        return $this->editMetadata($name, $key, function (?array $stored, object $record, ClassMetadata $mapping) use ($name, $setting, $input, $present, $expected, $manager): array {
            if ($name === self::PROFILE && $mapping->getFieldValue($record, 'settingsRole') !== null && ConfigManager::isExactLayeredFlag($setting)) {
                throw EditError::invalid('NPC Defaults cannot hold this setting. Set it on the NPC, on a named profile, or in Global.');
            }
            $current = $manager->overrideStatus($setting, $stored);
            if ($current['revision'] !== $expected) {
                throw EditError::conflict('This override changed. Reload it before saving.');
            }
            $metadata = $stored ?? [];
            $this->storeOverride($metadata, $setting, $present, $present ? $input['value'] : null);

            return $this->changeRecord($name, $mapping, $record, ['metadata' => $metadata]);
        });
    }

    /**
     * Sets or clears a named profile's own chat connector for one chat mode.
     *
     * The body is {"connector_id": int|null}; null removes the choice so the mode's connector applies. The connector
     * must be a configured dialogue connector. NPC Defaults hold no chat connectors.
     *
     * @param array<mixed> $values
     * @return array{mode_key: string, connector_id: int|null}
     */
    public function updateProfileChatConnector(int $profileId, string $modeKey, array $values): array
    {
        if (!array_key_exists('connector_id', $values) || array_diff(array_keys($values), ['connector_id']) !== []) {
            throw EditError::invalid('Supply only connector_id.');
        }
        $connectorId = $values['connector_id'];
        if ($connectorId !== null && (!is_int($connectorId) || $connectorId < 1)) {
            throw EditError::invalid('connector_id must be a connector id or null.');
        }

        return $this->entityManager->getConnection()->transactional(function (Connection $connection) use ($profileId, $modeKey, $connectorId): array {
            $role = $connection->fetchAssociative('SELECT settings_role FROM core_profiles WHERE id = ?', [$profileId]);
            if ($role === false) {
                throw EditError::notFound('Profile not found.');
            }
            if ($role['settings_role'] !== null) {
                throw EditError::invalid('NPC Defaults use the chat modes\' own connectors. Choose a connector on a named profile.');
            }
            if ($connection->fetchOne('SELECT 1 FROM core_chat_mode WHERE mode_key = ?', [$modeKey]) === false) {
                throw EditError::notFound('Chat mode not found.');
            }
            if ($connectorId === null) {
                $connection->executeStatement('DELETE FROM core_profile_chat_mode WHERE profile_id = ? AND mode_key = ?', [$profileId, $modeKey]);
            } else {
                $this->validateDialogueConnector($connectorId);
                $connection->executeStatement(
                    'INSERT INTO core_profile_chat_mode (profile_id, mode_key, connector_id) VALUES (?, ?, ?) '
                    . 'ON CONFLICT (profile_id, mode_key) DO UPDATE SET connector_id = EXCLUDED.connector_id',
                    [$profileId, $modeKey, $connectorId]
                );
            }

            return ['mode_key' => $modeKey, 'connector_id' => $connectorId];
        });
    }

    /**
     * Replaces both members of one allowlisted boolean pair when each override is still at its revision.
     *
     * The body is the same changes object as a global pair, except each
     * expected value is the revision string from the settings read. Scope,
     * NPC-defaults and consent checks are the ones updateSetting() uses, and
     * both writes share one row lock and one metadata update. A stale member
     * refuses the pair even when that member's new value matches what is stored.
     *
     * @param list<string> $key
     * @param array<mixed> $body
     * @return array<string, mixed>
     */
    public function updateSettingPair(string $name, array $key, array $body): array
    {
        $manager = new ConfigManager();
        $changes = $manager->booleanPairChanges($body, true);
        foreach ($changes as $setting => $change) {
            if ($change['present'] && $name === self::PROFILE && ConfigManager::isNamedProfileConsent($setting)) {
                $mapping = $this->writableMetadataFor($name);
                if ($mapping->getFieldValue($this->findRecord($name, $mapping, $key), 'settingsRole') !== null) {
                    throw EditError::invalid('Only a named profile can turn this setting on; NPC Defaults cannot hold it.');
                }
            }
            $editable = array_filter($manager->definitions(), static fn (array $definition): bool =>
                $definition['key'] === $setting && in_array($name, $definition['scopes'], true)
            );
            if ($editable === []) {
                throw EditError::invalid('This setting cannot be overridden here.');
            }
        }

        return $this->editMetadata($name, $key, function (?array $stored, object $record, ClassMetadata $mapping) use ($name, $changes, $manager): array {
            foreach ($changes as $setting => $change) {
                if ($name === self::PROFILE && $mapping->getFieldValue($record, 'settingsRole') !== null && ConfigManager::isExactLayeredFlag($setting)) {
                    throw EditError::invalid('NPC Defaults cannot hold this setting. Set it on the NPC, on a named profile, or in Global.');
                }
                $current = $manager->overrideStatus((string) $setting, $stored);
                if ($current['revision'] !== $change['expected']) {
                    throw EditError::conflict('This override changed. Reload it before saving.');
                }
            }
            $metadata = $stored ?? [];
            foreach ($changes as $setting => $change) {
                $this->storeOverride($metadata, (string) $setting, $change['present'], $change['value']);
            }

            return $this->changeRecord($name, $mapping, $record, ['metadata' => $metadata]);
        });
    }

    /**
     * Writes one canonical override into metadata, dropping every stored spelling of that key.
     *
     * Entries other than that setting are left as stored. An empty settings object is removed.
     *
     * @param array<string, mixed> $metadata
     */
    private function storeOverride(array &$metadata, string $setting, bool $present, mixed $value): void
    {
        $overrides = $metadata[ConfigManager::OVERRIDES_FIELD] ?? [];
        if (!is_array($overrides)) {
            throw EditError::conflict('Repair the stored settings object in metadata before editing individual overrides.');
        }
        foreach (array_keys($overrides) as $alias) {
            try {
                $canonical = ConfigManager::normalizeKey((string) $alias);
            } catch (InvalidArgumentException) {
                continue;
            }
            if ($canonical === $setting) {
                unset($overrides[$alias]);
            }
        }
        if ($present) {
            $overrides[$setting] = $value;
        }
        if ($overrides === []) {
            unset($metadata[ConfigManager::OVERRIDES_FIELD]);
        } else {
            $metadata[ConfigManager::OVERRIDES_FIELD] = $overrides;
        }
    }

    /** Return only the wheel's eight choices, without the full settings catalog or NPC profile. */
    public function npcWheelSettings(array $key): array
    {
        $npc = $this->read(self::NPC, $key);
        if (($npc['metadata']['kind'] ?? null) === NpcDAO::OBJECT_KIND) {
            return ['wheel' => null];
        }

        $manager = new ConfigManager();
        $id = $npc['character_id'];
        $wheel = [];
        // Inherited defaults do not veto a character's own choice. A switch press stores the NPC's own on or off.
        foreach ([ConfigManager::BGL_ENABLED, ConfigManager::DIARY_AUTO_ENABLED, ConfigManager::DIALOGUE_PRIVATE_THOUGHTS_ENABLED,
            ConfigManager::MIDDLE_TERM_ENABLED, ConfigManager::MEMORY_COMPACT_SCENE_HISTORY, ConfigManager::AUTO_GREETING_ENABLED] as $setting) {
            $override = $manager->overrideStatus($setting, $npc['metadata']);
            $wheel[$setting] = [
                'on' => $manager->isOn($setting, $id),
                'inherited' => !$override['present'],
                'expected' => $override['revision'],
                'reason' => $override['valid'] ? '' : 'Check settings',
            ];
        }
        $wheel['dynamic_profile'] = [
            'on' => $npc['dynamic_profile'] === null
                ? $manager->isOn(ConfigManager::BIOGRAPHY_DYNAMIC_NPC_DEFAULT, $id)
                : $npc['dynamic_profile'] === 1,
            'inherited' => $npc['dynamic_profile'] === null,
            'expected' => $npc['dynamic_profile'],
            'reason' => !$manager->isOn(ConfigManager::BIOGRAPHY_DYNAMIC_ENABLED)
                ? 'Off globally' : ($npc['lock_profile'] ? 'Profile locked' : ''),
        ];
        // The NPC's own boolean: never inherited, so the current value is its revision.
        $wheel[self::INDIVIDUAL_MEMORY] = [
            'on' => $npc[self::INDIVIDUAL_MEMORY],
            'inherited' => false,
            'expected' => $npc[self::INDIVIDUAL_MEMORY],
            'reason' => '',
        ];

        return ['wheel' => $wheel];
    }

    /**
     * Lists editable overrides and the configuration checks for the effective connectors.
     *
     * npc_defaults_profile_id identifies the protected Global row. Its effective values have source
     * npc_defaults or Global, choices is empty and npc_defaults is true: its
     * connector summaries are read-only and show what an NPC whose profile
     * chooses no connector uses in Global settings.
     *
     * An NPC read also includes connectors.diary_connector_id. That summary is
     * only the diary_connector_id stored on the ordinary profile assigned to
     * the NPC, the connector RequestedDiaryDAO::readSubject and WaitDiaries
     * use. It does not inherit Global, a dialogue slot, NPC Defaults, or a
     * value kept only in metadata.
     *
     * A named profile read also includes chat_modes: every chat mode in list
     * order with this profile's own connector for it (null when it uses the
     * mode's connector, mode_connector_id). Other reads list none.
     */
    public function readSettings(string $name, array $key): array
    {
        $record = $this->read($name, $key);
        $manager = new ConfigManager();
        $npcDefaultsId = $manager->npcDefaultsProfileId();
        $isNpcDefaults = $name === self::PROFILE && $npcDefaultsId !== null && $record['id'] === $npcDefaultsId;
        $settings = [];
        foreach ($manager->definitions() as $definition) {
            $setting = $definition['key'];
            // NPC Defaults never hold an exact layered flag; a stray value there stays ignored.
            $editable = in_array($name, $definition['scopes'], true) && !($isNpcDefaults && ConfigManager::isExactLayeredFlag($setting));
            if ($name === 'profile' && !$editable) {
                continue;
            }
            $effective = $name === 'npc'
                ? $manager->explain($setting, $record['character_id'])
                : $manager->explainProfile($setting, $record['id'], $record['metadata']);
            // NPC Defaults never hold named-profile consent; a stray stored value is ignored and can still be removed.
            if ($isNpcDefaults && ConfigManager::isNamedProfileConsent($setting)
                && !$manager->overrideStatus($setting, $record['metadata'])['present']) {
                continue;
            }
            $settings[] = $definition + [
                'effective' => $effective,
                'override' => $editable ? $manager->overrideStatus($setting, $record['metadata']) : null,
            ];
        }

        $connectors = [];
        if ($name === 'npc') {
            $profileId = $record['profile_id'];
            $vision = NpcVision::connectorFor($profileId);
            $connectors = [
                'Dialogue model' => $this->activeConversationConnector($profileId),
                ...$this->conversationConnectors($profileId),
                'NPC voice' => $this->connectorSummary('tts', NpcVoice::connectorFor($record['character_id'])),
                'Vision' => $this->connectorSummary('itt', $vision),
                'diary_connector_id' => $this->connectorSummary('llm', $this->assignedDiaryConnector((int) $record['character_id']), dialogue: true),
            ];
        }

        $choices = [];
        $chatModes = [];
        if ($isNpcDefaults) {
            // No connector of its own and no slot to edit: the summaries an NPC without a profile choice gets, read-only.
            $connectors = [
                'Dialogue model' => $this->activeConversationConnector(null),
                ...$this->conversationConnectors(null),
                'NPC voice' => $this->connectorSummary('tts', NpcVoice::connectorFor(null)),
                'Vision' => $this->connectorSummary('itt', NpcVision::connectorFor(null)),
            ];
        } elseif ($name === 'profile') {
            $connection = $this->entityManager->getConnection();
            $choices = [
                // The profile's LLM choices (chat modes, diary, fallback, formatter).
                'diary_connector_id' => $connection->fetchAllAssociative('SELECT id, label, model FROM core_llm_connector ORDER BY label, id'),
                'tts_connector_id' => $connection->fetchAllAssociative('SELECT id, label FROM core_tts_connector ORDER BY label, id'),
                'itt_connector_id' => $connection->fetchAllAssociative("SELECT id, label, metadata ->> 'model' AS model FROM core_itt_connector ORDER BY label, id"),
            ];
            // Each chat mode with this profile's own connector for it (null: the mode's connector).
            $own = NpcDialogueModel::profileConnectors($record['id']);
            foreach (NpcDialogueModel::modes() as $mode => $definition) {
                $chatModes[] = ['mode_key' => $mode, 'name' => $definition['name'], 'connector_id' => $own[$mode] ?? null,
                    'mode_connector_id' => $definition['connector_id']];
            }
            // Preview the selection an NPC assigned to this profile would use, including inheritance.
            $connectors['Dialogue model'] = $this->activeConversationConnector($record['id']);
            $connectors += $this->conversationConnectors($record['id']);
            // An unset profile connector inherits Global.
            foreach (['NPC voice' => ['tts', NpcVoice::forProfile($record['id'])],
                'Vision' => ['itt', NpcVision::connectorFor($record['id'])]] as $label => [$type, $choice]) {
                if ($choice['source'] === NpcVoice::SOURCE_NPC_PROFILE) {
                    $choice['source'] = 'profile';
                }
                $connectors[$label] = $this->connectorSummary($type, $choice);
            }
        }

        $connectors += $this->globalConnectors(false);

        return [
            'settings' => $settings,
            'connectors' => $connectors,
            'choices' => $choices,
            'chat_modes' => $chatModes,
            'warnings' => $manager->metadataWarnings($name, $record['metadata']),
            'npc_defaults_profile_id' => $npcDefaultsId,
            'npc_defaults' => $isNpcDefaults,
        ];
    }

    /**
     * Returns the diary connector an NPC diary would use, or none.
     *
     * The choice is the one in RequestedDiaryDAO::readSubject: the profile
     * assigned on core_npc and its diary_connector_id, else the global diary
     * model (ConfigManager::diaryConnectorId(), source "global"). A role row
     * such as NPC Defaults is not an assigned profile. A missing connector is
     * the same as none, which is how that join behaves.
     *
     * @return array{connector_id: int|null, source: string, profile_id: int|null}
     */
    private function assignedDiaryConnector(int $characterId): array
    {
        $unset = ['connector_id' => null, 'source' => 'unset', 'profile_id' => null];
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT p.id AS profile_id, c.id AS connector_id FROM core_npc n '
            . 'LEFT JOIN core_profiles p ON p.id = n.profile_id AND p.settings_role IS NULL '
            . 'LEFT JOIN core_llm_connector c ON c.id = p.diary_connector_id '
            . 'WHERE n.character_id = ?',
            [$characterId]
        );
        if ($row === false) {
            return $unset;
        }
        $connectorId = self::positiveInt($row['connector_id']);
        $profileId = self::positiveInt($row['profile_id']);
        if ($connectorId !== null && $profileId !== null) {
            return ['connector_id' => $connectorId, 'source' => NpcVoice::SOURCE_NPC_PROFILE, 'profile_id' => $profileId];
        }
        $global = ConfigManager::diaryConnectorId();
        $exists = $global !== null
            && $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM core_llm_connector WHERE id = ?', [$global]) !== false;

        return $exists ? ['connector_id' => $global, 'source' => 'global', 'profile_id' => null] : $unset;
    }

    /** Returns a stored id when it is a positive integer, as the diary subject requires. */
    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/\A[1-9][0-9]*\z/', $value) === 1) {
            $id = (int) $value;

            return $id > 0 ? $id : null;
        }

        return null;
    }

    /** Adds configuration status while preserving the selected ID even when it is unusable. */
    private function connectorSummary(string $type, array $selection, bool $dialogue = false, bool $decision = false): array
    {
        $result = $selection + ['type' => $type] + (new ConnectorReadiness($this->entityManager->getConnection()))->inspect($type, $selection['connector_id'], $dialogue, $decision);
        if ($selection['invalid'] ?? false) {
            $result['readiness'] = ['status' => 'incomplete', 'message' => 'The stored connector selection is invalid.', 'provider_tested' => false];
        } elseif ($selection['source'] === 'unset') {
            $result['readiness'] = ['status' => 'unset', 'message' => '', 'provider_tested' => false];
        }
        return $result;
    }

    /** Reports global routes and, optionally, the default NPC routes; no provider requests are made. */
    public function globalConnectors(bool $includeDefaults = true): array
    {
        $manager = new ConfigManager();
        $connectors = [];
        if ($includeDefaults) {
            $connectors = [
                'Default dialogue model' => $this->activeConversationConnector(null),
                'Default NPC voice' => $this->connectorSummary('tts', NpcVoice::connectorFor(null)),
                'Default vision' => $this->connectorSummary('itt', NpcVision::connectorFor(null)),
            ];
        }
        foreach (['Speech input' => ['stt', ConfigManager::STT_CONNECTOR_ID],
            'Player voice' => ['tts', 'player.tts_connector_id']] as $label => [$type, $key]) {
            $setting = $manager->explain($key);
            try {
                $id = $label === 'Player voice' ? ConfigManager::getPlayerTtsConnectorId() : $setting['value'];
                $schema = array_column($manager->definitions(), 'json_schema', 'key')[$key];
                if (!is_int($id) || $id < $schema['minimum'] || $id > $schema['maximum']) {
                    throw new InvalidArgumentException('Invalid connector setting.');
                }
            } catch (InvalidArgumentException) {
                $connectors[$label] = $this->connectorSummary($type, [
                    'connector_id' => null, 'source' => $setting['source'], 'profile_id' => null,
                ]);
                $connectors[$label]['readiness'] = ['status' => 'incomplete',
                    'message' => 'The stored connector setting is invalid. Choose a connector again.', 'provider_tested' => false];
                continue;
            }
            $enabled = $id > 0 && ($label !== 'Player voice' || ConfigManager::getPlayerTts());
            $connectors[$label] = $this->connectorSummary($type, [
                'connector_id' => $id > 0 ? $id : null, 'source' => $setting['source'], 'profile_id' => null,
                'enabled' => (bool) $enabled,
            ]);
        }
        return $connectors;
    }

    /** Shows the active route; a saved mode that no longer exists reads as Standard. */
    private function activeConversationConnector(?int $profileId): array
    {
        $mode = NpcDialogueModel::storedMode();
        $routeMode = $mode === NpcDialogueModel::ROTATE ? NpcDialogueModel::STANDARD : $mode;
        return $this->connectorSummary('llm', NpcDialogueModel::forProfile($profileId, $routeMode), dialogue: true)
            + ['requested_mode' => $mode];
    }

    /** Shows which connector each chat mode selects for the profile, keyed by mode key. */
    private function conversationConnectors(?int $profileId): array
    {
        $connectors = [];
        foreach (NpcDialogueModel::modes() as $mode => $definition) {
            $connectors[$mode] = $this->connectorSummary('llm', NpcDialogueModel::forProfile($profileId, $mode), dialogue: true)
                + ['requested_mode' => $mode, 'mode_name' => $definition['name']];
        }

        return $connectors;
    }

    /** Supplies separate background previews and the profile slots shared by both editors. */
    public function llmRouting(): array
    {
        $stored = ConfigSetting::readValues([
            ...ConfigManager::LLM_ROUTING_KEYS,
            ConfigManager::LLM_BACKGROUND_SMALL,
            ConfigManager::LLM_BACKGROUND_LARGE,
            ConfigManager::SINGLE_MODEL_MODE,
        ]);
        $standard = ConfigManager::singleModelDefault($stored[ConfigManager::SINGLE_MODEL_MODE] ?? false);
        $routes = [];
        foreach (ConfigManager::LLM_ROUTING_KEYS as $key) {
            if ($key === ConfigManager::LLM_DECISIONS) {
                $dedicated = ConfigManager::usableDecisionConnectorId($stored[$key] ?? null);
                $id = $dedicated ?? ConfigManager::smallModelId($stored);
                $inherited = isset($stored[ConfigManager::LLM_BACKGROUND_SMALL]) ? 'small_background' : 'standard';
                $routes[$key] = $this->connectorSummary('llm', [
                    'connector_id' => $id,
                    'source' => $id === null ? 'unset' : ($dedicated !== null ? 'category' : $inherited),
                    'profile_id' => null,
                ], dialogue: $id !== null && $dedicated === null, decision: $dedicated !== null);
                if ($id === null) {
                    $routes[$key]['readiness'] = ['status' => 'unset', 'message' => 'Choose a decision model or Small background.', 'provider_tested' => false];
                }
                continue;
            }
            if ($key === ConfigManager::LLM_PLAYER_RESPEECH) {
                $chosenKey = ConfigManager::playerRespeechRoute($stored);
            } elseif ($key === ConfigManager::LLM_PLAYER_AUTO_CHAT) {
                $chosenKey = ConfigManager::playerAutoChatRoute($stored);
            } else {
                $chosenKey = array_key_exists($key, $stored) ? $key : ConfigManager::LLM_DEFAULT;
            }
            $present = array_key_exists($chosenKey, $stored);
            $id = $present ? $stored[$chosenKey] : $standard;
            $valid = is_int($id) && $id > 0 && $id <= 2147483647;
            $routes[$key] = $this->connectorSummary('llm', [
                'connector_id' => $valid ? $id : null,
                'source' => !$present ? ($standard === null ? 'unset' : 'standard') : ($chosenKey === ConfigManager::LLM_DEFAULT ? 'llm_global' : 'category'),
                'profile_id' => null,
                'invalid' => $present && !$valid,
            ], dialogue: in_array($key, [ConfigManager::LLM_PLAYER_RESPEECH, ConfigManager::LLM_PLAYER_AUTO_CHAT], true));
        }
        // Preview inherited routes without changing the selectors' saved values.
        foreach ([ConfigManager::LLM_BACKGROUND_SMALL, ConfigManager::LLM_BACKGROUND_LARGE] as $key) {
            $present = array_key_exists($key, $stored);
            $id = $present ? $stored[$key] : $standard;
            $valid = is_int($id) && $id > 0 && $id <= 2147483647;
            $routes[$key] = $this->connectorSummary('llm', [
                'connector_id' => $valid ? $id : null,
                'source' => $present ? 'category' : ($standard === null ? 'unset' : 'standard'),
                'profile_id' => null,
                'invalid' => $present && !$valid,
            ]);
        }

        $manager = new ConfigManager();
        // Task connectors resolved like their runtime: their own value, then the listed fallbacks.
        foreach ([
            ConfigManager::BIOGRAPHY_GENERATION_CONNECTOR_ID => [null,
                [ConfigManager::LLM_BACKGROUND_LARGE => 'large_background', ConfigManager::LLM_CHARACTER => 'characters']],
            ConfigManager::QUEST_CREATION_CONNECTOR_ID => [ConfigManager::QUEST_CREATION_ENABLED,
                [ConfigManager::LLM_BACKGROUND_LARGE => 'large_background']],
            // Director Mode is always on, so its connector has no switch.
            ConfigManager::LLM_DIRECTOR => [null, []],
        ] as $key => [$switch, $fallbacks]) {
            $chosen = null;
            foreach ([$key => null] + $fallbacks as $candidate => $resolvedFrom) {
                if ($manager->get($candidate) !== null) {
                    $chosen = $candidate;
                    break;
                }
            }
            $id = $chosen === null ? $standard : ConfigManager::connectorIdOf($manager->get($chosen));
            $routes[$key] = $this->connectorSummary('llm', [
                'connector_id' => $id,
                'source' => match ($chosen) {
                    null => $standard === null ? 'unset' : 'standard',
                    $key => 'category',
                    ConfigManager::LLM_DEFAULT => 'llm_global',
                    ConfigManager::LLM_BACKGROUND_LARGE => 'large_background',
                    default => 'characters',
                },
                'profile_id' => null,
                'invalid' => $chosen !== null && $id === null,
            ]) + ['enabled' => $switch === null || $manager->get($switch) === true, 'resolved_from' => $chosen === null ? null : $fallbacks[$chosen] ?? null];
        }
        $memory = [];
        // A stored legacy row decides; without one the large background model writes the summaries.
        $large = $routes[ConfigManager::LLM_BACKGROUND_LARGE];
        $largeSource = $large['source'] === 'standard' ? 'standard' : 'large_background';
        $storedSummaryId = ConfigManager::storedMemorySummaryConnectorId();
        $summaryId = ConfigManager::memorySummaryConnectorId();
        $memory['Event summaries'] = $this->connectorSummary('llm', [
            'connector_id' => $summaryId,
            'source' => match (true) {
                $summaryId === null => 'disabled',
                $storedSummaryId !== null => 'global',
                default => $largeSource,
            },
            'profile_id' => null,
        ]);
        if ($summaryId !== null && $manager->get(ConfigManager::MEMORY_SUMMARY_ENABLED) === false) {
            $memory['Event summaries']['source'] = 'disabled';
            $memory['Event summaries']['readiness'] = ['status' => 'disabled',
                'message' => 'Paused by the Memory summaries switch. The saved connector is kept.', 'provider_tested' => false];
        }
        foreach ([
            'Middle-term consolidation' => ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID,
            'Background Life' => ConfigManager::BGL_LLM_CONNECTOR_ID,
        ] as $label => $key) {
            $setting = $manager->explain($key);
            $inherited = $setting['source'] === ConfigManager::SOURCE_DEFAULT
                ? $large['connector_id']
                : null;
            $id = $inherited ?? $setting['value'];
            // An empty default (Background Life) with no large tasks model is unset, not invalid.
            $valid = $id === null || (is_int($id) && $id >= 0 && $id <= 2147483647);
            $memory[$label] = $this->connectorSummary('llm', [
                'connector_id' => $valid && $id > 0 ? $id : null,
                'source' => $valid && $id === 0 ? 'disabled' : ($id === null ? 'unset' : ($inherited === null ? $setting['source'] : $largeSource)),
                'profile_id' => null,
                'invalid' => !$valid,
            ]);
            // The Background Life switch pauses its model requests and keeps the chosen connector.
            if ($key === ConfigManager::BGL_LLM_CONNECTOR_ID && $valid && $id > 0 && $manager->get(ConfigManager::BGL_LLM_ENABLED) === false) {
                $memory[$label]['source'] = 'disabled';
                $memory[$label]['readiness'] = ['status' => 'disabled',
                    'message' => 'Paused by the Background Life model requests switch; the connector is kept.', 'provider_tested' => false];
            }
        }

        foreach (ConfigManager::DECISION_CONNECTOR_KEYS as $key) {
            if ($key !== ConfigManager::LLM_DECISIONS) {
                $routes[$key] = $this->decisionSettingSummary($manager, $key);
            }
        }

        return [
            'background' => $routes,
            'conversation' => $this->conversationConnectors(null),
            'memory' => $memory,
        ];
    }

    /**
     * Gives global selectors existing connector records without credential copies.
     *
     * Each decision setting also gets its own list, decision connectors only, in the same picker
     * shape. decision_only on the general list uses the same rule, including the seeded decision router alias.
     * Only the service identifier is shared for artwork. Endpoints stay out of the choices.
     */
    public function globalConnectorChoices(): array
    {
        $connection = $this->entityManager->getConnection();
        $llm = [];
        $decisionChoices = [];
        foreach ($connection->fetchAllAssociative('SELECT id, label, model, driver, url FROM core_llm_connector ORDER BY label, id') as $row) {
            $parts = parse_url(trim((string) ($row['url'] ?? '')));
            $decisionOnly = LLMWrapper::isDecisionOnly(is_string($row['model'] ?? null) ? $row['model'] : null, is_array($parts) ? $parts : []);
            $choice = ['id' => $row['id'], 'label' => $row['label'], 'model' => $row['model'], 'decision_only' => $decisionOnly];
            // Compatible drivers share a protocol, but their local artwork follows the configured service.
            $host = strtolower($parts['host'] ?? '');
            $choice['icon'] = match ($host) {
                'localhost', '127.0.0.1' => match ($parts['port'] ?? null) {
                    1234 => 'dwemerdistro',
                    5001 => 'koboldcpp',
                    default => 'custom',
                },
                'api.openai.com' => 'openai',
                'openrouter.ai' => 'openrouter',
                'api.groq.com' => 'groq',
                'generativelanguage.googleapis.com' => 'google',
                'api.nano-gpt.com' => 'nanogpt',
                'ploofy.ai' => 'ploofy',
                default => match ($row['driver']) {
                    'openrouterjson' => 'openrouter',
                    'openaijson' => 'custom',
                    default => $row['driver'],
                },
            };
            $llm[] = $choice;
            if ($decisionOnly) {
                $decisionChoices[] = $choice;
            }
        }
        $choices = ['llm' => $llm];
        foreach (ConfigManager::DECISION_CONNECTOR_KEYS as $key) {
            $choices[$key] = $decisionChoices;
        }
        $choices['music.connector_id'] = [];
        foreach ($connection->fetchAllAssociative('SELECT id, label, driver, model FROM core_music_connector ORDER BY driver, label, id') as $row) {
            $service = MusicConnector::SERVICES[$row['driver']] ?? $row['driver'];
            $row['label'] = $service === $row['label'] ? $service : $service . ' · ' . $row['label'];
            $choices['music.connector_id'][] = $row;
        }
        $choices['stt.connector_id'] = [];
        foreach ($connection->fetchAllAssociative('SELECT id, label, driver, url FROM core_stt_connector ORDER BY label, id') as $row) {
            // Match the speech editor's two presets without exposing the endpoint.
            $parakeet = $row['driver'] === 'openai' && preg_match('~:8022/|parakeet~i', (string) $row['url']);
            $choices['stt.connector_id'][] = ['id' => $row['id'], 'label' => $row['label'],
                'icon' => $parakeet ? 'parakeet' : $row['driver']];
        }
        // The driver tells the Player page which provider settings apply to the chosen connector; no URL or key is sent.
        $choices['player.tts_connector_id'] = $connection->fetchAllAssociative('SELECT id, label, driver FROM core_tts_connector ORDER BY label, id');

        return $choices;
    }

    /**
     * Shows one decision assignment. A chat ID stays visible and is not ready. Empty inherits Decisions and zero disables the role.
     */
    private function decisionSettingSummary(ConfigManager $manager, string $key): array
    {
        $stored = $manager->explain($key)['value'];
        $explicitOff = $stored === 0;
        $id = ConfigManager::connectorIdOf($stored);
        $summary = $this->connectorSummary('llm', [
            'connector_id' => $id,
            'source' => $explicitOff ? 'disabled' : ($id === null ? 'unset' : 'category'),
            'profile_id' => null,
        ], decision: $id !== null);
        if ($explicitOff) {
            $summary['connector_id'] = null;
            $summary['source'] = 'disabled';
            $summary['readiness'] = ['status' => 'disabled', 'message' => 'Off.', 'provider_tested' => false];
        } elseif ($id === null) {
            $summary['source'] = 'unset';
            $summary['readiness'] = ['status' => 'unset', 'message' => 'Uses the decision model or Small background.', 'provider_tested' => false];
        }

        return $summary;
    }

    /** Supplies existing shared key choices and the saved connector's configuration status. */
    public function connectorSetup(string $name, ?array $key = null): array
    {
        $type = str_replace('-connector', '', $name);
        if (!in_array($type, ConnectorReadiness::TYPES, true) || $name !== $type . '-connector') {
            throw EditError::notFound('Unknown connector type.');
        }
        $readiness = new ConnectorReadiness($this->entityManager->getConnection());
        $drivers = match ($type) {
            'llm' => LLMWrapper::driverNames(),
            'tts' => TTSWrapper::driverNames(),
            'stt' => STTWrapper::driverNames(),
            'itt' => SceneDescription::driverNames(),
        };
        $result = ['badges' => $readiness->badges(), 'drivers' => $drivers];
        if ($type === 'llm') {
            // Model suggestions and context notes for decision connectors; any other model ID may still be typed.
            $result['decision_models'] = DecisionModelCatalog::all();
            $result['decision_alias'] = DecisionModelDriver::ROUTER_MODEL;
        }
        if ($key !== null) {
            $record = $this->read($name, $key);
            $result['connector'] = $this->connectorSummary($type, ['connector_id' => $record['id'], 'source' => 'selected', 'profile_id' => null]);
        }
        return $result;
    }

    /**
     * Refuses a generic write of the NPC defaults profile: its identity, columns and metadata are server-owned.
     *
     * Its settings change only through updateSetting(), one key at a time, or
     * updateSettingPair() for one allowlisted boolean pair, and its prompt
     * only through updateNpcDefaultsPrompt().
     *
     * @param ClassMetadata<object> $metadata
     */
    private function refuseNpcDefaults(ClassMetadata $metadata, object $record, string $action): void
    {
        if ($metadata->getFieldValue($record, 'settingsRole') !== null) {
            throw EditError::conflict("The NPC defaults profile cannot be {$action}. Change its settings one at a time at /profile/{id}/settings/{key}, both keys of one setting pair at /profile/{id}/settings, or its prompt alone with exactly prompt and expected_prompt.");
        }
    }

    /**
     * Tells whether a profile PATCH is exactly the NPC defaults prompt change: the keys prompt and expected_prompt, nothing else.
     *
     * @param array<string, mixed> $values
     */
    private static function isNpcDefaultsPromptPatch(array $values): bool
    {
        return count($values) === 2 && array_key_exists('prompt', $values) && array_key_exists('expected_prompt', $values);
    }

    /**
     * Changes only the NPC defaults profile's prompt, when it is still the expected_prompt the editor read.
     *
     * Both values are text or null. The prompt is stored exactly as given:
     * null and blank both mean no structural prompt, and blank is kept as
     * blank. It is valid UTF-8 without NUL, at most
     * NPC_DEFAULTS_PROMPT_MAX_LENGTH characters. The comparison and the
     * write run under the profile row lock (editMetadata()), so a stale
     * request is refused with a conflict and nothing else on the row changes.
     *
     * @param list<string> $key
     * @return array<string, mixed>
     */
    private function updateNpcDefaultsPrompt(array $key, mixed $prompt, mixed $expected): array
    {
        if ($prompt !== null && !is_string($prompt)) {
            throw EditError::invalid("Column 'prompt' must be text or null.");
        }
        if ($expected !== null && !is_string($expected)) {
            throw EditError::invalid("'expected_prompt' must be text or null: the prompt as last read.");
        }
        if ($prompt !== null && (!mb_check_encoding($prompt, 'UTF-8') || str_contains($prompt, "\0"))) {
            throw EditError::invalid("Column 'prompt' must be UTF-8 text without NUL characters, or null.");
        }
        if ($prompt !== null && mb_strlen($prompt, 'UTF-8') > self::NPC_DEFAULTS_PROMPT_MAX_LENGTH) {
            throw EditError::invalid("Column 'prompt' is longer than " . self::NPC_DEFAULTS_PROMPT_MAX_LENGTH . ' characters.');
        }

        try {
            return $this->editMetadata(self::PROFILE, $key, function (?array $stored, object $record, ClassMetadata $mapping) use ($prompt, $expected): array {
                // The role cannot change (database trigger), but the locked row is checked again all the same.
                if ($mapping->getFieldValue($record, 'settingsRole') === null) {
                    throw EditError::conflict('This profile is not the NPC defaults profile.');
                }
                $current = $mapping->getFieldValue($record, 'prompt');
                if ($expected !== $current) {
                    throw EditError::conflict('The NPC defaults prompt changed or expected_prompt was omitted. Reload the profile before saving.');
                }
                if ($prompt === $current) {
                    return $this->withCustom(self::PROFILE, [$this->toArray(self::PROFILE, $mapping, $record)])[0];
                }

                return $this->changeRecord(self::PROFILE, $mapping, $record, ['prompt' => $prompt]);
            });
        } catch (Throwable $exception) {
            // A rolled-back prompt must not stay in the entity manager for a later flush.
            $this->entityManager->clear();
            throw $exception;
        }
    }

    /** Returns the NPC defaults profile's ID; read once by this editor. */
    private function npcDefaultsId(): ?int
    {
        if ($this->npcDefaultsId === false) {
            $id = $this->entityManager->getConnection()->fetchOne(
                'SELECT id FROM core_profiles WHERE settings_role = ?',
                [ConfigManager::NPC_DEFAULTS_ROLE]
            );
            $this->npcDefaultsId = $id === false ? null : (int) $id;
        }

        return $this->npcDefaultsId;
    }

    /** Gives clients a token for a whole-metadata replacement. */
    private static function metadataRevision(?array $metadata): string
    {
        return hash('sha256', json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Returns the values of an NPC write with voice_filter_preset moved to voicefilter.
     *
     * Only a PATCH takes the older name voice_filter_preset, and only as
     * exactly a VoiceFilterCatalog ID; given with voicefilter, both must name
     * the same filter. voicefilter itself is checked in checkVoiceFilter().
     * metadata.tts_filter_preset is never read or written here: it is an inert
     * legacy key.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function npcVoiceFilter(array $values, bool $acceptsAlias): array
    {
        if (!array_key_exists(self::VOICE_FILTER_ALIAS, $values)) {
            return $values;
        }
        if (!$acceptsAlias) {
            throw EditError::invalid("Column '" . self::VOICE_FILTER_ALIAS . "' can only be changed on an existing NPC; give '" . self::VOICE_FILTER_FIELD . "' instead.");
        }
        $filter = $values[self::VOICE_FILTER_ALIAS];
        if (!is_string($filter) || !VoiceFilterCatalog::isKnown($filter)) {
            throw EditError::invalid(self::VOICE_FILTER_ALIAS . ' must be one of: ' . implode(', ', VoiceFilterCatalog::ids()) . '.');
        }
        if (array_key_exists(self::VOICE_FILTER_FIELD, $values) && ($values[self::VOICE_FILTER_FIELD] ?? VoiceFilterCatalog::NONE) !== $filter) {
            throw EditError::invalid(self::VOICE_FILTER_FIELD . ' and ' . self::VOICE_FILTER_ALIAS . ' name different filters; give only one.');
        }
        unset($values[self::VOICE_FILTER_ALIAS]);
        $values[self::VOICE_FILTER_FIELD] = $filter;

        return $values;
    }

    /**
     * Returns the voicefilter to store for an NPC write, given the stored one (null on create).
     *
     * A new value must be exactly a VoiceFilterCatalog ID; "none" clears the
     * filter and is stored as "none". Null is also taken as "none", so a record read with NULL can be
     * sent back whole. The stored text sent back unchanged is kept as it is,
     * even when it is not an ID (dialogue normalizes it when read), so a whole
     * record read and sent back never fails on its filter.
     */
    private function checkVoiceFilter(mixed $value, mixed $stored): string
    {
        if ($value === null) {
            return VoiceFilterCatalog::NONE;
        }
        if (is_string($value) && ($value === $stored || VoiceFilterCatalog::isKnown($value))) {
            return $value;
        }
        throw EditError::invalid(self::VOICE_FILTER_FIELD . ' must be one of: ' . implode(', ', VoiceFilterCatalog::ids()) . '.');
    }

    /**
     * Writes the given columns into a loaded record, stores it and returns it as stored.
     *
     * @param ClassMetadata<object> $metadata
     * @param array<string, mixed> $values Column name => new value.
     * @return array<string, mixed>
     */
    private function changeRecord(string $name, ClassMetadata $metadata, object $record, array $values): array
    {
        // One transaction and one write lock. A caller that already holds both is not entered again.
        if ($name === self::NPC && !$this->holdingNpcProfileLock) {
            $this->holdingNpcProfileLock = true;
            try {
                $write = function () use ($name, $metadata, $record, $values): array {
                    if (!$this->npcProfileRowLocked && $this->entityManager->contains($record)) {
                        $this->entityManager->refresh($record, LockMode::PESSIMISTIC_WRITE);
                    }

                    return $this->changeRecord($name, $metadata, $record, $values);
                };
                $connection = $this->entityManager->getConnection();
                try {
                    if ($connection->isTransactionActive()) {
                        return $write();
                    }

                    return $connection->transactional($write);
                } catch (Throwable $exception) {
                    $this->entityManager->clear();
                    throw $exception;
                }
            } finally {
                $this->holdingNpcProfileLock = false;
            }
        }
        $current = $this->toArray($name, $metadata, $record);
        // Check even an inherited (null) choice under the NPC row lock before a wheel edit.
        if ($name === self::NPC && array_key_exists('expected_dynamic_profile', $values)) {
            if ($values['expected_dynamic_profile'] !== $current['dynamic_profile'] || $current['lock_profile']
                || !(new ConfigManager())->isOn(ConfigManager::BIOGRAPHY_DYNAMIC_ENABLED)) {
                throw EditError::conflict('Dynamic profile changed or is unavailable.');
            }
            unset($values['expected_dynamic_profile']);
        }
        if ($name === self::NPC && array_key_exists('expected_individual_memory_enabled', $values)) {
            // Read the locked row, as only the stored number 1 is on.
            $document = $this->lockedExtendedDocument((int) $current['character_id']);
            if ($values['expected_individual_memory_enabled'] !== (is_array($document) && ($document[self::INDIVIDUAL_MEMORY] ?? null) === 1)) {
                throw EditError::conflict('Individual memory bank changed.');
            }
            unset($values['expected_individual_memory_enabled']);
        }
        if ($name === self::NPC && array_key_exists('expected_profile_hash', $values)) {
            $expected = $values['expected_profile_hash'];
            unset($values['expected_profile_hash']);
            if (!is_string($expected) || preg_match('/\A[0-9a-f]{64}\z/', $expected) !== 1) {
                throw EditError::invalid('expected_profile_hash must be the profile_hash from the list.');
            }
            if (!hash_equals(NpcProfileRevision::hash($current), $expected)) {
                throw EditError::conflict('The NPC profile changed after the restore check. Reload the NPC before saving.');
            }
        }
        $custom = $this->takeCustom($name, $values);
        $individualMemory = $this->takeIndividualMemory($name, $values);
        $writesExtendedData = $name === self::NPC && array_key_exists('extended_data', $values);
        $ruleChanges = [];

        foreach ($values as $column => $value) {
            $field = $this->writableField($name, $metadata, (string) $column);
            if ($metadata->isIdentifier($field) || $this->isFilledAutomatically($field) || $this->isServerSet($name, $column)) {
                if (array_key_exists($column, $current) && $current[$column] === $value) {
                    continue;
                }
                // A badge revision sent back is the one the client read: a different one is a stale edit.
                if ($name === self::API_BADGE && $column === 'revision') {
                    throw EditError::conflict('stale_revision: the API key changed. Reload it before saving.');
                }
                throw EditError::invalid("Column '{$column}' cannot be changed.");
            }
            $converted = $this->convertInput($metadata, $field, $value);
            $stored = $current[$column] ?? null;
            if ($name === self::NPC && $column === 'extended_data') {
                // Read the locked JSON directly. Doctrine's associative decoding cannot
                // distinguish a digest object with keys 0, 1, ... from a list.
                $stored = $this->lockedExtendedDocument((int) $current['character_id']);
            }
            $checked = $this->checkValue($name, (string) $column, $converted, $stored);
            if ($name === self::NPC_PROFILE_RULE) {
                $ruleChanges[$column] = $checked;
            } else {
                $metadata->setFieldValue($record, $field, $checked);
            }
        }
        if ($individualMemory !== null) {
            $this->applyIndividualMemory($metadata, $record, $individualMemory['enabled'], $writesExtendedData);
        }
        if ($name === self::NPC_PROFILE_RULE) {
            // Check the full rule before mutating the managed entity on a partial edit.
            NpcProfileRuleValues::checkMatchers($ruleChanges + $current);
            if (array_key_exists('profile_id', $ruleChanges) && $ruleChanges['profile_id'] !== $current['profile_id']) {
                NpcProfileRuleValues::checkTarget($this->entityManager->getConnection(), $ruleChanges['profile_id']);
            }
            foreach ($ruleChanges as $column => $value) {
                $metadata->setFieldValue($record, $this->knownField($metadata, $column), $value);
            }
        }
        foreach (self::UPDATED_FIELDS as $field) {
            if ($metadata->hasField($field)) {
                $metadata->setFieldValue($record, $field, new DateTimeImmutable('now', new DateTimeZone('UTC')));
            }
        }
        // Every badge edit raises its revision, so a guarded switch or edit read earlier is refused.
        if ($name === self::API_BADGE) {
            $revision = (int) $metadata->getFieldValue($record, 'revision');
            if ($revision >= ApiBadgeDAO::MAX_REVISION) {
                throw EditError::conflict('revision_exhausted: this API key cannot change again.');
            }
            $metadata->setFieldValue($record, 'revision', $revision + 1);
        }

        if ($name === self::NPC_ACTOR) {
            // Only a changed owner is checked; the other columns are written as given.
            $owner = $values['character_id'] ?? null;
            $this->storeActorLink(
                (string) $current['plugin'],
                (string) $current['refid'],
                $owner !== null && $owner !== $current['character_id'] ? $owner : null,
                static fn () => null,
                $record
            );
        } else {
            $characterId = $name === self::NPC ? (int) $current['character_id'] : 0;
            $previousProfile = null;
            if ($name === self::NPC) {
                $previousProfile = NpcProfileRevision::changedPrevious($current, $this->toArray($name, $metadata, $record));
            }
            $after = $custom === null && $previousProfile === null ? null : static function (Connection $connection) use ($characterId, $custom, $previousProfile): void {
                // Text sent back as stored is not written again.
                if ($custom !== null && (NpcDAO::readCustoms($connection, [$characterId])[$characterId] ?? null) !== $custom['value']) {
                    NpcDAO::writeCustom($connection, $characterId, $custom['value']);
                }
                if ($previousProfile !== null) {
                    NpcProfileRevisionDAO::recordPrevious($connection, $characterId, $previousProfile);
                }
            };
            $this->store(static fn () => null, $after);
        }

        return $this->withCustom($name, [$this->toArray($name, $metadata, $record)])[0];
    }

    /** Reads this installation's saved release/check summary without running or recording a status check. */
    public function recordedServerStatus(): array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            "SELECT id, version, release_name, release_date, status_checked_at, "
            . "CASE WHEN status IN ('ok', 'pending') THEN status ELSE NULL END AS status "
            . 'FROM core_server ORDER BY id ASC LIMIT 1'
        );
        if ($row === false) {
            return ['scope' => 'installation_record', 'available' => false, 'server' => null];
        }
        foreach (['version', 'release_name'] as $field) {
            if (!is_string($row[$field]) || mb_strlen($row[$field], 'UTF-8') > 255) {
                throw EditError::conflict('Recorded server information is not readable.');
            }
        }
        $releaseDate = null;
        if (is_string($row['release_date']) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $row['release_date']) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $row['release_date']);
            if ($date !== false && $date->format('Y-m-d') === $row['release_date']) {
                $releaseDate = $row['release_date'];
            }
        }
        $checkedAt = null;
        // Only timezone-bearing stored timestamps can be presented as UTC; never guess a legacy local timezone.
        if (is_string($row['status_checked_at'])
            && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-](?:0[0-9]|1[0-5])(?::[0-5][0-9])?)\z/', $row['status_checked_at']) === 1) {
            try {
                $time = new DateTimeImmutable($row['status_checked_at']);
                if ($time->format('Y-m-d H:i:s') === str_replace('T', ' ', substr($row['status_checked_at'], 0, 19))) {
                    $utc = $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
                    if (preg_match('/\A[0-9]{4}-/', $utc) === 1) {
                        $checkedAt = $utc;
                    }
                }
            } catch (Exception) {
                // Keep the release record readable without turning an invalid audit time into a current timestamp.
            }
        }
        return ['scope' => 'installation_record', 'available' => true, 'server' => [
            'id' => (int) $row['id'], 'version' => $row['version'], 'release_name' => $row['release_name'],
            'release_date' => $releaseDate, 'status' => $row['status'], 'status_checked_at' => $checkedAt,
        ]];
    }

    /** Deletes only the exact saved registration rule reviewed by the dedicated Rules dialog. */
    public function deleteReviewedProfileRule(string $id, array $values): array
    {
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $id) !== 1 || (int) $id > 2147483647) {
            throw EditError::invalid('Supply a canonical positive profile rule ID.');
        }
        $columns = [
            'label' => 'string', 'enabled' => 'boolean', 'priority' => 'integer',
            'profile_id' => 'integer', 'race' => 'string', 'gender' => 'string',
            'actor_class' => 'string', 'plugin' => 'string', 'local_formid' => 'string', 'faction' => 'string',
        ];
        if (array_keys($values) !== ['expected'] || !is_array($values['expected'])
            || count($values['expected']) !== count($columns)
            || array_diff(array_keys($values['expected']), array_keys($columns)) !== []) {
            throw EditError::invalid('Supply expected with every saved profile rule field and no other fields.');
        }
        $conditions = ['id = :id'];
        $parameters = ['id' => (int) $id];
        $types = ['id' => \Doctrine\DBAL\ParameterType::INTEGER];
        foreach ($columns as $column => $type) {
            $value = $values['expected'][$column];
            if ($value === null && !in_array($column, ['label', 'enabled', 'priority'], true)) {
                $conditions[] = $column . ' IS NULL';
                continue;
            }
            $valid = match ($type) {
                'string' => is_string($value),
                'boolean' => is_bool($value),
                'integer' => is_int($value) && $value >= -2147483648 && $value <= 2147483647,
            };
            if (!$valid) {
                throw EditError::invalid('Expected profile rule field has an invalid type: ' . $column . '.');
            }
            $conditions[] = $column . ' = :' . $column;
            $parameters[$column] = $value;
            $types[$column] = match ($type) {
                'string' => \Doctrine\DBAL\ParameterType::STRING,
                'boolean' => \Doctrine\DBAL\ParameterType::BOOLEAN,
                'integer' => \Doctrine\DBAL\ParameterType::INTEGER,
            };
        }
        // One conditional statement closes the gap between a separate browser check and DELETE.
        $deleted = $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM core_npc_profile_rule WHERE ' . implode(' AND ', $conditions), $parameters, $types
        );
        if ($deleted !== 1) {
            throw EditError::conflict('This rule changed or no longer exists. Reopen it and review before deleting.');
        }
        return ['deleted' => true];
    }

    /**
     * Deletes a record. Records that depend on it may be deleted or unlinked by the database.
     *
     * @param list<string> $key
     */
    public function delete(string $name, array $key): void
    {
        $metadata = $this->writableMetadataFor($name);
        if ($name === self::OGHMA_CUSTOM) {
            $topic = $this->oghmaTopicOf($metadata, $key);
            $this->writeOghmaCustom($metadata, static function () use ($topic): string {
                OghmaCustom::remove($topic);

                return $topic;
            });
            return;
        }
        if ($name === 'music-connector') {
            throw EditError::conflict('Music presets cannot be deleted. Turn music off in Global Settings instead.');
        }
        $record = $this->findRecord($name, $metadata, $key);
        $change = fn () => $this->entityManager->remove($record);
        if ($name === self::CHAT_MODE && $this->toArray($name, $metadata, $record)['is_standard'] === true) {
            throw EditError::conflict('Standard cannot be deleted. Every other chat mode falls back to it.');
        }
        if ($name === 'profile') {
            $id = (int) $key[0];
            $this->entityManager->getConnection()->transactional(function (Connection $connection) use ($id, $change): void {
                // FK assignments take KEY SHARE on this row; hold UPDATE through the reference check and delete.
                $lock = $connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform
                    ? ' FOR UPDATE' : '';
                $row = $connection->fetchAssociative('SELECT id, settings_role FROM core_profiles WHERE id = ?' . $lock, [$id]);
                if ($row === false) {
                    throw EditError::notFound('Profile no longer exists.');
                }
                if ($row['settings_role'] !== null) {
                    throw EditError::conflict('The NPC defaults profile cannot be deleted.');
                }
                if ($connection->fetchOne('SELECT 1 FROM core_npc WHERE profile_id = ? LIMIT 1', [$id]) !== false
                    || $connection->fetchOne('SELECT id FROM core_npc_profile_rule WHERE profile_id = ? LIMIT 1', [$id]) !== false) {
                    throw EditError::conflict('Profile is in use by NPCs or profile rules. Remove those assignments before deleting it.');
                }
                // A narrator whose profile is gone is refused in the game, so a narrator the Narrators page lists keeps its profile.
                // Older checkpoint definitions are history and do not block; the authored rows mirror each witnessed checkpoint.
                if ($lock !== '' && $connection->fetchOne("SELECT 1 WHERE to_regclass('core_narrator_authored') IS NOT NULL") !== false
                    && $connection->fetchOne(
                    "SELECT 1 FROM core_narrator_authored WHERE NOT retired AND settings->'profile_id' = to_jsonb(CAST(? AS integer)) LIMIT 1",
                    [$id]
                ) !== false) {
                    throw EditError::conflict('Profile is used by a narrator. Choose another profile for that narrator on the Narrators page before deleting it.');
                }
                $this->store($change);
            });
            return;
        }
        if ($name === self::API_BADGE) {
            $id = (int) $key[0];
            $this->entityManager->getConnection()->transactional(function (Connection $connection) use ($id, $change): void {
                ApiKeyAdmin::checkDelete($connection, $id);
                $this->store($change);
            });
            return;
        }
        if ($name === 'music-connector' || in_array($name, self::CONNECTORS, true)) {
            $id = (int) $key[0];
            $type = explode('-', $name)[0];
            $this->entityManager->getConnection()->transactional(function (Connection $connection) use ($id, $type, $change): void {
                if (!ConnectorReferences::lock($connection, $type, $id, deleting: true)) {
                    throw EditError::notFound('Connector no longer exists.');
                }
                $references = ConnectorReferences::find($connection, $type, $id);
                if ($references !== []) {
                    throw EditError::conflict('Connector is in use. ' . implode(', ', $references));
                }
                if ($type === 'llm' && ConfigManager::storedMemorySummaryConnectorId() === $id) {
                    // A paused legacy assignment can be cleared as part of deleting its connector.
                    [$enabled] = (new ConfigManager())->getLocked(ConfigManager::MEMORY_SUMMARY_ENABLED);
                    if ($enabled !== false) {
                        throw EditError::conflict('Pause Memory summaries before deleting its saved connector.');
                    }
                    ConfigSetting::saveValue(ConfigManager::MEMORY_SUMMARY_LLM_CONNECTOR_ID, null, present: false);
                }
                $this->store($change);
            });
            return;
        }
        if ($name === self::NPC_ACTOR) {
            $current = $this->toArray($name, $metadata, $record);
            $this->storeActorLink((string) $current['plugin'], (string) $current['refid'], null, $change, $record);
        } else {
            $this->store($change);
        }
    }

    /**
     * NPC list bulk tools: the donor's Bulk switch profile, Bulk unlock and Bulk delete unlocked.
     *
     * A preview lists exactly the NPCs the operation would change, with a digest of that set and of the options. Apply
     * takes the same body plus that digest, reads the set again under a lock on core_npc, and changes all of it in one
     * transaction, or nothing when the set or options differ. Each NPC goes through the ordinary record paths
     * (changeRecord() for lock and profile, the same removal as a single delete), so their checks and side writes stay.
     *
     * - switch_profile: from_profile_id and to_profile_id (an ordinary profile ID, or null for no profile) and
     *   include_locked (bool). NPCs on the source profile move to the target; locked NPCs only when include_locked.
     * - unlock: every locked NPC.
     * - delete_unlocked: every unlocked NPC except the one named "The Narrator".
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function npcBulk(array $body, bool $apply): array
    {
        $allowed = ['operation', 'from_profile_id', 'to_profile_id', 'include_locked'];
        if ($apply) {
            $allowed[] = 'preview_digest';
        }
        $unknown = array_diff(array_keys($body), $allowed);
        if ($unknown !== []) {
            throw EditError::invalid('Unknown NPC bulk property: ' . implode(', ', $unknown) . '.');
        }
        $operation = $body['operation'] ?? null;
        if (!in_array($operation, self::NPC_BULK_OPERATIONS, true)) {
            throw EditError::invalid('operation must be switch_profile, unlock or delete_unlocked.');
        }
        $profileOptions = ['from_profile_id', 'to_profile_id', 'include_locked'];
        $switch = $operation === 'switch_profile';
        if ($switch) {
            foreach ($profileOptions as $option) {
                if (!array_key_exists($option, $body)) {
                    throw EditError::invalid('switch_profile needs from_profile_id, to_profile_id and include_locked.');
                }
            }
            foreach (['from_profile_id', 'to_profile_id'] as $option) {
                $value = $body[$option];
                if ($value !== null && (!is_int($value) || $value < 1 || $value > 2147483647)) {
                    throw EditError::invalid("{$option} must be a profile ID, or null for no profile.");
                }
            }
            if (!is_bool($body['include_locked'])) {
                throw EditError::invalid('include_locked must be true or false.');
            }
            if ($body['from_profile_id'] === $body['to_profile_id']) {
                throw EditError::invalid('Choose a target profile different from the source.');
            }
        } elseif (array_intersect_key($body, array_flip($profileOptions)) !== []) {
            throw EditError::invalid("{$operation} takes no profile options.");
        }
        $expected = $body['preview_digest'] ?? null;
        if ($apply && (!is_string($expected) || preg_match('/\A[0-9a-f]{64}\z/', $expected) !== 1)) {
            throw EditError::invalid('Bulk apply needs the preview_digest of the reviewed preview.');
        }
        $options = $switch ? array_intersect_key($body, array_flip($profileOptions)) : [];
        ksort($options);

        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('NPC bulk tools need their own transaction.');
        }
        try {
            return $connection->transactional(function (Connection $connection) use ($operation, $switch, $options, $apply, $expected): array {
                $postgres = $connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform;
                if ($postgres && $apply) {
                    // NPC writes wait (at most 3 s) while the reviewed set is read again and changed.
                    $connection->executeStatement("SET LOCAL lock_timeout = '3s'");
                    $connection->executeStatement('LOCK TABLE core_npc IN SHARE ROW EXCLUSIVE MODE');
                } elseif ($postgres) {
                    $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                } elseif ($apply) {
                    // Reserve SQLite's writer before reading; this changes no stored rows.
                    $connection->executeStatement('UPDATE core_npc SET lock_profile = lock_profile WHERE 0 = 1');
                }
                $parameters = [];
                if ($switch) {
                    $target = $options['to_profile_id'];
                    if ($target !== null) {
                        $profile = $connection->fetchAssociative('SELECT settings_role FROM core_profiles WHERE id = ?'
                            . ($postgres && $apply ? ' FOR SHARE' : ''), [$target]);
                        if ($profile === false) {
                            throw EditError::invalid('The target profile does not exist.');
                        }
                        if ($profile['settings_role'] !== null) {
                            throw EditError::invalid('The NPC defaults profile applies to every NPC and cannot be assigned.');
                        }
                    }
                    $where = 'profile_id IS NULL';
                    if ($options['from_profile_id'] !== null) {
                        $where = 'profile_id = ?';
                        $parameters[] = $options['from_profile_id'];
                    }
                    if (!$options['include_locked']) {
                        $where .= ' AND COALESCE(lock_profile, 0) = 0';
                    }
                } elseif ($operation === 'unlock') {
                    $where = 'COALESCE(lock_profile, 0) <> 0';
                } else {
                    $where = 'COALESCE(lock_profile, 0) = 0 AND canonical_name <> ?';
                    $parameters[] = self::NPC_BULK_KEPT_NAME;
                }
                $count = (int) $connection->fetchOne('SELECT count(*) FROM (SELECT 1 FROM core_npc WHERE ' . $where
                    . ' LIMIT ' . (self::NPC_BULK_MAX + 1) . ') AS bounded', $parameters);
                if ($count > self::NPC_BULK_MAX) {
                    throw EditError::invalid('This would change more than ' . self::NPC_BULK_MAX . ' NPCs. Nothing was listed or changed.');
                }
                $rows = $connection->fetchAllAssociative('SELECT character_id, canonical_name, profile_id, lock_profile FROM core_npc WHERE '
                    . $where . ' ORDER BY character_id', $parameters);
                $items = array_map(static fn (array $row): array => [
                    'character_id' => (int) $row['character_id'],
                    // Scrubbed so a stored name that is not valid UTF-8 cannot break the digest or the JSON answer.
                    'canonical_name' => mb_scrub((string) $row['canonical_name'], 'UTF-8'),
                    'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
                    'lock_profile' => (int) ($row['lock_profile'] ?? 0),
                ], $rows);
                $digest = hash('sha256', json_encode(['operation' => $operation, 'options' => $options, 'items' => $items], JSON_THROW_ON_ERROR));
                if (!$apply) {
                    return ['operation' => $operation] + $options + ['count' => count($items), 'items' => $items, 'preview_digest' => $digest];
                }
                if ($items === [] || !hash_equals($digest, $expected)) {
                    throw EditError::conflict('The NPCs this would change are different now, or there are none. Preview again. Nothing was changed.');
                }
                $mapping = $this->writableMetadataFor(self::NPC);
                foreach ($items as $item) {
                    $record = $this->findRecord(self::NPC, $mapping, [(string) $item['character_id']]);
                    if ($operation === 'delete_unlocked') {
                        $this->store(fn () => $this->entityManager->remove($record));
                    } elseif ($operation === 'unlock') {
                        $this->changeRecord(self::NPC, $mapping, $record, ['lock_profile' => 0]);
                    } else {
                        $this->changeRecord(self::NPC, $mapping, $record, ['profile_id' => $options['to_profile_id']]);
                    }
                }

                return ['operation' => $operation] + $options + ['changed' => count($items)];
            });
        } catch (LockWaitTimeoutException|DeadlockException) {
            // The whole batch was rolled back: a known outcome, not an unknown one.
            $this->entityManager->clear();
            throw EditError::conflict('Other NPC changes were in progress, so nothing was changed. Try again in a moment.');
        } catch (Throwable $exception) {
            // Nothing a rolled-back batch changed in memory may be written by a later flush.
            $this->entityManager->clear();
            throw $exception;
        }
    }

    /**
     * Gives NPCs met earlier the profile the Assignment rules choose for them, or with undo puts back what an earlier
     * apply replaced. Each row names the NPC, the profile it had when the page listed it and the profile to give.
     * A row is skipped, not refused, when the NPC is gone or locked, its profile changed since the list, or (without
     * undo) the rules now choose another profile. Every write goes through changeRecord(), as an NPC editor save does,
     * in one transaction; a lock wait or deadlock rolls back the whole batch.
     *
     * @param array<string, mixed> $body {"rows": [{"character_id", "expected_profile_id", "profile_id"}], "undo"?: bool}
     * @return array{changed: list<array<string, mixed>>, skipped: list<array<string, mixed>>}
     */
    public function applyProfileRules(array $body): array
    {
        $undo = $body['undo'] ?? false;
        $rows = $body['rows'] ?? null;
        if (array_diff(array_keys($body), ['rows', 'undo']) !== [] || !is_bool($undo) || !is_array($rows) || !array_is_list($rows) || $rows === []) {
            throw EditError::invalid('Send rows, and undo: true to put back an earlier change.');
        }
        if (count($rows) > NpcProfileRuleLadder::APPLY_MAX) {
            throw EditError::invalid('At most ' . NpcProfileRuleLadder::APPLY_MAX . ' NPCs can change at once. Nothing was changed.');
        }
        $isProfile = static fn (mixed $id): bool => $id === null || (is_int($id) && $id >= 1 && $id <= 2147483647);
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 3 || !isset($row['character_id']) || !is_int($row['character_id']) || $row['character_id'] < 1
                || !array_key_exists('expected_profile_id', $row) || !array_key_exists('profile_id', $row)
                || !$isProfile($row['expected_profile_id']) || !$isProfile($row['profile_id']) || ($row['profile_id'] === null && !$undo)
                || $row['profile_id'] === $row['expected_profile_id'] || isset($seen[$row['character_id']])) {
                throw EditError::invalid('Each row needs a distinct character_id, its expected_profile_id and a different profile_id.');
            }
            $seen[$row['character_id']] = true;
        }

        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Applying profile rules needs its own transaction.');
        }
        try {
            return $connection->transactional(function (Connection $connection) use ($rows, $undo): array {
                if ($connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
                    $connection->executeStatement("SET LOCAL lock_timeout = '3s'");
                }
                $chosen = $undo ? [] : array_column(
                    (new NpcProfileRuleLadder($connection))->winners(array_column($rows, 'character_id')),
                    'new_profile_id',
                    'character_id'
                );
                $mapping = $this->writableMetadataFor(self::NPC);
                $changed = [];
                $skipped = [];
                foreach ($rows as $row) {
                    $id = $row['character_id'];
                    $record = $this->entityManager->find($mapping->getName(), $id);
                    if ($record === null) {
                        $skipped[] = ['character_id' => $id, 'reason' => 'missing'];
                        continue;
                    }
                    $this->entityManager->refresh($record, LockMode::PESSIMISTIC_WRITE);
                    $current = $this->toArray(self::NPC, $mapping, $record);
                    $reason = match (true) {
                        (int) ($current['lock_profile'] ?? 0) !== 0 => 'locked',
                        $current['profile_id'] !== $row['expected_profile_id'] => 'changed',
                        !$undo && ($chosen[$id] ?? null) !== $row['profile_id'] => 'rules_changed',
                        default => null,
                    };
                    $name = mb_scrub((string) $current['canonical_name'], 'UTF-8');
                    if ($reason !== null) {
                        $skipped[] = ['character_id' => $id, 'name' => $name, 'reason' => $reason];
                        continue;
                    }
                    $this->changeRecord(self::NPC, $mapping, $record, ['profile_id' => $row['profile_id']]);
                    $changed[] = ['character_id' => $id, 'name' => $name, 'old_profile_id' => $row['expected_profile_id'], 'profile_id' => $row['profile_id']];
                }

                return ['changed' => $changed, 'skipped' => $skipped];
            });
        } catch (LockWaitTimeoutException|DeadlockException) {
            $this->entityManager->clear();
            throw EditError::conflict('Other NPC changes were in progress, so nothing was changed. Try again in a moment.');
        } catch (Throwable $exception) {
            // Nothing a rolled-back batch changed in memory may be written by a later flush.
            $this->entityManager->clear();
            throw $exception;
        }
    }

    /**
     * Describes one field for describe(): column, JSON type, and how it can be written.
     *
     * @param ClassMetadata<object> $metadata
     * @return array<string, mixed>
     */
    private function describeField(string $name, ClassMetadata $metadata, string $field): array
    {
        $settings = EntityCatalog::get($name);
        $mapping = $metadata->getFieldMapping($field);
        $column = $mapping->columnName;
        $isKey = $metadata->isIdentifier($field);
        $isGenerated = $isKey && $metadata->usesIdGenerator();
        $isAutomatic = $this->isFilledAutomatically($field) || $this->isServerSet($name, $column);
        $property = new ReflectionProperty($metadata->getName(), $field);

        $description = [
            'name' => $column,
            'type' => $this->jsonTypeOf($mapping->type),
            'db_type' => $mapping->type,
            'nullable' => (bool) ($mapping->nullable ?? false),
            'key' => $isKey,
            'generated' => $isGenerated || $isAutomatic,
            'required_on_create' => $settings['writable']
                && !$isGenerated
                && !$isAutomatic
                && !($mapping->nullable ?? false)
                && !$property->hasDefaultValue(),
            'writable_on_create' => $settings['writable'] && !$isGenerated && !$isAutomatic,
            'writable_on_update' => $settings['writable'] && !$isKey && !$isAutomatic,
            'write_only' => in_array($column, $settings['write_only'] ?? [], true),
        ];
        if ($mapping->length !== null) {
            $description['max_length'] = $mapping->length;
        }
        if ($name === self::NPC_PROFILE_RULE && $column === 'profile_id') {
            $description['required_on_create'] = true;
        }
        if ($mapping->type === 'decimal') {
            $description['precision'] = $mapping->precision;
            $description['scale'] = $mapping->scale;
        }
        if ($mapping->enumType !== null) {
            $description['enum'] = array_map(
                static fn (BackedEnum $case): string|int => $case->value,
                $mapping->enumType::cases()
            );
        }
        if ($property->hasDefaultValue() && $property->getDefaultValue() !== null) {
            $description['default'] = $property->getDefaultValue();
        }
        if (isset($settings['references'][$column])) {
            $description['references'] = $settings['references'][$column];
        }
        if ($name === self::NPC && $column === self::NPC_BACKGROUND_LIFE_GOALS) {
            $description['max_length'] = NpcProfileValues::MAX_BACKGROUND_LIFE_GOALS_LENGTH;
        }

        return $description;
    }

    /**
     * Builds a JSON Schema (draft 2020-12) of a record from the field descriptions.
     *
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private function buildJsonSchema(string $name, array $fields): array
    {
        $properties = [];
        $required = [];
        foreach ($fields as $field) {
            $schema = match ($field['type']) {
                'integer' => ['type' => 'integer'],
                'number' => ['type' => 'number'],
                'boolean' => ['type' => 'boolean'],
                'decimal' => ['type' => 'string', 'pattern' => '^-?[0-9]+(\.[0-9]+)?$'],
                'date' => ['type' => 'string', 'format' => 'date'],
                'date-time' => ['type' => 'string', 'format' => 'date-time'],
                'uuid' => ['type' => 'string', 'format' => 'uuid'],
                'json' => [],
                default => ['type' => 'string'],
            };
            if (isset($schema['type']) && $field['nullable']) {
                $schema['type'] = [$schema['type'], 'null'];
            }
            if (isset($field['max_length'])) {
                $schema['maxLength'] = $field['max_length'];
            }
            if (isset($field['enum'])) {
                $schema['enum'] = $field['enum'];
            }
            if (array_key_exists('default', $field)) {
                $schema['default'] = $field['default'];
            }
            if (!$field['writable_on_create'] && !$field['writable_on_update']) {
                $schema['readOnly'] = true;
            }
            if ($field['write_only']) {
                $schema['writeOnly'] = true;
            }
            if (isset($field['references'])) {
                $schema['x-references'] = $field['references'];
            }
            if ($name === self::NPC && $field['name'] === self::NPC_GOALS) {
                $schema = NpcProfileValues::goalsJsonSchema();
            }
            $properties[$field['name']] = $schema === [] ? new \stdClass() : $schema;
            if ($field['required_on_create']) {
                $required[] = $field['name'];
            }
        }

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => $name,
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    /**
     * Returns the JSON type name used in descriptions for a Doctrine column type.
     */
    private function jsonTypeOf(string $type): string
    {
        return match (true) {
            in_array($type, self::INTEGER_TYPES, true) => 'integer',
            in_array($type, self::DATE_TYPES, true) => 'date',
            in_array($type, self::DATETIME_TYPES, true) => 'date-time',
            $type === 'float' => 'number',
            $type === 'boolean' => 'boolean',
            $type === 'decimal' => 'decimal',
            $type === 'guid' => 'uuid',
            $type === 'json' => 'json',
            default => 'string',
        };
    }

    /**
     * Turns a record into a column => value array, leaving out write-only columns.
     *
     * @param ClassMetadata<object> $metadata
     * @return array<string, mixed>
     */
    private function toArray(string $name, ClassMetadata $metadata, object $record): array
    {
        $settings = EntityCatalog::get($name);
        $hidden = [...($settings['write_only'] ?? []), ...($settings['retired'] ?? []), ...($settings['private'] ?? [])];
        $values = [];
        foreach ($metadata->getFieldNames() as $field) {
            $mapping = $metadata->getFieldMapping($field);
            if (in_array($mapping->columnName, $hidden, true)) {
                continue;
            }
            $value = $metadata->getFieldValue($record, $field);
            if ($name === 'stt-connector' && $mapping->columnName === 'metadata' && is_array($value)) {
                $value = STTWrapper::withoutRetiredTimeout($value);
            }
            if ($name === self::NPC && in_array($mapping->columnName, [self::NPC_METADATA, 'extended_data'], true)) {
                $value = NpcProfileValues::withoutBackgroundLifeGoals($value);
            }
            $values[$mapping->columnName] = match (true) {
                $value instanceof DateTimeInterface => in_array($mapping->type, self::DATE_TYPES, true)
                    ? $value->format('Y-m-d')
                    : $value->format('Y-m-d\TH:i:s.uP'),
                $value instanceof BackedEnum => $value->value,
                default => $value,
            };
        }

        if ($name === 'music-connector') {
            $values['service'] = MusicConnector::SERVICES[$values['driver']] ?? $values['driver'];
            $values['key_status'] = MusicProvider::keyStatus($values);
        }
        if (in_array($name, ['npc', 'profile'], true)) {
            $values['metadata_revision'] = self::metadataRevision($values['metadata']);
        }

        return $values;
    }

    /**
     * Checks a JSON value against its column type and returns what the entity stores.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function convertInput(ClassMetadata $metadata, string $field, mixed $value): mixed
    {
        $mapping = $metadata->getFieldMapping($field);
        $column = $mapping->columnName;
        $type = $mapping->type;

        if ($value === null) {
            if (!($mapping->nullable ?? false)) {
                throw EditError::invalid("Column '{$column}' cannot be null.");
            }
            return null;
        }
        if ($type === 'json') {
            return $value;
        }
        if ($mapping->enumType !== null) {
            $case = (is_string($value) || is_int($value)) ? $mapping->enumType::tryFrom($value) : null;
            return $case ?? throw EditError::invalid("Column '{$column}' has no option '" . json_encode($value) . "'.");
        }
        if (in_array($type, self::INTEGER_TYPES, true)) {
            return is_int($value) ? $value : throw EditError::invalid("Column '{$column}' must be an integer.");
        }
        if ($type === 'boolean') {
            return is_bool($value) ? $value : throw EditError::invalid("Column '{$column}' must be true or false.");
        }
        if ($type === 'float') {
            return (is_int($value) || is_float($value))
                ? (float) $value
                : throw EditError::invalid("Column '{$column}' must be a number.");
        }
        if ($type === 'decimal') {
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
            return (is_string($value) && is_numeric($value))
                ? $value
                : throw EditError::invalid("Column '{$column}' must be a number.");
        }
        if (in_array($type, self::DATE_TYPES, true) || in_array($type, self::DATETIME_TYPES, true)) {
            return $this->parseDate($column, $value);
        }

        if (!is_string($value)) {
            throw EditError::invalid("Column '{$column}' must be text.");
        }
        if ($mapping->length !== null && mb_strlen($value) > $mapping->length) {
            throw EditError::invalid("Column '{$column}' is longer than {$mapping->length} characters.");
        }
        if ($type === 'guid' && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) !== 1) {
            throw EditError::invalid("Column '{$column}' must be a UUID.");
        }

        return $value;
    }

    /**
     * Converts a text value from a URL (a key or a filter) to the value its column stores.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function convertQueryText(ClassMetadata $metadata, string $field, string $text): mixed
    {
        $mapping = $metadata->getFieldMapping($field);
        $type = $mapping->type;

        if (in_array($type, self::INTEGER_TYPES, true)) {
            if (preg_match('/^-?[0-9]+$/', $text) !== 1) {
                throw EditError::invalid("'{$mapping->columnName}' must be an integer.");
            }
            return (int) $text;
        }
        if ($type === 'boolean') {
            return match (strtolower($text)) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw EditError::invalid("'{$mapping->columnName}' must be true or false."),
            };
        }
        if ($type === 'float') {
            return is_numeric($text) ? (float) $text : throw EditError::invalid("'{$mapping->columnName}' must be a number.");
        }
        if (in_array($type, self::DATE_TYPES, true) || in_array($type, self::DATETIME_TYPES, true)) {
            return $this->parseDate($mapping->columnName, $text);
        }
        if ($mapping->enumType !== null) {
            return $mapping->enumType::tryFrom($text)
                ?? throw EditError::invalid("'{$mapping->columnName}' has no option '{$text}'.");
        }

        return $text;
    }

    /**
     * Reads an ISO 8601 date or date and time.
     */
    private function parseDate(string $column, mixed $value): DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            throw EditError::invalid("Column '{$column}' must be an ISO 8601 date.");
        }
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Exception) {
            throw EditError::invalid("Column '{$column}' must be an ISO 8601 date.");
        }
    }

    /**
     * Loads a record by its key text values, one per key column in the order describe() lists them.
     *
     * @param ClassMetadata<object> $metadata
     * @param list<string> $key
     */
    private function findRecord(string $name, ClassMetadata $metadata, array $key): object
    {
        $keyFields = $metadata->getIdentifierFieldNames();
        if (count($key) !== count($keyFields)) {
            $columns = implode('/', array_map(
                static fn (string $field): string => '{' . $metadata->getColumnName($field) . '}',
                $keyFields
            ));
            throw EditError::invalid("A '{$name}' record is addressed as /{$name}/{$columns}.");
        }

        $identifier = [];
        foreach ($keyFields as $index => $field) {
            $identifier[$field] = $this->convertQueryText($metadata, $field, $key[$index]);
        }

        $record = $this->entityManager->find($metadata->getName(), $identifier)
            ?? throw EditError::notFound("No '{$name}' record has the key " . implode('/', $key) . '.');
        // Registrations move and rename actor links in SQL; read the current row, not a cached copy.
        if ($name === self::NPC_ACTOR) {
            $this->entityManager->refresh($record);
        }

        return $record;
    }

    /**
     * Applies a change and writes it, turning database rule violations into clear errors.
     */
    private function store(callable $change, ?callable $afterFlush = null): void
    {
        try {
            if ($afterFlush === null) {
                $change();
                $this->entityManager->flush();

                return;
            }
            // The record and what $afterFlush writes beside it are stored together, or neither is.
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();
            try {
                $change();
                $this->entityManager->flush();
                $afterFlush($connection);
                $connection->commit();
            } catch (Throwable $exception) {
                $connection->rollBack();
                // Entities changed in memory are dropped, so no later flush writes what was rolled back.
                $this->entityManager->clear();
                throw $exception;
            }
        } catch (UniqueConstraintViolationException) {
            throw EditError::conflict('Another record already has this key or unique value.');
        } catch (ForeignKeyConstraintViolationException) {
            throw EditError::conflict('A referenced record does not exist, or other records still depend on this one.');
        } catch (NotNullConstraintViolationException) {
            throw EditError::invalid('A required column is missing.');
        } catch (ConstraintViolationException $exception) {
            throw EditError::conflict('The database rejected the change: ' . $exception->getMessage());
        }
    }

    /**
     * Stores an editor change of an actor link under the key's lock, the same lock npc.add takes.
     *
     * The key's locks are taken and a new owner is checked first
     * (NpcActor::editCurrentLink()); a missing new owner is a conflict and
     * nothing is written. The record is then reloaded, so a refused change
     * does not stay pending in the entity manager.
     */
    private function storeActorLink(string $plugin, string $refId, mixed $newCharacterId, callable $change, object $record): void
    {
        $outcome = NpcActor::editCurrentLink(
            $plugin,
            $refId,
            is_int($newCharacterId) || (is_string($newCharacterId) && ctype_digit($newCharacterId)) ? (int) $newCharacterId : null,
            fn () => $this->store($change)
        );
        if ($this->entityManager->contains($record)) {
            $this->entityManager->refresh($record);
        }
        if ($outcome['outcome'] !== 'accepted') {
            throw EditError::conflict("The new NPC of the actor link does not exist ({$outcome['reason']}); read it again.");
        }
    }

    /**
     * Returns the Doctrine mapping of an exposed entity.
     *
     * @return ClassMetadata<object>
     */
    private function metadataFor(string $name): ClassMetadata
    {
        return $this->entityManager->getClassMetadata(EntityCatalog::get($name)['class']);
    }

    /**
     * Returns the mapping of an entity whose records may be changed.
     *
     * @return ClassMetadata<object>
     */
    private function writableMetadataFor(string $name): ClassMetadata
    {
        if (!EntityCatalog::get($name)['writable']) {
            throw EditError::notAllowed("Entity '{$name}' is read-only.");
        }

        return $this->metadataFor($name);
    }

    /**
     * Returns the field mapped to a column name.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function knownField(ClassMetadata $metadata, string $column): string
    {
        foreach ($metadata->getFieldNames() as $field) {
            if ($metadata->getColumnName($field) === $column) {
                return $field;
            }
        }

        throw EditError::invalid("Unknown column '{$column}'.");
    }

    /**
     * Returns the field of a column that may be filtered or ordered on; write-only columns may not.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function readableField(string $name, ClassMetadata $metadata, string $column): string
    {
        if (in_array($column, EntityCatalog::get($name)['write_only'] ?? [], true)) {
            throw EditError::invalid("Unknown column '{$column}'.");
        }

        return $this->writableField($name, $metadata, $column);
    }

    /**
     * Removes the virtual custom field from the values of an NPC write and returns its checked text.
     *
     * Returns null when the write leaves Custom as it is, otherwise ['value' => text, or null to clear].
     *
     * @param array<string, mixed> $values
     * @return array{value: ?string}|null
     */
    private function takeCustom(string $name, array &$values): ?array
    {
        if ($name !== self::NPC || !array_key_exists(self::NPC_CUSTOM, $values)) {
            return null;
        }
        $given = $values[self::NPC_CUSTOM];
        unset($values[self::NPC_CUSTOM]);
        try {
            return ['value' => NpcProfileValues::validateCustom($given)];
        } catch (InvalidArgumentException $exception) {
            throw EditError::invalid("Column 'custom' " . $exception->getMessage());
        }
    }

    /**
     * Adds NPC Custom text or read-only event presentation; other entities are returned as given.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function withCustom(string $name, array $items): array
    {
        if ($name === 'context-event') {
            return $this->eventPresentation($items);
        }
        if ($name === 'playthrough') {
            // One server-side label for every page that shows a save; see SaveLabel.
            return SaveLabel::addTo($items);
        }
        if ($name !== self::NPC) {
            return $items;
        }
        $customs = NpcDAO::readCustoms(
            $this->entityManager->getConnection(),
            array_map(static fn (array $item): int => (int) $item['character_id'], $items)
        );

        return array_map(
            static function (array $item) use ($customs): array {
                $extended = $item['extended_data'] ?? null;

                return $item + [
                    self::NPC_CUSTOM => $customs[(int) $item['character_id']] ?? null,
                    // Only the stored number 1 is on. Absence, and any older value, reads as off.
                    self::INDIVIDUAL_MEMORY => is_array($extended)
                        && ($extended[self::INDIVIDUAL_MEMORY] ?? null) === 1,
                ];
            },
            $items
        );
    }

    /**
     * Removes the virtual individual-memory switch from an NPC write and returns its checked choice.
     *
     * Returns null when the write leaves the stored key as it is. True and false are the only accepted values.
     *
     * @param array<string, mixed> $values
     * @return array{enabled: bool}|null
     */
    private function takeIndividualMemory(string $name, array &$values): ?array
    {
        if ($name !== self::NPC || !array_key_exists(self::INDIVIDUAL_MEMORY, $values)) {
            return null;
        }
        $given = $values[self::INDIVIDUAL_MEMORY];
        unset($values[self::INDIVIDUAL_MEMORY]);
        if (!is_bool($given)) {
            throw EditError::invalid("Column '" . self::INDIVIDUAL_MEMORY . "' must be true or false.");
        }

        return ['enabled' => $given];
    }

    /**
     * Stores or removes the individual-memory key on the NPC document already locked for this write.
     *
     * $fromRecord is the document this same write just checked. Otherwise the key is merged into the
     * locked row, so a switch change does not replace worker documents read before the lock.
     * True stores 1. False removes the key. A 1 that is already stored is left untouched when this
     * write is not also replacing extended_data.
     */
    private function applyIndividualMemory(ClassMetadata $metadata, object $record, bool $enabled, bool $fromRecord): void
    {
        $field = $this->knownField($metadata, 'extended_data');
        $document = $fromRecord
            ? $metadata->getFieldValue($record, $field)
            : $this->lockedExtendedDocument((int) $metadata->getFieldValue($record, 'characterId'));
        if (!$enabled) {
            if (!is_array($document) || !array_key_exists(self::INDIVIDUAL_MEMORY, $document)) {
                return;
            }
            unset($document[self::INDIVIDUAL_MEMORY]);
            $metadata->setFieldValue($record, $field, $document === [] ? null : $document);

            return;
        }
        if (is_array($document) && ($document[self::INDIVIDUAL_MEMORY] ?? null) === 1) {
            return;
        }
        if ($document !== null && (!is_array($document) || (array_is_list($document) && $document !== []))) {
            throw EditError::invalid("Column 'extended_data' must be an object or null.");
        }
        $document ??= [];
        $document[self::INDIVIDUAL_MEMORY] = 1;
        $metadata->setFieldValue($record, $field, $document);
    }

    /**
     * Returns the locked NPC extended_data document without turning an object into a list.
     *
     * JSON null is null. An object is an associative array whose nested objects stay objects,
     * so digest keys "0" and "1" survive the write. A JSON array is returned as a list.
     */
    private function lockedExtendedDocument(int $characterId): mixed
    {
        $document = $this->entityManager->getConnection()->fetchOne(
            'SELECT extended_data FROM core_npc WHERE character_id = :id',
            ['id' => $characterId]
        );
        if (!is_string($document)) {
            return null;
        }
        $decoded = json_decode($document, false, 512, JSON_THROW_ON_ERROR);
        if (is_object($decoded)) {
            return (array) $decoded;
        }

        return $decoded;
    }

    /**
     * Puts one locked extended_data key back after a raw document has been stripped of it.
     */
    private function keepLockedExtendedKey(mixed $value, mixed $stored, string $key): mixed
    {
        if (!is_array($stored) || !array_key_exists($key, $stored)) {
            return $value;
        }
        if ($value !== null && !is_array($value)) {
            throw EditError::invalid("Column 'extended_data' must be an object or null.");
        }
        $value ??= [];
        $value[$key] = $stored[$key];

        return $value;
    }

    /**
     * Adds portrait_race and actor_gender to one NPC card page from a single actor query.
     *
     * Only the character ids already on the page are read. Missing actors stay null, and so does a gender the
     * linked actors disagree on.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function withCardPortraitRaces(array $items): array
    {
        if ($items === []) {
            return [];
        }
        $ids = array_map(static fn (array $item): int => (int) $item['character_id'], $items);
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT character_id, race, gender FROM core_npc_actor WHERE character_id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $races = [];
        $genders = [];
        foreach ($rows as $row) {
            $races[(int) $row['character_id']][] = $row['race'];
            $gender = is_string($row['gender']) ? mb_strtolower(trim($row['gender']), 'UTF-8') : '';
            if ($gender !== '') {
                $genders[(int) $row['character_id']][$gender] = true;
            }
        }
        foreach ($items as &$item) {
            $id = (int) $item['character_id'];
            $item['portrait_race'] = $this->agreedPortraitRace($races[$id] ?? []);
            $item['actor_gender'] = count($genders[$id] ?? []) === 1 ? (string) array_key_first($genders[$id]) : null;
        }
        unset($item);

        return $items;
    }

    /**
     * Returns one stored race when every nonblank linked race is the same race.
     *
     * Case, whitespace, punctuation and engine race variants are ignored only while comparing. Blank,
     * missing and punctuation-only values are unknown. Disagreeing races, and
     * an NPC with no usable race, return null. When spellings differ only by
     * that comparison, the trimmed spelling that sorts first is kept.
     *
     * @param list<mixed> $storedRaces
     */
    private function agreedPortraitRace(array $storedRaces): ?string
    {
        $agreed = null;
        $spelling = null;
        foreach ($storedRaces as $stored) {
            if (!is_string($stored)) {
                continue;
            }
            $trimmed = trim($stored);
            if ($trimmed === '') {
                continue;
            }
            $key = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($trimmed, 'UTF-8'));
            $key = preg_replace('/(?:race(?:child|vampire)*|vampire)$/u', '', $key ?? '');
            if (!is_string($key) || $key === '') {
                continue;
            }
            if ($agreed === null) {
                $agreed = $key;
                $spelling = $trimmed;
                continue;
            }
            if ($key !== $agreed) {
                return null;
            }
            if (strcmp($trimmed, (string) $spelling) < 0) {
                $spelling = $trimmed;
            }
        }

        return $spelling;
    }

    /**
     * Adds read-only event labels in two bounded batch lookups, using the existing game clock.
     *
     * Each event also gets its status for the event monitor: stored, filtered or expired, with the reason.
     * It is worked out from the listed rows and one read of the newest game time of their playthroughs.
     */
    private function eventPresentation(array $items): array
    {
        $people = [];
        $locations = [];
        $playthroughs = [];
        foreach ($items as $item) {
            foreach ($item['characters_present'] as $person) {
                if (isset($person['character_id'])) $people[(int) $person['character_id']] = true;
            }
            if ($item['location_id'] !== null) $locations[(int) $item['location_id']] = true;
            $playthroughs[(string) $item['playthrough_id']] = true;
        }
        $latestGamets = [];
        if ($playthroughs !== []) {
            $rows = $this->entityManager->createQueryBuilder()->select('e.playthroughId', 'MAX(e.gamets) AS latest')
                ->from(EntityCatalog::get('context-event')['class'], 'e')->where('e.playthroughId IN (:ids)')
                ->groupBy('e.playthroughId')->setParameter('ids', array_keys($playthroughs))->getQuery()->getArrayResult();
            $latestGamets = array_map('intval', array_column($rows, 'latest', 'playthroughId'));
        }
        $statuses = EventMonitor::createDefault()->statuses($items, $latestGamets);
        $npcs = [];
        if ($people !== []) {
            $rows = $this->entityManager->createQueryBuilder()->select('n.characterId', 'n.canonicalName', 'n.portraitImageId')
                ->from(EntityCatalog::get('npc')['class'], 'n')->where('n.characterId IN (:ids)')
                ->setParameter('ids', array_keys($people))->getQuery()->getArrayResult();
            $npcs = array_column($rows, null, 'characterId');
        }
        $places = [];
        if ($locations !== []) {
            $rows = $this->entityManager->createQueryBuilder()->select('l.locationId', 'l.name')
                ->from(EntityCatalog::get('location')['class'], 'l')->where('l.locationId IN (:ids)')
                ->setParameter('ids', array_keys($locations))->getQuery()->getArrayResult();
            $places = array_column($rows, 'name', 'locationId');
        }
        foreach ($items as $index => &$item) {
            $item['_display'] = [
                'clock' => WorldManager::clock($item['gamets']),
                'people' => array_map(static fn (array $person): array => [...$person,
                    'name' => ($person['player'] ?? false) === true ? 'Player'
                        : ($npcs[$person['character_id'] ?? 0]['canonicalName'] ?? null),
                    'portrait_image_id' => ($person['player'] ?? false) ? null
                        : ($npcs[$person['character_id'] ?? 0]['portraitImageId'] ?? null),
                ], $item['characters_present']),
                'location' => $places[$item['location_id']] ?? null,
                'status' => $statuses[$index],
            ];
        }
        unset($item);
        return $items;
    }

    /**
     * Returns the field of a column a client may name; retired columns are unknown.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function writableField(string $name, ClassMetadata $metadata, string $column): string
    {
        if ($this->isRetired($name, $column)) {
            throw EditError::invalid("Unknown column '{$column}'.");
        }

        return $this->knownField($metadata, $column);
    }

    /**
     * Tells whether a column is retired: kept in the table only for old data and save history.
     */
    private function isRetired(string $name, string $column): bool
    {
        $settings = EntityCatalog::get($name);

        // Private columns belong to a guarded route and are just as unknown here.
        return in_array($column, [...($settings['retired'] ?? []), ...($settings['private'] ?? [])], true);
    }

    /**
     * Checks one chat-mode column, with the same rules as the core_chat_mode checks, so a bad value gets a clear message.
     *
     * The key is fixed once the mode exists, because llm.conversation_mode and captured exchanges store it.
     */
    private static function checkChatModeValue(string $column, mixed $value, mixed $stored): mixed
    {
        if ($column === 'mode_key') {
            if ($stored !== null && $value !== $stored) {
                throw EditError::invalid("A chat mode's key cannot change. Create a new mode instead.");
            }
            if (!is_string($value) || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $value) !== 1 || $value === NpcDialogueModel::ROTATE) {
                throw EditError::invalid("Column 'mode_key' must be 1-32 lower-case letters, digits or underscores, start with a letter, and not be 'rotate'.");
            }
        }
        if ($column === 'name') {
            $value = is_string($value) ? trim($value) : $value;
            if (!is_string($value) || $value === '' || mb_strlen($value) > 40) {
                throw EditError::invalid("Column 'name' must be 1-40 characters.");
            }
        }
        if ($column === 'icon' && (!is_string($value) || preg_match('/\A[a-z][a-z0-9-]{0,31}\z/', $value) !== 1)) {
            throw EditError::invalid("Column 'icon' must be an icon name such as chat or shield.");
        }
        if ($column === 'color' && (!is_string($value) || ($value !== '' && preg_match('/\A#[0-9a-fA-F]{6}\z/', $value) !== 1))) {
            throw EditError::invalid("Column 'color' must be empty or a colour such as #3a7bd5.");
        }

        return $value;
    }

    /**
     * Applies the rules a column has beyond its type, and returns what is stored.
     *
     * $stored is the value before the change, null on create.
     */
    private function checkValue(string $name, string $column, mixed $value, mixed $stored): mixed
    {
        if ($name === self::NPC_PROFILE_RULE) {
            return NpcProfileRuleValues::normalize($column, $value);
        }
        if ($name === self::CHAT_MODE) {
            return self::checkChatModeValue($column, $value, $stored);
        }
        if ($name === self::NPC && $column === self::VOICE_FILTER_FIELD) {
            return $this->checkVoiceFilter($value, $stored);
        }
        if ($name === self::NPC && $column === self::NPC_PROFILE_ID && $value !== null && $value !== $stored && $value === $this->npcDefaultsId()) {
            throw EditError::invalid('The NPC defaults profile applies to every NPC and cannot be assigned. Choose an ordinary profile, or none.');
        }
        // A memory's emotion, type and importance must be values recall understands.
        if ($name === self::MEMORY) {
            try {
                return Memory::checkEditedField($column, $value);
            } catch (InvalidArgumentException $exception) {
                throw EditError::invalid("Column '{$column}' " . $exception->getMessage());
            }
        }
        if ($name === 'stt-connector' && $column === 'metadata') {
            // Only the retired time limit is removed. Other provider keys stay, including ones this server does not interpret.
            return is_array($value) ? STTWrapper::withoutRetiredTimeout($value) : $value;
        }
        if (in_array($name, ['npc', 'profile'], true) && $column === self::NPC_METADATA) {
            if ($value !== null && !is_array($value)) {
                throw EditError::invalid("Column 'metadata' must be an object or null.");
            }
            $validated = (new ConfigManager())->validateMetadata($name, $value, $stored);

            return $name === self::NPC ? NpcProfileValues::withoutBackgroundLifeGoals($validated) : $validated;
        }
        if ($name === self::NPC && $column === 'extended_data') {
            $value = NpcProfileValues::withoutBackgroundLifeGoals($value);
            // The NPC write already holds the row lock. A raw document cannot replace the
            // current worker documents, or carry the individual-memory switch: that switch
            // is applied afterwards from the typed field, or kept as stored.
            if (is_array($value)) {
                unset($value['middle_term_memory'], $value[self::INDIVIDUAL_MEMORY]);
                // A document the worker has not written yet can still be supplied. Once it exists, the locked copy wins.
                if (is_array($stored) && array_key_exists(NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY, $stored)) {
                    unset($value[NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY]);
                }
            }
            foreach (['middle_term_memory', NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY, self::INDIVIDUAL_MEMORY] as $key) {
                $value = $this->keepLockedExtendedKey($value, $stored, $key);
            }

            return $value;
        }
        if ($name === self::NPC && $column === self::NPC_BACKGROUND_LIFE_GOALS) {
            try {
                return NpcProfileValues::validateBackgroundLifeGoals($value, $stored);
            } catch (InvalidArgumentException $exception) {
                throw EditError::invalid("Column '" . self::NPC_BACKGROUND_LIFE_GOALS . "' " . $exception->getMessage());
            }
        }
        if ($name !== self::NPC || $column !== self::NPC_GOALS) {
            return $value;
        }
        try {
            return NpcProfileValues::validateGoals($value, $stored);
        } catch (InvalidArgumentException $exception) {
            throw EditError::invalid("Column 'goals': " . $exception->getMessage());
        }
    }

    /**
     * Returns the text fields the q search looks in.
     *
     * @param ClassMetadata<object> $metadata
     * @return list<string>
     */
    private function searchableFields(string $name, ClassMetadata $metadata): array
    {
        $settings = EntityCatalog::get($name);
        $hidden = [...($settings['write_only'] ?? []), ...($settings['retired'] ?? []), ...($settings['private'] ?? [])];
        $fields = [];
        foreach ($metadata->getFieldNames() as $field) {
            $mapping = $metadata->getFieldMapping($field);
            if (in_array($mapping->type, ['text', 'string'], true)
                && $mapping->enumType === null
                && !in_array($mapping->columnName, $hidden, true)) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * Reads the order option, defaulting to the key columns in ascending order.
     *
     * @param ClassMetadata<object> $metadata
     * @return array<string, 'ASC'|'DESC'>
     */
    private function readOrder(string $name, ClassMetadata $metadata, mixed $order): array
    {
        if ($order === null || $order === '') {
            return array_fill_keys($metadata->getIdentifierFieldNames(), 'ASC');
        }
        if (!is_string($order)) {
            throw EditError::invalid('order must be a column name, with a leading - for descending order.');
        }

        $direction = str_starts_with($order, '-') ? 'DESC' : 'ASC';
        $field = $this->readableField($name, $metadata, ltrim($order, '-'));
        if ($metadata->getFieldMapping($field)->type === 'json') {
            throw EditError::invalid("Column '" . ltrim($order, '-') . "' holds JSON and cannot be ordered on.");
        }

        // The key columns follow, so records with the same value keep a stable order across pages.
        $sort = [$field => $direction];
        foreach ($metadata->getIdentifierFieldNames() as $keyField) {
            $sort[$keyField] ??= 'ASC';
        }

        return $sort;
    }

    /**
     * Reads a non-negative whole number from the query, or returns the default when it is absent.
     *
     * @param array<string, mixed> $query
     */
    private function readPageNumber(array $query, string $option, int $default): int
    {
        if (!isset($query[$option]) || $query[$option] === '') {
            return $default;
        }
        $value = $query[$option];
        if ((!is_string($value) && !is_int($value)) || preg_match('/^[0-9]+$/', (string) $value) !== 1) {
            throw EditError::invalid("{$option} must be a whole number.");
        }

        return (int) $value;
    }

    /**
     * Tells whether the editor sets this field itself (creation and update times).
     *
     */
    private function isFilledAutomatically(string $field): bool
    {
        return in_array($field, self::CREATED_FIELDS, true) || in_array($field, self::UPDATED_FIELDS, true);
    }

    /**
     * Tells whether the catalog lists this column as set only by the server, such as the kind of an Oghma addition.
     */
    private function isServerSet(string $name, string|int $column): bool
    {
        return in_array((string) $column, EntityCatalog::get($name)['server_set'] ?? [], true);
    }

    /**
     * Returns the playthrough ID a player background is addressed by, exactly as given in the path.
     *
     * @param list<string> $key
     */
    private function backgroundKeyOf(string $name, array $key): string
    {
        if (!$this->hasPlayerBackground($name)) {
            throw EditError::notFound("Entity '{$name}' has no player background.");
        }
        if (count($key) !== 1) {
            throw EditError::invalid("A player background is addressed as /{$name}/{playthrough_id}/" . self::BACKGROUND_PATH . '.');
        }

        return $key[0];
    }

    /**
     * Runs one read or write of a player background and turns invalid values into edit errors.
     *
     * Database failures become a plain RuntimeException, because some of them
     * are also InvalidArgumentException: their details reach the server log
     * and never the client.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function runBackground(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (DatabaseException $exception) {
            throw new RuntimeException('The player background could not be read or stored: ' . $exception->getMessage(), 0, $exception);
        } catch (InvalidArgumentException $exception) {
            throw EditError::invalid($exception->getMessage());
        }
    }

    /**
     * Returns the topic an Oghma addition is addressed by, exactly as given in the path.
     *
     * The topic is never normalized here: only a new topic is, when it is created.
     *
     * @param ClassMetadata<object> $metadata
     * @param list<string> $key
     */
    private function oghmaTopicOf(ClassMetadata $metadata, array $key): string
    {
        if (count($key) !== 1) {
            throw EditError::invalid("An '" . self::OGHMA_CUSTOM . "' record is addressed as /" . self::OGHMA_CUSTOM
                . '/{' . $metadata->getColumnName($metadata->getSingleIdentifierFieldName()) . '}.');
        }

        return $key[0];
    }

    /**
     * Runs one write of an Oghma addition through OghmaCustom and turns its refusals into edit errors.
     *
     * OghmaCustom writes with plain SQL, so any copy of the topic this editor
     * already tracks is dropped afterwards; the next read loads the row as
     * stored, or finds it gone. Database failures are not turned into edit
     * errors, so their details reach the server log and never the client.
     *
     * @param ClassMetadata<object> $metadata
     * @param callable(DateTimeImmutable): string $write Returns the topic it wrote.
     */
    private function writeOghmaCustom(ClassMetadata $metadata, callable $write): string
    {
        try {
            $topic = $write(new DateTimeImmutable('now', new DateTimeZone('UTC')));
        } catch (DatabaseException $exception) {
            // Some database errors are also InvalidArgumentException; they must not become a 400 with their text.
            throw $exception;
        } catch (InvalidArgumentException $exception) {
            throw EditError::invalid($exception->getMessage());
        } catch (OutOfBoundsException $exception) {
            throw EditError::notFound($exception->getMessage());
        } catch (DomainException $exception) {
            if (!str_starts_with($exception->getMessage(), OghmaCustom::CONFLICT)) {
                throw $exception;
            }
            throw EditError::conflict($exception->getMessage());
        } catch (RuntimeException $exception) {
            // Before the first catalog import, kind cannot be decided, so a new topic is refused.
            if (!str_starts_with($exception->getMessage(), OghmaCatalogState::NOT_IMPORTED)) {
                throw $exception;
            }
            throw EditError::conflict($exception->getMessage());
        }

        $tracked = $this->entityManager->getUnitOfWork()->tryGetById($topic, $metadata->rootEntityName);
        if ($tracked !== false) {
            $this->entityManager->detach($tracked);
        }

        return $topic;
    }
}
