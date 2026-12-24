<?php

/**
 * Provides application-facing operations for NPC profiles.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Dao\NpcBiographyApplicationDAO;
use Chim\Core\Entities\Base\AbstractNpc;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\PluginBioPack;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use InvalidArgumentException;

class Npc extends AbstractNpc
{
    use CopiesMappedEntity;

    private const CONFIG_FILE = __DIR__ . '/../../../config/config.inc.php';
    // Game method that reads an actor's inventory; implemented natively by the DLL.
    private const INVENTORY_METHOD = 'actor.inventory.get';
    public const DEFAULT_GAME_TIMEOUT_MS = 3000;

    /** Reads the template revision used at creation, without applying or replaying it. */
    public static function biographyApplication(string $characterId): ?array
    {
        $id = filter_var($characterId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($id === false) {
            throw new InvalidArgumentException('Invalid NPC ID.');
        }
        return NpcBiographyApplicationDAO::read($id);
    }

    /**
     * Returns the profile texts for the prompt: the background with any retired skills text as expertise, and goals as text.
     *
     * There is no separate skills entry: text still stored in the retired
     * skills column follows the background, as NpcProfileValues::withExpertise()
     * writes it. Goals are rendered by NpcProfileValues::goalsText(). custom
     * is the author's Custom text, read from core_npc_custom as stored now.
     * Background Life goals are not included; BglLifeWorker reads that column itself.
     * Fields the profile leaves empty take the text an enabled plugin ships for the NPC's base record
     * (PluginBioPack); that text is never stored in the profile.
     * home is the place named in the Background Life setting bgl.home; without one the key is absent.
     *
     * @return array<string, string|null>
     */
    public function getProfileTexts(): array
    {
        $texts = parent::getProfileTexts();
        $texts['bio'] = NpcProfileValues::withExpertise($texts['bio'], $this->getLegacySkills());
        $texts['goals'] = NpcProfileValues::goalsText($this->getGoals());
        $texts['custom'] = $this->getCharacterId() === null ? null : NpcDAO::findCustom($this->getCharacterId());
        $home = $this->getCharacterId() === null ? ''
            : trim((string) (new ConfigManager())->getForCharacter(ConfigManager::BGL_HOME, $this->getCharacterId()));
        if ($home !== '') {
            $texts['home'] = $home;
        }

        return $this->withPluginBio($texts);
    }

    /**
     * Fills the empty texts among $texts from the biographies enabled plugins ship for this NPC.
     *
     * The NPC's actor links are only read while some enabled plugin ships biographies.
     *
     * @param array<string, string|null> $texts
     * @return array<string, string|null>
     */
    private function withPluginBio(array $texts): array
    {
        $host = PluginHost::shared();
        if ($this->getCharacterId() === null || !$host->hasNpcBios()) {
            return $texts;
        }

        return PluginBioPack::fill($texts, NpcActor::findByCharacterId($this->getCharacterId()), $host);
    }

    /**
     * Returns the profile texts as the dialogue prompt shows them, with recent_developments.
     *
     * getProfileTexts() stays authored only. While the NPC has a dynamic
     * profile (hasDynamicProfile()), recent_developments is the text the
     * dynamic-biography worker wrote, and the evolved values of the fields
     * the NPC selects replace their authored text (NpcDynamicBiography::project()).
     * Turning the dynamic profile off hides both without deleting them.
     *
     * Without $includeAuthoredSkills, bio is the stored background alone,
     * without the retired skills text getProfileTexts() adds. Expertise typed
     * into the background itself has no separate source and stays.
     *
     * @return array<string, string|null>
     */
    public function getPromptProfileTexts(bool $includeAuthoredSkills = true): array
    {
        return NpcDynamicBiography::project(
            $this->getProfileTexts(),
            $this->hasDynamicProfile(),
            $this->getExtendedData(),
            $this->getMetadata(),
            $this->getProfileId(),
            $includeAuthoredSkills ? [] : $this->withPluginBio(['bio' => $this->npcStaticBio])
        );
    }

    /**
     * Tells whether the NPC has a dynamic profile: its own dynamic_profile when 0 or 1, else biography.dynamic.npc_default.
     *
     * The inherited value is read as ConfigManager resolves it for this NPC
     * (profile, NPC defaults, Global, else off), the same order the worker's SQL uses.
     */
    public function hasDynamicProfile(): bool
    {
        if ($this->dynamicProfile !== null) {
            return $this->dynamicProfile === 1;
        }

        return $this->getCharacterId() !== null
            && (new ConfigManager())->isOn(ConfigManager::BIOGRAPHY_DYNAMIC_NPC_DEFAULT, $this->getCharacterId());
    }

    /**
     * Returns the number of available NPCs.
     */
    public static function countAvailable(): int
    {
        return NpcDAO::count();
    }

    /**
     * Finds the NPCs whose name is this one, ignoring case, or else whose name contains it.
     *
     * Used by command-line tools, where a person types a name instead of an ID.
     *
     * @return array<int, self>
     */
    public static function findByName(string $name): array
    {
        $wanted = mb_strtolower(trim($name));
        $exact = [];
        $partial = [];
        foreach (NpcDAO::findAll() as $npc) {
            $candidate = mb_strtolower($npc->getCanonicalName());
            if ($candidate === $wanted) {
                $exact[] = self::copyOf($npc);
            } elseif ($wanted !== '' && str_contains($candidate, $wanted)) {
                $partial[] = self::copyOf($npc);
            }
        }

        return $exact !== [] ? $exact : $partial;
    }

    /**
     * Finds an NPC by its stable ID.
     */
    public static function findByCharacterId(int $characterId): ?self
    {
        $npc = NpcDAO::find($characterId);

        return $npc === null ? null : self::copyOf($npc);
    }

    /**
     * Turns this NPC's individual memory bank on or off. The NPC does not inherit the switch.
     */
    public static function setIndividualMemoryEnabled(int $characterId, bool $enabled): void
    {
        NpcDAO::setIndividualMemoryEnabled($characterId, $enabled);
    }

    /**
     * Tells whether this NPC's own extended_data enables the individual memory bank.
     */
    public static function individualMemoryEnabled(int $characterId): bool
    {
        return NpcDAO::individualMemoryEnabled($characterId);
    }

    /**
     * Creates a new NPC for an actor reference, or returns the NPC that already owns it.
     *
     * Safe when two requests register the same reference at once: exactly one
     * NPC is created, and both get its character_id.
     *
     * @param int $createdGamets In-game time of registration; a load before it keeps the NPC but resets its activation and middle-term summary.
     * @param list<string> $factionKeys The actor's factions as profile rules may name them (NpcFactions::prepare()).
     * @return array{character_id: int, created: bool}
     */
    public static function registerActor(
        int $createdGamets,
        string $name,
        string $plugin,
        string $refId,
        ?string $race,
        ?string $gender,
        ?string $actorClass,
        ?string $basePlugin,
        ?string $baseFormid,
        array $factionKeys = []
    ): array {
        return NpcDAO::createWithActor(
            $createdGamets, $name, $plugin, $refId, $race, $gender, $actorClass, $basePlugin, $baseFormid, factionKeys: $factionKeys
        );
    }

    /**
     * Finds or creates the NPC of an actor created at run time (FF rid); a rid reused under another name gets a new NPC.
     *
     * @return array{character_id: int, created: bool, replaced_character_id: int|null}
     */
    public static function registerRuntimeActor(
        int $createdGamets,
        string $name,
        string $rid,
        ?string $race,
        ?string $gender,
        ?string $actorClass,
        ?string $basePlugin,
        ?string $baseFormid,
        ?string $templatePlugin,
        ?string $templateFormid,
        array $factionKeys = []
    ): array {
        return NpcDAO::registerRuntimeActor(
            $createdGamets,
            $name,
            $rid,
            $race,
            $gender,
            $actorClass,
            $basePlugin,
            $baseFormid,
            $templatePlugin,
            $templateFormid,
            $factionKeys
        );
    }

    /**
     * Overwrites the NPC's name and its actor link's name, and returns the name it had before.
     *
     * Used when the game renamed an NPC that is already registered (npc.add
     * with previous_name). Returns null and changes nothing when the NPC
     * does not exist.
     */
    public static function rename(int $characterId, string $plugin, string $refId, string $name): ?string
    {
        return NpcDAO::rename($characterId, $plugin, $refId, $name);
    }

    /**
     * Stores the NPC's voice where it is still empty; values already stored are never overwritten.
     */
    public static function fillMissingVoice(int $characterId, ?string $voiceId): void {
        NpcDAO::fillMissingVoice($characterId, $voiceId);
    }

    /**
     * Marks the NPC as an object the player turned into an NPC; the voice fills only an empty value, and the
     * biography replaces the stored one only with $replaceBio (a new NPC). $private keeps it heard by the player only.
     */
    public static function markObject(int $characterId, ?string $bio, ?string $voiceId, bool $replaceBio, bool $private = false): void
    {
        NpcDAO::markObject($characterId, $bio, $voiceId, $replaceBio, $private);
    }

    /**
     * Returns the stored settings of an object NPC (private, talk_while_carried), or null for any other NPC.
     *
     * @return array{private: bool, talk_while_carried: bool}|null
     */
    public static function objectSettings(int $characterId): ?array
    {
        return NpcDAO::objectSettings($characterId);
    }

    /**
     * Tells whether the NPC is a private object NPC, which only the player hears.
     */
    public static function isPrivateObject(int $characterId): bool
    {
        return NpcDAO::isPrivateObject($characterId);
    }

    /**
     * Tells whether the NPC is an object the player turned into an NPC, so it cannot move or act.
     */
    public static function isObject(int $characterId): bool
    {
        return NpcDAO::isObject($characterId);
    }

    /**
     * Apply activation under the metadata row lock, preserving key choices during discovery.
     * @return array{active: bool, reason: string|null}
     */
    public static function activate(int $characterId, string $reason, bool $active = true): array
    {
        return NpcDAO::activate($characterId, $reason, $active);
    }

    /**
     * Captures one NPC's middle-term work inside the worker's shared-control capture; null when it does not qualify.
     *
     * Returns the exact eligible actor endpoint it chose, and the name,
     * profile, settings, summaries and cursor the summary is built from. Call
     * it only from Playthrough::captureWorkerControl()'s reader.
     *
     * @param array<string, mixed> $control
     * @return array<string, mixed>|null
     */
    public static function captureMiddleTermWork(array $control, int $characterId, bool $globalEnabled, int $candidateCursor): ?array
    {
        return NpcDAO::captureMiddleTermWork($control, $characterId, $globalEnabled, $candidateCursor);
    }

    /**
     * Writes a captured middle-term summary only if its endpoint, NPC values, cursor and memories are all unchanged.
     *
     * Call it only from Playthrough::withCurrentWorkerCapture()'s publication.
     *
     * @param array<string, mixed> $control
     * @param array<string, mixed> $work
     * @param list<array{id: int, gamets: int, text: string}> $memories
     * @param callable(): list<array{id: int, gamets: int, text: string}> $currentMemories
     * @param array<int, string> $summaries
     */
    public static function commitMiddleTermWork(array $control, array $work, array $memories, callable $currentMemories, bool $globalEnabled, array $summaries): bool
    {
        return NpcDAO::commitMiddleTermWork($control, $work, $memories, $currentMemories, $globalEnabled, $summaries);
    }

    /**
     * Returns the stored activation of an NPC; an NPC never activated, or missing, is inactive.
     *
     * @return array{active: bool, reason: string|null}
     */
    public static function findActivation(int $characterId): array
    {
        return NpcDAO::findActivation($characterId);
    }

    /**
     * Returns the TTS voice name stored for a character, or null when it has none or does not exist.
     */
    public static function findVoiceId(int $characterId): ?string
    {
        return NpcDAO::findVoiceId($characterId);
    }

    /** Reads the currently saved goals for the Background Life simulation. */
    public static function findBackgroundLifeGoals(int $characterId): ?string
    {
        return NpcDAO::findBackgroundLifeGoals($characterId);
    }

    /**
     * Returns the voice filter ID saved in a character's voicefilter column, or "none" when it has none, an unknown one or does not exist.
     */
    public static function findVoiceFilter(int $characterId): string
    {
        return VoiceFilterCatalog::normalize(NpcDAO::findVoiceFilter($characterId));
    }

    /**
     * Returns only the authored public summary and appearance of these NPCs, by character_id, read in one query.
     *
     * Blank texts are kept as stored; the caller decides what counts as written.
     *
     * @param list<int> $characterIds
     * @return array<int, array{public_summary: ?string, public_appearance: ?string}>
     */
    public static function findPublicProfiles(array $characterIds): array
    {
        return NpcDAO::findPublicProfiles($characterIds);
    }

    /**
     * Returns the inventory last stored for the NPC, or null when none is stored yet.
     *
     * It is read from the database, so it is fast but may be behind the game.
     * Use it where latency matters, such as building a dialogue prompt.
     *
     * @return array<string, mixed>|null
     */
    public static function findInventory(int $characterId): ?array
    {
        return NpcDAO::findInventory($characterId);
    }

    /**
     * Returns the race stored for an NPC's actor, used when a race topic is forced.
     *
     * @return array{race: ?string}
     */
    public static function knowledgeFacts(int $characterId): array
    {
        return NpcDAO::findKnowledgeFacts($characterId);
    }

    /**
     * Reads the NPC's inventory from the running game and returns it, without storing it.
     *
     * Blocks until the game answers, for at most $timeoutMs plus a short
     * margin, so it suits workers rather than interactive requests. The
     * result has "actor", "items", "gold" and "truncated", as the DLL's
     * actor.inventory.get returns them.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the NPC is linked to no actor reference.
     * @throws GameRpcException When the game is not connected, does not answer in time, or answers with an error.
     */
    public static function fetchInventoryFromGame(
        int $characterId,
        int $timeoutMs = self::DEFAULT_GAME_TIMEOUT_MS,
        ?GameRpcClient $client = null
    ): array {
        // The game finds the actor by its plugin and local FormID, so the load order does not matter here.
        // An actor created at run time has no plugin; its refid is the full rid instead.
        $actor = NpcActor::findByCharacterId($characterId)[0] ?? null;
        if ($actor === null) {
            throw new InvalidArgumentException("NPC {$characterId} is not linked to any actor reference.");
        }
        $params = $actor->getPlugin() === NpcActor::RUNTIME_PLUGIN
            ? ['rid' => $actor->getRefId()]
            : ['plugin' => $actor->getPlugin(), 'refid' => $actor->getRefId()];
        $client ??= GameRpcClient::fromConfig(require self::CONFIG_FILE);

        return $client->call(self::INVENTORY_METHOD, $params, $timeoutMs);
    }

    /**
     * Returns the NPC's middle-term summaries keyed by the gamets they reach, oldest first.
     *
     * They live in extended_data.middle_term_memory, so loading a save
     * restores them with the rest of the NPC row.
     *
     * @return array<int, string>
     */
    public static function findMiddleTermMemory(int $characterId): array
    {
        return NpcDAO::findMiddleTermMemory($characterId);
    }

    /**
     * Replaces the NPC's middle-term summaries if its newest one still reaches $expectedLastGamets (-1: none).
     *
     * Returns false and changes nothing when the NPC moved on in the meantime.
     *
     * @param array<int, string> $summaries
     */
    public static function replaceMiddleTermMemory(int $characterId, int $expectedLastGamets, array $summaries): bool
    {
        return NpcDAO::replaceMiddleTermMemory($characterId, $expectedLastGamets, $summaries);
    }
}
