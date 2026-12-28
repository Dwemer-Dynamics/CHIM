<?php

/**
 * Named presets of native profile settings: save as new, overwrite, apply, export and import.
 *
 * A preset holds every native profile-scoped setting at the time it was
 * captured, each either as an explicit value (false, zero and blank
 * included) or as inheritance. Applying it changes only those settings in
 * one profile; other settings, unknown legacy keys, metadata, prompts,
 * connectors and slots are kept. Original CHIM preset files are refused with
 * the names of their settings, which have no native equivalent.
 *
 * Named-profile consent (ConfigManager::isNamedProfileConsent()) is never part
 * of a preset: it is not captured, a stored or imported snapshot drops it, its
 * override revision is not required, and applying a preset keeps the
 * profile's own value, so only an explicit edit of that profile sets it.
 *
 * Exact retired setting keys are the same on a stored or imported snapshot:
 * they are dropped and never applied. A snapshot of only those keys changes
 * nothing. A new capture cannot name them, and a misspelling is refused.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ProfileSettingsPresetDAO;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Managers\ConfigManager\ConfigManager;
use InvalidArgumentException;

final class ProfileSettingsPreset
{
    public const FORMAT = 'chim-profile-settings-preset';
    public const DONOR_FORMAT = 'chim-profile-settings-preset';
    public const VERSION = 1;
    public const MAX_NAME_LENGTH = 60;
    // Lowercasing can lengthen a name (U+0130 becomes two code points); the stored key allows three per character.
    public const MAX_NAME_KEY_LENGTH = 180;
    public const MAX_PRESETS = 500;
    // The original Profiles page accepted preset files under 256 KB.
    public const MAX_IMPORT_BYTES = 262144;
    public const DESCRIPTION = 'Saved profile settings.';

    /** Lists every saved preset by name; the list is bounded by MAX_PRESETS. */
    public static function catalog(array $query): array
    {
        if ($query !== []) {
            throw EditError::invalid('The profile preset list does not accept query options.');
        }
        return ProfileSettingsPresetDAO::catalog();
    }

    /** Saves the saved settings of one profile as a new named preset. */
    public static function saveNew(array $body): array
    {
        self::requireKeys($body, ['name', 'profile_id', 'expected']);
        $name = self::normalizeName($body['name']);
        [$profileId, $expected] = self::profileGuard($body);
        return ProfileSettingsPresetDAO::saveNew($name, self::nameKey($name), $profileId, $expected, new ConfigManager());
    }

    /** Replaces a preset's snapshot with the saved settings of one profile, when the preset is unchanged. */
    public static function overwrite(string $id, array $body): array
    {
        self::requireKeys($body, ['profile_id', 'expected', 'expected_revision']);
        [$profileId, $expected] = self::profileGuard($body);
        return ProfileSettingsPresetDAO::overwrite(self::presetId($id), self::revision($body), $profileId, $expected, new ConfigManager());
    }

    /** Applies a preset to one profile, when both are unchanged since the editor read them. */
    public static function apply(string $id, array $body): array
    {
        self::requireKeys($body, ['profile_id', 'expected', 'expected_revision']);
        [$profileId, $expected] = self::profileGuard($body);
        return ProfileSettingsPresetDAO::apply(self::presetId($id), self::revision($body), $profileId, $expected, new ConfigManager());
    }

    /** Returns a portable file of one preset; the snapshot is validated again first. */
    public static function export(string $id): array
    {
        $preset = ProfileSettingsPresetDAO::read(self::presetId($id));
        $snapshot = self::normalizeSnapshot($preset['snapshot'], new ConfigManager());
        // Keep "settings" a JSON object in the file even when every setting inherits.
        if ($snapshot['settings'] === []) {
            $snapshot['settings'] = new \stdClass();
        }
        $slug = trim((string) preg_replace('/[^a-z0-9_-]+/', '_', mb_strtolower($preset['name'])), '_');
        return [
            'filename' => ($slug === '' ? 'profile' : $slug) . '_profile_preset.json',
            'document' => ['format' => self::FORMAT, 'version' => self::VERSION, 'name' => $preset['name']] + $snapshot,
        ];
    }

    /** Stores an exported preset under a free "(Imported)" name; nothing is applied to a profile. */
    public static function import(array $body): array
    {
        self::requireKeys($body, ['document']);
        $document = $body['document'];
        if (!is_array($document) || ($document !== [] && array_is_list($document))) {
            throw new InvalidArgumentException('Profile preset document is required.');
        }
        $encoded = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($encoded) > self::MAX_IMPORT_BYTES) {
            throw new InvalidArgumentException('Profile preset files must be under 256 KB.');
        }
        // Both formats share a name and version. Only the original files wrap their values in a snapshot.
        if (($document['format'] ?? null) === self::DONOR_FORMAT && array_key_exists('snapshot', $document)) {
            throw new InvalidArgumentException(self::donorRefusal($document));
        }
        if (($document['format'] ?? null) !== self::FORMAT || ($document['version'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException('Unsupported profile preset file.');
        }
        $unknown = array_diff(array_keys($document), ['format', 'version', 'name', 'settings', 'inherit']);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unsupported profile preset property: ' . (string) reset($unknown) . '. Nothing was imported.');
        }
        $name = self::normalizeName($document['name'] ?? null);
        $snapshot = self::normalizeSnapshot(['settings' => $document['settings'] ?? null, 'inherit' => $document['inherit'] ?? null], new ConfigManager());
        if ($snapshot['settings'] === [] && $snapshot['inherit'] === []) {
            throw new InvalidArgumentException('The file holds only retired settings. Nothing was imported.');
        }
        return ProfileSettingsPresetDAO::import($name, $snapshot);
    }

    /**
     * Returns the canonical keys of every setting a preset holds: those a profile may override, in definition order,
     * except named-profile consent.
     *
     * @return list<string>
     */
    public static function profileKeys(ConfigManager $manager): array
    {
        $keys = [];
        foreach ($manager->definitions() as $definition) {
            if (in_array(ConfigManager::SCOPE_PROFILE, $definition['scopes'], true)
                && !ConfigManager::isNamedProfileConsent($definition['key'])) {
                $keys[] = $definition['key'];
            }
        }
        return $keys;
    }

    /**
     * Validates a stored or imported snapshot against the native profile settings, refusing anything it cannot apply.
     *
     * A capture this server just built ($fresh) may not name a retired key. A stored or imported snapshot drops the
     * exact retired keys and keeps every other entry. A snapshot that held only those keys changes nothing.
     *
     * @return array{settings: array<string, mixed>, inherit: list<string>}
     */
    public static function normalizeSnapshot(mixed $snapshot, ConfigManager $manager, bool $fresh = false): array
    {
        if (!is_array($snapshot)) {
            throw new InvalidArgumentException('Profile preset settings are required.');
        }
        $settings = $snapshot['settings'] ?? null;
        $inherit = $snapshot['inherit'] ?? null;
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw new InvalidArgumentException('Preset settings must be a JSON object of native setting keys.');
        }
        if (!is_array($inherit) || !array_is_list($inherit)) {
            throw new InvalidArgumentException('Preset inheritance must be a list of native setting keys.');
        }
        // A snapshot saved or exported before consent was excluded may hold it; it is dropped, never copied or cleared.
        unset($settings[ConfigManager::DIARY_LATEST_CONTEXT_ENABLED], $settings[ConfigManager::DIARY_PHYSICAL_ENABLED]);
        $inherit = array_values(array_filter($inherit, static fn (mixed $name): bool => !in_array($name, [ConfigManager::DIARY_LATEST_CONTEXT_ENABLED, ConfigManager::DIARY_PHYSICAL_ENABLED], true)));
        $retired = false;
        if (!$fresh) {
            // A retired prompt-part switch saved as off keeps its part out through the Prompt sections list.
            $converted = ConfigManager::withRetiredPromptPartSwitches($settings, false);
            if (array_key_exists(ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS, $converted) && !array_key_exists(ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS, $settings)) {
                $inherit = array_values(array_filter($inherit, static fn (mixed $name): bool => $name !== ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS));
            }
            $settings = $converted;
            $before = count($settings) + count($inherit);
            // A retired comment switch saved as off becomes its chance of 0; any switch is then dropped.
            $converted = ConfigManager::withRetiredCommentSwitches($settings);
            $added = array_keys(array_diff_key($converted, $settings));
            $inherit = array_values(array_filter($inherit, static fn (mixed $name): bool => !in_array($name, $added, true)));
            $settings = $converted;
            $skipped = ConfigManager::RETIRED_SETTING_KEYS;
            $settings = array_diff_key($settings, array_fill_keys($skipped, true));
            $inherit = array_values(array_filter($inherit, static fn (mixed $name): bool
                => !in_array($name, $skipped, true)));
            $retired = count($settings) + count($inherit) < $before;
        }
        $allowed = self::profileKeys($manager);
        $names = array_merge(array_map('strval', array_keys($settings)), $inherit);
        $unsupported = [];
        foreach ($names as $name) {
            if (!is_string($name) || !in_array($name, $allowed, true)) {
                $unsupported[] = is_string($name) ? $name : json_encode($name);
            }
        }
        if ($unsupported !== []) {
            throw new InvalidArgumentException('These preset settings are not native profile settings: '
                . implode(', ', array_slice(array_unique($unsupported), 0, 20)) . '. Nothing was saved or applied.');
        }
        if (count(array_unique($names)) !== count($names)) {
            throw new InvalidArgumentException('A preset setting is listed both as a value and as inheritance, or twice.');
        }
        if ($names === []) {
            if ($retired) {
                return ['settings' => [], 'inherit' => []];
            }
            throw new InvalidArgumentException('A profile preset must hold at least one setting.');
        }
        $validated = $manager->validateMetadata(ConfigManager::SCOPE_PROFILE, [ConfigManager::OVERRIDES_FIELD => $settings], null);
        $settings = $validated[ConfigManager::OVERRIDES_FIELD];
        ksort($settings, SORT_STRING);
        sort($inherit, SORT_STRING);
        return ['settings' => $settings, 'inherit' => $inherit];
    }

    /**
     * Captures a profile's saved settings after checking every override revision the editor read.
     *
     * @param array<string, string> $expected
     * @return array{settings: array<string, mixed>, inherit: list<string>}
     */
    public static function capture(?array $metadata, array $expected, ConfigManager $manager, string $action = 'saving a preset'): array
    {
        self::checkRevisions($metadata, $expected, $manager);
        $settings = [];
        $inherit = [];
        foreach (self::profileKeys($manager) as $key) {
            $status = $manager->overrideStatus($key, $metadata);
            if (!$status['valid']) {
                throw EditError::conflict("The saved override of {$key} is invalid. Repair it before {$action}. Nothing was changed.");
            }
            if ($status['present']) {
                $settings[$key] = $manager->explainProfile($key, null, $metadata)['value'];
            } else {
                $inherit[] = $key;
            }
        }
        return self::normalizeSnapshot(['settings' => $settings, 'inherit' => $inherit], $manager, true);
    }

    /**
     * Plans applying a preset to profile metadata: the stored spellings of its settings to remove, the values to
     * write, whether the settings object ends up empty and whether anything changes. Only those entries of the
     * settings object are rewritten, so every other stored JSON value keeps its exact form.
     *
     * @param array{settings: array<string, mixed>, inherit: list<string>} $snapshot
     * @return array{remove: list<string>, write: array<string, mixed>, empty: bool, changed: bool}
     */
    public static function applyPlan(?array $metadata, array $snapshot): array
    {
        $overrides = $metadata[ConfigManager::OVERRIDES_FIELD] ?? [];
        $managed = array_merge(array_keys($snapshot['settings']), $snapshot['inherit']);
        $remove = [];
        $stored = [];
        $kept = 0;
        foreach ($overrides as $alias => $value) {
            $alias = (string) $alias;
            try {
                // The key and its historical spellings are replaced; unrelated legacy keys stay.
                $isManaged = in_array(ConfigManager::normalizeKey($alias), $managed, true);
            } catch (InvalidArgumentException) {
                $isManaged = false;
            }
            if ($isManaged) {
                $remove[] = $alias;
                $stored[$alias] = $value;
            } else {
                $kept++;
            }
        }
        // A snapshot that manages nothing, such as one that held only retired keys, must not clear the settings object.
        $empty = $kept === 0 && $snapshot['settings'] === [] && $managed !== [];
        // JSONB reorders object keys, so compare objects by key while keeping list order and scalar types.
        $changed = self::canonicalJson($stored) !== self::canonicalJson($snapshot['settings'])
            || ($empty && array_key_exists(ConfigManager::OVERRIDES_FIELD, $metadata ?? []));
        return ['remove' => $remove, 'write' => $snapshot['settings'], 'empty' => $empty, 'changed' => $changed];
    }

    /**
     * Encodes a decoded JSON value with object keys sorted at every depth, list order kept and scalar types exact,
     * so two metadata values compare equal exactly when they hold the same JSON.
     */
    public static function canonicalJson(mixed $value): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (!is_array($value)) {
                return $value;
            }
            $value = array_map($sort, $value);
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            return $value;
        };
        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Refuses stored metadata a bulk settings write must not repair silently. */
    public static function checkMetadata(mixed $stored): ?array
    {
        $field = ConfigManager::OVERRIDES_FIELD;
        if ($stored !== null && (!is_array($stored) || ($stored !== [] && array_is_list($stored)))) {
            throw EditError::conflict('Repair malformed profile metadata before using presets. Nothing was changed.');
        }
        if (array_key_exists($field, $stored ?? []) && (!is_array($stored[$field])
            || ($stored[$field] !== [] && array_is_list($stored[$field])))) {
            throw EditError::conflict('Repair the stored settings object in profile metadata before using presets. Nothing was changed.');
        }
        return $stored;
    }

    /** Trims and collapses a preset name, then checks its length. */
    public static function normalizeName(mixed $name): string
    {
        if (!is_string($name)) {
            throw new InvalidArgumentException('Preset name is required.');
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
            throw new InvalidArgumentException('Preset name is required.');
        }
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException('Preset name must be 60 characters or fewer.');
        }
        return $name;
    }

    /** Returns the case-insensitive uniqueness key of a normalized name. */
    public static function nameKey(string $name): string
    {
        return mb_strtolower($name);
    }

    /**
     * Returns the first candidate of "name (Imported)", "name (Imported 2)" … that $taken does not hold.
     *
     * @param callable(string): bool $taken
     */
    public static function importedName(string $name, callable $taken): string
    {
        $base = preg_replace('/(?:\s*\(Imported(?: \d+)?\))+$/iu', '', $name) ?: $name;
        for ($index = 1; $index <= 999; $index++) {
            $suffix = $index === 1 ? ' (Imported)' : ' (Imported ' . $index . ')';
            $candidate = rtrim(mb_substr($base, 0, self::MAX_NAME_LENGTH - mb_strlen($suffix))) . $suffix;
            if (!$taken(self::nameKey($candidate))) {
                return $candidate;
            }
        }
        throw EditError::conflict('Could not choose a unique imported preset name.');
    }

    /** Checks that the editor read every current profile-scoped override exactly as it is saved now. */
    private static function checkRevisions(?array $metadata, array $expected, ConfigManager $manager): void
    {
        // Presets never read or write named-profile consent, so its revision is not compared; an older page may still send it.
        unset($expected[ConfigManager::DIARY_LATEST_CONTEXT_ENABLED], $expected[ConfigManager::DIARY_PHYSICAL_ENABLED]);
        $keys = self::profileKeys($manager);
        $given = array_keys($expected);
        sort($given, SORT_STRING);
        $sorted = $keys;
        sort($sorted, SORT_STRING);
        if ($given !== $sorted) {
            throw EditError::conflict('The profile settings list changed. Reload the profile before using presets. Nothing was changed.');
        }
        foreach ($keys as $key) {
            if ($manager->overrideStatus($key, $metadata)['revision'] !== $expected[$key]) {
                throw EditError::conflict('Saved profile settings changed since this page read them. Reload the profile. Nothing was changed.');
            }
        }
    }

    /** Explains why an original CHIM preset file cannot be imported, naming its settings. */
    private static function donorRefusal(array $document): string
    {
        $snapshot = is_array($document['snapshot'] ?? null) ? $document['snapshot'] : [];
        $names = [];
        foreach (['profile_values', 'profile_overrides'] as $part) {
            if (is_array($snapshot[$part] ?? null)) {
                $names = array_merge($names, array_map('strval', array_keys($snapshot[$part])));
            }
        }
        $names = array_values(array_unique($names));
        return 'This is an original CHIM profile preset. Its settings ('
            . ($names === [] ? 'none listed' : implode(', ', array_slice($names, 0, 30)) . (count($names) > 30 ? ', …' : ''))
            . ') have no exact native equivalent, so nothing was imported. Recreate the values in a profile and save a new preset.';
    }

    /** Requires exactly the documented body properties. */
    private static function requireKeys(array $body, array $keys): void
    {
        $given = array_keys($body);
        sort($given);
        sort($keys);
        if ($given !== $keys) {
            throw new InvalidArgumentException('Send exactly these properties: ' . implode(', ', $keys) . '.');
        }
    }

    /**
     * Reads the target profile ID and the override revisions the editor read.
     *
     * @return array{0: int, 1: array<string, string>}
     */
    private static function profileGuard(array $body): array
    {
        $profileId = $body['profile_id'];
        if (!is_int($profileId) || $profileId < 1 || $profileId > 2147483647) {
            throw new InvalidArgumentException('Supply a valid profile ID.');
        }
        $expected = $body['expected'];
        if (!is_array($expected) || ($expected !== [] && array_is_list($expected))) {
            throw new InvalidArgumentException('Supply the override revisions of every profile setting.');
        }
        foreach ($expected as $key => $revision) {
            if (!is_string($revision) || preg_match('/\A[0-9a-f]{64}\z/', $revision) !== 1) {
                throw new InvalidArgumentException("Supply a valid override revision for {$key}.");
            }
        }
        return [$profileId, $expected];
    }

    /** Reads a canonical preset ID from the path. */
    private static function presetId(string $id): int
    {
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $id) !== 1 || (int) $id > 2147483647) {
            throw EditError::invalid('Invalid profile preset ID.');
        }
        return (int) $id;
    }

    /** Reads the preset revision the editor read. */
    private static function revision(array $body): int
    {
        $revision = $body['expected_revision'];
        if (!is_int($revision) || $revision < 1) {
            throw new InvalidArgumentException('Supply the preset revision you selected.');
        }
        return $revision;
    }
}
