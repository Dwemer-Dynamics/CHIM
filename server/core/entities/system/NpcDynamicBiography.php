<?php

/**
 * Provides application-facing operations for an NPC's dynamic profile: evolved profile fields and "recent developments".
 *
 * The dynamic-biography worker rewrites the selected profile fields (FIELDS)
 * from what the NPC lived, and keeps a short "recent developments" text. Both
 * live in core_npc.extended_data.dynamic_biography (documentOf()), a runtime
 * key: each playthrough keeps its own, and loading a save restores the one of
 * that moment. The authored columns are never written; while the Dynamic
 * profile flag is set the prompt shows an evolved value instead of the
 * authored one of a field the NPC still selects (project()). The backstory
 * (npc_static_bio) is never a field.
 *
 * The NPC's metadata.dynamic_biography_fields, when present, is its
 * selection ([] or a malformed one selects none); otherwise it inherits the
 * biography.dynamic.fields setting (ConfigManager) of its profile level when
 * valid (the assigned profile), else of the protected NPC
 * defaults profile, else the Global value, else DEFAULT_FIELDS
 * (resolveFields()).
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcDynamicBiographyDAO;
use Chim\Managers\ConfigManager\ConfigManager;

final class NpcDynamicBiography
{
    // The longest recent developments text stored and shown, in characters.
    public const MAX_TEXT_LENGTH = 1500;
    // The longest evolved value of a text field, in characters; core is a one-line identity.
    public const MAX_FIELD_LENGTH = 1000;
    public const MAX_CORE_LENGTH = 300;
    // Personality is asked for as about three paragraphs.
    public const MAX_PERSONALITY_LENGTH = 2500;
    // Speech style keeps the rules and example phrases of the authored one, which alone can be about 1000 characters.
    public const MAX_SPEECHSTYLE_LENGTH = 2000;
    // The purpose the worker's calls carry in core_llm_request_log; their correlation is npc:<id>:<field>.
    public const PROMPT_PURPOSE = 'worker.dynamic-biography';
    // The name of the recent developments call beside the field names.
    public const RECENT_DEVELOPMENTS = 'recent_developments';
    // Goals one update may add.
    public const MAX_NEW_GOALS = 5;
    // Copies kept per NPC and playthrough for revert.
    public const MAX_COPIES = NpcDynamicBiographyDAO::MAX_COPIES;
    // NPC metadata key whose presence overrides the profile's selection: a list of FIELDS keys, [] for none.
    public const METADATA_FIELDS = 'dynamic_biography_fields';
    // Profile setting (core_profiles.metadata.settings) that assigned NPCs without their own selection inherit.
    public const PROFILE_SETTING = 'biography.dynamic.fields';
    // The profile fields the dynamic profile may update, in the order they are asked for, with their prompt text key.
    public const FIELDS = [
        'personality' => 'personality',
        'occupation' => 'occupation',
        'speechstyle' => 'speech_style',
        'goals' => 'goals',
        'core' => 'short_description',
        'appearance' => 'appearance',
    ];
    // The authored column of each field, as the worker's capture reads it.
    public const COLUMNS = [
        'personality' => 'personality',
        'occupation' => 'occupation',
        'speechstyle' => 'speechstyle',
        'goals' => 'goals',
        'core' => 'core',
        'appearance' => 'appearance',
    ];
    // The fields updated when no level selects any: core and appearance must be picked explicitly.
    public const DEFAULT_FIELDS = ['personality', 'occupation', 'speechstyle', 'goals'];
    // Field names an older selection may hold; they are dropped when read, never accepted on write.
    public const RETIRED_FIELDS = ['skills'];

    /**
     * Holds static operations only.
     */
    private function __construct()
    {
    }

    /**
     * Returns a stored dynamic_biography value as a clean document; anything malformed reads as empty.
     *
     * text is '' without one, profile holds only FIELDS keys with valid
     * values (texts, goals as a list), and the cursor values are -1 when
     * missing. A document written before profiles existed (text and
     * memory_gamets) reads as its text with no profile and no cursor.
     * prompts maps each call of the last update (a field, or
     * RECENT_DEVELOPMENTS) to its core_llm_request_log ID; other entries are dropped.
     *
     * @return array{text: string, profile: array<string, mixed>, event_gamets: int, middle_term_key: int, updated_gamets: int, prompts: array<string, int>}
     */
    public static function documentOf(mixed $stored): array
    {
        $stored = is_array($stored) ? $stored : [];
        $profile = [];
        foreach (is_array($stored['profile'] ?? null) && !array_is_list($stored['profile']) ? $stored['profile'] : [] as $field => $value) {
            if (!isset(self::FIELDS[$field])) {
                continue;
            }
            if ($field === 'goals' ? is_array($value) && array_is_list($value) : is_string($value) && trim($value) !== '') {
                $profile[$field] = $value;
            }
        }
        $int = static fn (string $key): int => is_int($stored[$key] ?? null) || is_float($stored[$key] ?? null) ? (int) $stored[$key] : -1;
        // In call order (FIELDS, then the recent developments), whatever order the stored JSON keeps.
        $prompts = [];
        $storedPrompts = is_array($stored['prompts'] ?? null) && !array_is_list($stored['prompts']) ? $stored['prompts'] : [];
        foreach ([...array_keys(self::FIELDS), self::RECENT_DEVELOPMENTS] as $call) {
            $logId = $storedPrompts[$call] ?? null;
            if (is_int($logId) && $logId > 0) {
                $prompts[$call] = $logId;
            }
        }

        return [
            'text' => is_string($stored['text'] ?? null) ? trim($stored['text']) : '',
            'profile' => $profile,
            'event_gamets' => $int('event_gamets'),
            'middle_term_key' => $int('middle_term_key'),
            'updated_gamets' => $int('updated_gamets'),
            'prompts' => $prompts,
        ];
    }

    /**
     * Returns the longest evolved value of a text field, in characters.
     */
    public static function maxLengthOf(string $field): int
    {
        return match ($field) {
            'core' => self::MAX_CORE_LENGTH,
            'personality' => self::MAX_PERSONALITY_LENGTH,
            'speechstyle' => self::MAX_SPEECHSTYLE_LENGTH,
            default => self::MAX_FIELD_LENGTH,
        };
    }

    /**
     * Returns the newest core_llm_request_log ID, 0 when the log is empty; the worker reads it before its calls.
     */
    public static function latestPromptLogId(): int
    {
        return NpcDynamicBiographyDAO::latestLogId();
    }

    /**
     * Returns, for each call of one update, the log row the LLM log recorded for it after $afterLogId.
     *
     * A row matches by PROMPT_PURPOSE and its correlation npc:<id>:<call>;
     * the newest one wins. A call the log did not record is left out.
     *
     * @param list<string> $calls Field names and RECENT_DEVELOPMENTS.
     * @return array<string, int>
     */
    public static function promptLogIds(int $characterId, array $calls, int $afterLogId): array
    {
        return NpcDynamicBiographyDAO::promptLogIds($characterId, $calls, $afterLogId, self::PROMPT_PURPOSE);
    }

    /**
     * Returns the recent developments text stored in an NPC's extended_data, or null when there is none.
     *
     * @param array<string, mixed>|null $extendedData
     */
    public static function textOf(?array $extendedData): ?string
    {
        $text = self::documentOf($extendedData[NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY] ?? null)['text'];

        return $text === '' ? null : $text;
    }

    /**
     * Returns a field selection as FIELDS keys in FIELDS order, or null unless it is a list of distinct FIELDS keys.
     *
     * The one allowlist check: ConfigManager validates PROFILE_SETTING with it
     * too, with $strict so a new value can never name a retired field. Read
     * leniently, a stored selection drops RETIRED_FIELDS first, so a list
     * saved while "skills" was offered keeps its other fields.
     *
     * @return list<string>|null
     */
    public static function selectionOf(mixed $selection, bool $strict = false): ?array
    {
        if (!is_array($selection) || !array_is_list($selection)) {
            return null;
        }
        if (!$strict) {
            $selection = array_values(array_filter($selection, static fn (mixed $field): bool => !in_array($field, self::RETIRED_FIELDS, true)));
        }
        if (count($selection) > count(self::FIELDS)) {
            return null;
        }
        foreach ($selection as $field) {
            if (!is_string($field) || !isset(self::FIELDS[$field])) {
                return null;
            }
        }
        if (count(array_unique($selection)) !== count($selection)) {
            return null;
        }

        return array_values(array_intersect(array_keys(self::FIELDS), $selection));
    }

    /**
     * Returns a stored field selection as FIELDS keys in FIELDS order; [] when it is malformed.
     *
     * @return list<string>
     */
    public static function fieldsOf(mixed $selection): array
    {
        return self::selectionOf($selection) ?? [];
    }

    /**
     * Returns the selection that applies to an NPC, and the level it came from.
     *
     * The NPC's own METADATA_FIELDS decides whenever it is present, also as
     * [] or malformed (which select nothing, failing closed). Otherwise the
     * profile level's PROFILE_SETTING, as ConfigManager reads that level,
     * decides when it is valid, [] included; then the NPC defaults profile's when valid; then the
     * Global value when valid; else DEFAULT_FIELDS, the setting's default.
     * An invalid profile, defaults or Global value is skipped, as
     * ConfigManager skips invalid overrides. source is npc, profile,
     * npc_defaults, global or default. A level is read only when the ones
     * before it leave the selection open.
     *
     * @param (callable(): mixed)|null $profile The profile level's PROFILE_SETTING value; null without a profile level.
     * @param callable(): mixed $defaults The NPC defaults profile's PROFILE_SETTING value.
     * @param (callable(): mixed)|null $global The stored Global PROFILE_SETTING value, or null when none is stored.
     * @return array{fields: list<string>, source: string}
     */
    public static function resolveFields(bool $ownPresent, mixed $own, ?callable $profile, callable $defaults, ?callable $global = null): array
    {
        if ($ownPresent) {
            return ['fields' => self::fieldsOf($own), 'source' => 'npc'];
        }
        $selection = $profile === null ? null : self::selectionOf($profile());
        if ($selection !== null) {
            return ['fields' => $selection, 'source' => 'profile'];
        }
        $selection = self::selectionOf($defaults());
        if ($selection !== null) {
            return ['fields' => $selection, 'source' => 'npc_defaults'];
        }
        $selection = $global === null ? null : self::selectionOf($global());

        return $selection === null ? ['fields' => self::DEFAULT_FIELDS, 'source' => 'default'] : ['fields' => $selection, 'source' => 'global'];
    }

    /**
     * Returns the selection that applies to an NPC now, read from its metadata and profile levels.
     *
     * @param array<string, mixed>|null $metadata
     * @return array{fields: list<string>, source: string}
     */
    public static function selectionFor(?array $metadata, ?int $profileId): array
    {
        return self::resolveFields(
            is_array($metadata) && array_key_exists(self::METADATA_FIELDS, $metadata),
            $metadata[self::METADATA_FIELDS] ?? null,
            static fn (): mixed => $profileId === null ? null : self::settingOf(Profile::findById($profileId)?->getMetadata()),
            static fn (): mixed => self::settingOf(Profile::findNpcDefaults()?->getMetadata()),
            static fn (): mixed => ConfigSetting::findByKey(self::PROFILE_SETTING)?->getValue()
        );
    }

    /**
     * Returns an NPC's prompt texts with its recent developments, and its evolved values in place of the authored ones.
     *
     * Only while the Dynamic profile flag is set. recent_developments is
     * textOf() alone. An evolved value replaces the authored text of its
     * field only while the NPC still selects that field (selectionFor()); the
     * selection is read only when evolved values are stored, so an NPC
     * without them costs no query. Goals show as their active text.
     *
     * $shown replaces the authored text the prompt shows for a key, such as
     * the background without the retired skills text.
     *
     * @param array<string, string|null> $texts Npc::getProfileTexts().
     * @param array<string, mixed>|null $extendedData
     * @param array<string, mixed>|null $metadata
     * @param array<string, string|null> $shown Texts shown instead of those of $texts, by prompt key.
     * @return array<string, string|null>
     */
    public static function project(
        array $texts,
        bool $dynamic,
        ?array $extendedData,
        ?array $metadata,
        ?int $profileId,
        array $shown = []
    ): array {
        $prompt = array_replace($texts, $shown);
        $document = self::documentOf($extendedData[NpcDataKeys::EXTENDED_DYNAMIC_BIOGRAPHY] ?? null);
        $prompt['recent_developments'] = $dynamic && $document['text'] !== '' ? $document['text'] : null;
        if (!$dynamic || $document['profile'] === []) {
            return $prompt;
        }
        foreach (self::selectionFor($metadata, $profileId)['fields'] as $field) {
            if (!array_key_exists($field, $document['profile'])) {
                continue;
            }
            $value = $document['profile'][$field];
            $prompt[self::FIELDS[$field]] = $field === 'goals' ? NpcProfileValues::goalsText($value) : $value;
        }

        return $prompt;
    }

    /**
     * Returns the NPCs whose dynamic profile is due, queued requests first.
     *
     * Without a request an NPC needs at least $minUpdateEvents new events, whatever made it due.
     *
     * @return list<array{character_id: int, name: string, requested: bool, forced: bool, pending: int}>
     */
    public static function findCandidates(string $playthroughId, int $nowGamets, int $minEvents, int $minUpdateEvents, int $minIntervalGamets, int $limit): array
    {
        return NpcDynamicBiographyDAO::findCandidates($playthroughId, $nowGamets, $minEvents, $minUpdateEvents, $minIntervalGamets, $limit);
    }

    /**
     * Captures one NPC's name, authored texts, field selection, document, middle-term summary and request state; null when it no longer qualifies.
     *
     * Call it only from Playthrough::captureWorkerControl()'s reader.
     *
     * @return array<string, mixed>|null
     */
    public static function captureWork(int $characterId, string $playthroughId): ?array
    {
        return NpcDynamicBiographyDAO::captureWork($characterId, $playthroughId);
    }

    /**
     * Stores a new document only if the NPC is exactly as captured, after copying the replaced one for revert.
     *
     * Call it only from Playthrough::withCurrentWorkerCapture()'s publication.
     *
     * @param array<string, mixed> $work What captureWork() returned.
     * @param array<string, mixed> $document
     */
    public static function commitWork(array $work, string $playthroughId, array $document, int $updatedGamets): bool
    {
        return NpcDynamicBiographyDAO::commitWork($work, $playthroughId, $document, $updatedGamets);
    }

    /**
     * Queues an "Update profile now" request, or with $forced a "Force update" that ignores the fewest-events check; returns when it was asked.
     */
    public static function requestRefresh(int $characterId, string $playthroughId, bool $forced = false): string
    {
        return NpcDynamicBiographyDAO::upsertRequest($characterId, $playthroughId, $forced);
    }

    /**
     * Returns whether the NPC's queued request for the playthrough is a "Force update"; false when none is queued.
     */
    public static function findRequestForced(int $characterId, string $playthroughId): bool
    {
        return NpcDynamicBiographyDAO::findRequestForced($characterId, $playthroughId);
    }

    /**
     * Deletes an NPC's queued request unless it is forced; returns whether one was deleted.
     */
    public static function dropUnforcedRequest(int $characterId, string $playthroughId): bool
    {
        return NpcDynamicBiographyDAO::dropUnforcedRequest($characterId, $playthroughId);
    }

    /**
     * Counts, up to $limit, the lasting events an NPC was present for since its last update.
     */
    public static function countPendingEvents(int $characterId, string $playthroughId, int $limit): int
    {
        return NpcDynamicBiographyDAO::countPendingEvents($characterId, $playthroughId, $limit);
    }

    /**
     * Returns when an NPC's queued request was asked, or null when none is queued for the playthrough.
     */
    public static function findRequest(int $characterId, string $playthroughId): ?string
    {
        return NpcDynamicBiographyDAO::findRequest($characterId, $playthroughId);
    }

    /**
     * Returns the eligibility facts and stored document of one NPC, or null when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    public static function findStatus(int $characterId): ?array
    {
        return NpcDynamicBiographyDAO::findStatus($characterId);
    }

    /**
     * Returns the newest copy kept for revert, or null when none is.
     *
     * @return array{copy_id: int, updated_gamets: int, state: string}|null
     */
    public static function findLatestCopy(int $characterId, string $playthroughId): ?array
    {
        return NpcDynamicBiographyDAO::findLatestCopy($characterId, $playthroughId);
    }

    /**
     * Counts the copies kept for an NPC in a playthrough.
     */
    public static function countCopies(int $characterId, string $playthroughId): int
    {
        return NpcDynamicBiographyDAO::countCopies($characterId, $playthroughId);
    }

    /**
     * Puts the text and evolved fields of a copy back, keeping the current cursor, if the stored document is still $expectedStored.
     *
     * The cursor (event_gamets, middle_term_key, updated_gamets) stays as it
     * is now, so the reverted events are not read again at once. Call it
     * inside Playthrough::withActivePlaythrough().
     */
    public static function revertTo(int $characterId, array $copy, string $expectedStored): bool
    {
        $current = self::documentOf(json_decode($expectedStored, true));
        $previous = self::documentOf(json_decode($copy['state'], true));
        $document = [
            'text' => $previous['text'],
            'profile' => (object) $previous['profile'],
            'event_gamets' => $current['event_gamets'],
            'middle_term_key' => $current['middle_term_key'],
            'updated_gamets' => $current['updated_gamets'],
            // The prompts that wrote the restored values.
            'prompts' => (object) $previous['prompts'],
        ];

        return NpcDynamicBiographyDAO::restoreCopy($characterId, $copy['copy_id'], $expectedStored, $document);
    }

    /**
     * Returns a short revision of a stored document, which a revert must name.
     */
    public static function revisionOf(string $stored): string
    {
        return substr(hash('sha256', $stored), 0, 16);
    }

    /**
     * Returns the PROFILE_SETTING value a profile's metadata holds, or null when it has none.
     *
     * @param array<string, mixed>|null $metadata
     */
    private static function settingOf(?array $metadata): mixed
    {
        $settings = $metadata['settings'] ?? null;

        return is_array($settings) ? ($settings[self::PROFILE_SETTING] ?? null) : null;
    }
}
