<?php

/**
 * Lists the entities the edit API exposes, under the names its routes use.
 *
 * Only entities listed here can be reached through /api/v1/edit. Each entry
 * says which mapped class holds the data, whether records can be changed, which
 * columns are never returned (such as API keys), and which columns point at a
 * record of another entity, so a UI can offer a choice instead of a raw ID.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use Chim\Core\Entities\Base\AbstractApiBadge;
use Chim\Core\Entities\Base\AbstractBook;
use Chim\Core\Entities\Base\AbstractChatMode;
use Chim\Core\Entities\Base\AbstractContextEvent;
use Chim\Core\Entities\Base\AbstractDialogueRequest;
use Chim\Core\Entities\Base\AbstractIttConnector;
use Chim\Core\Entities\Base\AbstractLlmConnector;
use Chim\Core\Entities\Base\AbstractLlmRequestLog;
use Chim\Core\Entities\Base\AbstractLocation;
use Chim\Core\Entities\Base\AbstractLocationMarker;
use Chim\Core\Entities\Base\AbstractLocationState;
use Chim\Core\Entities\Base\AbstractMediaRequestLog;
use Chim\Core\Entities\Base\AbstractMemory;
use Chim\Core\Entities\Base\AbstractNpc;
use Chim\Core\Entities\Base\AbstractNpcActor;
use Chim\Core\Entities\Base\AbstractNpcHistory;
use Chim\Core\Entities\Base\AbstractNpcProfileRule;
use Chim\Core\Entities\Base\AbstractOghmaArticle;
use Chim\Core\Entities\Base\AbstractOghmaCustom;
use Chim\Core\Entities\Base\AbstractPlaythrough;
use Chim\Core\Entities\Base\AbstractGameFile;
use Chim\Core\Entities\Base\AbstractProfile;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use Chim\Core\Entities\Base\AbstractReplyRating;
use Chim\Core\Entities\Base\AbstractSavePoint;
use Chim\Core\Entities\Base\AbstractServer;
use Chim\Core\Entities\Base\AbstractMusicConnector;
use Chim\Core\Entities\Base\AbstractSttConnector;
use Chim\Core\Entities\Base\AbstractTtsConnector;
use Chim\Core\Entities\Base\AbstractWorldspace;

final class EntityCatalog
{
    /**
     * Every exposed entity by route name.
     *
     * - class: the mapped Doctrine class.
     * - writable: true when records can be created, changed and deleted.
     * - write_only: columns that can be written but are never returned.
     * - retired: columns kept in the table for old data and save history only; they are never
     *   described, returned, searched, filtered, ordered on or written.
     * - private: columns of state owned by a dedicated guarded route; like retired columns they are
     *   never described, returned, searched, filtered, ordered on or written here.
     * - server_set: columns only the server sets; they are returned but never written by a client.
     * - references: column => entity name of the record the column points at.
     * - player_background: true when each record keeps a player background, read and written
     *   at /{entity}/{key}/background with a revision check, even if the entity is not writable.
     * - sentiments: true when each record keeps the feelings of NPCs toward the player, read at
     *   /{entity}/{key}/sentiments/{source}/player, with a report and a recalculation beside it.
     *
     * @var array<string, array{
     *     class: class-string,
     *     label: string,
     *     description: string,
     *     writable: bool,
     *     write_only?: list<string>,
     *     retired?: list<string>,
     *     private?: list<string>,
     *     server_set?: list<string>,
     *     references?: array<string, string>,
     *     player_background?: bool,
     *     sentiments?: bool
     * }>
     */
    private const ENTITIES = [
        'npc' => [
            'class' => AbstractNpc::class,
            'label' => 'NPCs',
            'description' => 'Characters the AI voices: biography, personality, voice and profile. '
                . 'Goals are a list of {"id", "text", "status"} objects. '
                . 'Deleting an NPC also deletes its actors and history.',
            'writable' => true,
            // Skills text now belongs in npc_static_bio; stored skills text still reaches the prompt after the background.
            'retired' => ['skills'],
            // The portrait is picked on the Soulgaze gallery page, which checks the image exists.
            // Sentiment seeds come from the biography catalog or a template and are shown read only.
            'server_set' => ['portrait_image_id', 'sentiments'],
            'references' => ['profile_id' => 'profile'],
        ],
        'memory' => [
            'class' => AbstractMemory::class,
            'label' => 'Memories',
            'description' => 'Long-term memories created from context windows or copied sources. '
                . 'Loading an earlier save removes memories created after that point. Read only here: edit, forget '
                . 'or restore them through /edit/memory-edits, which re-embeds edited text and keeps the edit audit.',
            'writable' => false,
            'references' => ['playthrough_id' => 'playthrough', 'owner_character_id' => 'npc'],
        ],
        'npc-actor' => [
            'class' => AbstractNpcActor::class,
            'label' => 'NPC actors',
            'description' => 'In-game actor references (refid within a plugin) that belong to an NPC. '
                . 'Actors created at run time (FF) have an empty plugin and their full FormID as refid.',
            'writable' => true,
            'references' => ['character_id' => 'npc', 'plugin' => 'game-file', 'base_plugin' => 'game-file'],
        ],
        'npc-history' => [
            'class' => AbstractNpcHistory::class,
            'label' => 'NPC history',
            'description' => 'Snapshots of an NPC taken at each save, used to restore it on load.',
            'writable' => false,
            'references' => ['character_id' => 'npc'],
        ],
        'profile' => [
            'class' => AbstractProfile::class,
            'label' => 'Profiles',
            'description' => 'Sets of connectors (LLM, TTS, ITT) and prompt used by the NPCs that pick the profile.',
            'writable' => true,
            // The server-owned role of the NPC defaults profile, which lists, writes and deletes leave out;
            // its settings change only through /profile/{id}/settings/{key}.
            'private' => ['settings_role'],
            // The old per-profile chat slots; chat modes (chat-mode) choose the chat connector now.
            'retired' => ['llm_primary_id', 'llm_secondary_id', 'llm_tertiary_id', 'llm_quaternary_id'],
            'references' => [
                'tts_connector_id' => 'tts-connector',
                'itt_connector_id' => 'itt-connector',
                'llm_formatter_id' => 'llm-connector',
                'llm_fallback_id' => 'llm-connector',
                'diary_connector_id' => 'llm-connector',
            ],
        ],
        'npc-profile-rule' => [
            'class' => AbstractNpcProfileRule::class,
            'label' => 'NPC profile rules',
            'description' => 'Choose profiles for newly registered NPCs. All filled conditions must match. '
                . 'Highest priority wins, then lowest rule ID. Existing NPCs keep their profiles.',
            'writable' => true,
            'references' => ['profile_id' => 'profile'],
        ],
        'chat-mode' => [
            'class' => AbstractChatMode::class,
            'label' => 'Chat modes',
            'description' => 'The chat modes the player switches between, at most 8, in position order. Each names the LLM connector '
                . 'NPC replies use while it is selected (llm.conversation_mode holds its mode_key). A mode with no connector uses '
                . "Standard's. Standard cannot be deleted, and a mode's key cannot change once created. "
                . 'in_rotation says whether Rotate may pick it.',
            'writable' => true,
            'server_set' => ['is_standard'],
            'references' => ['connector_id' => 'llm-connector'],
        ],
        'llm-connector' => [
            'class' => AbstractLlmConnector::class,
            'label' => 'LLM connectors',
            'description' => 'Language model endpoints with their model and sampling settings.',
            'writable' => true,
            'references' => ['api_badge_id' => 'api-badge'],
        ],
        'tts-connector' => [
            'class' => AbstractTtsConnector::class,
            'label' => 'TTS connectors',
            'description' => 'Text-to-speech services that voice dialogue.',
            'writable' => true,
            'references' => ['api_badge_id' => 'api-badge'],
        ],
        'itt-connector' => [
            'class' => AbstractIttConnector::class,
            'label' => 'ITT connectors',
            'description' => 'Image-to-text services that describe what the player sees.',
            'writable' => true,
            'references' => ['api_badge_id' => 'api-badge'],
        ],
        'music-connector' => [
            'class' => AbstractMusicConnector::class,
            'label' => 'Music connectors',
            'description' => 'Saved music arrangements. Select one in Global Settings. Credentials come from Global API Keys.',
            'writable' => true,
        ],
        'stt-connector' => [
            'class' => AbstractSttConnector::class,
            'label' => 'STT connectors',
            'description' => 'Speech-to-text services that turn push-to-talk recordings into text. '
                . 'The metadata holds model, language and any other provider keys; the time limit is fixed and timeout_seconds is ignored. The key stays in the API badge. '
                . 'The setting stt.connector_id chooses the one in use.',
            'writable' => true,
            'references' => ['api_badge_id' => 'api-badge'],
        ],
        'api-badge' => [
            'class' => AbstractApiBadge::class,
            'label' => 'API keys',
            'description' => 'Named API keys that connectors use. The key itself can be set but is never returned. '
                . 'Every change raises the revision. A badge used by a connector cannot be deleted. '
                . 'Global key links are managed only at /api/v1/edit/api-keys.',
            'writable' => true,
            'write_only' => ['api_key'],
            // The global key link changes only through its guarded routes (ApiKeyAdmin).
            'private' => ['shared_key_id', 'shared_provider'],
            'server_set' => ['revision'],
        ],
        'game-file' => [
            'class' => AbstractGameFile::class,
            'label' => 'Game files',
            'description' => 'Game files (esm/esp/esl) and their load order. Deleting a game file also deletes its actors.',
            'writable' => true,
        ],
        'playthrough' => [
            'class' => AbstractPlaythrough::class,
            'label' => 'Playthroughs',
            'description' => 'Game sessions identified by the save game, and which one is active. '
                . 'The player background of each playthrough is edited on its own, with a revision check.',
            'writable' => false,
            // The speech style, the background audience and the player appearance are read and written only through the
            // guarded background route.
            'private' => ['player_speech_style', 'player_bio_known_by_all', 'player_appearance'],
            'player_background' => true,
            'sentiments' => true,
        ],
        'save-point' => [
            'class' => AbstractSavePoint::class,
            'label' => 'Save points',
            'description' => 'Moments of a playthrough at which the game was saved.',
            'writable' => false,
            'references' => ['playthrough_id' => 'playthrough'],
        ],
        'context-event' => [
            'class' => AbstractContextEvent::class,
            'label' => 'Context events',
            'description' => 'Everything that happened in the game, as recorded for dialogue context.',
            'writable' => false,
            'references' => ['playthrough_id' => 'playthrough', 'location_id' => 'location'],
        ],
        'location' => [
            'class' => AbstractLocation::class,
            'label' => 'Locations',
            'description' => 'Places of the game (kind game, sent by the Locations tool of the Utilities window), '
                . 'with their parent, hold, tags and position on the world map, which the server works out. '
                . 'Read only: a new export refreshes them.',
            'writable' => false,
            'references' => [
                'parent_location_id' => 'location',
                'hold_location_id' => 'location',
                'map_worldspace_id' => 'worldspace',
                'playthrough_id' => 'playthrough',
            ],
        ],
        'location-marker' => [
            'class' => AbstractLocationMarker::class,
            'label' => 'Location markers',
            'description' => 'The references that place each location (map marker, location center, entrances, '
                . 'world and horse markers) with their cell, worldspace and position.',
            'writable' => false,
            'references' => ['location_id' => 'location', 'worldspace_id' => 'worldspace'],
        ],
        'worldspace' => [
            'class' => AbstractWorldspace::class,
            'label' => 'Worldspaces',
            'description' => 'Worldspaces seen in location markers, and the world map each one is drawn on.',
            'writable' => false,
            'references' => ['map_worldspace_id' => 'worldspace'],
        ],
        'location-state' => [
            'class' => AbstractLocationState::class,
            'label' => 'Location states',
            'description' => 'Whether each location is cleared in a playthrough.',
            'writable' => false,
            'references' => ['location_id' => 'location', 'playthrough_id' => 'playthrough'],
        ],
        'book' => [
            'class' => AbstractBook::class,
            'label' => 'Books',
            'description' => 'Books, notes and letters with their full text, stored the first time the player reads them. '
                . 'Each read is a book.read context event.',
            'writable' => true,
        ],
        'oghma-article' => [
            'class' => AbstractOghmaArticle::class,
            'label' => 'Oghma articles',
            'description' => 'Original Skyrim knowledge supplied with the server. Read-only: refresh it with '
                . 'php bin/oghma-catalog.php import --bundled, which keeps your additions.',
            'writable' => false,
        ],
        'oghma-custom' => [
            'class' => AbstractOghmaCustom::class,
            'label' => 'Oghma additions',
            'description' => 'Your own text and tags for an Oghma topic. On a supplied topic (kind addition) they are '
                . 'added after the original, which never changes: clearing a field removes only your text, and '
                . 'deleting removes all your additions. On a topic of your own (kind custom_only) deleting removes '
                . 'the whole topic. The topic is set when you create it; kind, source, provenance and plugin_id (the plugin '
                . 'that owns the row) are set by the server. Access uses basic and advanced knowledge tags only.',
            'writable' => true,
            'server_set' => ['kind', 'source', 'provenance', 'plugin_id'],
        ],
        'dialogue-request' => [
            'class' => AbstractDialogueRequest::class,
            'label' => 'Dialogue requests',
            'description' => 'Lines the player said and the dialogue requests they started.',
            'writable' => false,
            'references' => ['speaker_character_id' => 'npc', 'listener_character_id' => 'npc'],
        ],
        'message-queue' => [
            'class' => AbstractQueuedMessage::class,
            'label' => 'Message queue',
            'description' => 'Responses waiting for, or already delivered to, the game.',
            'writable' => false,
        ],
        'llm-request-log' => [
            'class' => AbstractLlmRequestLog::class,
            'label' => 'LLM request log',
            'description' => 'Every request sent to a language model, with its response, usage and cost.',
            'writable' => false,
            'references' => ['connector_id' => 'llm-connector', 'replay_of_id' => 'llm-request-log'],
        ],
        'media-request-log' => [
            'class' => AbstractMediaRequestLog::class,
            'label' => 'Speech, transcription and vision log',
            'description' => 'Every speech (TTS), transcription (STT) and vision call, with the text sent and the text that came back.',
            'writable' => false,
        ],
        'reply-rating' => [
            'class' => AbstractReplyRating::class,
            'label' => 'Reply ratings',
            'description' => 'A score from 1 to 5, tags and remarks the player gave a reply in the LLM request log. '
                . 'Read-only here: ratings are saved through /edit/playthrough/{playthrough_id}/responses/{log_id}/rating.',
            'writable' => false,
            'references' => ['log_id' => 'llm-request-log'],
        ],
        'server' => [
            'class' => AbstractServer::class,
            'label' => 'Server',
            'description' => 'Version of this server and the latest status check of the root page.',
            'writable' => false,
        ],
    ];

    /**
     * Returns the route names of every exposed entity, in a stable order.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::ENTITIES);
    }

    /**
     * Returns the settings of one entity.
     *
     * @return array{class: class-string, label: string, description: string, writable: bool, write_only?: list<string>, retired?: list<string>, private?: list<string>, server_set?: list<string>, references?: array<string, string>, player_background?: bool}
     * @throws EditError When no entity has this name.
     */
    public static function get(string $name): array
    {
        return self::ENTITIES[$name] ?? throw EditError::notFound("Unknown entity '{$name}'.");
    }
}
